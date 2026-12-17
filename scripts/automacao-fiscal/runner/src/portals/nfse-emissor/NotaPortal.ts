import { createHash } from 'node:crypto';
import type { Dialog, Locator, Page, Response } from 'playwright';
import { z } from 'zod';
import { assertCompanyIdentity, type WebAccessInput } from './WebAccess.js';
import { dadosDanfseDaVisualizacao } from './parseVisualizacaoNfse.js';

const text = z.string().max(255).nullable().optional();
export const noteSchema = z.object({
    competencia: z.string().regex(/^\d{4}-\d{2}-\d{2}$/),
    descricao: z.string().min(1).max(2000),
    valor: z.string().regex(/^\d{1,13}\.\d{2}$/),
    snapshot: z
        .object({
            prestador: z
                .object({
                    cnpj: z.string(),
                    inscricao_municipal: text,
                    codigo_municipio_ibge: text,
                })
                .passthrough(),
            tomador: z
                .object({
                    documento: z.string().regex(/^(?:\d{11}|\d{14})$/),
                    nome: z.string(),
                    email: text,
                    telefone: text,
                    inscricao_municipal: text,
                    cep: text,
                    logradouro: text,
                    numero: text,
                    complemento: text,
                    bairro: text,
                    codigo_municipio_ibge: text,
                    uf: text,
                })
                .passthrough(),
            servico: z
                .object({
                    codigo_tributacao_nacional: z.string().regex(/^\d{6}$/),
                    codigo_tributacao_municipal: text,
                    nbs: text,
                })
                .passthrough(),
        })
        .passthrough(),
    tributacao: z.record(z.string().nullable()),
});
export type PortalNote = z.infer<typeof noteSchema>;
export class NoteFailure extends Error {
    constructor(
        readonly code: string,
        readonly field = '',
    ) {
        super(code);
    }
}
const ROOT = 'https://www.nfse.gov.br/EmissorNacional';
const money = (v: string): string => v.replace('.', ',');
const digits = (v: string): string => v.replace(/\D/g, '');
export const summaryHash = (s: string): string => createHash('sha256').update(s).digest('hex');

export async function assertMunicipalitiesAvailable(page: Page): Promise<void> {
    const messages = page.getByText(/^Não foi possível recuperar a lista de municípios\.?$/i);
    for (const message of await messages.all()) {
        if (await message.isVisible())
            throw new NoteFailure('MUNICIPALITIES_UNAVAILABLE', 'Prestador_EnderecoNacional_CodigoMunicipio');
    }
}

async function waitForPeopleUpdate(page: Page): Promise<void> {
    await assertMunicipalitiesAvailable(page);
    // Os controles da competência e do emitente disparam consultas assíncronas.
    // Não interagir com os campos dependentes enquanto a consulta está em andamento.
    await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
    await assertMunicipalitiesAvailable(page);
}

async function radio(page: Page, name: string, value: string): Promise<boolean> {
    const field = page.locator(`input[type="radio"][name="${name}"][value="${value}"]`);
    if (!(await field.count())) throw new NoteFailure('LAYOUT_CHANGED');
    if (await field.isDisabled()) {
        if (!(await field.isChecked())) throw new NoteFailure('PORTAL_REJECTED', name);
        return false;
    }
    return checkField(field, true);
}
async function checkField(field: Locator, checked: boolean): Promise<boolean> {
    if ((await field.isChecked()) === checked) return false;
    const parent = field.locator('..');
    if ((await parent.evaluate((e) => e.tagName)) === 'LABEL') await parent.click();
    else await field.setChecked(checked, { force: true });
    if ((await field.isChecked()) !== checked) throw new NoteFailure('PORTAL_REJECTED');
    return true;
}
// As respostas do portal podem limpar seleções dependentes depois do evento change.
export async function waitForPortalRequests(page: Page, field: string, timeout = 30000): Promise<void> {
    try {
        await page.waitForFunction(() => {
            const jquery = (window as unknown as { jQuery?: { active: number } }).jQuery;
            return !jquery || jquery.active === 0;
        }, undefined, { timeout });
    } catch (error) {
        if (error instanceof Error && error.name === 'TimeoutError')
            throw new NoteFailure('PORTAL_AJAX_TIMEOUT', field);
        throw error;
    }
}

