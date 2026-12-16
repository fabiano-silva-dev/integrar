import type { BrowserContext } from 'playwright';
import { AccessFailure, assertCompanyIdentity, testWebAccess, type WebAccessInput } from './WebAccess.js';
import { camposDaVisualizacao, dadosDanfseDaVisualizacao, type CamposNotaVisualizada, type SecaoDanfse } from './parseVisualizacaoNfse.js';

const origin = 'https://www.nfse.gov.br';

export async function lerVisualizacaoPortal(
    access: WebAccessInput,
    chave: string,
    fixture?: (context: BrowserContext) => Promise<void>,
    danfse = false,
) {
    if (!/^[A-Za-z0-9]{50}$/.test(chave)) {
        return { code: 'INVALID_INPUT' as const, identityConfirmed: false, representationConfirmed: false };
    }
    const leitura: { campos: CamposNotaVisualizada | null; dados: { emitenteDocumento: string; secoes: SecaoDanfse[] } | null } = { campos: null, dados: null };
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
            const lidos = danfse ? dadosDanfseDaVisualizacao(html, chave) : camposDaVisualizacao(html, chave);
            if (!lidos) throw new AccessFailure('LAYOUT_CHANGED');
            if (lidos.emitenteDocumento !== access.companyDocument) throw new AccessFailure('IDENTITY_MISMATCH');
            await assertCompanyIdentity(page, access);
            if ('secoes' in lidos) leitura.dados = lidos;
            else leitura.campos = lidos;
        },
        false,
        true,
    );
    const campos = leitura.campos;
    const dados = leitura.dados;
    if (
        result.code !== 'ACCESS_CONFIRMED' ||
        !result.identityConfirmed ||
        result.representationConfirmed !== access.mode.endsWith('_representante') ||
        (danfse ? dados === null : campos === null)
    ) {
        return { ...result, code: result.code === 'ACCESS_CONFIRMED' ? 'LAYOUT_CHANGED' : result.code };
    }
    if (danfse && dados) return { ...result, chave, ...dados };
    if (!campos) return { ...result, code: 'LAYOUT_CHANGED' as const };
    return {
        ...result,
        emitenteDocumento: campos.emitenteDocumento,
        tomadorDocumento: campos.tomadorDocumento,
        endereco: campos.endereco,
    };
}
