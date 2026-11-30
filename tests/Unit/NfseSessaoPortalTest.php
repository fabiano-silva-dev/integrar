<?php

namespace Tests\Unit;

use App\Services\Nfse\SessaoPortalNfse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

class NfseSessaoPortalTest extends TestCase
{
    public function test_mesmo_processo_atende_varias_notas_e_fechamento_libera_recursos(): void
    {
        $sessao = $this->sessao(<<<'PHP'
            while (($line = fgets(STDIN)) !== false) {
                $input = json_decode($line, true);
                echo json_encode(['event'=>'result','ok'=>true,'code'=>'ACCESS_CONFIRMED',
                    'pid'=>getmypid(),'nota'=>$input['nota'],'sessionReusable'=>true])."\n";
            }
            PHP);
        try {
            $pid = null;
            foreach ([1, 1, 2, 2, 3, 3] as $nota) {
                $resultado = $sessao->executar(['nota'=>$nota], fn () => null);
                $this->assertTrue($resultado['ok']);
                $this->assertSame($nota, $resultado['nota']);
                $this->assertTrue($sessao->podeReutilizar());
                $pid ??= $resultado['pid'];
                $this->assertSame($pid, $resultado['pid']);
            }
        } finally {
            $sessao->encerrar();
        }
        $this->assertFalse($sessao->podeReutilizar());
    }

    private function sessao(string $script): SessaoPortalNfse
    {
        return new class($script) extends SessaoPortalNfse
        {
            public function __construct(private string $script) {}

            protected function criarProcesso(InputStream $entrada): Process
            {
                return new Process([PHP_BINARY, '-r', $this->script], null, null, $entrada, 10);
            }
        };
    }

    public function test_pendencia_preserva_sessao_confirmada_para_outra_nota(): void
    {
        $sessao = $this->sessao(<<<'PHP'
            fgets(STDIN);
            echo json_encode(['event'=>'result','ok'=>false,'code'=>'UNAVAILABLE','attempted'=>true,
                'pid'=>getmypid(),'sessionReusable'=>true])."\n";
            fgets(STDIN);
            echo json_encode(['event'=>'result','ok'=>true,'code'=>'ACCESS_CONFIRMED',
                'pid'=>getmypid(),'sessionReusable'=>true])."\n";
            fgets(STDIN);
            PHP);
        try {
            $primeira = $sessao->executar(['nota'=>1], fn () => null);
            $this->assertFalse($primeira['ok']);
            $this->assertTrue($primeira['attempted']);
            $this->assertTrue($sessao->podeReutilizar());
            $segunda = $sessao->executar(['nota'=>2], fn () => null);
            $this->assertTrue($segunda['ok']);
            $this->assertSame($primeira['pid'], $segunda['pid']);
        } finally {
            $sessao->encerrar();
        }
    }

    public function test_dois_comandos_usam_mesmo_processo_e_resultados_ficam_separados(): void
    {
        $sessao = $this->sessao(<<<'PHP'
            $primeiro = json_decode(fgets(STDIN), true);
            echo json_encode(['event'=>'draft','id'=>'rascunho-fixture-123'])."\n";
            echo json_encode(['event'=>'result','ok'=>true,'code'=>'ACCESS_CONFIRMED','pid'=>getmypid(),'action'=>$primeiro['action']])."\n";
            $segundo = json_decode(fgets(STDIN), true);
            echo json_encode(['event'=>'issuing'])."\n";
            echo json_encode(['event'=>'result','ok'=>true,'code'=>'ACCESS_CONFIRMED','attempted'=>true,'pid'=>getmypid(),'action'=>$segundo['action']])."\n";
            PHP);
        $eventos = [];
        $evento = function ($e) use (&$eventos) { $eventos[] = $e['event']; };
        try {
            $primeiro = $sessao->executar(['action'=>'salvar'], $evento);
            $this->assertTrue($primeiro['ok']);
            $this->assertSame(['draft'], $eventos);
            $segundo = $sessao->executar(['action'=>'emitir'], $evento);
            $this->assertTrue($segundo['ok']);
            $this->assertSame($primeiro['pid'], $segundo['pid']);
            $this->assertSame('emitir', $segundo['action']);
            $this->assertSame(['draft','issuing'], $eventos);
        } finally {
            $sessao->encerrar();
        }
        $this->assertFalse($sessao->executar(['action'=>'emitir'], $evento)['ok']);
    }

    public function test_interrupcao_apos_comando_nao_nega_tentativa_nem_reinicia_processo(): void
    {
        $sessao = $this->sessao(<<<'PHP'
            fgets(STDIN);
            echo json_encode(['event'=>'issuing'])."\n";
            PHP);
        $eventos = [];
        $evento = function ($e) use (&$eventos) { $eventos[] = $e['event']; };
        $resultado = $sessao->executar(['action'=>'emitir'], $evento);
        $this->assertFalse($resultado['ok']);
        $this->assertTrue($resultado['attempted']);
        $this->assertSame(['issuing'], $eventos);
        $this->assertFalse($sessao->executar(['action'=>'emitir'], $evento)['ok']);
        $this->assertSame(['issuing'], $eventos);
    }

    public function test_fechamento_apos_preparo_descarta_a_sessao_sem_segundo_comando(): void
    {
        $sessao = $this->sessao(<<<'PHP'
            fgets(STDIN);
            echo json_encode(['event'=>'result','ok'=>true,'code'=>'ACCESS_CONFIRMED'])."\n";
            if (fgets(STDIN) !== false) exit(1);
            PHP);
        $this->assertTrue($sessao->executar(['action'=>'salvar'], fn () => null)['ok']);
        $sessao->encerrar();
        $this->assertFalse($sessao->executar(['action'=>'emitir'], fn () => null)['ok']);
    }
}