async function select(page: Page, id: string, value: string): Promise<boolean> {
    await waitForPortalRequests(page, id);
    const field = page.locator(`select#${id}`);
    if (!(await field.count())) throw new NoteFailure('LAYOUT_CHANGED');
    const current = await field.inputValue();
    if (current === value) return false;
    if (await field.isDisabled()) {
        if ((await field.inputValue()) !== value) throw new NoteFailure('PORTAL_REJECTED', id);
        return false;
    }
    // Chosen usa selects ocultos, mas mantém o evento change do controle original.
    await field.selectOption(value, { force: true });
    await waitForPortalRequests(page, id);
    if ((await field.inputValue()) !== value) throw new NoteFailure('PORTAL_REJECTED', id);
    return true;
}
// O Indicador Municipal pode ser bloqueado e vazio para o prestador identificado pelo portal.
export async function selectProviderMunicipalRegistration(
    page: Page,
    registration?: string | null,
): Promise<void> {
    const id = 'Prestador_InscricaoMunicipal';
    const field = page.locator('#' + id);
    const expected = registration?.trim() ?? '';
    const normalize = (value: string): string => value.trim().replace(/^0+(?=\d)/, '');

    if (!(await field.count())) {
        if (expected) throw new NoteFailure('LAYOUT_CHANGED', id);
        return;
    }

    const current = (await field.inputValue()).trim();
    if (await field.isDisabled()) {
        // Um campo bloqueado sem valor significa que o portal não permite informar a inscrição.
        // Não forçar seleção nem exigir uma opção fictícia. Divergências explícitas são mantidas.
        if (expected && current && normalize(current) !== normalize(expected))
            throw new NoteFailure('PORTAL_REJECTED', id);
        return;
    }

    if (current && (!expected || normalize(current) === normalize(expected))) return;

    const options = await field.locator('option').evaluateAll((nodes) =>
        nodes
            .map((node) => node as HTMLOptionElement)
            .filter((option) => !option.matches(':disabled') && option.value.trim() !== '')
            .map((option) => option.value),
    );

    if (expected) {
        const matches = options.filter((value) => normalize(value) === normalize(expected));
        if (matches.length !== 1) throw new NoteFailure('PORTAL_REJECTED', id);
        await select(page, id, matches[0]!);
        return;
    }

    // Sem inscrição cadastrada, não escolher arbitrariamente entre vários vínculos.
    // Se não houver opção, deixar o campo vazio e permitir a validação normal do portal.
    if (options.length > 1) throw new NoteFailure('PORTAL_REJECTED', id);
    if (options.length === 1) await select(page, id, options[0]!);
}

/** Competência em texto (dd/mm/aaaa) ou calendário nativo (aaaa-mm-dd). */
export async function fillCompetence(page: Page, iso: string): Promise<boolean> {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(iso)) throw new NoteFailure('PORTAL_REJECTED', 'DataCompetencia');
    const field = page.locator('#DataCompetencia');
    if (!(await field.count()) || !(await field.isVisible()))
        throw new NoteFailure('PORTAL_REJECTED', 'DataCompetencia');
    const br = iso.split('-').reverse().join('/');
    const type = ((await field.getAttribute('type')) ?? '').toLowerCase();
    const target = type === 'date' ? iso : br;
    const current = await field.inputValue();
    if (current === target || current === iso || current === br) return false;
    if (!(await field.isEditable())) throw new NoteFailure('PORTAL_REJECTED', 'DataCompetencia');
    try {
        await field.fill(target);
    } catch (error) {
        const detail = error instanceof Error ? error.message : '';
        if (target !== iso && /malformed value/i.test(detail)) await field.fill(iso);
        else throw new NoteFailure('PORTAL_REJECTED', 'DataCompetencia');
    }
    await field.dispatchEvent('change');
    await field.press('Tab');
    const written = await field.inputValue();
    if (written !== target && written !== iso && written !== br)
        throw new NoteFailure('PORTAL_REJECTED', 'DataCompetencia');
    return true;
}

