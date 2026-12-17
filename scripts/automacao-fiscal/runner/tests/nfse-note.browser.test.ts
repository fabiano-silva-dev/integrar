import assert from 'node:assert/strict';
import { test } from 'node:test';
import { chromium, type BrowserContext, type Page } from 'playwright';
import { runNoteSession } from '../src/portals/nfse-emissor/NoteSession.js';
import { captureNoteFailure, runWebNote, type NoteEvent, type NoteInput } from '../src/portals/nfse-emissor/NoteOperation.js';
import {
    assertMunicipalitiesAvailable,
    waitForPortalRequests,
    fillCompetence,
    fillReceiverAddress,
    issuePortalNote,
    NoteFailure,
    readSummary,
    savePortalNote,
    selectProviderMunicipalRegistration,
    summaryHash,
    type PortalNote,
} from '../src/portals/nfse-emissor/NotaPortal.js';

const access = {
    mode: 'senha_propria' as const,
    companyDocument: '12345678000190',
    loginDocument: '12345678000190',
    password: 'fixture',
};
const root = 'https://www.nfse.gov.br/EmissorNacional';
const key = '1'.repeat(50);
const header = '<header>12.345.678/0001-90</header>';
const html = `${header}<main id="main-content"><h2>Resumo</h2><dl><dt>Valor</dt><dd>10,00</dd></dl><button id="btnProsseguir" value="DPS" onclick="location.href='${root}/DPS/NFSe/Index?idr=fixture-123'">Emitir NFS-e</button></main>`;
const issued = `${header}<main id="main-content"><h2>Identificação da NFS-e</h2><p>Chave de acesso: ${key}</p><a href="${root}/Notas/Download/NFSe/${key}">XML</a><section id="nfse">12.345.678/0001-90 Situação da NFS-e: 100 - NFS-e Gerada</section></main>`;

test('identifica timeout AJAX e captura somente DPS da empresa confirmada', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.fulfill({
            contentType: 'text/html',
            body: header + '<main>Tributação</main><script>window.jQuery = { active: 1 };</script>',
        }));
        await page.goto(root + '/DPS/Tributacao?idr=fixture-123');
        await assert.rejects(waitForPortalRequests(page, 'ISSQN_RegimeEspecial', 100),
            (error) => error instanceof NoteFailure && error.code === 'PORTAL_AJAX_TIMEOUT' && error.field === 'ISSQN_RegimeEspecial');
        const capture = await captureNoteFailure(page, access);
        assert.equal(capture.screenshotReason, 'CAPTURED');
        assert.ok(capture.screenshot);
        const mismatch = await captureNoteFailure(page, { ...access, loginDocument: '11111111000111', companyDocument: '11111111000111' });
        assert.equal(mismatch.screenshotReason, 'IDENTITY_NOT_CONFIRMED');
        assert.equal(mismatch.screenshot, undefined);
        await page.goto(root + '/Login');
        assert.equal((await captureNoteFailure(page, access)).screenshotReason, 'OUTSIDE_DPS');
    } finally { await browser.close(); }
});

