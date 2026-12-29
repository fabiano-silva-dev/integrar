<?php

namespace App\Services\Nfse;

use App\Jobs\Nfse\GerarArquivoExportacaoJob;
use App\Jobs\Nfse\GerarPdfExportacaoJob;
use App\Jobs\Nfse\GerarXmlExportacaoJob;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Exportacao;
use App\Models\Nfse\Nota;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use ZipArchive;

class ExportacaoNotasNfse
{
    /** Cancelamento confirmado ou ainda sem confirmação: a nota não entra na exportação de XMLs. */
    private const CANCELAMENTO_EXCLUI_XML = ['cancelada', 'enviando', 'incerto'];

    public function solicitar(Empresa $empresa, Builder $consulta, string $formato): Exportacao
    {
        abort_unless(in_array($formato, ['xls', 'pdf', 'xml'], true), 422);
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = app(PreparacaoNfse::class)->empresa($empresa->id);
        abort_unless((int) session('empresa_selecionada_id') === (int) $empresa->id, 403);
        $consulta = (clone $consulta)->where('nfse_notas.empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('nfse_notas.empresa_id', $empresa->id);
        if ($formato !== 'xls') {
            $consulta->where('status', 'emitida');
        }
        if ($formato === 'xml') {
            $consulta->where(fn (Builder $q) => $q->whereNull('nfse_notas.portal->cancelamento->estado')
                ->orWhereNotIn('nfse_notas.portal->cancelamento->estado', self::CANCELAMENTO_EXCLUI_XML));
        }
        $limite = $formato === 'xls' ? 65530 : 5000;
        $ids = $consulta->limit($limite + 1)->pluck('nfse_notas.id')->map(fn ($id) => (int) $id)->all();
        if (! $ids || count($ids) > $limite) {
            throw ValidationException::withMessages(['exportacao' => ! $ids
                ? 'Nenhuma nota elegível para exportação nos filtros atuais.'
                : 'O limite por arquivo é de '.$limite.' notas. Reduza o período e tente novamente.']);
        }
        $exportacao = Exportacao::create([
            'empresa_operadora_id' => $empresa->empresa_operadora_id, 'empresa_id' => $empresa->id,
            'usuario_id' => auth()->id(), 'empresa_nome' => $empresa->razao_social ?: $empresa->nome,
            'formato' => $formato, 'status' => 'pendente', 'notas' => $ids,
            'total' => count($ids), 'expira_em' => now()->addDays(7),
        ]);
        $op = (int) $empresa->empresa_operadora_id;
        $id = (int) $exportacao->id;
        try {
            if ($formato === 'xls') {
                GerarArquivoExportacaoJob::dispatch($op, $id);
            } else {
                $jobs = array_map(fn ($nota) => $formato === 'xml'
                    ? new GerarXmlExportacaoJob($op, $id, $nota) : new GerarPdfExportacaoJob($op, $id, $nota), $ids);
                $batch = Bus::batch($jobs)->name('Exportar '.($formato === 'xml' ? 'XMLs' : 'PDFs').' NFS-e #'.$id)->allowFailures()
                    ->onConnection('database')->onQueue('default')
                    ->finally(static function () use ($op, $id) {
                        GerarArquivoExportacaoJob::dispatch($op, $id);
                    })->dispatch();
                $exportacao->update(['batch_id' => $batch->id]);
            }
        } catch (\Throwable) {
            $exportacao->update(['status' => 'erro']);
            throw ValidationException::withMessages(['exportacao' => 'Não foi possível agendar a exportação. Tente novamente.']);
        }

        return $exportacao;
    }

    public function registro(int $op, int $id): ?Exportacao
    {
        return Exportacao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op)->find($id);
    }

    public function empresaAutorizada(Exportacao $e): Empresa
    {
        $u = User::find($e->usuario_id);
        abort_unless($u && $u->podeAcessarSistema() && in_array($u->role, ['operador', 'admin', 'gerente', 'super_admin'], true)
            && ($u->isSuperAdmin() || (int) $u->empresa_operadora_id === (int) $e->empresa_operadora_id)
            && EmpresasOperadora::whereKey($e->empresa_operadora_id)->where('ativo', true)->exists(), 403);

        return Empresa::withoutGlobalScope('operadora')->where('empresa_operadora_id', $e->empresa_operadora_id)
            ->where('ativo', true)->findOrFail($e->empresa_id);
    }

