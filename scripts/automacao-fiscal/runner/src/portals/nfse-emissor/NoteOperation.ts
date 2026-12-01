import type { BrowserContext, Page, Request, Response } from 'playwright';
import { z } from 'zod';
import { assertCompanyIdentity, testWebAccess, webAccessSchema } from './WebAccess.js';
import { assertMunicipalitiesAvailable, issuePortalNote, noteSchema, NoteFailure, savePortalNote } from './NotaPortal.js';

export const noteInputSchema = z
    .object({
        access: webAccessSchema,
        action: z.enum(['salvar', 'emitir']),
        draftId: z
            .string()
            .regex(/^[A-Za-z0-9+=/_-]{8,500}$/)
            .nullable(),
        expectedHash: z
            .string()
            .regex(/^[a-f0-9]{64}$/)
            .nullable(),
        note: noteSchema,
        session: z.object({
            operadoraId: z.number().int().positive(),
            empresaId: z.number().int().positive(),
            loteId: z.number().int().positive(),
            token: z.string().uuid(),
            notaId: z.number().int().positive(),
        }).strict().optional(),
    })
    .strict();
export type NoteInput = z.infer<typeof noteInputSchema>;
export type NoteEvent = Record<string, unknown>;
export type NoteResult = NoteEvent & { event: 'result'; ok: boolean; code: string; attempted: boolean };

