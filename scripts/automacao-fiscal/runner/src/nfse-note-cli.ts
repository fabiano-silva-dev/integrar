import { noteInputSchema, runWebNote } from './portals/nfse-emissor/NoteOperation.js';

const send = (event: object): void => { process.stdout.write(JSON.stringify(event) + '\n'); };
try {
    process.stdin.setEncoding('utf8');
    let content = '';
    for await (const chunk of process.stdin) {
        content += String(chunk);
        if (Buffer.byteLength(content) > 250000) throw new Error('INVALID_INPUT');
    }
    const input = noteInputSchema.parse(JSON.parse(content));
    content = '';
    await runWebNote(input, send);
} catch {
    send({ event: 'result', ok: false, code: 'INVALID_INPUT' });
    process.exitCode = 1;
}