async function dismissFutureIssuerNotice(page: Page): Promise<void> {
    const box = page.locator('.jconfirm-box, [role="dialog"]').filter({
        hasText: /tomador e intermedi[aá]rio n[aã]o est[aã]o dispon[ií]veis/i,
    });
    if (!(await box.first().isVisible().catch(() => false))) return;
    const close = box.first().getByRole('button', { name: /^fechar$/i });
    if (await close.count()) await close.click();
}

async function fill(page: Page, id: string, value: string): Promise<boolean> {
    const field = page.locator(`#${id}`);
    if (!(await field.count()) || !(await field.isVisible())) {
        if (value !== '') throw new NoteFailure('PORTAL_REJECTED', id);
        return false;
    }
    const current = await field.inputValue();
    if (current === value) return false;
    if (!(await field.isEditable())) {
        if (digits(current) !== digits(value))
            throw new NoteFailure('PORTAL_REJECTED', id);
        return false;
    }
    await field.fill(value);
    await field.press('Tab');
    return true;
}

export async function fillReceiverAddress(
    page: Page,
    receiver: PortalNote['snapshot']['tomador'],
): Promise<void> {
    const prefix = 'Tomador_EnderecoNacional_';
    const cepId = prefix + 'CEP';
    const cep = digits(receiver.cep ?? '');
    const field = page.locator('#' + cepId);
    const loading = page.locator('#modalLoading');
    let observedLoading = false;
    try {
        // O change do CEP consulta o portal e sobrescreve logradouro e bairro.
        // Registrar a espera antes do evento e também consultar em rascunhos já preenchidos.
        const [response] = await Promise.all([
            page.waitForResponse(
                (response) => new URL(response.url()).pathname.toLowerCase().endsWith('/api/emissaodps/cep/' + cep),
                { timeout: 15000 },
            ),
            (async () => {
                if (digits(await field.inputValue()) === cep)
                    await field.dispatchEvent('change');
                else await fill(page, cepId, receiver.cep ?? '');
                observedLoading = await loading.isVisible();
            })(),
        ]);
        if (!response.ok() || await response.finished())
            throw new NoteFailure('PORTAL_REJECTED', cepId);
        // A resposta HTTP pode chegar antes de o callback atualizar o formulário.
        // Quando o modal da própria consulta foi observado, aguardar seu fechamento.
        // Sem essa evidência, preservar a espera conservadora anterior.
        if (!observedLoading) await page.waitForLoadState('networkidle', { timeout: 15000 });
        await loading.waitFor({ state: 'hidden', timeout: 15000 });
        if (digits(await field.inputValue()) !== cep) throw new NoteFailure('PORTAL_REJECTED', cepId);
    } catch {
        throw new NoteFailure('PORTAL_REJECTED', cepId);
    }

    for (const [suffix, fallback] of [
        ['Logradouro', receiver.logradouro],
        ['Bairro', receiver.bairro],
    ] as const) {
        const id = prefix + suffix;
        // Preservar o que a consulta do CEP retornou; completar apenas os campos vazios.
        if (!(await page.locator('#' + id).inputValue()).trim())
            await fill(page, id, fallback?.trim() ?? '');
        if (!(await page.locator('#' + id).inputValue()).trim())
            throw new NoteFailure('PORTAL_REJECTED', id);
    }
    // Número e complemento pertencem ao endereço da nota e não são obtidos pelo CEP.
    await fill(page, prefix + 'Numero', receiver.numero ?? '');
    await fill(page, prefix + 'Complemento', receiver.complemento ?? '');
    if (!(await page.locator('#' + prefix + 'Numero').inputValue()).trim())
        throw new NoteFailure('PORTAL_REJECTED', prefix + 'Numero');
}

