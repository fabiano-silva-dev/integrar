import type { BrowserContext, Page, Request, Response } from 'playwright';
import { z } from 'zod';
import { AccessFailure, assertCompanyIdentity, testWebAccess, webAccessSchema } from './WebAccess.js';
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

// Nunca capturar login, outra empresa ou página que mudou durante a captura.
export async function captureNoteFailure(page: Page, access: NoteInput['access']): Promise<{ screenshot?: string; screenshotReason: string }> {
    const allowed = (raw: string): boolean => {
        try {
            const url = new URL(raw);
            return url.origin === 'https://www.nfse.gov.br' && /^\/EmissorNacional\/DPS\//i.test(url.pathname);
        } catch { return false; }
    };
    if (page.isClosed()) return { screenshotReason: 'PAGE_CLOSED' };
    const initial = page.url();
    if (!allowed(initial)) return { screenshotReason: 'OUTSIDE_DPS' };
    try { await assertCompanyIdentity(page, access); }
    catch { return { screenshotReason: 'IDENTITY_NOT_CONFIRMED' }; }
    const deadline = Date.now() + 10000;
    let oversized = false;
    for (const quality of [55, 30, 15]) {
        try {
            if (page.url() !== initial) return { screenshotReason: 'PAGE_CHANGED' };
            if (Date.now() >= deadline) break;
            const image = await page.screenshot({
                type: 'jpeg', quality, scale: 'css', timeout: Math.max(1, Math.min(5000, deadline - Date.now())),
                mask: [page.locator('input[type="password"], input[type="hidden"], input[autocomplete="one-time-code"]')],
            });
            if (page.url() !== initial) return { screenshotReason: 'PAGE_CHANGED' };
            try { await assertCompanyIdentity(page, access); }
            catch { return { screenshotReason: 'IDENTITY_NOT_CONFIRMED' }; }
            if (page.url() !== initial) return { screenshotReason: 'PAGE_CHANGED' };
            if (image.length <= 450000) return { screenshot: image.toString('base64'), screenshotReason: 'CAPTURED' };
            oversized = true;
        } catch {
            if (page.isClosed()) return { screenshotReason: 'PAGE_CLOSED' };
        }
    }
    return { screenshotReason: oversized ? 'IMAGE_TOO_LARGE' : 'CAPTURE_FAILED' };
}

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
    let screenshotReason = 'NOT_ATTEMPTED';
    let currentField = '';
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
                (value, field) => {
                    if (stage !== value) mark(value);
                    stage = value;
                    currentField = field ?? '';
                    send({ event: 'started', stage: value, ...(field ? { field } : {}) });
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
        failure = error instanceof NoteFailure || error instanceof AccessFailure ? error.code
            : error instanceof Error && error.name === 'TimeoutError' ? 'PORTAL_TIMEOUT' : 'UNAVAILABLE';
        field = error instanceof NoteFailure && error.field ? error.field : currentField;
        ({ screenshot, screenshotReason } = await captureNoteFailure(page, input.access));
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
        if (missing.length && !field) field = missing.join(', ').slice(0, 250);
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
    } finally {
        mark('fim');
        page.off('request', requestStarted);
        page.off('requestfailed', requestFailed);
        page.off('response', responseReceived);
    }

    return {
        ...(result ?? { event: 'result', ok: false, code: failure ?? 'UNAVAILABLE', stage, field, message, screenshot, screenshotReason, network }),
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
