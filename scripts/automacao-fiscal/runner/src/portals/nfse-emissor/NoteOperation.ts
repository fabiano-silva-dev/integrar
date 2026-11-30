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
    let attempted = false;
    let result: NoteEvent | null = null;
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
                    stage = value;
                    send({ event: 'started', stage: value });
                },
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
            const key = await issuePortalNote(
                page,
                input.access,
                input.draftId,
                input.expectedHash,
                () => {
                    attempted = true;
                    stage = 'enviar';
                    send({ event: 'issuing' });
                },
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
        page.off('requestfailed', requestFailed);
        page.off('response', responseReceived);
    }

    return {
        ...(result ?? { event: 'result', ok: false, code: failure ?? 'UNAVAILABLE', stage, field, message, screenshot, network }),
        attempted,
    } as NoteResult;
}

export async function runWebNote(input: NoteInput, send: (event: NoteEvent) => void, fixture?: (context: BrowserContext) => Promise<void>): Promise<void> {
    const started = performance.now();
    let completed = false;
    const access = await testWebAccess(input.access, fixture, async (page) => {
        const result = await executeNoteOperation(page, input, send);
        send({ ...result, durationMs: Math.round(performance.now() - started), sessionReused: false });
        completed = true;
    }, input.action === 'emitir');
    if (!completed)
        send({ event: 'result', ok: false, code: access.code, stage: access.stage, attempted: false,
            durationMs: Math.round(performance.now() - started), sessionReused: false });
}
