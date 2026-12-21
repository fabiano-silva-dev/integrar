<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$banco = config('database.connections.mysql.database');
if (! app()->environment('testing') || ! is_string($banco) || ! str_ends_with($banco, '_test')) {
    throw new RuntimeException('Os dados fictícios exigem APP_ENV=testing e banco exclusivo terminado em _test.');
}
$destino = storage_path('framework/testing/nfse-browser');
Illuminate\Support\Facades\File::ensureDirectoryExists($destino);
$op = App\Models\EmpresasOperadora::factory()->create(['razao_social' => 'Escritório de homologação', 'nome_fantasia' => 'Escritório de homologação', 'ativo' => true]);
$user = App\Models\User::factory()->create(['name' => 'Contador de homologação', 'email' => 'nfse-'.Illuminate\Support\Str::uuid().'@example.test', 'password' => Illuminate\Support\Facades\Hash::make('HomologacaoLocal2026!'), 'role' => 'admin', 'empresa_operadora_id' => $op->id]);
auth()->login($user);
$emp = App\Models\Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'nome' => 'Prestador fictício A', 'razao_social' => 'Prestador fictício A', 'cnpj' => '11.222.333/0001-81', 'codigo_municipio_ibge' => '4316907', 'municipio' => 'Santa Maria', 'uf' => 'RS', 'ativo' => true]);
$emp2 = App\Models\Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'nome' => 'Prestador fictício B', 'razao_social' => 'Prestador fictício B', 'cnpj' => '00.000.000/0001-91', 'ativo' => true]);
$semEmissao = App\Models\Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'nome' => 'Cadastro bancário fictício', 'razao_social' => 'Cadastro bancário fictício', 'cnpj' => '529.982.247-25', 'ativo' => true]);
$prep = app(App\Services\Nfse\PreparacaoNfse::class);
$prep->salvarConfiguracao($emp->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal', 'serie_dps' => '1']);
$prep->salvarConfiguracao($emp2->id, ['habilitado_preparo' => true]);
$t = $prep->salvarTomador($emp->id, null, ['documento' => '52998224725', 'nome' => 'Tomador fictício A', 'ativo' => true]);
$s = $prep->salvarServico($emp->id, null, ['codigo' => '1', 'nome' => 'Consultoria fictícia', 'descricao' => 'Consultoria de homologação', 'codigo_tributacao_nacional' => '170101', 'valor_padrao' => '350.00', 'ativo' => true]);
$perfis = app(App\Services\Nfse\PerfisTributariosNfse::class);
$perfis->cadastrar($emp->id, null, '2026-11', ['regime' => 'normal', 'regime_especial' => 'nao', 'fundamento' => 'Cenário sintético sem validade fiscal.'], null, null, true, true);
$perfis->cadastrar($emp->id, $s->id, '2026-11', ['municipio_prestacao' => '4316907', 'iss' => 'tributado', 'iss_retido' => 'nao', 'deducoes_beneficios' => 'nao', 'retencoes' => array_fill_keys(['irrf', 'pis', 'cofins', 'csll', 'inss'], 'nao'), 'ibscbs' => 'dispensado', 'percentuais_tributos' => ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00'], 'fundamento' => 'Cenário sintético sem validade fiscal.'], null, null, true);
$usuarios = [];
foreach (['operador', 'gerente', 'super_admin'] as $papel) {
    $usuarios[$papel] = App\Models\User::factory()->create(['name' => ucfirst($papel).' de homologação', 'email' => $papel.'-'.Illuminate\Support\Str::uuid().'@example.test', 'password' => Illuminate\Support\Facades\Hash::make('HomologacaoLocal2026!'), 'role' => $papel, 'empresa_operadora_id' => $papel === 'super_admin' ? null : $op->id]);
}
$key = openssl_pkey_new(['private_key_bits' => 2048]);
$csr = openssl_csr_new(['commonName' => 'Prestador ficticio A:11222333000181'], $key);
$cert = openssl_csr_sign($csr, null, $key, 10);
openssl_pkcs12_export($cert, $pfx, $key, 'SenhaFicticiaA1');
file_put_contents($destino.'/certificado-ficticio.pfx', $pfx);
$book = new PhpOffice\PhpSpreadsheet\Spreadsheet;
$book->getActiveSheet()->fromArray([['CPF', 'Valor', 'Servico', 'Descricao'], ['52998224725', 610.25, '1', 'Importação fictícia A'], ['', 25, '1', 'Linha incompleta']]);
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($destino.'/planilha.xlsx');
$book->disconnectWorksheets();
file_put_contents($destino.'/fixtures.json', json_encode(['email' => $user->email, 'empresa' => $emp->id, 'outra_empresa' => $emp2->id, 'empresa_sem_emissao' => $semEmissao->id, 'servico' => $s->id, 'tomador' => $t->id, 'operadora' => $op->id, 'operador_email' => $usuarios['operador']->email, 'gerente_email' => $usuarios['gerente']->email, 'super_admin_email' => $usuarios['super_admin']->email, 'perfil' => App\Models\Nfse\PerfilTributario::daEmpresa($emp)->where('escopo', 'empresa')->value('id')], JSON_THROW_ON_ERROR));
echo "Dados fictícios preparados para o navegador.\n";
