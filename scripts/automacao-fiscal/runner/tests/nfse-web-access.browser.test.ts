import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { after, before, test } from 'node:test';
import { testWebAccess, type WebAccessInput } from '../src/portals/nfse-emissor/WebAccess.js';
import { consultarPortal } from '../src/portals/nfse-emissor/ConsultaPortal.js';
import type { BrowserContext } from 'playwright';
import { baixarXmlPortal } from '../src/portals/nfse-emissor/XmlPortal.js';

const company = '11222333000181';
const representative = '52998224725';
let work = '';
let certificate: { cert: string; key: string };
before(() => {
    work = mkdtempSync('tests/.nfse-access-');
    execFileSync(
        'openssl',
        [
            'req',
            '-x509',
            '-newkey',
            'rsa:2048',
            '-nodes',
            '-keyout',
            `${work}/key.pem`,
            '-out',
            `${work}/cert.pem`,
            '-days',
            '1',
            '-subj',
            '/CN=NfseFixture',
        ],
        { stdio: 'ignore' },
    );
    certificate = {
        cert: readFileSync(`${work}/cert.pem`, 'utf8'),
        key: readFileSync(`${work}/key.pem`, 'utf8'),
    };
});
after(() => {
    if (work) rmSync(work, { recursive: true, force: true });
});

async function fixture(input: WebAccessInput, scenario = 'ok', query = false, tipo: 'emitidas' | 'recebidas' = 'emitidas', download = false) {
    const posts: string[] = [];
    const downloads: string[] = [];
    const chave = scenario === 'alpha_key' ? '1'.repeat(45) + 'D0KS3' : '1'.repeat(50);
    const setup = async (context: BrowserContext) => {
        await context.route('**/*', async (route) => {
            const req = route.request();
            const path = new URL(req.url()).pathname;
            if (req.method() === 'POST') posts.push(path);
            const own = input.loginDocument;
            const initial = scenario === 'wrong_identity' ? '11444777000161' : own;
            let html = `<form method="post" action="/EmissorNacional/Login"><input id="Inscricao" name="Inscricao" placeholder="CPF/CNPJ"><input id="Senha" name="Senha" type="password" placeholder="Senha"><button>Entrar</button></form><a href="https://certificado.nfse.gov.br/EmissorNacional/Certificado">Acesso via certificado digital</a>`;
            if (scenario === 'manual') html += '<p>Digite o código de verificação</p>';
            const authenticated = req.method() === 'POST' || path.endsWith('/Certificado');
            if (authenticated) {
                if (scenario === 'reject') html = '<p>Usuário ou senha incorretos</p>';
                else if (scenario === 'secure_logout')
                    html = `<header><span id="active">${initial}</span><div class="dropdown-menu" style="display:none"><a href="/EmissorNacional/Logout">Sair com segurança</a></div></header>`;
                else {
                    const field =
                        scenario === 'inscricao'
                            ? '<input id="Inscricao" name="Inscricao" type="text">'
                            : '<input placeholder="CPF/CNPJ">';
                    const button =
                        scenario === 'inscricao'
                            ? `<button id="btnRepresentar" type="button" onclick="document.querySelector('#active').textContent='Representante: ${own}; Representado: ${company}';document.querySelector('#notice').textContent='Atuando em nome de terceiros';this.parentNode.style.display='none'">Representar</button>`
                            : `<button onclick="${scenario === 'denied' ? "document.querySelector('#notice').textContent='Procuração inexistente'" : `document.querySelector('#active').textContent='Representante: ${own}; Representado: ${scenario === 'wrong_company' ? '11444777000161' : company}';document.querySelector('#notice').textContent='Atuando em nome de terceiros';this.parentNode.style.display='none'`}">Representar</button>`;
                    html = `<header><span id="active">${initial}</span><a href="/EmissorNacional/Logout">Sair</a><a href="#" onclick="document.querySelector('[role=dialog]').style.display='block';return false">Procuração/Representação</a><div class="dropdown-menu" style="display:none">Representações recentes: ${company}</div></header><p id="notice" role="alert"></p><div role="dialog" style="display:none">${field}${button}</div>`;
                }
            }
            if (path === '/EmissorNacional/Notas/Download/NFSe/' + chave) {
                downloads.push(path);
                await route.fulfill({ status: 200, contentType: scenario === 'html_xml' ? 'text/html' : 'application/xml', body: scenario === 'html_xml' ? '<html>Login</html>' : '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS' + chave + '"/></NFSe>' });
                return;
            }
            if (path === '/EmissorNacional/Notas/Emitidas' || path === '/EmissorNacional/Notas/Recebidas' || path === '/EmissorNacional/Notas/Visualizar/Index/' + chave) {
                const represented = input.mode.endsWith('_representante');
                const active = !represented || scenario === 'lost_representation' ? own : `Representante: ${own}; Representado: ${company}`;
                const alert = represented ? '<p role="alert">Atuando em nome de terceiros</p>' : '';
                html = `<header><span>${active}</span><a href="/EmissorNacional/Logout">Sair</a></header>${alert}`;
                if (['paginated', 'incomplete', 'no_total', 'missing_empty'].includes(scenario)) {
                    const pg = new URL(req.url()).searchParams.get('pg') ?? '1';
                    const key = (scenario === 'incomplete' ? '1' : pg).repeat(50);
                    if (scenario !== 'missing_empty') {
                        html += `<table><tr data-chave="${key}"><td>15/10/2026</td><td>Cliente</td><td>10/2026</td><td>Santa Maria/RS</td><td>100,00</td><td><a href="/EmissorNacional/Notas/Visualizar/Index/${key}">Visualizar</a></td></tr></table>`;
                    }
                    if (scenario === 'paginated' || scenario === 'incomplete') {
                        html += '<span>Total de 2 registros</span><a href="?pg=2">Página 2</a>';
                    }
                } else {
                    html += '<p>Nenhum registro encontrado</p>';
                }
            }
            if (scenario === 'hostile_action' && !authenticated)
                html = html.replace(
                    'action="/EmissorNacional/Login"',
                    'action="https://evil.invalid/password"',
                );
            await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
        });
    };
    const result = download ? await baixarXmlPortal(input, chave, setup) : query ? await consultarPortal(input, { tipo, periodoInicial: '2026-10-01', periodoFinal: '2026-10-31', busca: '' }, setup) : await testWebAccess(input, setup);
    assert.ok(
        posts.every((path) => path === '/EmissorNacional/Login'),
        'nenhuma transmissão fiscal',
    );
    assert.equal(JSON.stringify(result).includes('ficticia'), false);
    return { result, posts, downloads };
}

