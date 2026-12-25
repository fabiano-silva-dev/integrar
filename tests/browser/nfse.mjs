import { chromium } from '../../scripts/automacao-fiscal/runner/node_modules/playwright/index.mjs';
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';

const dir = process.env.NFSE_BROWSER_DIR || 'storage/framework/testing/nfse-browser';
const fixture = JSON.parse(fs.readFileSync(path.join(dir, 'fixtures.json'), 'utf8'));
const base = process.env.NFSE_BROWSER_URL || 'http://127.0.0.1:8093';
assert(['127.0.0.1', 'localhost'].includes(new URL(base).hostname), 'O navegador de teste exige endereço local.');
const browser = await chromium.launch({ executablePath: process.env.NFSE_CHROMIUM_PATH || undefined, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, locale: 'pt-BR' });
page.setDefaultTimeout(15000);
const errors = [];
page.on('pageerror', error => errors.push(error.message));
page.on('dialog', dialog => dialog.accept());
await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin ? route.continue() : route.abort());
const field = model => page.locator(`[wire\\:model="${model}"], [wire\\:model\\.live="${model}"]`);
const ui = async action => {
    await Promise.all([page.waitForResponse(r => r.url().endsWith('/livewire/update') && r.request().method() === 'POST'), action()]);
    await page.waitForTimeout(100);
};
const screen = async name => { await page.screenshot({ path: path.join(dir, `${name}.png`), fullPage: true, animations: 'disabled' }); console.log('APROVADO', name); };
try {
    for (let i = 0; i < 40; i++) { try { await page.goto(base + '/login'); break; } catch { await page.waitForTimeout(250); } }
    await page.locator('[name="email"]').fill(fixture.email);
    await page.locator('[name="password"]').fill('HomologacaoLocal2026!');
    await page.locator('button[type="submit"]').click();
    await page.waitForURL(url => !url.pathname.includes('/login'));
    await page.goto(`${base}/trocar-empresa/${fixture.empresa}?redirect=/nfse`);

    await page.goto(`${base}/empresas?empresa=${fixture.empresa}&aba=nfse`);
    await page.getByRole('button', { name: 'Configurar e validar acesso', exact: true }).waitFor();
    await screen('empresa-configuracao');
    await page.goto(base + '/nfse/acessos');
    await ui(() => field('modo').selectOption('senha_propria'));
    await page.getByLabel('CPF/CNPJ do login').fill('11222333000181');
    await page.getByLabel('Senha do Emissor Web').fill('CredencialFicticiaNaoAutenticar');
    await ui(() => page.getByRole('button', { name: 'Salvar configuração', exact: true }).click());
    await page.getByText('Configuração salva:', { exact: false }).waitFor();
    assert(! (await page.content()).includes('CredencialFicticiaNaoAutenticar'));
    await screen('acesso-configurado-sem-autenticar');
    // O teste não solicita login ao portal: credenciais acima são exclusivamente fictícias.

    await page.goto(base + '/nfse');
    await page.locator('aside nav').getByRole('link', { name: 'Tomadores', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('aba') === 'tomadores');
    await ui(() => page.getByRole('button', { name: '+ Novo tomador', exact: true }).click());
    await page.locator('[wire\\:model\\.blur="form.documento"]').fill('11144477735');
    await field('form.nome').fill('Tomador fictício B');
    await ui(() => page.getByRole('button', { name: 'Salvar', exact: true }).click());
    await page.getByRole('cell', { name: 'Tomador fictício B', exact: true }).waitFor();
    await ui(() => page.getByRole('row').filter({ hasText: 'Tomador fictício B' }).getByRole('button', { name: 'Editar', exact: true }).click());
    await field('form.nome').fill('Tomador fictício B revisado');
    await ui(() => page.getByRole('button', { name: 'Salvar', exact: true }).click());
    await screen('tomador-cadastrado-editado');
    await page.locator('aside nav').getByRole('link', { name: 'Serviços', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('aba') === 'servicos');
    await ui(() => page.getByRole('button', { name: '+ Novo serviço', exact: true }).click());
    await field('form.nome').fill('Serviço fictício B');
    await field('form.descricao').fill('Descrição fictícia para testar códigos fiscais.');
    await ui(() => page.getByPlaceholder('Busque a atividade ou o código nacional', { exact: true }).fill('171401'));
    await page.getByPlaceholder('Busque a atividade ou o código nacional', { exact: true }).press('ArrowDown');
    await page.waitForFunction(() => document.activeElement?.getAttribute('wire:click')?.startsWith('escolherCodigoNacional'));
    await ui(() => page.keyboard.press('Enter'));
    await page.getByPlaceholder('Busque a atividade ou o código nacional', { exact: true }).waitFor({ state: 'hidden' });
    await ui(() => page.getByPlaceholder('Pesquise o código ou a descrição da NBS', { exact: true }).fill('101011100'));
    await ui(() => page.getByRole('button', { name: /^101011100/ }).click());
    await ui(() => page.getByRole('button', { name: 'Salvar', exact: true }).click());
    await screen('servico-codigos-nbs');
    await ui(() => page.getByRole('row').filter({ hasText: 'Serviço fictício B' }).getByRole('button', { name: 'Editar', exact: true }).click());
    await field('form.nome').fill('Serviço fictício B revisado');
    await field('form.descricao').fill('Descrição revisada na homologação visual.');
    await ui(() => page.getByRole('button', { name: 'Salvar', exact: true }).click());
    await page.getByRole('cell', { name: 'Serviço fictício B revisado', exact: true }).waitFor();
    await screen('servico-editado');

    await page.goto(base + '/nfse/perfis-tributarios');
    await ui(() => page.getByRole('button', { name: '+ Novo perfil tributário', exact: true }).click());
    await ui(() => field('vigencia').fill('2026-12'));
    await ui(() => field('form.regime_especial').selectOption('nao'));
    await field('form.fundamento').fill('Nova vigência sintética. Sem validade fiscal.');
    await ui(() => page.getByRole('button', { name: 'Salvar tributação', exact: true }).click());
    await page.getByText('Histórico de versões', { exact: true }).waitFor();
    await screen('perfis-vigencias');

    // A fixture é histórica. Selecione a competência na interface: a URL por
    // si só não garante que o filtro mensal permaneça ativo após salvar.
    const selecionarNovembro = async () => {
        const mensal = page.getByRole('button', { name: 'Competência', exact: true }).and(page.locator('[aria-pressed]'));
        if (await mensal.getAttribute('aria-pressed') !== 'true') {
            await ui(() => mensal.click());
        }
        await field('competencia').waitFor({ state: 'visible' });
        if (await field('competencia').inputValue() !== '2026-11') {
            await ui(() => field('competencia').fill('2026-11'));
        }
        assert.equal(await mensal.getAttribute('aria-pressed'), 'true');
        assert.equal(await field('competencia').inputValue(), '2026-11');
    };
    await page.goto(base + '/nfse?mes=2026-11');
    await selecionarNovembro();
    await ui(() => page.getByRole('button', { name: '+ Nova nota', exact: true }).click());
    assert.equal(await page.locator('details').evaluate(e => e.open), false);
    await ui(() => page.getByPlaceholder('Busque pelo nome ou documento', { exact: true }).fill('fictício'));
    await ui(() => page.getByRole('button', { name: /Tomador fictício A/ }).click());
    await ui(() => page.getByPlaceholder('Busque pelo nome do serviço', { exact: true }).fill('consultoria'));
    await ui(() => page.getByRole('button', { name: /1 — Consultoria fictícia/ }).click());
    if (await field('nota.competencia').inputValue() !== '2026-11-01') {
        await ui(() => field('nota.competencia').fill('2026-11-01'));
    }
    assert.equal(await page.getByLabel('Valor (R$)', { exact: true }).inputValue(), '350,00');
    await page.getByText('Tributação — visualizar e editar', { exact: true }).click();
    assert.equal(await page.getByLabel('Estadual (%)', { exact: true }).inputValue(), '0,00');
    await page.getByLabel('Valor (R$)', { exact: true }).fill('45000');
    await screen('nota-tributacao-automatica');
    await ui(() => page.getByRole('button', { name: 'Salvar rascunho', exact: true }).click());
    const avisoRascunho = page.getByText(/^Rascunho #\d+ salvo no IntegraExpert\./);
    await avisoRascunho.waitFor();
    const idRascunho = (await avisoRascunho.innerText()).match(/Rascunho #(\d+)/)?.[1];
    assert(idRascunho, 'O aviso de gravação deve identificar o rascunho criado.');
    await selecionarNovembro();
    await screen('rascunho-local');
    // Reabra exatamente a nota recém-salva, não a primeira nota da listagem.
    const abrirRascunho = page.locator(`button[wire\\:click="abrirNota(${idRascunho})"]`);
    await abrirRascunho.waitFor({ state: 'visible' });
    await ui(() => abrirRascunho.click());
    await ui(() => page.getByRole('button', { name: 'Editar competência e valor', exact: true }).click());
    assert.equal(await page.getByLabel('Valor (R$)', { exact: true }).inputValue(), '450,00');
    await page.getByLabel('Valor (R$)', { exact: true }).fill('49000');
    await ui(() => page.getByRole('button', { name: 'Salvar rascunho', exact: true }).click());
    await page.getByText(/^Rascunho #\d+ salvo no IntegraExpert\./).waitFor();
    await screen('central-estados');

    await page.locator('aside nav').getByRole('link', { name: 'Importar planilha', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('aba') === 'importar');
    await page.goto(base + '/nfse?aba=importar&mes=2026-12');
    await page.locator('input[type="file"]').setInputFiles(path.join(dir, 'planilha.xlsx'));
    await page.getByText('Mapeamento de colunas', { exact: true }).waitFor();
    await ui(() => field('config.coluna_servico').selectOption('2'));
    await field('nomeLayout').fill('Planilha de homologação');
    await ui(() => page.getByRole('button', { name: 'Conferir dados', exact: true }).click());
    await page.getByText('Conferência para gerar rascunhos', { exact: true }).waitFor();
    await screen('importacao-conferida');
    await ui(() => page.getByRole('button', { name: /^Gerar 1 rascunhos$/ }).click());
    await page.getByText('1 rascunhos gerados. Nenhuma nota transmitida.', { exact: true }).waitFor();
    await screen('importacao-parcial');

    await page.locator('aside nav').getByRole('link', { name: 'Recorrências', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('aba') === 'recorrencias');
    await page.goto(base + '/nfse?aba=recorrencias&mes=2026-12');
    await ui(() => page.getByRole('button', { name: '+ Novo contrato', exact: true }).click());
    await field('form.referencia').fill('RECORRENCIA-FICTICIA');
    await ui(() => page.getByPlaceholder('Busque pelo nome ou documento', { exact: true }).fill('fictício'));
    await ui(() => page.getByRole('button', { name: /Tomador fictício A/ }).click());
    await ui(() => page.getByPlaceholder('Busque pelo nome do serviço', { exact: true }).fill('consultoria'));
    await ui(() => page.getByRole('button', { name: 'Consultoria fictícia', exact: true }).click());
    await field('form.inicio').fill('2026-12');
    await ui(() => page.getByRole('button', { name: 'Cadastrar contrato', exact: true }).click());
    if (await field('mes').inputValue() !== '2026-12') {
        await ui(() => field('mes').fill('2026-12'));
    }
    await ui(() => page.getByRole('button', { name: 'Conferir recorrências', exact: true }).click());
    await screen('recorrencia-previa');
    await ui(() => page.getByRole('button', { name: 'Pausar mês', exact: true }).click());
    await page.getByText('Pausada', { exact: true }).waitFor();
    await ui(() => page.getByRole('button', { name: 'Retomar mês', exact: true }).click());
    await ui(() => page.getByRole('button', { name: 'Gerar rascunhos aptos', exact: true }).click());
    await screen('recorrencia-gerada');
    assert(await page.getByRole('button', { name: 'Gerar rascunhos aptos', exact: true }).isDisabled());

    await page.locator('aside nav').getByRole('link', { name: 'Conferência e lotes', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('aba') === 'conferencia');
    await page.goto(base + '/nfse?aba=conferencia&mes=2026-12');
    const selecaoGeral = page.getByRole('checkbox', { name: /^Selecionar todas \(\d+\)$/ });
    assert(!(await selecaoGeral.isChecked()));
    await ui(() => selecaoGeral.click());
    await page.waitForFunction(() => document.querySelector('[data-selecao-geral]')?.checked === true);
    await ui(() => selecaoGeral.click());
    await page.waitForFunction(() => document.querySelector('[data-selecao-geral]')?.checked === false);
    await ui(() => selecaoGeral.click());
    await page.waitForFunction(() => document.querySelector('[data-selecao-geral]')?.checked === true);
    await ui(() => page.getByRole('button', { name: 'Preparar lote', exact: true }).click());
    await page.getByText('Preparado — não transmitido', { exact: true }).waitFor();
    await screen('lote-preparado');
    await ui(() => page.getByRole('button', { name: 'Desfazer lote', exact: true }).click());
    await screen('lote-desfeito');
    await page.setViewportSize({ width: 390, height: 844 });
    await screen('central-mobile');
    assert.deepEqual(errors, [], 'Erros JavaScript durante a navegação.');
    console.log('Navegação concluída sem emissão fiscal e sem erros JavaScript.');
} catch (error) {
    await screen('falha');
    console.error(await page.locator('body').innerText());
    throw error;
} finally { await browser.close(); }
