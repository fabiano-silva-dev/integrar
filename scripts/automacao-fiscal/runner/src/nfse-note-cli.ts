import { z } from 'zod';
import { testWebAccess, webAccessSchema } from './portals/nfse-emissor/WebAccess.js';
import {
    issuePortalNote,
    noteSchema,
    NoteFailure,
    savePortalNote,
} from './portals/nfse-emissor/NotaPortal.js';

const schema = z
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
    })
    .strict();
const send = (v: object): void => {
    process.stdout.write(JSON.stringify(v) + '\n');
};
let attempted = false;
try {
    let content = '';
    for await (const chunk of process.stdin) {
        content += String(chunk);
        if (Buffer.byteLength(content) > 250000) throw new Error('INVALID_INPUT');
    }
    const input = schema.parse(JSON.parse(content));
    content = '';
    let result: object | null = null;
    let failure: string | null = null;
    let message = '';
    let stage = 'acesso';
    let field = '';
    const access = await testWebAccess(
        input.access,
        undefined,
        async (page) => {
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
                            send({ event: 'started' });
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
                    const key = await issuePortalNote(
                        page,
                        input.access,
                        input.draftId,
                        input.expectedHash,
                        () => {
                            attempted = true;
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
            }
        },
        input.action === 'emitir',
    );
    send({
        ...(result ?? {
            event: 'result',
            ok: false,
            code: failure ?? access.code,
            stage: failure ? stage : access.stage,
            field,
            message,
        }),
        attempted,
    });
} catch {
    send({ event: 'result', ok: false, code: 'INVALID_INPUT', attempted });
    process.exitCode = 1;
}