async function advance(page: Page, step: string): Promise<void> {
    const confirm = async (dialog: Dialog): Promise<void> => {
        if (
            dialog.type() === 'confirm' &&
            /dados j[aá] informados.*passos subsequentes.*perdidos.*continuar/is.test(
                dialog.message(),
            )
        )
            await dialog.accept();
        else await dialog.dismiss();
    };
    page.on('dialog', confirm);
    try {
        await page.getByRole('button', { name: /^Avançar$/i }).click();
        const warning = page.locator('.jconfirm-box').filter({
            hasText: /dados j[aá] informados.*passos subsequentes.*perdidos.*continuar/is,
        });
        await Promise.race([
            page
                .waitForURL(new RegExp(`/DPS/${step}(?:\\?|$)`, 'i'), { timeout: 15000 })
                .catch(() => {}),
            warning.waitFor({ state: 'visible', timeout: 15000 }).catch(() => {}),
        ]);
        if (await warning.isVisible())
            await warning.getByRole('button', { name: /^sim$/i }).click();
        if (await page.locator('#modalCaptcha').isVisible())
            throw new NoteFailure('MANUAL_REQUIRED');
        await page
            .waitForURL(new RegExp(`/DPS/${step}(?:\\?|$)`, 'i'), { timeout: 15000 })
            .catch(() => {
                throw new NoteFailure('PORTAL_REJECTED', 'avancar_' + step);
            });
    } finally {
        page.off('dialog', confirm);
    }
}
async function selectSearch(page: Page, id: string, value: string, query: string): Promise<void> {
    const field = page.locator(`select#${id}`);
    if (
        (await field.locator(`option[value="${value}"]`).count())
    ) {
        await select(page, id, value);
        return;
    }
    const container = page.locator(`[role="combobox"][aria-labelledby="select2-${id}-container"]`);
    await container.click();
    const search = page.locator('.select2-container--open input.select2-search__field');
    await search.fill(query);
    const results = page.locator(
        '.select2-results__option[role="option"]:not([aria-disabled="true"]):not(.loading-results)',
    );
    await results.first().waitFor({ state: 'visible', timeout: 10000 });
    const matches = results.filter({ hasText: value });
    const labelMatches = results.filter({
        hasText: new RegExp('^\\s*' + query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$', 'i'),
    });
    if ((await matches.count()) === 1) await matches.click();
    else if ((await labelMatches.count()) === 1) await labelMatches.click();
    else if ((await results.count()) === 1) await results.click();
    else throw new NoteFailure('PORTAL_REJECTED', id + '_ambiguous');
    if ((await field.inputValue()) !== value)
        throw new NoteFailure('PORTAL_REJECTED', id + '_mismatch');
}

async function selectIbsClassification(page: Page, prefix: string, tax: PortalNote['tributacao'], progress: (field: string) => void = () => {}): Promise<void> {
    progress(`${prefix}_CodigoSituacaoTributaria`);
    if (await select(page, `${prefix}_CodigoSituacaoTributaria`, tax.cst!))
        await page.waitForLoadState('networkidle');
    progress(`${prefix}_CodigoClassificacaoTributaria`);
    await page.locator(`#${prefix}_CodigoClassificacaoTributaria option[value="${tax.cclass_trib}"]`)
        .waitFor({ state: 'attached', timeout: 10000 });
    if (await select(page, `${prefix}_CodigoClassificacaoTributaria`, tax.cclass_trib!))
        await page.waitForLoadState('networkidle');
}

export async function readSummary(page: Page): Promise<string> {
    if (!/\/DPS\/EmitirNFSe(?:\?|$)/i.test(page.url())) throw new NoteFailure('LAYOUT_CHANGED');
    return page.locator('#main-content').evaluate((main) => {
        const copy = main.cloneNode(true) as HTMLElement;
        copy.querySelectorAll('a, button, input, script, style, .nav').forEach((n) => n.remove());
        return (copy.innerText || copy.textContent || '')
            .replace(/(?:\.\s*){5,}/g, '')
            .replace(/[ \t]+/g, ' ')
            .replace(/\n\s*\n/g, '\n')
            .trim();
    });
}

export async function savePortalNote(
    page: Page,
    access: WebAccessInput,
    note: PortalNote,
    draftId: string | null,
    checkpoint: (id: string) => void,
    progress: (stage: string, field?: string) => void = () => {},
    metric: (stage: string, durationMs: number) => void = () => {},
): Promise<{ id: string; summary: string; hash: string }> {
    const tax = note.tributacao;
    const receiver = note.snapshot.tomador;
    const service = note.snapshot.servico;
    if (digits(note.snapshot.prestador.cnpj) !== access.companyDocument)
        throw new NoteFailure('IDENTITY_MISMATCH');
    await page.goto(`${ROOT}/DPS/Pessoas${draftId ? `?idr=${encodeURIComponent(draftId)}` : ''}`, {
        waitUntil: 'domcontentloaded',
    });
    await assertCompanyIdentity(page, access);
    let id = new URL(page.url()).searchParams.get('idr');
    if (draftId && draftId !== id) throw new NoteFailure('LAYOUT_CHANGED');
    if (id) checkpoint(id);
    progress('pessoas');
    await waitForPeopleUpdate(page);
    if (await fillCompetence(page, note.competencia)) await waitForPeopleUpdate(page);
    // A competência pode revelar a pergunta de IBS/CBS; não clicar na versão oculta.
    const ibscbs = page.locator(`input[type="radio"][name="PreencherInfoIBSCBS"][value="${tax.ibscbs}"]`);
    if ((await ibscbs.count()) && (await ibscbs.locator('..').isVisible())
        && await radio(page, 'PreencherInfoIBSCBS', tax.ibscbs!))
        await waitForPeopleUpdate(page);
    if (await radio(page, 'TipoEmitente', '1')) await waitForPeopleUpdate(page);
    await dismissFutureIssuerNotice(page);
    if (note.snapshot.prestador.codigo_municipio_ibge && await select(
            page,
            'Prestador_EnderecoNacional_CodigoMunicipio',
            note.snapshot.prestador.codigo_municipio_ibge,
        )) await waitForPeopleUpdate(page);
    await assertMunicipalitiesAvailable(page);
    await selectProviderMunicipalRegistration(page, note.snapshot.prestador.inscricao_municipal);
    if (tax.regApTribSN)
        await select(page, 'SimplesNacional_RegimeApuracaoTributosSN', tax.regApTribSN);
    await radio(page, 'EhCompraGovernamental', '0');
    await radio(page, 'Tomador.LocalDomicilio', '1');
    if (
        digits(await page.locator('#Tomador_Inscricao').inputValue()) !== receiver.documento ||
        !(await page.locator('#Tomador_Nome').inputValue())
    ) {
        await fill(page, 'Tomador_Inscricao', receiver.documento);
        await page.locator('#btn_Tomador_Inscricao_pesquisar').click();
    }
    await page.waitForFunction(
        () => (document.querySelector('#Tomador_Nome') as HTMLInputElement | null)?.value,
        undefined,
        { timeout: 15000 },
    );
    if (digits(await page.locator('#Tomador_Inscricao').inputValue()) !== receiver.documento)
        throw new NoteFailure('IDENTITY_MISMATCH');
    await fill(page, 'Tomador_Telefone', receiver.telefone ?? '');
    await fill(page, 'Tomador_Email', receiver.email ?? '');
    await fill(page, 'Tomador_InscricaoMunicipal', receiver.inscricao_municipal ?? '');
    const address =
        /^\d{8}$/.test(digits(receiver.cep ?? '')) &&
        /^[1-9]\d{6}$/.test(receiver.codigo_municipio_ibge?.trim() ?? '') &&
        Boolean(receiver.uf?.trim() && receiver.logradouro?.trim() && receiver.numero?.trim() && receiver.bairro?.trim());
    await checkField(page.locator('#Tomador_InformarEndereco[type="checkbox"]'), address);
    if (address) {
        const started = performance.now();
        try { await fillReceiverAddress(page, receiver); }
        finally { metric('cep', Math.round(performance.now() - started)); }
    }
    if (tax.ibscbs === '1') await radio(page, 'DestinatarioEhOAdquirente', '1');
    await radio(page, 'Intermediario.LocalDomicilio', '0');
    await assertCompanyIdentity(page, access);
    await advance(page, 'Servico');
    id = new URL(page.url()).searchParams.get('idr');
    if (!id || !/^[A-Za-z0-9+=/_-]{8,500}$/.test(id) || (draftId && id !== draftId))
        throw new NoteFailure('LAYOUT_CHANGED');
    checkpoint(id);
    progress('servico');
    await assertCompanyIdentity(page, access);
    const national = service.codigo_tributacao_nacional.replace(
        /(\d{2})(\d{2})(\d{2})/,
        '$1.$2.$3',
    );
    await select(page, 'LocalPrestacao_CodigoPaisPrestacao', 'BR');
    const city = tax.municipio_prestacao!;
    // A busca Select2 por código devolve uma opção cujo valor é conferido após a escolha.
    if ((await page.locator('#LocalPrestacao_CodigoMunicipioPrestacao').inputValue()) !== city)
        await selectSearch(
            page,
            'LocalPrestacao_CodigoMunicipioPrestacao',
            city,
            tax.municipio_nome ?? city,
        );
    await selectSearch(page, 'ServicoPrestado_CodigoTributacaoNacional', national, national);
    if (service.codigo_tributacao_municipal)
        await select(
            page,
            'ServicoPrestado_CodigoComplementarMunicipal',
            service.codigo_tributacao_municipal,
        );
    await radio(page, 'ServicoPrestado.HaExportacaoImunidadeNaoIncidencia', '0');
    if (service.nbs) await select(page, 'ServicoPrestado_CodigoNBS', service.nbs);
    const classificationOnService = await page.locator('#ServicoPrestado_CodigoSituacaoTributaria').count() > 0;
    if (tax.ibscbs === '1' && classificationOnService)
        await selectIbsClassification(page, 'ServicoPrestado', tax);
    if (tax.ibscbs === '1') await select(page, 'ServicoPrestado_CodigoIndOp', tax.ind_op!);
    await fill(page, 'ServicoPrestado_Descricao', note.descricao);
    await advance(page, 'Tributacao');
    progress('tributacao');
    await assertCompanyIdentity(page, access);
    const taxFill = (id: string, value: string) => { progress('tributacao', id); return fill(page, id, value); };
    const taxSelect = (id: string, value: string) => { progress('tributacao', id); return select(page, id, value); };
    const taxRadio = (id: string, value: string) => { progress('tributacao', id); return radio(page, id, value); };
    await taxFill('Valores_ValorServico', money(note.valor));
    await taxSelect('ISSQN_RegimeEspecial', tax.regime_especial!);
    await taxRadio('ISSQN.HaRetencao', tax.iss_retido === '0' ? '0' : '1');
    if (tax.iss_retido !== '0') await taxRadio('ISSQN.TipoRetencao', tax.iss_retido!);
    if (tax.aliquota_iss) await taxFill('ISSQN_AliquotaInformada', money(tax.aliquota_iss));
    const fields: Record<string, string> = {
        irrf: 'TributacaoFederal_ValorIRRF',
        csll: 'TributacaoFederal_ValorCSLL',
        inss: 'TributacaoFederal_ValorCP',
        bc_pis_cofins: 'TributacaoFederal_PISCofins_BaseDeCalculo',
        aliquota_pis: 'TributacaoFederal_PISCofins_AliquotaPIS',
        aliquota_cofins: 'TributacaoFederal_PISCofins_AliquotaCOFINS',
    };
    if (tax.pis_cofins_situacao)
        await taxSelect(
            'TributacaoFederal_PISCofins_SituacaoTributaria',
            tax.pis_cofins_situacao,
        );
    if (tax.pis_cofins_retencao)
        await taxSelect('TributacaoFederal_PISCofins_TipoRetencao', tax.pis_cofins_retencao);
    for (const [key, field] of Object.entries(fields))
        if (tax[key]) await taxFill(field, money(tax[key]!));
    if (tax.ibscbs === '1' && !classificationOnService)
        await selectIbsClassification(page, 'ValorTributos', tax, (id) => progress('tributacao', id));
    await taxRadio('ValorTributos.TipoValorTributos', '2');
    for (const [key, field] of [
        ['percentual_federal', 'Federal'],
        ['percentual_estadual', 'Estadual'],
        ['percentual_municipal', 'Municipal'],
    ])
        await taxFill(`ValorTributos_PercentualTotal${field}`, money(tax[key!]!));
    if (
        tax.ibscbs === '1' && !classificationOnService &&
        (await page.locator('#ValorTributos_CodigoClassificacaoTributaria').inputValue()) !==
            tax.cclass_trib
    ) {
        await taxSelect('ValorTributos_CodigoClassificacaoTributaria', tax.cclass_trib!);
        await page.waitForLoadState('networkidle');
    }
    await assertCompanyIdentity(page, access);
    // Uma navegação GET real para o resumo do mesmo rascunho já comprova a leitura
    // do estado salvo no servidor. POST ou navegação apenas no cliente exigem nova leitura.
    const summaryReads: Response[] = [];
    const summaryResponse = (response: Response): void => {
        const url = new URL(response.url());
        const request = response.request();
        if (url.origin === new URL(ROOT).origin && url.pathname === '/EmissorNacional/DPS/EmitirNFSe'
            && url.searchParams.get('idr') === id && request.method() === 'GET'
            && request.isNavigationRequest() && request.frame() === page.mainFrame()
            && response.status() === 200 && !response.fromServiceWorker()) summaryReads.push(response);
    };
    page.on('response', summaryResponse);
    progress('tributacao', 'avancar_EmitirNFSe');
    try { await advance(page, 'EmitirNFSe'); }
    finally { page.off('response', summaryResponse); }
    if (new URL(page.url()).searchParams.get('idr') !== id) throw new NoteFailure('LAYOUT_CHANGED');
    progress('resumo');
    await assertCompanyIdentity(page, access);
    const summary = await readSummary(page);
    if (
        !digits(summary).includes(receiver.documento) ||
        !summary.includes(note.competencia.split('-').reverse().join('/')) ||
        !summary.replace(/\.(?=\d{3})/g, '').includes(money(note.valor)) ||
        !summary.includes(note.descricao)
    )
        throw new NoteFailure('PORTAL_REJECTED');
    const freshRead = summaryReads.find((response) => response.url() === page.url());
    if (freshRead && await freshRead.finished().then((error) => error === null).catch(() => false))
        return { id, summary, hash: summaryHash(summary) };
    // Sem GET confirmado, reabrir o resumo para comprovar a persistência.
    await page.goto(`${ROOT}/DPS/EmitirNFSe?idr=${encodeURIComponent(id)}`, {
        waitUntil: 'domcontentloaded',
    });
    await assertCompanyIdentity(page, access);
    const persisted = await readSummary(page);
    if (summaryHash(persisted) !== summaryHash(summary)) throw new NoteFailure('SUMMARY_CHANGED');
    return { id, summary: persisted, hash: summaryHash(persisted) };
}

export async function issuePortalNote(
    page: Page,
    access: WebAccessInput,
    draftId: string,
    expectedHash: string,
    beforeIssue: () => void,
    progress: (stage: string) => void = () => {},
): Promise<string> {
    await page.goto(`${ROOT}/DPS/EmitirNFSe?idr=${encodeURIComponent(draftId)}`, {
        waitUntil: 'domcontentloaded',
    });
    await assertCompanyIdentity(page, access);
    if (summaryHash(await readSummary(page)) !== expectedHash)
        throw new NoteFailure('SUMMARY_CHANGED');
    const button = page.locator('button#btnProsseguir');
    if (!['DPS', 'ByPass'].includes((await button.getAttribute('value')) ?? ''))
        throw new NoteFailure('MANUAL_REQUIRED');
    // Único clique de emissão, sempre sobre o resumo aprovado. Nunca há retry.
    beforeIssue();
    await button.click();
    if (access.mode.endsWith('_representante')) {
        const confirmation = page
            .locator('.jconfirm-box')
            .filter({ hasText: /esta NFS-e ser[aá] gerada.*emitente.*confirmar a emiss[aã]o/is });
        await confirmation.waitFor({ state: 'visible', timeout: 10000 });
        const content = digits(await confirmation.innerText());
        if (!content.includes(access.companyDocument) || !content.includes(access.loginDocument))
            throw new NoteFailure('IDENTITY_MISMATCH');
        await assertCompanyIdentity(page, access);
        await confirmation.getByRole('button', { name: /^sim$/i }).click();
    }
    const result = await page.waitForFunction(
        () => {
            if (
                !/^\/EmissorNacional\/(?:(?:DPS|ByPass)\/NFSe\/|Notas\/Visualizar\/Index\/)/i.test(
                    location.pathname,
                )
            )
                return false;
            const main = document.querySelector<HTMLElement>('#main-content');
            if (!main) return false;
            const content = main.innerText;
            if (
                !/Chave de acesso|gerada com sucesso|emitida com sucesso|Identifica[çc][aã]o da NFS-e/i.test(
                    content,
                )
            )
                return false;
            const paths = [
                location.href,
                ...Array.from(main.querySelectorAll<HTMLAnchorElement>('a[href]')).map(
                    (a) => a.href,
                ),
            ];
            const link = paths.find((path) =>
                /\/(?:Notas\/Visualizar\/Index|Notas\/Download\/(?:NFSe|DANFSe))\/[A-Za-z0-9]{50}(?:[?#]|$)/i.test(
                    path,
                ),
            );
            if (link) return link;
            const keys = [
                ...new Set(content.match(/(?<![A-Za-z0-9])[A-Za-z0-9]{50}(?![A-Za-z0-9])/g) ?? []),
            ];
            return keys.length === 1
                ? `https://www.nfse.gov.br/EmissorNacional/Notas/Visualizar/Index/${keys[0]}`
                : false;
        },
        undefined,
        { timeout: 30000 },
    );
    const href = await result.jsonValue();
    if (typeof href !== 'string') throw new NoteFailure('LAYOUT_CHANGED');
    const url = new URL(href);
    if (url.origin !== 'https://www.nfse.gov.br') throw new NoteFailure('LAYOUT_CHANGED');
    const key = url.pathname.match(/\/([A-Za-z0-9]{50})$/)?.[1];
    if (!key) throw new NoteFailure('LAYOUT_CHANGED');
    progress('confirmacao');
    const proofPage = `${ROOT}/Notas/Visualizar/Index/${key}`;
    // Só dispensar a navegação quando o portal já abriu o documento oficial desta chave.
    if (new URL(page.url()).origin + new URL(page.url()).pathname !== proofPage) {
        const response = await page.goto(proofPage, { waitUntil: 'domcontentloaded' });
        if (!response?.ok()) throw new NoteFailure('UNAVAILABLE');
    }
    await confirmIssuedPortalNote(page, access, key);
    return key;
}

/** Consulta o documento oficial sem transmitir ou repetir o comando de emissão. */
export async function confirmIssuedPortalNote(page: Page, access: WebAccessInput, key: string): Promise<void> {
    const url = new URL(page.url());
    if (!/^[A-Za-z0-9]{50}$/.test(key) || url.origin !== 'https://www.nfse.gov.br'
        || url.pathname !== `${new URL(ROOT).pathname}/Notas/Visualizar/Index/${key}`)
        throw new NoteFailure('LAYOUT_CHANGED');
    await assertCompanyIdentity(page, access);
    const document = dadosDanfseDaVisualizacao(await page.content(), key);
    if (document) {
        if (document.emitenteDocumento !== access.companyDocument) throw new NoteFailure('IDENTITY_MISMATCH');
        const identification = document.secoes.find(section => /^(?:Informações da|Identificação da) NFS-e$/i.test(section.titulo));
        const fields = identification?.campos ?? [];
        if (!fields.some(field => /^Chave de acesso$/i.test(field.rotulo) && field.valor === key)
            || !fields.some(field => /^Situação$/i.test(field.rotulo) && /^100\s*-\s*NFS-e Gerada$/i.test(field.valor)))
            throw new NoteFailure('PORTAL_REJECTED');
        return;
    }
    // Compatibilidade com o documento anterior, que agrupava a prova em #nfse.
    const legacy = page.locator('#nfse');
    if (!(await legacy.count())) throw new NoteFailure('LAYOUT_CHANGED');
    const proof = await legacy.innerText();
    if (!digits(proof).includes(access.companyDocument) || !/100\s*-\s*NFS-e Gerada/i.test(proof))
        throw new NoteFailure('PORTAL_REJECTED');
}
