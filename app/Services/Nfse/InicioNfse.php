<?php

namespace App\Services\Nfse;

use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\Servico;
use Illuminate\Support\Facades\Validator;

class InicioNfse
{
    public function dados(int $empresaId, string $mes): array
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        Validator::make(['mes' => $mes], ['mes' => 'required|date_format:Y-m'])->validate();
        $inicio = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes);
        $notas = Nota::daEmpresa($empresa)->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()])->get(['status', 'portal']);
        $acesso = AcessoEmissao::daEmpresa($empresa)->first();
        $cfg = Configuracao::daEmpresa($empresa)->first();
        $indicadores = [
            'Emitidas no portal' => $notas->filter(fn ($n) => ($n->portal['estado'] ?? '') === 'emitida')->count(),
            'Rascunhos' => $notas->where('status', 'rascunho')->count(),
            'Em lote' => $notas->where('status', 'em_lote')->count(),
            'Erros e resultados incertos' => $notas->filter(fn ($n) => in_array($n->portal['estado'] ?? '', ['erro', 'rejeitada', 'incerta'], true))->count(),
            'Recorrências vigentes' => Recorrencia::daEmpresa($empresa)->where('inicio', '<=', $inicio->toDateString())->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $inicio->toDateString()))->count(),
        ];
        $etapas = [
            ['Cadastro da empresa', filled($empresa->cnpj) && filled($empresa->codigo_municipio_ibge), route('nfse.empresas', ['empresa' => $empresa->id])],
            ['Configurações fiscais', (bool) $cfg?->habilitado_preparo && filled($cfg?->regime_tributario), route('nfse.empresas', ['empresa' => $empresa->id, 'aba' => 'nfse'])],
            ['Perfil tributário da empresa', PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->where('vigencia', '<=', $inicio->toDateString())->exists(), route('nfse.perfis-tributarios')],
            ['Certificados e acessos', $acesso?->status_validacao === 'portal_confirmado', route('nfse.acessos')],
            ['Serviços', Servico::daEmpresa($empresa)->where('ativo', true)->exists(), route('nfse.central', ['aba' => 'servicos'])],
        ];

        return compact('indicadores', 'etapas');
    }
}