test('aguarda a consulta do CEP e completa somente o endereço que ela não retornou', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    const receiver = {
        documento: '52998224725', nome: 'Cliente fictício', cep: '84320000',
        logradouro: 'Rua do cadastro', bairro: 'Centro', numero: '1173', complemento: 'Sala 2',
    };
    try {
        const page = await browser.newPage();
        for (const scenario of [
            { street: 'Rua retornada pelo CEP', district: '', initialCep: '', readonly: false, status: 200 },
            { street: 'Rua retornada pelo CEP', district: 'Bairro do CEP', initialCep: '', readonly: true, status: 200 },
            { street: '', district: '  ', initialCep: '84.320-000', readonly: false, status: 200 },
            { street: 'Rua retornada pelo CEP', district: '', initialCep: '', readonly: true, status: 200, error: 'Bairro' },
            { street: '', district: '', initialCep: '', readonly: false, status: 404, error: 'CEP' },
        ]) {
            const queries: string[] = [];
            await page.unrouteAll();
            await page.route('**/*', async (route) => {
                if (route.request().url().includes('/api/EmissaoDPS/Cep/')) {
                    queries.push(route.request().url());
                    // Uma resposta tardia apagava o bairro que a automação já havia preenchido.
                    await new Promise((resolve) => setTimeout(resolve, 800));
                    await route.fulfill({
                        status: scenario.status, contentType: 'application/json',
                        body: JSON.stringify({ Logradouro: scenario.street, Bairro: scenario.district }),
                    });
                    return;
                }
                const input = (suffix: string, value = '', readonly = false) =>
                    `<input id="Tomador_EnderecoNacional_${suffix}" value="${value}" ${readonly ? 'readonly' : ''}>`;
                await route.fulfill({
                    status: 200, contentType: 'text/html; charset=utf-8',
                    body: `<main id="main-content">${[
                        input('CEP', scenario.initialCep), input('Logradouro', '', scenario.readonly),
                        input('Bairro', '', scenario.readonly), input('Numero', '99'), input('Complemento', 'Antigo'),
                    ].join('')}</main><div id="modalLoading" style="display:none">Consultando</div><script>
                        window.filledBeforeLookup = false;
                        window.lookupFinished = false;
                        for (const suffix of ['Logradouro', 'Bairro', 'Numero', 'Complemento'])
                            document.querySelector('#Tomador_EnderecoNacional_' + suffix).addEventListener('input', () => {
                                if (!window.lookupFinished) window.filledBeforeLookup = true;
                            });
                        document.querySelector('#Tomador_EnderecoNacional_CEP').addEventListener('change', async () => {
                            document.querySelector('#modalLoading').style.display = 'block';
                            const response = await fetch('${root}/api/EmissaoDPS/Cep/84320000');
                            if (response.ok) {
                                const result = await response.json();
                                // O callback pode terminar muito depois da resposta HTTP.
                                await new Promise(resolve => setTimeout(resolve, 750));
                                document.querySelector('#Tomador_EnderecoNacional_Numero').value = '';
                                document.querySelector('#Tomador_EnderecoNacional_Complemento').value = '';
                                document.querySelector('#Tomador_EnderecoNacional_Logradouro').value = result.Logradouro;
                                document.querySelector('#Tomador_EnderecoNacional_Bairro').value = result.Bairro;
                            }
                            window.lookupFinished = true;
                            document.querySelector('#modalLoading').style.display = 'none';
                        });
                    </script>`,
                });
            });
            await page.goto(root + '/DPS/Pessoas');
            if (scenario.error) {
                await assert.rejects(
                    fillReceiverAddress(page, receiver),
                    (error) => error instanceof NoteFailure && error.code === 'PORTAL_REJECTED'
                        && error.field === 'Tomador_EnderecoNacional_' + scenario.error,
                );
            } else {
                await fillReceiverAddress(page, receiver);
                assert.equal(await page.locator('#Tomador_EnderecoNacional_Logradouro').inputValue(), scenario.street || receiver.logradouro);
                assert.equal(await page.locator('#Tomador_EnderecoNacional_Bairro').inputValue(), scenario.district.trim() || receiver.bairro);
                assert.equal(await page.locator('#Tomador_EnderecoNacional_Numero').inputValue(), receiver.numero);
                assert.equal(await page.locator('#Tomador_EnderecoNacional_Complemento').inputValue(), receiver.complemento);
                assert.equal(await page.evaluate(() => (window as unknown as { filledBeforeLookup: boolean }).filledBeforeLookup), false);
            }
            assert.equal(queries.length, 1, 'consultar também o CEP já preenchido no rascunho');
        }
    } finally {
        await browser.close();
    }
});

