import type { BrowserContext } from 'playwright';
import { isDeepStrictEqual } from 'node:util';
import { executeNoteOperation, noteInputSchema, type NoteEvent, type NoteInput } from './NoteOperation.js';
import { assertCompanyIdentity, testWebAccess } from './WebAccess.js';

const batchScope = (input: NoteInput): unknown => input.session ? {
    operadoraId: input.session.operadoraId, empresaId: input.session.empresaId,
    loteId: input.session.loteId, token: input.session.token,
} : null;

// Uma sessão por sequência do mesmo lote. Credenciais e cookies ficam somente em memória.
export async function runNoteSession(
    commands: AsyncIterable<unknown>,
    send: (event: NoteEvent) => void,
    fixture?: (context: BrowserContext) => Promise<void>,
    timeoutMs = 285_000,
): Promise<void> {
    const iterator = commands[Symbol.asyncIterator]();
    const first = noteInputSchema.parse((await iterator.next()).value);
    if (first.action !== 'salvar') throw new Error('INVALID_INPUT');
    const scope = batchScope(first);
    const visited = new Set<number>();
    const attemptedDrafts = new Set<string>();
    let issueAllowed = false;
    let completed = false;
    const started = performance.now();
    const accessTimingsMs: Record<string, number> = {};
    const access = await testWebAccess(first.access, fixture, async (page) => {
        let input = first;
        let prepared: { input: NoteInput; draftId: string | null; hash: unknown } | null = null;
        for (let count = 0; count < 1000; count++) {
            const reused = count > 0;
            const operationStarted = count === 0 ? started : performance.now();
            const invalid = !isDeepStrictEqual(input.access, first.access)
                || !isDeepStrictEqual(batchScope(input), scope)
                || (input.action === 'salvar' && (
                    (reused && !first.session)
                    || (input.session && visited.has(input.session.notaId))
                    || (input.draftId !== null && attemptedDrafts.has(input.draftId))
                ))
                || (input.action === 'emitir' && (
                    !prepared || input.draftId !== prepared.draftId || input.expectedHash !== prepared.hash
                    || !isDeepStrictEqual(input.note, prepared.input.note)
                    || input.session?.notaId !== prepared.input.session?.notaId
                ));
            if (invalid) {
                send({ event: 'result', ok: false, code: 'INVALID_INPUT', attempted: false,
                    sessionReused: reused, sessionReusable: false });
                return;
            }
            let draftId = input.draftId;
            if (input.action === 'salvar') {
                prepared = null;
                if (input.session) visited.add(input.session.notaId);
            } else {
                // Consumir a autorização antes da operação: nunca repetir uma tentativa de emissão.
                prepared = null;
                if (draftId) attemptedDrafts.add(draftId);
            }
            issueAllowed = input.action === 'emitir';
            const result = await executeNoteOperation(page, input, (event) => {
                if (event.event === 'draft' && typeof event.id === 'string') draftId = event.id;
                send(event);
            });
            issueAllowed = false;
            if (input.action === 'salvar' && result.ok)
                prepared = { input, draftId, hash: result.hash };
            let reusable = result.ok && (Boolean(first.session) || input.action === 'salvar');
            if (first.session) {
                // Uma nota com pendência não invalida o login. Só continuar com a empresa confirmada.
                try {
                    await assertCompanyIdentity(page, first.access);
                    reusable = true;
                } catch {
                    reusable = false;
                }
            }
            send({ ...result, ...(reused ? {} : { accessTimingsMs }), durationMs: Math.round(performance.now() - operationStarted),
                sessionReused: reused, sessionReusable: reusable });
            completed = true;
            if (!reusable) return;

            // Cada comando só chega após as validações e transações correspondentes no PHP.
            const next = await iterator.next();
            if (next.done) return;
            const parsed = noteInputSchema.safeParse(next.value);
            if (!parsed.success) {
                send({ event: 'result', ok: false, code: 'INVALID_INPUT', attempted: false,
                    sessionReused: true, sessionReusable: false });
                return;
            }
            input = parsed.data;
        }
    }, () => issueAllowed, false, timeoutMs,
    (stage, duration) => { accessTimingsMs[stage] = duration; });
    if (!completed)
        send({ event: 'result', ok: false, code: access.code, stage: access.stage, attempted: false,
            durationMs: Math.round(performance.now() - started), sessionReused: false, sessionReusable: false, accessTimingsMs });
}