for (const mode of [
    'senha_propria',
    'senha_representante',
    'certificado_proprio',
    'certificado_representante',
] as const) {
    test(`login ${mode} e confirmação do perfil esperado`, async () => {
        const input: WebAccessInput = {
            mode,
            companyDocument: company,
            loginDocument: mode.endsWith('_representante') ? representative : company,
            ...(mode.startsWith('senha_') ? { password: 'ficticia' } : { certificate }),
        };
        const { result } = await fixture(input);
        assert.deepEqual(result, {
            code: 'ACCESS_CONFIRMED',
            identityConfirmed: true,
            representationConfirmed: mode.endsWith('_representante'),
            stage: 'concluido',
        });
    });
}
const own: WebAccessInput = {
    mode: 'senha_propria',
    companyDocument: company,
    loginDocument: company,
    password: 'ficticia',
};
test('saída rotulada como sair com segurança confirma o perfil', async () => {
    const { result } = await fixture(own, 'secure_logout');
    assert.deepEqual(result, {
        code: 'ACCESS_CONFIRMED',
        identityConfirmed: true,
        representationConfirmed: false,
        stage: 'concluido',
    });
});
test('senha recusada não confirma o acesso', async () => {
    const { result } = await fixture(own, 'reject');
    assert.equal(result.code, 'LOGIN_REJECTED');
    assert.equal(result.stage, 'confirmar_identidade');
});
test('outro titular no cabeçalho bloqueia acesso', async () => {
    assert.equal((await fixture(own, 'wrong_identity')).result.code, 'IDENTITY_MISMATCH');
});
test('desafio manual interrompe antes de enviar a senha', async () => {
    const { result, posts } = await fixture(own, 'manual');
    assert.equal(result.code, 'MANUAL_REQUIRED');
    assert.equal(posts.length, 0);
});
test('formulário de outro domínio não recebe credenciais', async () => {
    const { result, posts } = await fixture(own, 'hostile_action');
    assert.equal(result.code, 'LAYOUT_CHANGED');
    assert.equal(posts.length, 0);
});
test('modal do portal com campo Inscricao confirma representação', async () => {
    const input: WebAccessInput = {
        ...own,
        mode: 'senha_representante',
        loginDocument: representative,
    };
    const { result } = await fixture(input, 'inscricao');
    assert.deepEqual(result, {
        code: 'ACCESS_CONFIRMED',
        identityConfirmed: true,
        representationConfirmed: true,
        stage: 'concluido',
    });
});
test('procuração recusada não confirma representação', async () => {
    const input: WebAccessInput = {
        ...own,
        mode: 'senha_representante',
        loginDocument: representative,
    };
    const { result } = await fixture(input, 'denied');
    assert.equal(result.code, 'REPRESENTATION_NOT_CONFIRMED');
    assert.equal(result.stage, 'selecionar_representacao');
});
test('troca para representado diferente não confirma representação', async () => {
    const input: WebAccessInput = {
        ...own,
        mode: 'senha_representante',
        loginDocument: representative,
    };
    assert.equal(
        (await fixture(input, 'wrong_company')).result.code,
        'REPRESENTATION_NOT_CONFIRMED',
    );
});