for (const completeAddress of [true, false]) {
for (const mode of ['save', 'single_save', 'session', 'keys_reordered', 'hash_changed', 'company_changed', 'note_changed', 'cancelled', 'summary_changed', 'identity_changed', 'batch_session', 'batch_lote', 'batch_empresa', 'batch_escritorio', 'batch_token', 'batch_replay', 'batch_identity', 'batch_note_replay', 'batch_draft_replay', 'batch_uncertain'] as const) {
if (!completeAddress && mode !== 'save' && mode !== 'session') continue;
test(`${mode}: salva novo rascunho ${completeAddress ? 'com endereço completo' : 'sem endereço completo'}, confirma troca de etapa e reabre o resumo sem emitir`, async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    const input = (id: string, value = '') => `<input id="${id}" value="${value}">`;
    const select = (id: string, value: string) =>
        `<select id="${id}"><option value="${value}">${value}</option></select>`;
    const radio = (name: string, value: string, checked = true) =>
        `<label><input style="display:none" type="radio" name="${name}" value="${value}" ${checked ? 'checked' : ''}>${value}</label>`;
    const next = (step: string) =>
        `<button onclick="setTimeout(()=>document.querySelector('#warning').style.display='block',25)">Avançar</button><div id="warning" class="jconfirm-box" style="display:none">Os dados já informados para os passos subsequentes serão perdidos. Deseja continuar?<button onclick="location.href='${root}/DPS/${step}'+(location.search||'?idr=fixture-123')">Sim</button></div>`;
    const note: PortalNote = {
        competencia: '2026-11-29',
        descricao: 'Serviço da fixture',
        valor: '10.00',
        snapshot: {
            tributacao: { municipio_prestacao: '4308003', ibscbs: '1' },
            prestador: { cnpj: access.companyDocument, codigo_municipio_ibge: '4308003' },
            tomador: {
                documento: '52998224725', nome: 'Cliente fictício', cep: '84320000',
                logradouro: 'Rua do cadastro', bairro: 'Centro', numero: '1173',
                codigo_municipio_ibge: completeAddress ? '4117305' : null, uf: 'PR',
            },
            servico: {
                codigo_tributacao_nacional: '171901',
                codigo_tributacao_municipal: '001',
                nbs: '113022100',
            },
        },
        tributacao: {
            ibscbs: '1',
            regApTribSN: '1',
            municipio_prestacao: '4308003',
            municipio_nome: 'Faxinal do Soturno/RS',
            ind_op: '100301',
            cst: '200',
            cclass_trib: '200052',
            regime_especial: '0',
            iss_retido: '0',
            percentual_federal: '1.00',
            percentual_estadual: '0.00',
            percentual_municipal: '2.00',
        },
    };
    const people = [
        mode === 'save'
            ? '<div id="ibs-question" style="display:none"><label><input type="radio" name="PreencherInfoIBSCBS" value="1"></label></div>'
            : radio('PreencherInfoIBSCBS', '1'),
        input('DataCompetencia'),
        mode === 'save'
            ? `<label><input type="radio" name="TipoEmitente" value="1" disabled></label><script>
                document.querySelector('#DataCompetencia').addEventListener('change', () => {
                    document.querySelector('[name=TipoEmitente]').disabled = false;
                    if (${completeAddress}) document.querySelector('#ibs-question').style.display = 'block';
                });
              </script>`
            : radio('TipoEmitente', '1'),
        select('Prestador_EnderecoNacional_CodigoMunicipio', '4308003'),
        '<select id="Prestador_InscricaoMunicipal" disabled><option value=""></option></select>',
        select('SimplesNacional_RegimeApuracaoTributosSN', '1'),
        radio('EhCompraGovernamental', '0'),
        radio('Tomador.LocalDomicilio', '1'),
        input('Tomador_Inscricao', '52998224725'),
        input('Tomador_Nome', 'Cliente fictício'),
        input('Tomador_Telefone'),
        input('Tomador_Email'),
        input('Tomador_InscricaoMunicipal'),
        `<input type="checkbox" id="Tomador_InformarEndereco" ${completeAddress ? '' : 'checked'}>`,
        input('Tomador_EnderecoNacional_CEP'),
        input('Tomador_EnderecoNacional_Logradouro'),
        input('Tomador_EnderecoNacional_Bairro'),
        input('Tomador_EnderecoNacional_Numero'),
        input('Tomador_EnderecoNacional_Complemento'),
        `<script>document.querySelector('#Tomador_EnderecoNacional_CEP').addEventListener('change', async () => {
            const data = await (await fetch('${root}/api/EmissaoDPS/Cep/84320000')).json();
            document.querySelector('#Tomador_EnderecoNacional_Logradouro').value = data.Logradouro;
            document.querySelector('#Tomador_EnderecoNacional_Bairro').value = data.Bairro;
        });</script>`,
        radio('DestinatarioEhOAdquirente', '1'),
        radio('Intermediario.LocalDomicilio', '0'),
        next('Servico'),
        `<script>document.querySelector('button').addEventListener('click', () => {
            sessionStorage.setItem('addressChecked', String(document.querySelector('#Tomador_InformarEndereco').checked));
            sessionStorage.setItem('addressAtAdvance', JSON.stringify(
                Array.from(document.querySelectorAll('[id^="Tomador_EnderecoNacional_"]'), field => field.value)
            ));
        });</script>`,
    ].join('');
    const citySearch = `<select id="LocalPrestacao_CodigoMunicipioPrestacao"><option value=""></option></select>
        <span role="combobox" aria-labelledby="select2-LocalPrestacao_CodigoMunicipioPrestacao-container" onclick="document.querySelector('#city-search').style.display='block'">Município</span>
        <div id="city-search" class="select2-container--open" style="display:none"><input class="select2-search__field" oninput="document.querySelector('#city-results').style.display='block'">
        <ul id="city-results" style="display:none"><li role="option" class="select2-results__option" onclick="throw new Error('Município errado')">Faxinal dos Guedes/SC</li>
        <li role="option" class="select2-results__option" onclick="document.querySelector('#LocalPrestacao_CodigoMunicipioPrestacao').add(new Option('Faxinal do Soturno/RS','4308003',true,true));document.querySelector('#city-search').style.display='none'">Faxinal do Soturno/RS</li></ul></div>`;
    const newIbsLayout = mode === 'save' && completeAddress;
    const service = [
        select('LocalPrestacao_CodigoPaisPrestacao', 'BR'),
        citySearch,
        select('ServicoPrestado_CodigoTributacaoNacional', '17.19.01'),
        select('ServicoPrestado_CodigoComplementarMunicipal', '001'),
        radio('ServicoPrestado.HaExportacaoImunidadeNaoIncidencia', '0', false),
        select('ServicoPrestado_CodigoNBS', '113022100'),
        ...(newIbsLayout ? [
            '<select id="ServicoPrestado_CodigoSituacaoTributaria"><option value=""></option><option value="200">200</option></select>',
            '<select id="ServicoPrestado_CodigoClassificacaoTributaria" disabled><option value=""></option><option value="200052">200052</option></select>',
            `<script>window.jQuery = { active: 0 };
            document.querySelector('#ServicoPrestado_CodigoSituacaoTributaria').addEventListener('change', () => {
                window.jQuery.active++;
                setTimeout(() => {
                    const field = document.querySelector('#ServicoPrestado_CodigoClassificacaoTributaria');
                    field.value = ''; field.disabled = false; window.jQuery.active--;
                }, 150);
            });</script>`,
        ] : []),
        select('ServicoPrestado_CodigoIndOp', '100301'),
        '<textarea id="ServicoPrestado_Descricao"></textarea>',
        next('Tributacao'),
        ...(newIbsLayout ? [`<script>document.querySelector('button').addEventListener('click', () => {
            sessionStorage.setItem('classificationAtAdvance', JSON.stringify(
                [...document.querySelectorAll('#ServicoPrestado_CodigoSituacaoTributaria,#ServicoPrestado_CodigoClassificacaoTributaria')].map(n => n.value)
            ));
        });</script>`] : []),
    ].join('');
    const tax = [
        input('Valores_ValorServico'),
        select('ISSQN_RegimeEspecial', '0'),
        radio('ISSQN.HaRetencao', '0'),
        ...(newIbsLayout ? [] : [
            select('ValorTributos_CodigoSituacaoTributaria', '200'),
            select('ValorTributos_CodigoClassificacaoTributaria', '200052'),
        ]),
        radio('ValorTributos.TipoValorTributos', '2'),
        ...['Federal', 'Estadual', 'Municipal'].map((k) =>
            input('ValorTributos_PercentualTotal' + k),
        ),
        next('EmitirNFSe'),
    ].join('');
    try {
        const page = await browser.newPage();
        let issued = 0;
        let cepQueries = 0;
        let logins = 0;
        let summaries = 0;
        let activePage: Page | undefined;
        const fixture = async (context: BrowserContext) => {
        context.on('page', (page) => { activePage = page; });
        await context.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            if (url.pathname.endsWith('/api/EmissaoDPS/Cep/84320000')) {
                cepQueries++;
                await new Promise((resolve) => setTimeout(resolve, 800));
                await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ Logradouro: 'Rua do CEP', Bairro: '' }) });
                return;
            }
            if (url.pathname.endsWith('/Login')) {
                const authenticating = route.request().method() === 'POST';
                if (authenticating) logins++;
                await route.fulfill({ status: 200, contentType: 'text/html', body: authenticating
                    ? `${header}<a href='/EmissorNacional/Logout'>Sair</a>`
                    : '<form method="post" action="/EmissorNacional/Login"><input id="Inscricao" name="Inscricao"><input id="Senha" name="Senha" type="password"><button>Entrar</button></form>' });
                return;
            }
            if (url.searchParams.has('early')) { await route.fallback(); return; }
            if (url.pathname.endsWith('/NFSe/Index')) issued++;
            if (mode === 'batch_uncertain' && issued === 1 && url.pathname.endsWith('/NFSe/Index')) {
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: `${header}<main id="main-content"><p class="alert-warning">Endereço incompleto na primeira nota da fixture</p></main>` });
                return;
            }
            if (url.pathname.endsWith('/NFSe/Index') || url.pathname.includes('/Notas/Visualizar/Index/')) {
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: `${header}<main id="main-content">Chave de acesso: ${key}<a href="${root}/Notas/Download/NFSe/${key}">XML</a><div id="nfse">12.345.678/0001-90 100 - NFS-e Gerada</div></main>` });
                return;
            }
            if (url.pathname.endsWith('/EmitirNFSe')) summaries++;
            const tampered = mode === 'summary_changed' && summaries >= 2 ? 'Resumo alterado' : '';
            const pageHeader = ((mode === 'identity_changed' && summaries >= 2) || (mode === 'batch_identity' && summaries >= 2 && url.pathname.endsWith('/Pessoas'))) ? header.replace('12.345.678/0001-90', '98.765.432/0001-00') : header;
            const body = url.pathname.endsWith('/Pessoas')
                ? people
                : url.pathname.endsWith('/Servico')
                  ? service
                  : url.pathname.endsWith('/Tributacao')
                    ? tax
                    : `<p>52998224725 29/11/2026 10,00 Serviço da fixture ${tampered}</p><button id="btnProsseguir" value="DPS" onclick="location.href='${root}/DPS/NFSe/Index'+(location.search||'?idr=fixture-123')">Emitir NFS-e</button>`;
            await route.fulfill({
                status: 200,
                contentType: 'text/html; charset=utf-8',
                body: `${pageHeader}<main id="main-content">${body}</main>`,
            });
        });
        };
        const batch = mode.startsWith('batch_');
        const session = { operadoraId: 1, empresaId: 20, loteId: 10, token: '11111111-1111-4111-8111-111111111111', notaId: 1 };
        const command: NoteInput = { access, action: 'salvar', draftId: null, expectedHash: null, note,
            ...(batch ? { session } : {}) };
        if (mode !== 'save') {
            const events: NoteEvent[] = [];
            const send = (event: NoteEvent) => { events.push(event); };
            if (mode === 'single_save') await runWebNote(command, send, fixture);
            else {
                async function* commands() {
                    if (batch) {
                        yield command;
                        const firstSave = events.find((event) => event.event === 'result')!;
                        assert.equal(firstSave.ok, true);
                        const emit = { ...command, action: 'emitir', draftId: 'fixture-123', expectedHash: firstSave.hash };
                        yield emit;
                        assert.equal(events.filter((event) => event.event === 'result').at(-1)?.ok, mode !== 'batch_uncertain');
                        if (mode === 'batch_replay') { yield emit; return; }
                        if (mode === 'batch_note_replay') { yield command; return; }
                        const nextSession = { ...session, notaId: 2,
                            loteId: mode === 'batch_lote' ? 11 : session.loteId,
                            empresaId: mode === 'batch_empresa' ? 21 : session.empresaId,
                            operadoraId: mode === 'batch_escritorio' ? 2 : session.operadoraId,
                            token: mode === 'batch_token' ? '22222222-2222-4222-8222-222222222222' : session.token };
                        const second = { ...command, session: nextSession, draftId: mode === 'batch_draft_replay' ? 'fixture-123' : 'fixture-second-123' };
                        yield second;
                        if (mode !== 'batch_session' && mode !== 'batch_uncertain') return;
                        const saved = events.filter((event) => event.event === 'result').at(-1)!;
                        assert.equal(saved.ok, true);
                        yield { ...second, action: 'emitir', expectedHash: saved.hash };
                        return;
                    }
                    yield command;
                    const saved = events.find((event) => event.event === 'result');
                    assert.equal(saved?.ok, true);
                    if (mode === 'cancelled') return;
                    // A sessão ainda não tem autorização para transmitir neste intervalo.
                    for (const path of ['/DPS/NFSe/Index', '//DPS//NFSe/Index']) {
                        const blocked = await activePage!.evaluate(async (url) => {
                            try { await fetch(url); return false; } catch { return true; }
                        }, root + path + '?early=1');
                        assert.equal(blocked, true);
                    }
                    assert.equal(issued, 0);
                    yield { ...command, action: 'emitir', draftId: 'fixture-123',
                        expectedHash: mode === 'hash_changed' ? 'a'.repeat(64) : saved!.hash,
                        access: mode === 'company_changed' ? { ...access, companyDocument: '98765432000190', loginDocument: '98765432000190' } : access,
                        note: mode === 'note_changed' ? { ...note, valor: '20.00' }
                            : mode === 'keys_reordered' ? { ...note, snapshot: { ...note.snapshot, tributacao: { ibscbs: '1', municipio_prestacao: '4308003' } } } : note };
                }
                await runNoteSession(commands(), send, fixture);
            }
            const results = events.filter((event) => event.event === 'result');
            assert.equal(logins, 1, 'uma autenticação por nota, inclusive ao preparar e emitir');
            if (batch) {
                assert.equal(results.length, (mode === 'batch_session' || mode === 'batch_uncertain') ? 4 : 3, JSON.stringify(results.map(({ code, field, message }) => ({ code, field, message }))));
                assert.equal(results[0]?.sessionReused, false);
                assert.equal(results.slice(1).every((result) => result.sessionReused === true), true);
                assert.equal(results[1]?.ok, mode !== 'batch_uncertain');
                assert.equal(results.at(-1)?.ok, mode === 'batch_session' || mode === 'batch_uncertain');
                assert.equal(issued, mode === 'batch_session' || mode === 'batch_uncertain' ? 2 : 1);
                if (mode !== 'batch_session' && mode !== 'batch_uncertain') assert.equal(results.at(-1)?.attempted, false);
                if (mode === 'batch_uncertain') {
                    assert.equal(results[1]?.attempted, true);
                    assert.equal(results[1]?.sessionReusable, true);
                }
                return;
            }
            assert.equal(results[0]?.ok, true);
            assert.equal(results[0]?.sessionReused, false);
            assert.equal(typeof results[0]?.durationMs, 'number');
            assert.equal(typeof (results[0]?.timingsMs as Record<string, unknown>)?.pessoas, 'number');
            assert.equal(typeof (results[0]?.accessTimingsMs as Record<string, unknown>)?.autenticar, 'number');
            assert.equal((results[0]?.counters as Record<string, unknown>)?.cepQueries, completeAddress ? 1 : 0);
            if (mode === 'single_save' || mode === 'cancelled') {
                assert.equal(results.length, 1);
                assert.equal(issued, 0);
            } else {
                assert.equal(results.length, 2);
                assert.equal(results[1]?.sessionReused, true);
                const shouldIssue = mode === 'session' || mode === 'keys_reordered';
                assert.equal(results[1]?.ok, shouldIssue);
                assert.equal(issued, shouldIssue ? 1 : 0);
                assert.equal(results[1]?.attempted, shouldIssue);
                if (shouldIssue) assert.equal(results[1]?.key, key);
            }
            return;
        }
        await fixture(page.context());
        const ids: string[] = [];
        const result = await savePortalNote(page, access, note, null, (id) => ids.push(id));
        if (newIbsLayout) assert.deepEqual(await page.evaluate(() => JSON.parse(sessionStorage.getItem('classificationAtAdvance') ?? '[]')), ['200', '200052']);
        assert.equal(result.id, 'fixture-123');
        assert.deepEqual(ids, ['fixture-123']);
        assert.equal(result.hash, summaryHash(result.summary));
        assert.equal(issued, 0);
        assert.equal(summaries, 1, 'GET do resumo já confirmado pelo servidor não deve ser repetido');
        assert.equal(await page.evaluate(() => sessionStorage.getItem('addressChecked')), String(completeAddress));
        assert.equal(cepQueries, completeAddress ? 1 : 0);
        assert.deepEqual(await page.evaluate(() => JSON.parse(sessionStorage.getItem('addressAtAdvance') ?? '[]')),
            completeAddress ? ['84320000', 'Rua do CEP', 'Centro', '1173', ''] : ['', '', '', '', '']);
    } finally {
        await browser.close();
    }
});
}
}

