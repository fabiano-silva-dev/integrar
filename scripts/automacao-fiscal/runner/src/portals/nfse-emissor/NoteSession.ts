import type { BrowserContext } from 'playwright';
import { isDeepStrictEqual } from 'node:util';
import { executeNoteOperation, noteInputSchema, type NoteEvent } from './NoteOperation.js';
import { testWebAccess } from './WebAccess.js';

// Apenas duas operações da mesma nota. Credenciais e cookies ficam somente em memória.
export async function runNoteSession(
    commands: AsyncIterable<unknown>,
    send: (event: NoteEvent) => void,
    fixture?: (context: BrowserContext) => Promise<void>,
): Promise<void> {
    const iterator = commands[Symbol.asyncIterator]();
    const first = noteInputSchema.parse((await iterator.next()).value);
    if (first.action !== 'salvar') throw new Error('INVALID_INPUT');
    let issueAllowed = false;
    let completed = false;
    const started = performance.now();
    const access = await testWebAccess(first.access, fixture, async (page) => {
        let draftId = first.draftId;
        const saved = await executeNoteOperation(page, first, (event) => {
            if (event.event === 'draft' && typeof event.id === 'string') draftId = event.id;
            send(event);
        });
        send({ ...saved, durationMs: Math.round(performance.now() - started), sessionReused: false });
        completed = true;
        if (!saved.ok) return;

        // PHP persiste o rascunho e revalida versão, escritório, lote e autorização antes de enviar esta mensagem.
        const next = await iterator.next();
        if (next.done) return;
        const issuingStarted = performance.now();
        const parsed = noteInputSchema.safeParse(next.value);
        if (!parsed.success || parsed.data.action !== 'emitir'
            || parsed.data.draftId !== draftId || parsed.data.expectedHash !== saved.hash
            || !isDeepStrictEqual(parsed.data.access, first.access)
            || !isDeepStrictEqual(parsed.data.note, first.note)) {
            send({ event: 'result', ok: false, code: 'INVALID_INPUT', attempted: false, sessionReused: true });
            return;
        }
        issueAllowed = true;
        const issued = await executeNoteOperation(page, parsed.data, send);
        issueAllowed = false;
        send({ ...issued, durationMs: Math.round(performance.now() - issuingStarted), sessionReused: true });
    }, () => issueAllowed, false, 285_000);
    if (!completed)
        send({ event: 'result', ok: false, code: access.code, stage: access.stage, attempted: false,
            durationMs: Math.round(performance.now() - started), sessionReused: false });
}