test('consulta por certificado do procurador confirma perfil antes de retornar extrato vazio', async () => {
    const input: WebAccessInput = { mode: 'certificado_representante', companyDocument: company, loginDocument: representative, certificate };
    const { result } = await fixture(input, 'ok', true);
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.equal(result.representationConfirmed, true);
    assert.ok('quantidade' in result && result.quantidade === 0);
    assert.ok('coberturaConfirmada' in result && result.coberturaConfirmada === true);
});
test('consulta recebidas por senha própria confirma identidade', async () => {
    const { result } = await fixture(own, 'ok', true, 'recebidas');
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.equal(result.representationConfirmed, false);
    assert.ok('quantidade' in result && result.quantidade === 0);
    assert.ok('coberturaConfirmada' in result && result.coberturaConfirmada === true);
});
test('consulta com procuração recusada não retorna extrato', async () => {
    const input: WebAccessInput = { mode: 'certificado_representante', companyDocument: company, loginDocument: representative, certificate };
    const { result } = await fixture(input, 'denied', true);
    assert.equal(result.code, 'REPRESENTATION_NOT_CONFIRMED');
    assert.ok(!('extrato' in result));
});
test('consulta que perde a representação ao navegar não retorna extrato', async () => {
    const input: WebAccessInput = { mode: 'certificado_representante', companyDocument: company, loginDocument: representative, certificate };
    const { result } = await fixture(input, 'lost_representation', true);
    assert.equal(result.code, 'IDENTITY_MISMATCH');
    assert.ok(!('extrato' in result));
});

test('download XML pelo certificado do procurador após representar a empresa', async () => {
    const input: WebAccessInput = { mode: 'certificado_representante', companyDocument: company, loginDocument: representative, certificate };
    const { result, downloads } = await fixture(input, 'ok', false, 'emitidas', true);
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.equal(result.representationConfirmed, true);
    assert.equal(downloads.length, 1);
    assert.ok('xmlBase64' in result && typeof result.xmlBase64 === 'string');
});
test('download não é executado se o perfil representado for perdido', async () => {
    const input: WebAccessInput = { mode: 'certificado_representante', companyDocument: company, loginDocument: representative, certificate };
    const { result, downloads } = await fixture(input, 'lost_representation', false, 'emitidas', true);
    assert.equal(result.code, 'IDENTITY_MISMATCH');
    assert.equal(downloads.length, 0);
    assert.ok(!('xmlBase64' in result));
});
test('download rejeita resposta HTML em vez de XML', async () => {
    const { result } = await fixture(own, 'html_xml', false, 'emitidas', true);
    assert.equal(result.code, 'LAYOUT_CHANGED');
    assert.ok(!('xmlBase64' in result));
});


test('download XML preserva a chave alfanumérica', async () => {
    const { result, downloads } = await fixture(own, 'alpha_key', false, 'emitidas', true);
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.equal(downloads.length, 1);
    assert.ok(downloads[0]?.endsWith('1'.repeat(45) + 'D0KS3'));
    assert.ok('xmlBase64' in result && typeof result.xmlBase64 === 'string');
});

test('consulta confirma cobertura quando todas as páginas e o total coincidem', async () => {
    const { result } = await fixture(own, 'paginated', true);
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.ok('quantidade' in result && result.quantidade === 2);
    assert.ok('coberturaConfirmada' in result && result.coberturaConfirmada === true);
});
test('consulta com página repetida não confirma cobertura', async () => {
    const { result } = await fixture(own, 'incomplete', true);
    assert.equal(result.code, 'LAYOUT_CHANGED');
    assert.ok(!('extrato' in result));
});
test('consulta sem total explícito não comprova cobertura integral', async () => {
    const { result } = await fixture(own, 'no_total', true);
    assert.equal(result.code, 'ACCESS_CONFIRMED');
    assert.ok('coberturaConfirmada' in result && result.coberturaConfirmada === false);
});
test('consulta sem notas nem estado vazio explícito é falha de layout', async () => {
    const { result } = await fixture(own, 'missing_empty', true);
    assert.equal(result.code, 'LAYOUT_CHANGED');
    assert.ok(!('extrato' in result));
});