test('emite uma única vez somente depois de conferir o resumo salvo', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        let posts = 0;
        await page.route('**/*', async (route) => {
            if (new URL(route.request().url()).pathname.endsWith('/NFSe/Index')) posts++;
            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: /\/(?:DPS\/NFSe|Notas\/Visualizar)\/Index/.test(route.request().url())
                    ? issued
                    : html,
            });
        });
        await page.goto(`${root}/DPS/EmitirNFSe?idr=fixture-123`);
        const hash = summaryHash(await readSummary(page));
        let attempts = 0;
        assert.equal(
            await issuePortalNote(page, access, 'fixture-123', hash, () => {
                attempts++;
            }),
            key,
        );
        assert.equal(posts, 1);
        assert.equal(attempts, 1);
    } finally {
        await browser.close();
    }
});

test('alteração no portal impede emissão antes de qualquer envio', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        let posts = 0;
        await page.route('**/*', async (route) => {
            if (new URL(route.request().url()).pathname.endsWith('/NFSe/Index')) posts++;
            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: /\/(?:DPS\/NFSe|Notas\/Visualizar)\/Index/.test(route.request().url())
                    ? issued
                    : html,
            });
        });
        await assert.rejects(
            issuePortalNote(page, access, 'fixture-123', 'a'.repeat(64), () => {
                throw new Error('não deve tentar');
            }),
            (error) => error instanceof NoteFailure && error.code === 'SUMMARY_CHANGED',
        );
        assert.equal(posts, 0);
    } finally {
        await browser.close();
    }
});

