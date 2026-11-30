import type { BrowserContext, Page } from 'playwright';
import { AccessFailure, assertCompanyIdentity, testWebAccess, type WebAccessInput } from './WebAccess.js';
import { buildNfseNotasListUrl, type ExtractNfseParams } from './extractNfseParams.js';
import { buildExtratoNfseTxt, mergeNfseListItems, parseNfseListHtml, parseNfsePaginationInfo, type NfseListItem } from './parseNfseListHtml.js';
import { NfseEmissorExtractSelectors as selectors } from './NfseEmissorExtractSelectors.js';

export async function consultarPortal(access: WebAccessInput, params: ExtractNfseParams, fixture?: (context: BrowserContext) => Promise<void>) {
    let collected: NfseListItem[] | undefined;
    const result = await testWebAccess(access, fixture, async (page: Page) => {
        const pages: NfseListItem[][] = [];
        let total: number | null = null;
        for (let pg = 1; pg <= 50; pg++) {
            const target = new URL(buildNfseNotasListUrl(params, 'https://www.nfse.gov.br', pg));
            const response = await page.goto(target.href, { waitUntil: 'domcontentloaded' });
            const actual = new URL(page.url());
            if (!response?.ok() || actual.origin !== target.origin || actual.pathname !== target.pathname) {
                throw new AccessFailure('LAYOUT_CHANGED');
            }
            await assertCompanyIdentity(page, access);
            const html = await page.content();
            const items = parseNfseListHtml(html);
            const info = parseNfsePaginationInfo(html, pg);
            if (info.totalRegistros !== null) total = info.totalRegistros;
            if (!items.length) {
                const empty = await selectors.emptyState(page).isVisible();
                if (pg !== 1 || !empty || (total !== null && total !== 0)) throw new AccessFailure('LAYOUT_CHANGED');
                collected = [];
                return;
            }
            pages.push(items);
            if (pg >= info.ultimaPagina) {
                const merged = mergeNfseListItems(...pages);
                if (total !== null && merged.length !== total) throw new AccessFailure('LAYOUT_CHANGED');
                collected = merged;
                return;
            }
        }
        throw new AccessFailure('LAYOUT_CHANGED');
    }, false, true);
    if (result.code !== 'ACCESS_CONFIRMED' || !result.identityConfirmed ||
        result.representationConfirmed !== access.mode.endsWith('_representante') || collected === undefined) {
        return { ...result, code: result.code === 'ACCESS_CONFIRMED' ? 'LAYOUT_CHANGED' : result.code };
    }
    const items: NfseListItem[] = collected;
    return { ...result, quantidade: items.length, extrato: buildExtratoNfseTxt(items, { tipo: params.tipo }) };
}
