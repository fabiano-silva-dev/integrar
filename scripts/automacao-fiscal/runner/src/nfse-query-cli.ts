import { z } from 'zod';
import { webAccessSchema } from './portals/nfse-emissor/WebAccess.js';
import { extractNfseParamsSchema } from './portals/nfse-emissor/extractNfseParams.js';
import { consultarPortal } from './portals/nfse-emissor/ConsultaPortal.js';

const schema = z.object({ access: webAccessSchema, params: extractNfseParamsSchema }).strict();
try {
    let content = '';
    for await (const chunk of process.stdin) {
        content += String(chunk);
        if (Buffer.byteLength(content) > 250000) throw new Error('INVALID_INPUT');
    }
    const input = schema.parse(JSON.parse(content));
    content = '';
    process.stdout.write(JSON.stringify(await consultarPortal(input.access, input.params)) + '\n');
} catch {
    process.stdout.write(JSON.stringify({ code: 'INVALID_INPUT', identityConfirmed: false, representationConfirmed: false }) + '\n');
}