test('perfil de outra empresa impede a emissão', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        let posts = 0;
        await page.route('**/*', async (route) => {
            if (new URL(route.request().url()).pathname.endsWith('/NFSe/Index')) posts++;
            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: html.replace('12.345.678/0001-90', '98.765.432/0001-00'),
            });
        });
        await assert.rejects(
            issuePortalNote(page, access, 'fixture-123', 'a'.repeat(64), () => {}),
        );
        assert.equal(posts, 0);
    } finally {
        await browser.close();
    }
});

for (const correctCompany of [true, false]) {
    test(`representação ${correctCompany ? 'confirma o emitente e emite uma vez' : 'divergente bloqueia a emissão'}`, async () => {
        const browser = await chromium.launch({
            headless: true,
            args: ['--disable-dev-shm-usage'],
        });
        const represented = {
            ...access,
            mode: 'senha_representante' as const,
            loginDocument: '52998224725',
        };
        const representedHeader =
            '<header>CNPJ: 12.345.678/0001-90 Representado por: 529.982.247-25</header>';
        const noticeCompany = correctCompany ? '12.345.678/0001-90' : '98.765.432/0001-00';
        const modal = `<div class="jconfirm-box" style="display:none">529.982.247-25 representa ${noticeCompany}. Esta NFS-e será gerada tendo a empresa como emitente. Deseja confirmar a emissão?<button onclick="location.href='${root}/DPS/NFSe/Index?idr=fixture-123'">Sim</button></div>`;
        const summary = `${representedHeader}<main id="main-content">Resumo aprovado<button value="DPS" id="btnProsseguir" onclick="document.querySelector('.jconfirm-box').style.display='block'">Emitir NFS-e</button></main>${modal}`;
        try {
            const page = await browser.newPage();
            let emissions = 0;
            await page.route('**/*', async (route) => {
                const isResult = /\/(?:DPS\/NFSe|Notas\/Visualizar)\/Index/.test(
                    route.request().url(),
                );
                if (new URL(route.request().url()).pathname.endsWith('/NFSe/Index')) emissions++;
                await route.fulfill({
                    status: 200,
                    contentType: 'text/html; charset=utf-8',
                    body: isResult ? issued.replace(header, representedHeader) : summary,
                });
            });
            await page.goto(`${root}/DPS/EmitirNFSe?idr=fixture-123`);
            const hash = summaryHash(await readSummary(page));
            if (correctCompany)
                assert.equal(
                    await issuePortalNote(page, represented, 'fixture-123', hash, () => {}),
                    key,
                );
            else
                await assert.rejects(
                    issuePortalNote(page, represented, 'fixture-123', hash, () => {}),
                    (error) => error instanceof NoteFailure && error.code === 'IDENTITY_MISMATCH',
                );
            assert.equal(emissions, correctCompany ? 1 : 0);
        } finally {
            await browser.close();
        }
    });
}

