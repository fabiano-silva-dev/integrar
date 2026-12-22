@php
    if ($campo === 'codigo_tributacao_municipal') {
        $codigo = (string) ($form['codigo_tributacao_municipal'] ?? '');
        $item = collect($codigosMunicipais)->firstWhere('municipal', $codigo);
        $selecionado = $codigo !== '';
        $descricaoMunicipal = is_array($item) ? (string) ($item['descricao'] ?? '') : '';
        $exibicaoMunicipal = \App\Services\Nfse\CatalogoServicosNfse::pontuarMunicipal((string) ($form['codigo_tributacao_nacional'] ?? ''), $codigo);
        $rotuloSelecionado = $codigo === '' ? '' : $exibicaoMunicipal.' - '.($descricaoMunicipal !== '' ? $descricaoMunicipal : 'código salvo, não localizado nesta lista');
        $model = 'buscaMunicipal';
        $valorBusca = $buscaMunicipal;
        $opcoes = $opcoesMunicipais;
        $escolher = 'escolherMunicipal';
        $limpar = 'limparMunicipal';
        $placeholder = 'Busque o complemento municipal';
        $vazio = blank($form['codigo_tributacao_nacional'] ?? null) ? 'Selecione primeiro o código nacional.' : 'Nenhum complemento municipal para este código.';
    } elseif ($campo === 'nbs') {
        $selecionado = filled($form['nbs'] ?? null);
        $rotuloSelecionado = $selecionado ? ($form['nbs'].' - '.($descricaoNbs ?? 'código salvo, não localizado na tabela')) : '';
        $model = 'buscaNbs';
        $valorBusca = $buscaNbs;
        $opcoes = $opcoesNbs;
        $escolher = 'escolherNbs';
        $limpar = 'limparNbs';
        $placeholder = blank($form['codigo_tributacao_nacional'] ?? null) ? 'Selecione primeiro o código nacional' : 'Pesquise o código ou a descrição da NBS';
        $vazio = $catalogoErro ? 'Catálogo indisponível. Solicite a atualização dos arquivos do sistema.' : (blank($form['codigo_tributacao_nacional'] ?? null) ? 'Selecione primeiro o código nacional.' : 'Pesquise no catálogo completo de NBS.');
    } else {
        $selecionado = filled($form['codigo_tributacao_nacional'] ?? null);
        $rotuloSelecionado = $selecionado ? (\App\Services\Nfse\CatalogoServicosNfse::pontuarNacional((string) $form['codigo_tributacao_nacional']).' - '.($descricaoNacional ?? 'código salvo, não localizado na tabela')) : '';
        $model = 'buscaNacional';
        $valorBusca = $buscaNacional;
        $opcoes = $opcoesNacional;
        $escolher = 'escolherCodigoNacional';
        $limpar = 'limparCodigoNacional';
        $placeholder = 'Busque a atividade ou o código nacional';
        $vazio = $catalogoErro ? 'Catálogo indisponível. Solicite a atualização dos arquivos do sistema.' : 'Nenhum código encontrado.';
    }
@endphp
<div wire:key="servico-tributacao-{{ $campo }}" class="block text-sm">
    <p>{{ $rotulo }}</p>
    <x-nfse.combobox class="mt-1" largo :selecionado="$selecionado" :rotulo="$rotuloSelecionado" :busca-model="$model" :busca-valor="$valorBusca" :resultados="$opcoes" :selecionar-method="$escolher" :limpar-method="$limpar" :placeholder="$placeholder" :vazio="$vazio" :sem-resultados="! $selecionado && $opcoes === [] && ($campo === 'codigo_tributacao_municipal' || $campo === 'nbs' || mb_strlen(trim($valorBusca)) >= 2 || $catalogoErro)" />
    @if($campo === 'codigo_tributacao_municipal' && ($cargaMunicipal ?? true) && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar() && filled($empresa->codigo_municipio_ibge))
        <details class="mt-2 border rounded-md p-3">
            <summary class="cursor-pointer text-blue-700">Carregar tabela municipal</summary>
            <p class="text-xs text-gray-600 mt-2">Utilize a exportação Lista Simples do município, com código completo (XX.XX.XX.XXX), descrição e código original opcional separados por |. A carga substitui a lista de complementos deste município para o escritório. Não altera serviços cadastrados.</p>
            <x-zona-upload input-id="nfse-tabela-municipal" wire:model="tabelaMunicipal" accept=".csv,.txt" formato="CSV ou TXT · até 2 MB" :nome-arquivo="$tabelaMunicipal instanceof \Illuminate\Http\UploadedFile ? $tabelaMunicipal->getClientOriginalName() : null" />
            <button type="button" wire:click="importarTabelaMunicipal" wire:confirm="Confirma que a lista corresponde ao município selecionado e deseja substituir a tabela deste município?" wire:loading.attr="disabled" class="mt-2 border rounded-md px-3 py-2">Carregar códigos</button>
        </details>
    @endif
</div>
