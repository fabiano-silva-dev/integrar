import { runNoteSession } from './portals/nfse-emissor/NoteSession.js';

const send = (event: object): void => { process.stdout.write(JSON.stringify(event) + '\n'); };
async function* commands(): AsyncGenerator<unknown> {
    let buffer = '';
    for await (const chunk of process.stdin) {
        buffer += String(chunk);
        if (Buffer.byteLength(buffer) > 250000) throw new Error('INVALID_INPUT');
        let end: number;
        while ((end = buffer.indexOf('\n')) >= 0) {
            const line = buffer.slice(0, end);
            buffer = buffer.slice(end + 1);
            yield JSON.parse(line);
        }
    }
    if (buffer.trim()) throw new Error('INVALID_INPUT');
}
try {
    process.stdin.setEncoding('utf8');
    const configured = Number(process.env.NFSE_SESSION_TIMEOUT_MS ?? 285000);
    const timeoutMs = Number.isInteger(configured) && configured >= 30000 && configured <= 885000 ? configured : 285000;
    await runNoteSession(commands(), send, undefined, timeoutMs);
} catch {
    // Uma interrupção sem resultado de emissão continua incerta no PHP.
    send({ event: 'result', ok: false, code: 'UNAVAILABLE' });
    process.exitCode = 1;
} finally {
    process.stdin.destroy();
}