test('assinador externo é identificado antes de qualquer tentativa de emissão', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        await page.route('**/*', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'text/html; charset=utf-8',
                body: html.replace('value="DPS"', 'value="AssinaturaDps"'),
            }),
        );
        await page.goto(`${root}/DPS/EmitirNFSe?idr=fixture-123`);
        const hash = summaryHash(await readSummary(page));
        await assert.rejects(
            issuePortalNote(page, access, 'fixture-123', hash, () => {
                throw new Error('não deve enviar');
            }),
            (error) => error instanceof NoteFailure && error.code === 'MANUAL_REQUIRED',
        );
    } finally {
        await browser.close();
    }
});

test('indicador municipal respeita campo bloqueado, ausência e opções reais do portal', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    const id = 'Prestador_InscricaoMunicipal';
    try {
        const page = await browser.newPage();
        const scenarios: {
            name: string;
            html: string;
            registration?: string;
            expected?: string;
            error?: string;
        }[] = [
            { name: 'bloqueado e vazio', html: '<select disabled><option value=""></option></select>', expected: '' },
            { name: 'bloqueado vazio com inscrição local', html: '<select disabled><option value=""></option></select>', registration: '4485', expected: '' },
            { name: 'bloqueado preenchido pelo portal', html: '<select disabled><option value="0004485">4485</option></select>', expected: '0004485' },
            { name: 'bloqueado com divergência explícita', html: '<select disabled><option value="123">123</option></select>', registration: '4485', error: 'PORTAL_REJECTED' },
            { name: 'campo ausente sem cadastro', html: '' },
            { name: 'campo ausente com cadastro explícito', html: '', registration: '4485', error: 'LAYOUT_CHANGED' },
            { name: 'editável sem opções válidas', html: '<select><option value=""></option><option disabled value="123">123</option></select>', expected: '' },
            { name: 'único vínculo disponível', html: '<select><option value=""></option><option value="0004485">4485</option></select>', expected: '0004485' },
            { name: 'vínculos múltiplos sem indicação', html: '<select><option value=""></option><option value="123">123</option><option value="0004485">4485</option></select>', error: 'PORTAL_REJECTED' },
            { name: 'vínculos múltiplos com inscrição cadastrada', html: '<select><option value=""></option><option value="123">123</option><option value="0004485">4485</option></select>', registration: '4485', expected: '0004485' },
            { name: 'vínculo previamente selecionado', html: '<select><option value="123">123</option><option value="0004485" selected>4485</option></select>', expected: '0004485' },
            { name: 'inscrição explícita não encontrada', html: '<select><option value=""></option><option value="123">123</option></select>', registration: '4485', error: 'PORTAL_REJECTED' },
        ];
        for (const scenario of scenarios) {
            await page.setContent(scenario.html.replace('<select', '<select id="' + id + '"'));
            if (scenario.error) {
                await assert.rejects(
                    selectProviderMunicipalRegistration(page, scenario.registration),
                    (error) => error instanceof NoteFailure && error.code === scenario.error && error.field === id,
                    scenario.name,
                );
            } else {
                await selectProviderMunicipalRegistration(page, scenario.registration);
                if (scenario.expected !== undefined)
                    assert.equal(await page.locator('#' + id).inputValue(), scenario.expected, scenario.name);
            }
        }
    } finally {
        await browser.close();
    }
});

