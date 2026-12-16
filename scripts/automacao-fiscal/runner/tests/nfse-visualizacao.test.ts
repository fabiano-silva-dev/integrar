import assert from 'node:assert/strict';
import { test } from 'node:test';
import { camposDaVisualizacao, dadosDanfseDaVisualizacao } from '../src/portals/nfse-emissor/parseVisualizacaoNfse.js';

const chave = '1'.repeat(50);

function pagina(tomador: string, emitente = '11.222.333/0001-81'): string {
    const grupo = (rotulo: string, valor: string) =>
        `<div class="form-group"><label class="control-label"><span>${rotulo}</span></label><span class="form-control-static texto">${valor}</span></div>`;
    return `<div id="nfse"><h3 class="panel-title">Emitente</h3><div class="panel-body">${grupo('CNPJ', emitente)}${grupo('Endereço do Estabelecimento/Domicílio', 'Rua do Prestador , 1 , Centro , CEP 97010000 , Santa Maria/RS')}</div></div>
<div id="pessoas"><h3 class="panel-title">Tomador</h3><div class="panel-body">${tomador}</div></div>
<a href="/EmissorNacional/Notas/Download/NFSe/${chave}">XML</a>`;
}

test('lê documento e endereço do tomador na visualização', () => {
    const html = pagina(
        `<div class="form-group"><label class="control-label"><span>CPF</span></label><span class="form-control-static texto">529.982.247-25</span></div>
<div class="form-group"><label class="control-label"><span>Endereço do Estabelecimento/Domicílio</span></label><span class="form-control-static texto">Rua Teste , 10 /casa , Centro , CEP 97220000 , Santa Maria/RS</span></div>`,
    );
    assert.deepEqual(camposDaVisualizacao(html, chave), {
        emitenteDocumento: '11222333000181',
        tomadorDocumento: '52998224725',
        endereco: 'Rua Teste , 10 /casa , Centro , CEP 97220000 , Santa Maria/RS',
    });
});

test('rejeita visualização sem a chave ou sem o endereço do tomador', () => {
    const html = pagina(
        `<div class="form-group"><label class="control-label"><span>CPF</span></label><span class="form-control-static texto">529.982.247-25</span></div>`,
    );
    assert.equal(camposDaVisualizacao(html, chave), null);
    assert.equal(camposDaVisualizacao(html.replaceAll(chave, '2'.repeat(50)), chave), null);
});

test('DANFSe conserva valores exibidos e não exige endereço do tomador', () => {
    const grupo = (r: string, v: string) => '<label><span>' + r + '</span></label><span class="form-control-static">' + v + '</span>';
    const html = pagina(grupo('CPF', '529.982.247-25')) +
        '<h3 class="panel-title">Tributação IBS/CBS</h3>' +
        grupo('cClassTrib', '200052') + grupo('Valor IBS', 'R$ 0,56') + grupo('Valor CBS', 'R$ 5,04');
    const ret = dadosDanfseDaVisualizacao(html, chave);
    assert.equal(ret?.emitenteDocumento, '11222333000181');
    assert.deepEqual(ret?.secoes.find(s => s.titulo === 'Tributação IBS/CBS')?.campos, [
        { rotulo: 'cClassTrib', valor: '200052' },
        { rotulo: 'Valor IBS', valor: 'R$ 0,56' },
        { rotulo: 'Valor CBS', valor: 'R$ 5,04' },
    ]);
    assert.equal(dadosDanfseDaVisualizacao(html, '2'.repeat(50)), null);
});

test('DANFSe reconhece cabeçalho abreviado e valores em p ou div', () => {
    const chave = '1'.repeat(50);
    const html = '<label>Nº da NFS-e:</label><p class="form-control-static">36</p>' +
        '<h4 class="panel-title">Prestador de serviços</h4>' +
        '<label>CNPJ:</label><div class="form-control-static">11.222.333/0001-81</div>' +
        '<h3 class="panel-title">Serviço prestado</h3>' +
        '<label><span>Discriminação do serviço</span></label><p class="form-control-static">Teste</p>' +
        '<label>Valor do serviço</label><span class="form-control-static">R$ 800,00</span>' +
        '<a href="/EmissorNacional/Notas/Visualizar/Index/' + chave + '">Nota</a>';
    const ret = dadosDanfseDaVisualizacao(html, chave);
    assert.equal(ret?.emitenteDocumento, '11222333000181');
    assert.equal(ret?.secoes[0]?.campos[0]?.valor, '36');
    assert.equal(ret?.secoes.find(s => s.titulo === 'Serviço prestado')?.campos.length, 2);
});

test('lê documento atual com chave alfanumérica, novos títulos e valores em input-group', () => {
    const key = '1'.repeat(45) + 'D0KS3';
    const html = `<h3 class="panel-title">Informações da NFS-e</h3>
        <label>Chave de acesso</label><span class="form-control-static">${key}</span>
        <h3 class="panel-title">Prestador/Fornecedor</h3>
        <label>CNPJ</label><span class="form-control-static">11.222.333/0001-81</span>
        <h3 class="panel-title">Tomador/Adquirente</h3>
        <label>CNPJ</label><span class="form-control-static">95.591.764/0001-05</span>
        <label>Endereço</label><span class="form-control-static">Rua Teste, 10</span>
        <h3 class="panel-title">ISSQN</h3>
        <label>Valor do Serviço</label><div class="input-group"><span class="input-group-addon">R$</span><span class="form-control-static numero">1.072,80</span></div>`;
    const parsed = dadosDanfseDaVisualizacao(html, key);
    assert.equal(parsed?.emitenteDocumento, '11222333000181');
    assert.deepEqual(parsed?.secoes.find(s => s.titulo === 'ISSQN')?.campos, [{ rotulo: 'Valor do Serviço', valor: 'R$ 1.072,80' }]);
    assert.equal(camposDaVisualizacao(html, key)?.tomadorDocumento, '95591764000105');
});
