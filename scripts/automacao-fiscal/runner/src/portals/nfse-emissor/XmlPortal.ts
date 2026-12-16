import type { BrowserContext } from 'playwright';
import { AccessFailure, assertCompanyIdentity, testWebAccess, type WebAccessInput } from './WebAccess.js';

const origin = 'https://www.nfse.gov.br';

export async function baixarXmlPortal(access: WebAccessInput, chave: string, fixture?: (context: BrowserContext) => Promise<void>) {
    if (!/^[A-Za-z0-9]{50}$/.test(chave)) return { code: 'INVALID_INPUT', identityConfirmed: false, representationConfirmed: false };
    let xmlBase64: string | undefined;
    const result = await testWebAccess(access, fixture, async (page) => {
        const target = new URL('/EmissorNacional/Notas/Visualizar/Index/' + chave, origin);
        const response = await page.goto(target.href, { waitUntil: 'domcontentloaded' });
        const actual = new URL(page.url());
        if (!response?.ok() || actual.origin !== origin || actual.pathname !== target.pathname)
            throw new AccessFailure('LAYOUT_CHANGED');
        await assertCompanyIdentity(page, access);
        const url = origin + '/EmissorNacional/Notas/Download/NFSe/' + chave;
        const xml = await page.evaluate(async (href) => {
            const response = await fetch(href, { method: 'GET', credentials: 'same-origin', redirect: 'error' });
            if (!response.ok || !response.body || /text\/html/i.test(response.headers.get('content-type') ?? '')) return null;
            const reader = response.body.getReader();
            const chunks: Uint8Array[] = [];
            let size = 0;
            while (true) {
                const { done, value } = await reader.read();
                if (done) break;
                size += value.byteLength;
                if (size > 8388608) {
                    await reader.cancel();
                    return null;
                }
                chunks.push(value);
            }
            let binary = '';
            for (const chunk of chunks)
                for (let i = 0; i < chunk.length; i += 8192)
                    binary += String.fromCharCode(...chunk.subarray(i, i + 8192));
            return binary.length ? btoa(binary) : null;
        }, url);
        await assertCompanyIdentity(page, access);
        if (!xml) throw new AccessFailure('LAYOUT_CHANGED');
        xmlBase64 = xml;
    }, false, true);
    if (result.code !== 'ACCESS_CONFIRMED' || !result.identityConfirmed ||
        result.representationConfirmed !== access.mode.endsWith('_representante') || !xmlBase64) {
        return { ...result, code: result.code === 'ACCESS_CONFIRMED' ? 'LAYOUT_CHANGED' : result.code };
    }
    return { ...result, xmlBase64 };
}