test('preenche a competência no calendário nativo e no campo de texto', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        await page.setContent('<input id="DataCompetencia" type="date">');
        assert.equal(await fillCompetence(page, '2026-12-16'), true);
        assert.equal(await page.locator('#DataCompetencia').inputValue(), '2026-12-16');
        assert.equal(await fillCompetence(page, '2026-12-16'), false);
        await page.setContent('<input id="DataCompetencia">');
        assert.equal(await fillCompetence(page, '2026-12-16'), true);
        assert.equal(await page.locator('#DataCompetencia').inputValue(), '16/12/2026');
        assert.equal(await fillCompetence(page, '2026-12-16'), false);
    } finally {
        await browser.close();
    }
});

test('identifica a falha de municípios no modal externo sem tentar avançar', async () => {
    const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
    try {
        const page = await browser.newPage();
        const message = 'Não foi possível recuperar a lista de municípios.';
        await page.setContent('<main id="main-content"></main><div style="display:none">' + message + '</div>');
        await assertMunicipalitiesAvailable(page);
        await page.setContent('<main id="main-content"></main><div class="jconfirm-box"><h2>Mensagem do Sistema</h2><p>' + message + '</p><button>FECHAR</button></div>');
        await assert.rejects(
            assertMunicipalitiesAvailable(page),
            (error) => error instanceof NoteFailure && error.code === 'MUNICIPALITIES_UNAVAILABLE' && error.field === 'Prestador_EnderecoNacional_CodigoMunicipio',
        );
    } finally {
        await browser.close();
    }
});

