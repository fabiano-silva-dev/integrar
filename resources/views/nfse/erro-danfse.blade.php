<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Não foi possível {{ ($tipoDocumento ?? '') === 'XML' ? 'obter o XML' : 'gerar o DANFSe' }}</title>
</head>
<body style="font-family:system-ui,sans-serif;background:#f4f6fa;color:#253047;margin:0">
    <main style="max-width:640px;margin:48px auto;padding:24px;background:white;border:1px solid #dce2eb;border-radius:12px">
        <h1 style="font-size:22px">Não foi possível {{ ($tipoDocumento ?? '') === 'XML' ? 'obter o XML' : 'gerar o DANFSe' }}</h1>
        <p>Nota interna #{{ $nota->id }}</p>
        <p role="alert">{{ $mensagem }}</p>
        @if(!$nota->importacao_id && !$nota->recorrencia_id)
            <p><a href="{{ route('nfse.central', ['aba' => 'notas', 'nota' => $nota->id, 'mes' => $nota->competencia->format('Y-m')]) }}">Abrir nota #{{ $nota->id }} para importar o XML autorizado</a></p>
        @endif
        <p>Nenhuma nota foi emitida novamente. Confira o acesso ou os dados da nota e tente outra vez.</p>
        <p><a href="{{ request()->fullUrl() }}">Tentar novamente</a> · <a href="{{ route('nfse.central') }}">Voltar às notas de serviço</a></p>
    </main>
</body>
</html>
