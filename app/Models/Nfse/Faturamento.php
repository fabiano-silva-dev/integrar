<?php

namespace App\Models\Nfse;

class Faturamento extends RegistroNfse
{
    public const ANDAMENTO = 'andamento';

    /** Um bloco foi interrompido (portal ou canal indisponível): os seguintes só seguem com decisão do usuário. */
    public const INTERROMPIDO = 'interrompido';

    public const CONCLUIDO = 'concluido';

    public const ENCERRADO = 'encerrado';

    public const ATIVOS = [self::ANDAMENTO, self::INTERROMPIDO];

    protected $table = 'nfse_faturamentos';
    protected $fillable = ['competencia', 'status', 'quantidade', 'blocos', 'usuario_id'];
    protected $casts = ['competencia' => 'date', 'blocos' => 'array'];
}