for (const scenario of ['ok', 'wrong_provider', 'cancelled', 'wrong_key'] as const) {
    test(`confirma documento atual sem #nfse e com chave alfanumérica: ${scenario}`, async () => {
        const browser = await chromium.launch({ headless: true, args: ['--disable-dev-shm-usage'] });
        const alphaKey = '1'.repeat(45) + 'D0KS3';
        const field = (label: string, value: string) => `<label>${label}</label><span class="form-control-static">${value}</span>`;
        const document = `${header}<main id="main-content"><h3 class="panel-title">Informações da NFS-e</h3>
            ${field('Chave de acesso', scenario === 'wrong_key' ? '2'.repeat(50) : alphaKey)}
            ${field('Número', '57')}${field('Situação', scenario === 'cancelled' ? '101 - NFS-e Cancelada' : '100 - NFS-e Gerada')}
            <h3 class="panel-title">Prestador/Fornecedor</h3>
            ${field('CNPJ', scenario === 'wrong_provider' ? '98.765.432/0001-00' : '12.345.678/0001-90')}
            <a href="${root}/Notas/Download/NFSe/${alphaKey}">XML</a></main>`;
        try {
            const page = await browser.newPage();
            await page.route('**/*', route => route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8',
                body: route.request().url().includes('/DPS/EmitirNFSe') ? html : document }));
            await page.goto(`${root}/DPS/EmitirNFSe?idr=fixture-123`);
            const hash = summaryHash(await readSummary(page));
            let attempts = 0;
            const operation = issuePortalNote(page, access, 'fixture-123', hash, () => { attempts++; });
            if (scenario === 'ok') assert.equal(await operation, alphaKey);
            else await assert.rejects(operation, error => error instanceof NoteFailure && error.code ===
                (scenario === 'wrong_provider' ? 'IDENTITY_MISMATCH' : 'PORTAL_REJECTED'));
            assert.equal(attempts, 1);
        } finally { await browser.close(); }
    });
}
