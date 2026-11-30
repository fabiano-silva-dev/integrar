import type { BrowserContext } from 'playwright';
import { AccessFailure, assertCompanyIdentity, testWebAccess, type WebAccessInput } from './WebAccess.js';
import { camposDaVisualizacao, type CamposNotaVisualizada } from './parseVisualizacaoNfse.js';

const origin = 'https://www.nfse.gov.br';

export async function lerVisualizacaoPortal(
    access: WebAccessInput,
    chave: string,
    fixture?: (context: BrowserContext) => Promise<void>,
) {
    if (!/^\d{50}$/.test(chave)) {
        return { code: 'INVALID_INPUT' as const, identityConfirmed: false, representationConfirmed: false };
    }
    const leitura: { campos: CamposNotaVisualizada | null } = { campos: null };
    const result = await testWebAccess(
        access,
        fixture,
        async (page) => {
            const target = new URL('/EmissorNacional/Notas/Visualizar/Index/' + chave, origin);
            const response = await page.goto(target.href, { waitUntil: 'domcontentloaded' });
            const actual = new URL(page.url());
            if (!response?.ok() || actual.origin !== origin || actual.pathname !== target.pathname) {
                throw new AccessFailure('LAYOUT_CHANGED');
            }
            await assertCompanyIdentity(page, access);
            const html = await page.content();
            const lidos = camposDaVisualizacao(html, chave);
            if (!lidos) throw new AccessFailure('LAYOUT_CHANGED');
            if (lidos.emitenteDocumento !== access.companyDocument) throw new AccessFailure('IDENTITY_MISMATCH');
            await assertCompanyIdentity(page, access);
            leitura.campos = lidos;
        },
        false,
        true,
    );
    const campos = leitura.campos;
    if (
        result.code !== 'ACCESS_CONFIRMED' ||
        !result.identityConfirmed ||
        result.representationConfirmed !== access.mode.endsWith('_representante') ||
        campos === null
    ) {
        return { ...result, code: result.code === 'ACCESS_CONFIRMED' ? 'LAYOUT_CHANGED' : result.code };
    }
    return {
        ...result,
        emitenteDocumento: campos.emitenteDocumento,
        tomadorDocumento: campos.tomadorDocumento,
        endereco: campos.endereco,
    };
}
