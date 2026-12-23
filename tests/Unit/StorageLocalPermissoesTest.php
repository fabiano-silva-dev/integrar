<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageLocalPermissoesTest extends TestCase
{
    private string $raiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->raiz = sys_get_temp_dir().'/storage-permissoes-'.uniqid('', true);
        mkdir($this->raiz, 0775);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->raiz);
        parent::tearDown();
    }

    private function modo(string $caminho): int
    {
        clearstatcache(true, $caminho);

        return fileperms($caminho) & 07777;
    }

    public function test_pastas_do_disco_local_continuam_acessiveis_ao_grupo_do_servidor_web(): void
    {
        $disco = Storage::build([...config('filesystems.disks.local'), 'root' => $this->raiz]);

        // Pasta já existente e fechada (como ficou em produção): makeDirectory a reabre para o grupo.
        mkdir($this->raiz.'/nfse-autorizadas/1/21', 0700, true);
        chmod($this->raiz.'/nfse-autorizadas', 0700);
        $disco->makeDirectory('nfse-autorizadas');
        $this->assertSame(02770, $this->modo($this->raiz.'/nfse-autorizadas'));

        // Pastas criadas pela gravação: o grupo precisa entrar e ler.
        $disco->put('nfse/diagnosticos/21/339/resposta.enc', 'conteudo');
        foreach (['nfse', 'nfse/diagnosticos', 'nfse/diagnosticos/21', 'nfse/diagnosticos/21/339'] as $pasta) {
            $this->assertSame(0050, $this->modo($this->raiz.'/'.$pasta) & 0050, $pasta);
        }
        $this->assertSame(0040, $this->modo($this->raiz.'/nfse/diagnosticos/21/339/resposta.enc') & 0040);
    }
}
