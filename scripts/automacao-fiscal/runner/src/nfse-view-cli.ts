import { z } from 'zod';
import { webAccessSchema } from './portals/nfse-emissor/WebAccess.js';
import { lerVisualizacaoPortal } from './portals/nfse-emissor/VisualizacaoPortal.js';

const schema = z.object({ access: webAccessSchema, chave: z.string().regex(/^[A-Za-z0-9]{50}$/), danfse: z.boolean().optional() }).strict();
try {
    let content = '';
    for await (const chunk of process.stdin) {
        content += String(chunk);
        if (Buffer.byteLength(content) > 250000) throw new Error('INVALID_INPUT');
    }
    const input = schema.parse(JSON.parse(content));
    content = '';
    process.stdout.write(JSON.stringify(await lerVisualizacaoPortal(input.access, input.chave, undefined, input.danfse ?? false)) + '\n');
} catch {
    process.stdout.write(JSON.stringify({ code: 'INVALID_INPUT', identityConfirmed: false, representationConfirmed: false }) + '\n');
}