export async function executeNoteOperation(page: Page, input: NoteInput, send: (event: NoteEvent) => void): Promise<NoteResult> {
    const operationStarted = performance.now();
    let metricStarted = operationStarted;
    let metricStage = 'abrir_nota';
    const timingsMs: Record<string, number> = {};
    const mark = (next: string): void => {
        const now = performance.now();
        timingsMs[metricStage] = (timingsMs[metricStage] ?? 0) + Math.round(now - metricStarted);
        metricStarted = now;
        metricStage = next;
    };
    const counters = { requests: 0, navigations: 0, cepQueries: 0 };
    const requestStarted = (request: Request): void => {
        try {
            const url = new URL(request.url());
            if (url.origin !== 'https://www.nfse.gov.br') return;
            counters.requests++;
            if (request.isNavigationRequest() && request.resourceType() === 'document') counters.navigations++;
            if (/\/api\/emissaodps\/cep\//i.test(url.pathname)) counters.cepQueries++;
        } catch { /* Métricas auxiliares, sem registrar URL ou dados. */ }
    };
    let attempted = false;
    let result: (NoteEvent & Pick<NoteResult, 'event' | 'ok' | 'code'>) | null = null;
    let failure: string | null = null;
    let message = '';
    let stage = 'acesso';
    let field = '';
    let screenshot: string | undefined;
    const network: { route: string; method: string; status: string }[] = [];
    // Diagnóstico somente de chamadas auxiliares do próprio portal, sem query,
    // corpo, cabeçalhos, documentos ou identificadores de rascunho.
    const registerNetwork = (raw: string, method: string, kind: string, status: string): void => {
        if (!['xhr', 'fetch'].includes(kind)) return;
        try {
            const url = new URL(raw);
            if (url.origin !== 'https://www.nfse.gov.br') return;
            const match = url.pathname.match(/^\/EmissorNacional\/([A-Za-z_]{1,45})\/([A-Za-z_]{1,65})\/?$/i);
            if (!match || !['GET','POST','HEAD','OPTIONS','PUT','DELETE','PATCH'].includes(method)) return;
            const item = { route: '/EmissorNacional/' + match[1] + '/' + match[2], method, status };
            if (!network.some((n) => n.route === item.route && n.method === method && n.status === status)) {
                network.push(item);
                if (network.length > 8) network.shift();
            }
        } catch {
            // Diagnóstico auxiliar; ignorar URLs que não puderem ser interpretadas.
        }
    };
    const requestFailed = (request: Request): void => {
        const error = request.failure()?.errorText ?? '';
        if (error === 'net::ERR_ABORTED') return;
        registerNetwork(request.url(), request.method(), request.resourceType(),
            /BLOCKED_BY_CLIENT/i.test(error) ? 'BLOCKED_BY_CLIENT' : 'NETWORK_ERROR');
    };
    const responseReceived = (response: Response): void => {
        if (response.status() >= 400)
            registerNetwork(response.url(), response.request().method(), response.request().resourceType(), String(response.status()));
    };
    page.on('request', requestStarted);
    page.on('requestfailed', requestFailed);
    page.on('response', responseReceived);
    try {
        if (input.action === 'salvar') {
            const saved = await savePortalNote(
                page,
                input.access,
                input.note,
                input.draftId,
                (id) => send({ event: 'draft', id }),
                (value) => {
                    mark(value);
                    stage = value;
                    send({ event: 'started', stage: value });
                },
                (name, duration) => { timingsMs[name] = (timingsMs[name] ?? 0) + duration; },
            );
            result = {
                event: 'result',
                ok: true,
                code: 'ACCESS_CONFIRMED',
                hash: saved.hash,
                summary: saved.summary,
            };
        } else {
            if (!input.draftId || !input.expectedHash)
                throw new NoteFailure('INVALID_INPUT');
            stage = 'resumo';
            mark('resumo');
            const key = await issuePortalNote(
                page,
                input.access,
                input.draftId,
                input.expectedHash,
                () => {
                    mark('transmissao');
                    attempted = true;
                    stage = 'enviar';
                    send({ event: 'issuing' });
                },
                mark,
            );
            result = { event: 'result', ok: true, code: 'ACCESS_CONFIRMED', key };
        }
    } catch (error) {
        failure = error instanceof NoteFailure ? error.code : 'UNAVAILABLE';
        field =
            error instanceof NoteFailure
                ? error.field
                : error instanceof Error
                  ? (
                        error.message.match(/waiting for ([^\n]+)/)?.[1] ??
                        error.message.split('\n')[0] ??
                        ''
                    ).slice(0, 250)
                  : '';
        message = (
            await page
                .locator(
                    '#main-content .field-validation-error, #main-content .validation-summary-errors, #main-content .alert-danger, #main-content .has-error .help-block, #main-content .text-danger',
                )
                .allTextContents()
                .catch(() => [])
        )
            .join(' ')
            .slice(0, 1500);
        const missing = await page
            .locator('#main-content [data-valmsg-for]')
            .evaluateAll((nodes) =>
                nodes
                    .filter((n) => n.textContent?.trim())
                    .map((n) => n.getAttribute('data-valmsg-for'))
                    .filter(Boolean),
            )
            .catch(() => []);
        if (missing.length) field = missing.join(', ').slice(0, 250);
        message = message.replace(/\s+/g, ' ').trim();
        // O modal do sistema fica fora de #main-content; não perder sua mensagem.
        if (input.action === 'salvar') {
            try {
                await assertMunicipalitiesAvailable(page);
            } catch (municipalError) {
                if (municipalError instanceof NoteFailure && municipalError.code === 'MUNICIPALITIES_UNAVAILABLE') {
                    failure = municipalError.code;
                    field = municipalError.field;
                }
            }
            if (failure === 'MUNICIPALITIES_UNAVAILABLE') {
                message = 'O Portal Nacional informou: Não foi possível recuperar a lista de municípios. Nenhuma nota foi transmitida. Tente reprocessar a pendência.';
            }
        }
        // Captura apenas telas da DPS, após confirmar a empresa, nunca login.
        try {
            const url = new URL(page.url());
            if (url.hostname === 'www.nfse.gov.br' && /\/DPS\//i.test(url.pathname)) {
                await assertCompanyIdentity(page, input.access);
                const image = await page.screenshot({
                    type: 'jpeg', quality: 55, timeout: 3000,
                    mask: [page.locator('input[type="password"], input[type="hidden"], input[autocomplete="one-time-code"]')],
                });
                if (image.length <= 450000) screenshot = image.toString('base64');
            }
        } catch {
            // Captura auxiliar; não modifica o resultado fiscal.
        }
    } finally {
        mark('fim');
        page.off('request', requestStarted);
        page.off('requestfailed', requestFailed);
        page.off('response', responseReceived);
    }

    return {
        ...(result ?? { event: 'result', ok: false, code: failure ?? 'UNAVAILABLE', stage, field, message, screenshot, network }),
        attempted,
        timingsMs,
        counters,
        operationMs: Math.round(performance.now() - operationStarted),
    };
}

export async function runWebNote(input: NoteInput, send: (event: NoteEvent) => void, fixture?: (context: BrowserContext) => Promise<void>): Promise<void> {
    const started = performance.now();
    let completed = false;
    const accessTimingsMs: Record<string, number> = {};
    const access = await testWebAccess(input.access, fixture, async (page) => {
        const result = await executeNoteOperation(page, input, send);
        send({ ...result, accessTimingsMs, durationMs: Math.round(performance.now() - started), sessionReused: false });
        completed = true;
    }, input.action === 'emitir', false, 135_000,
    (stage, duration) => { accessTimingsMs[stage] = duration; });
    if (!completed)
        send({ event: 'result', ok: false, code: access.code, stage: access.stage, attempted: false,
            durationMs: Math.round(performance.now() - started), sessionReused: false, accessTimingsMs });
}