    public function gerarPdf(int $op, int $id, int $notaId): void
    {
        $e = $this->registro($op, $id);
        if (! $e || $e->formato !== 'pdf' || ! in_array($e->status, ['pendente', 'processando'], true)
            || $e->expira_em->isPast() || ! in_array($notaId, $e->notas, true)) return;
        Exportacao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op)->whereKey($id)
            ->where('status', 'pendente')->update(['status' => 'processando']);
        $empresa = $this->empresaAutorizada($e);
        $nota = Nota::withoutGlobalScope('operadora')->daEmpresa($empresa)->where('status', 'emitida')->findOrFail($notaId);
        $pdf = app(DanfseNotaNfse::class)->gerar($empresa, $nota, (int) $e->usuario_id);
        $this->prepararDiretorio($e);
        if (! str_starts_with($pdf, '%PDF') || ! Storage::put($e->diretorio().'/'.$notaId.'.pdf', $pdf)
            || ! chmod(Storage::path($e->diretorio().'/'.$notaId.'.pdf'), 0660)) {
            throw new \RuntimeException('Não foi possível armazenar o PDF.');
        }
    }

    public function gerarXml(int $op, int $id, int $notaId): void
    {
        $e = $this->registro($op, $id);
        if (! $e || $e->formato !== 'xml' || ! in_array($e->status, ['pendente', 'processando'], true)
            || $e->expira_em->isPast() || ! in_array($notaId, $e->notas, true)) return;
        Exportacao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op)->whereKey($id)
            ->where('status', 'pendente')->update(['status' => 'processando']);
        $empresa = $this->empresaAutorizada($e);
        $nota = Nota::withoutGlobalScope('operadora')->daEmpresa($empresa)->where('status', 'emitida')->findOrFail($notaId);
        // A nota pode ter sido cancelada depois da solicitação.
        if (in_array($nota->portal['cancelamento']['estado'] ?? null, self::CANCELAMENTO_EXCLUI_XML, true)) return;
        $xml = app(DocumentosAutorizadosNfse::class)->xml($empresa, $nota, (int) $e->usuario_id);
        $this->prepararDiretorio($e);
        $arquivo = $e->diretorio().'/'.$notaId.'.xml';
        if (! str_contains($xml, '<NFSe') || ! Storage::put($arquivo, $xml) || ! chmod(Storage::path($arquivo), 0660)) {
            throw new \RuntimeException('Não foi possível armazenar o XML.');
        }
    }

    public function finalizar(int $op, int $id): void
    {
        $e = $this->registro($op, $id);
        if (! $e || ! in_array($e->status, ['pendente', 'processando'], true) || $e->expira_em->isPast()) return;
        $empresa = $this->empresaAutorizada($e);
        $e->update(['status' => 'processando']);
        $this->prepararDiretorio($e);
        $sucesso = $e->formato === 'xls' ? $this->xls($e, $empresa) : $this->zip($e);
        if ($sucesso && ! chmod(Storage::path($e->arquivo()), 0660)) {
            throw new \RuntimeException('Não foi possível compartilhar o arquivo da exportação com o processo de download.');
        }
        $e->update(['sucesso' => $sucesso, 'status' => $sucesso === $e->total ? 'concluido' : ($sucesso ? 'parcial' : 'erro'),
            'expira_em' => now()->addDays(7), 'lida_em' => null]);
    }

    private function prepararDiretorio(Exportacao $e): void
    {
        $diretorio = '';
        // A fila e o PHP-FPM podem usar usuários diferentes do mesmo grupo.
        foreach (explode('/', $e->diretorio()) as $parte) {
            $diretorio = ltrim($diretorio.'/'.$parte, '/');
            if (! Storage::directoryExists($diretorio) && ! Storage::makeDirectory($diretorio)) {
                throw new \RuntimeException('Não foi possível criar a pasta da exportação.');
            }
            $path = Storage::path($diretorio);
            if ((fileperms($path) & 02770) !== 02770 && ! chmod($path, 02770)) {
                throw new \RuntimeException('Não foi possível compartilhar a pasta da exportação com o processo de download.');
            }
        }
    }

    private function xls(Exportacao $e, Empresa $empresa): int
    {
        $planilha = new Spreadsheet;
        try {
            $s = $planilha->getActiveSheet();
            $s->setTitle('Notas de serviço');
            $s->fromArray(['Registro', 'Tomador', 'CPF/CNPJ', 'Serviço', 'Descrição', 'Competência', 'Valor', 'Situação', 'Origem', 'Chave'], null, 'A1');
            $s->getStyle('A1:J1')->getFont()->setBold(true);
            $s->freezePane('A2');
            $linha = 2;
            foreach (array_chunk($e->notas, 250) as $ids) {
                $notas = Nota::withoutGlobalScope('operadora')->daEmpresa($empresa)->whereIn('id', $ids)->get()->keyBy('id');
                foreach ($ids as $id) {
                    $n = $notas->get($id);
                    if (! $n) continue;
                    $origem = $n->importacao_id ? 'Planilha #'.$n->importacao_id : ($n->recorrencia_id ? 'Recorrência #'.$n->recorrencia_id : 'Avulsa');
                    $valores = [(string) $n->id, data_get($n->snapshot, 'tomador.nome'), data_get($n->snapshot, 'tomador.documento'),
                        data_get($n->snapshot, 'servico.nome'), $n->descricao, $n->competencia->format('d/m/Y'),
                        $n->valor, $n->situacaoOperacional(), $origem, data_get($n->portal, 'chave')];
                    foreach ($valores as $i => $valor) {
                        $celula = chr(65 + $i).$linha;
                        if ($i === 6) $s->setCellValue($celula, (float) $valor);
                        else $s->setCellValueExplicit($celula, (string) $valor, DataType::TYPE_STRING);
                    }
                    $linha++;
                }
            }
            if ($linha === 2) return 0;
            $s->getStyle('G2:G'.($linha - 1))->getNumberFormat()->setFormatCode('#,##0.00');
            $s->setAutoFilter('A1:J'.($linha - 1));
            foreach (['A'=>12,'B'=>38,'C'=>20,'D'=>32,'E'=>50,'F'=>16,'G'=>16,'H'=>40,'I'=>24,'J'=>55] as $coluna => $largura) {
                $s->getColumnDimension($coluna)->setWidth($largura);
            }
            (new Xls($planilha))->save(Storage::path($e->arquivo()));

            return $linha - 2;
        } finally {
            $planilha->disconnectWorksheets();
        }
    }

    private function zip(Exportacao $e): int
    {
        $zip = new ZipArchive;
        $path = Storage::path($e->arquivo());
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Não foi possível criar o ZIP.');
        }
        $extensao = $e->formato === 'xml' ? 'xml' : 'pdf';
        $chaves = $extensao === 'xml' ? Nota::withoutGlobalScope('operadora')->where('empresa_operadora_id', $e->empresa_operadora_id)
            ->where('empresa_id', $e->empresa_id)->whereIn('id', $e->notas)->get(['id', 'portal'])
            ->mapWithKeys(fn ($n) => [(int) $n->id => (string) ($n->portal['chave'] ?? '')])->all() : [];
        $sucesso = 0;
        $falhas = [];
        foreach ($e->notas as $id) {
            $origem = $e->diretorio().'/'.$id.'.'.$extensao;
            $chave = $chaves[$id] ?? '';
            $nome = $extensao === 'xml' && preg_match('/^[A-Za-z0-9]{50}$/D', $chave) ? $chave.'.xml' : 'nota-'.$id.'.'.$extensao;
            if (Storage::exists($origem) && $zip->addFile(Storage::path($origem), $nome)) $sucesso++;
            else $falhas[] = $id;
        }
        if ($falhas) $zip->addFromString('notas-nao-exportadas.txt', 'Não foi possível obter o '.strtoupper($extensao)
            ." dos registros abaixo. Confira a situação da nota (inclusive se foi cancelada), a chave e o acesso ao portal.\n".implode("\n", $falhas));
        if (! $zip->close()) throw new \RuntimeException('Não foi possível finalizar o ZIP.');
        foreach ($e->notas as $id) Storage::delete($e->diretorio().'/'.$id.'.'.$extensao);
        if (! $sucesso) Storage::delete($e->arquivo());

        return $sucesso;
    }

    public function falhar(int $op, int $id): void
    {
        $e = $this->registro($op, $id);
        if ($e && in_array($e->status, ['pendente', 'processando'], true)) {
            $e->update(['status' => 'erro', 'lida_em' => null]);
            Storage::deleteDirectory($e->diretorio());
        }
    }
}
