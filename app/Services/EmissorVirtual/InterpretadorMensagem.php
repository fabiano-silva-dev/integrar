<?php

namespace App\Services\EmissorVirtual;

use App\Rules\CnpjValido;
use App\Rules\CpfValido;
use Illuminate\Support\Str;

/**
 * Leitura determinística da mensagem. A IA só complementa o que estas regras não resolvem.
 */
class InterpretadorMensagem
{
    // Só um aceite expresso confirma a emissão; concordâncias casuais pedem o SIM.
    private const CONFIRMAR = ['sim', 'confirmo', 'confirmar', 'confirma', 'confirmado', 'pode emitir', 'emitir', 'sim pode emitir', 'sim, pode emitir', 'sim, emitir', 'sim emitir'];

    private const CONFIRMACAO_INFORMAL = ['s', 'ok', 'okay', 'pode', 'isso', 'correto', 'certo', 'positivo', 'pode sim', 'beleza', 'blz', 'ta bom', 'ta certo', 'perfeito', 'show'];

    private const CANCELAR = ['cancelar', 'cancela', 'cancele', 'nao', 'n', 'desistir', 'desisto', 'esquece', 'deixa', 'parar', 'cancelar solicitacao', 'nao emitir'];

    private const SAUDACAO = '/^(?:oi+|ola|opa|hey|alo|e ai|eai|bom dia|boa tarde|boa noite)(?:[\s,!.?]+(?:oi|ola|bom dia|boa tarde|boa noite|tudo (?:bem|bom|certo|joia|tranquilo|ok)|td (?:bem|bom)|como vai|como (?:vc|voce) (?:esta|ta)|pessoal|gente|equipe|amig[oa]|tudo bem com (?:vc|voce|voces)|e voce))*[\s,!.?]*$/';

    // Pedidos de nota costumam citar um destes termos; sem eles e sem dado fiscal, a mensagem não abre pedido.
    private const TERMOS_EMISSAO = '/\b(emit\w*|emita|emite|nota|notinha|notas|nfs-?e|nfe|nf|fatur\w*|cobr\w*|recibo)\b/';

    public static function normalizar(string $texto): string
    {
        $texto = Str::lower(Str::ascii(trim($texto)));
        $texto = preg_replace('/[!?.¿¡]+$/u', '', $texto) ?? $texto;

        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }

    public function intencao(string $texto): ?string
    {
        $n = self::normalizar($texto);
        if ($n === '') {
            return null;
        }
        if (in_array($n, self::CONFIRMAR, true)) {
            return 'confirmar';
        }
        if (in_array($n, self::CANCELAR, true)) {
            return 'cancelar';
        }
        if (in_array($n, self::CONFIRMACAO_INFORMAL, true)) {
            return 'confirmacao_informal';
        }
        if (preg_match('/\b(notas?|nfs-?es?|emissoes|emitidas?)\b.*\bhoje\b|\bhoje\b.*\b(notas?|nfs-?es?|emitidas?)\b|^(resumo|relatorio) (do dia|de hoje)$/', $n)) {
            return 'notas_hoje';
        }
        if ($this->pedidoCancelamento($texto) !== null) {
            return 'cancelar_nota';
        }
        if ($this->pedidoPdf($texto) !== null) {
            return 'pdf';
        }
        if (preg_match('/\b(reenvi\w*|segunda via|pdf|(manda|envia|mande|envie)\w* (de novo |novamente )?(a (ultima )?|aquela |essa |esta |dessa )nota( de novo| novamente)?)\b/', $n)) {
            return 'reenviar';
        }
        if (preg_match(self::SAUDACAO, $n)) {
            return 'saudacao';
        }

        return $this->intencaoDeConversa($n);
    }

    /**
     * Mensagens que não são pedido de nota: agradecimento, ajuda, atendimento humano, situação do pedido e
     * cancelamento sem dizer qual nota. Nenhuma delas cria ou altera solicitação.
     */
    private function intencaoDeConversa(string $n): ?string
    {
        if (preg_match('/\b(troca\w*|trocar|mud\w*|outra)\b.{0,20}\bempresas?\b|\bempresa\b.{0,15}\b(errad\w*|outra)\b|\bnao e (d?essa|desta|por essa|pela|para essa|nessa) empresa\b/', $n)
            && ! preg_match('/\d/', $n)) {
            return 'trocar_empresa';
        }
        if (preg_match('/^(?:(?:ok|certo|beleza|blz|entao|bora)[\s,!.]+)?(?:vamos |pode |podemos |quero |vou )?(continuar|continua|continue|seguir|segue|retomar|retoma|voltar)\b(?:\s+(?:com |ao |o |a |do |de onde )?(?:o |a )?(?:pedido|nota|emissao|parou|paramos)\b)?[\s!.?]*$|\bonde (a gente )?paramos\b/', $n)) {
            return 'continuar';
        }
        if (preg_match('/\b(falar|conversar|atendimento) (com )?(alguem|uma pessoa|pessoa|humano|atendente|o contador|a contadora|contador|contadora|o escritorio|escritorio|voces)\b|\b(atendente|atendimento humano|pessoa de verdade|falar com humano)\b|\bme (ligue|liga|ligar)\b/', $n)) {
            return 'humano';
        }
        if (preg_match('/\b(cancel\w*|anul\w*)\b/', $n) && preg_match('/\b(nota|notas|nfs-?e)\b/', $n)) {
            return 'cancelar_ambiguo';
        }
        // Consultas por período ainda não existem (etapa 3 do plano de evolução): não viram pedido de nota.
        if (preg_match('/\b(ontem|semana|mes|periodo|ano|total|quanto (eu )?(faturei|emiti|vendi)|faturamento|quantas notas|ultima nota|ultimas notas)\b/', $n)
            && preg_match('/\b(notas?|nfs-?es?|emiti\w*|emitid\w*|faturei|faturamento|vendi|total|quantas)\b/', $n)
            && ! preg_match('/\b(emit[ae]|emitir|faz|faca|fazer|gera|gerar)\b|\d/', $n)) {
            return 'consulta_periodo';
        }
        if (preg_match('/^(?:(?:ok|certo|show|beleza|blz|perfeito|otimo|top|massa|combinado|entendi|ta|ta bom)[\s,!.]+)?(?:muito |mt |mto )?(obrigad[oa]s?|obg|obgd[oa]?|brigad[oa]|valeu|vlw|agradec\w*|grat[oa])\b/', $n)
            && ! preg_match('/\d|\bemit/', $n) && strlen($n) <= 80) {
            return 'agradecimento';
        }
        if (! preg_match('/\d/', $n) && preg_match('/\b(saiu|ja saiu|cade|status|situacao|andamento|ja (?:foi )?emitid\w*|foi emitid\w*|ja emitiu|emitiu|deu certo)\b/', $n)
            && (preg_match('/\b(nota|pedido|nfs-?e|ela|isso)\b/', $n) || preg_match('/^(e ai[, ]+)?(ja )?(saiu|deu certo|foi emitid\w*|emitiu)\b/', $n))) {
            return 'situacao';
        }
        if (preg_match('/^(ajuda|menu|opcoes|comandos|help|duvida|socorro|instrucoes)$|\bcomo (funciona|faco|faz|uso|usar|eu (faco|peco|emito|consigo))\b|\bo que (voce|vc|voces|da pra|eu posso|posso)\b|\b(me ajuda|preciso de ajuda|tenho uma duvida|quais as opcoes)\b/', $n)) {
            return 'ajuda';
        }

        return null;
    }

    /** A mensagem tem algo de pedido de nota: dado fiscal reconhecido ou termo de emissão. */
    public function pareceEmissao(string $texto): bool
    {
        $e = $this->extrair($texto);
        if ($e['documentos'] || $e['documentos_invalidos'] || $e['valores'] || $e['email'] || $e['cep'] || $e['nome'] || $e['complemento']) {
            return true;
        }

        return (bool) preg_match(self::TERMOS_EMISSAO, self::normalizar($texto));
    }

    /**
     * PDF de uma nota pelo número ("pdf da nota 123", "segunda via nº 123") ou pelo cliente
     * ("pdf da Maria", "pdf CPF 529.982.247-25"). Sem alvo, vale o reenvio da última nota.
     *
     * @return array{numero: ?string, documento: ?string, nome: ?string}|null
     */
    public function pedidoPdf(string $texto): ?array
    {
        $n = self::normalizar($texto);
        $pdf = (bool) preg_match('/\b(pdf|segunda via|2a via|danfse)\b/', $n);
        $envio = (bool) preg_match('/\b(reenvi\w*|manda\w*|mande|envia\w*|envie)\b.*\bnota\b/', $n);
        if (! $pdf && ! $envio) {
            return null;
        }
        $e = $this->extrair($texto);
        if (count($e['documentos']) === 1) {
            return ['numero' => null, 'documento' => $e['documentos'][0], 'nome' => null];
        }
        // "manda a nota do João 350": parece pedido de emissão, não de PDF.
        if (! $pdf && $e['valores'] !== [] && ! preg_match('/\b(numero|n[o.])\s*\d/', $n)) {
            return null;
        }
        if (preg_match('/\b(?:nota|nfs-?e|numero|n[o.]?)\s*(?:numero\s*|n[o.]?\s*)?(\d{1,13})\b/', $n, $m)
            || preg_match('/\b(?:pdf|via|danfse)\s+(?:da\s+|do\s+)?(?:nota\s*)?(\d{1,13})$/', $n, $m)) {
            return ['numero' => $m[1], 'documento' => null, 'nome' => null];
        }
        if (preg_match('/\b(?:cliente|tomador|tomadora)\s+(.{3,})$/', $n, $m)
            || preg_match('/\b(?:nota|pdf|via|danfse)\s+(?:d[aoe]s?|para|pra)\s+(?!ultima\b|nota\b|novo\b|hoje\b)(.{3,})$/', $n, $m)) {
            $nome = trim(preg_replace('/\b(de novo|novamente|por favor|pf|pfv)\b/', '', $m[1]) ?? '');
            if (mb_strlen($nome) >= 3) {
                return ['numero' => null, 'documento' => null, 'nome' => $nome];
            }
        }

        return null;
    }

    /**
     * Pedido para cancelar uma nota já emitida: "cancelar a nota 15", "cancela a NFS-e nº 15 porque o valor está errado",
     * "cancelar a nota da Maria". Sem número ou cliente ("cancela essa nota") não é pedido de cancelamento fiscal:
     * vale o cancelamento do pedido em andamento.
     *
     * @return array{numero: ?string, documento: ?string, nome: ?string, motivo: ?string}|null
     */
    public function pedidoCancelamento(string $texto): ?array
    {
        $n = self::normalizar($texto);
        if (! preg_match('/\b(cancel\w*|anula\w*|anule)\b\s+(?:a\s+|da\s+|essa\s+|esta\s+)?(nota|nfs-?e)\b/', $n)) {
            return null;
        }
        $motivo = null;
        $conectivo = '(?:porque|por que|pois|motivo:?|por causa d[aoe]s?)';
        if (preg_match('/\b'.$conectivo.'\s+/', $n, $m, PREG_OFFSET_CAPTURE)) {
            $n = trim(substr($n, 0, $m[0][1]));
            if (preg_match('/(?:^|\s)'.$conectivo.'\s+(.+)$/iu', trim($texto), $mm)) {
                $motivo = mb_substr(trim($mm[1]), 0, 255);
            }
        }
        $e = $this->extrair($texto);
        if (count($e['documentos']) === 1) {
            return ['numero' => null, 'documento' => $e['documentos'][0], 'nome' => null, 'motivo' => $motivo];
        }
        if (preg_match('/\b(?:nota|nfs-?e)\s*(?:numero\s*|n[o.]?\s*)?(\d{1,13})\b/', $n, $m)) {
            return ['numero' => $m[1], 'documento' => null, 'nome' => null, 'motivo' => $motivo];
        }
        if (preg_match('/\b(?:nota|nfs-?e)\s+(?:d[aoe]s?|para|pra|do cliente|da cliente)\s+(?!ultima\b|hoje\b)(.{3,})$/', $n, $m)) {
            return ['numero' => null, 'documento' => null, 'nome' => trim($m[1]), 'motivo' => $motivo];
        }

        return null;
    }

    /**
     * @return array{documentos: list<string>, documentos_invalidos: list<string>, valores: list<string>, email: ?string, cep: ?string, nome: ?string, complemento: ?string}
     */
    public function extrair(string $texto): array
    {
        $documentos = [];
        $invalidos = [];
        $resto = $texto;
        if (preg_match_all('/(?<![\d])(\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}|\d{3}\.?\d{3}\.?\d{3}-?\d{2})(?![\d])/', $texto, $m)) {
            foreach ($m[1] as $bruto) {
                $digitos = preg_replace('/\D/', '', $bruto);
                $valido = strlen($digitos) === 11 ? CpfValido::isValid($digitos) : (strlen($digitos) === 14 && CnpjValido::isValid($digitos));
                if ($valido) {
                    $documentos[] = $digitos;
                } else {
                    $invalidos[] = $digitos;
                }
                $resto = str_replace($bruto, ' ', $resto);
            }
        }
        $email = null;
        if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $resto, $m)) {
            $email = Str::lower($m[0]);
            $resto = str_replace($m[0], ' ', $resto);
        }
        $cep = null;
        if (preg_match('/\b(?:cep\s*:?\s*)?(\d{5}-\d{3}|\d{2}\.\d{3}-\d{3})\b/i', $resto, $m) || preg_match('/\bcep\s*:?\s*(\d{8})\b/i', $resto, $m)) {
            $cep = preg_replace('/\D/', '', $m[1]);
            $resto = str_replace($m[0], ' ', $resto);
        }
        // Telefones e datas não são valores da nota.
        $resto = preg_replace('/\(?\b\d{2}\)?\s?9?\d{4}-\d{4}\b/', ' ', $resto) ?? $resto;
        $resto = preg_replace('/\b\d{1,2}\/\d{1,2}(\/\d{2,4})?\b/', ' ', $resto) ?? $resto;

        return [
            'documentos' => array_values(array_unique($documentos)),
            'documentos_invalidos' => array_values(array_unique($invalidos)),
            'valores' => $this->valores($resto),
            'email' => $email,
            'cep' => $cep,
            'nome' => $this->nome($texto),
            'complemento' => $this->complemento($texto),
        ];
    }

    /** @return list<string> valores em formato canônico 1234.56 */
    public function valores(string $texto): array
    {
        $numero = '(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+(?:[,.]\d{1,2})?)';
        $candidatos = [];
        if (preg_match_all('/r\$\s*'.$numero.'/i', $texto, $m)) {
            $candidatos = $m[1];
        }
        if (! $candidatos && preg_match_all('/'.$numero.'\s*(?:reais|real|rs)\b/i', $texto, $m)) {
            $candidatos = $m[1];
        }
        if (! $candidatos && preg_match_all('/(?<![\d.,])(\d{1,3}(?:\.\d{3})+,\d{2}|\d+,\d{2})(?![\d])/', $texto, $m)) {
            $candidatos = $m[1];
        }
        if (! $candidatos && ! preg_match('/\b(rua|r\.|av\.?|avenida|apto|apartamento|bairro|casa|n[º°o]\.?|numero|quadra|lote|sala)\b/i', $texto)
            && preg_match_all('/(?<![\d.,\/-])(\d{1,6}(?:\.\d{1,2})?)(?![\d,\/-])/', $texto, $m) && count($m[1]) === 1) {
            $candidatos = $m[1];
        }
        $valores = [];
        foreach ($candidatos as $c) {
            $v = $this->canonico($c);
            if ($v !== null) {
                $valores[] = $v;
            }
        }

        return array_values(array_unique($valores));
    }

    public function canonico(string $valor): ?string
    {
        $valor = trim($valor);
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $valor)) {
            $valor = str_replace(',', '.', str_replace('.', '', $valor));
        } elseif (str_contains($valor, ',')) {
            $valor = str_replace(',', '.', $valor);
        }
        if (! preg_match('/^\d{1,13}(\.\d{1,2})?$/', $valor) || (float) $valor <= 0) {
            return null;
        }

        return number_format((float) $valor, 2, '.', '');
    }

    public function nome(string $texto): ?string
    {
        if (! preg_match('/\b(?:para|pra|p\/)\s+(?:(?:o|a|os|as)\s+)?(?:(?:sr|sra|dr|dra)\.?\s+)?(.+)/iu', $texto, $m)) {
            return null;
        }
        $extenso = 'um|uma|dois|duas|tres|três|quatro|cinco|seis|sete|oito|nove|dez|onze|doze|quinze|vinte|trinta|quarenta|cinquenta|sessenta|setenta|oitenta|noventa|cem|cento|duzentos|trezentos|quatrocentos|quinhentos|seiscentos|setecentos|oitocentos|novecentos|mil';
        $nome = preg_split('/[\d,;:\n\/]|r\$|\s(?:de|no|na|pelo|pela|no valor|valor|referente|ref|cpf|cnpj|reais|'.$extenso.')\b/iu', $m[1])[0] ?? '';
        $nome = trim($nome, " \t-.");

        return mb_strlen($nome) >= 2 && preg_match('/\pL/u', $nome) ? mb_substr($nome, 0, 80) : null;
    }

    public function complemento(string $texto): ?string
    {
        if (! preg_match('/\b(?:referente|ref\.?)\s+(?:(?:a|ao|aos|as|à|às)\s+)?(.+)$/iu', $texto, $m)) {
            return null;
        }
        $c = trim(preg_split('/\n/', $m[1])[0] ?? '', " \t.");

        return $c !== '' ? mb_substr($c, 0, 300) : null;
    }

    public function escolhaNumerica(string $texto): ?int
    {
        $n = self::normalizar($texto);
        if (preg_match('/^(?:opcao\s*)?(\d{1,2})$/', $n, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private const ORDINAIS = ['primeir' => 1, 'segund' => 2, 'terceir' => 3, 'quart' => 4, 'quint' => 5, 'sext' => 6, 'setim' => 7, 'oitav' => 8, 'non' => 9];

    /**
     * Escolha entre opções numeradas: "2", "opção 2", "2ª", "a segunda", "a última" ou o nome de uma opção
     * ("Maria Oliveira", "a Oliveira"). Devolve a posição (1…n) e o resto da mensagem, que pode trazer uma correção
     * ("A segunda. Na verdade, o valor é 380"). O número da escolha nunca fica no resto, para não virar valor.
     *
     * @param  list<string>  $rotulos  textos das opções, na ordem apresentada
     * @return array{indice: int, resto: string}|null
     */
    public function escolhaOpcao(string $texto, array $rotulos): ?array
    {
        $total = count($rotulos);
        $original = trim($texto);
        $n = self::normalizar($original);
        if ($total === 0 || $n === '') {
            return null;
        }
        // Casado no texto original (minúsculo, com acentos), para o resto sair intacto.
        $minusculo = mb_strtolower($original);
        $indice = null;
        $casado = '';
        if (preg_match('/^(?:(?:a|o)\s+)?(?:op[cç][aã]o|n[uú]mero|n[º°o.])?\s*(\d{1,2})(?:\s*[ªºao](?![\pL-]))?(?!\d|[,.]\d|-|\s*(?:reais|real|rs)\b)/u', $minusculo, $m)) {
            $indice = (int) $m[1];
            $casado = $m[0];
        } elseif (preg_match('/^(?:(?:a|o)\s+)?(primeir|segund|terceir|quart|quint|sext|s[eé]tim|oitav|non|[uú]ltim)[ao]s?(?![\pL-])(?:\s+(?:op[cç][aã]o|cliente|empresa|servi[cç]o|da lista|delas?|deles?)(?!\pL))?/u', $minusculo, $m)) {
            $chave = str_replace(['é', 'ú'], ['e', 'u'], $m[1]);
            $indice = $chave === 'ultim' ? $total : self::ORDINAIS[$chave];
            $casado = $m[0];
        }
        if ($indice !== null) {
            if ($indice < 1 || $indice > $total) {
                return null;
            }

            return ['indice' => $indice, 'resto' => trim(ltrim(mb_substr($original, mb_strlen($casado)), " \t,.;:!-"))];
        }

        // Pelo nome: o rótulo inteiro ou uma palavra que só ele tem.
        $palavras = array_map(fn ($r) => array_values(array_filter(explode(' ', preg_replace('/[^a-z0-9 ]/', ' ', self::normalizar($r)) ?? ''), fn ($p) => strlen($p) >= 3)), $rotulos);
        $candidatos = [];
        foreach ($rotulos as $i => $rotulo) {
            $alvo = self::normalizar($rotulo);
            if ($alvo !== '' && preg_match('/\b'.preg_quote($alvo, '/').'\b/', $n)) {
                $candidatos[$i] = true;

                continue;
            }
            $outras = array_merge(...array_values(array_diff_key($palavras, [$i => true])) ?: [[]]);
            foreach (array_diff($palavras[$i], $outras) as $palavra) {
                if (preg_match('/\b'.preg_quote($palavra, '/').'\b/', $n)) {
                    $candidatos[$i] = true;
                }
            }
        }

        return count($candidatos) === 1 ? ['indice' => array_key_first($candidatos) + 1, 'resto' => $original] : null;
    }

    /**
     * Serviços citados pelo nome ou por apelido aprovado.
     *
     * @param  array<int, string>  $nomes  id => nome
     * @param  list<array{alias: string, servico_id: int}>  $aliases
     * @return list<int>
     */
    public function servicosCitados(string $texto, array $nomes, array $aliases): array
    {
        $n = ' '.self::normalizar($texto).' ';
        $ids = [];
        foreach ($aliases as $a) {
            $alias = self::normalizar((string) $a['alias']);
            if ($alias !== '' && preg_match('/\b'.preg_quote($alias, '/').'\b/', $n)) {
                $ids[] = (int) $a['servico_id'];
            }
        }
        foreach ($nomes as $id => $nome) {
            $nome = self::normalizar($nome);
            if ($nome !== '' && preg_match('/\b'.preg_quote($nome, '/').'\b/', $n)) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** Há conteúdo além dos dados que as regras já reconhecem? Usado para decidir se vale chamar a IA. */
    public function temTextoLivre(string $texto): bool
    {
        $n = self::normalizar($texto);
        $n = preg_replace('/[\d\W_]+/u', ' ', $n) ?? $n;
        $n = preg_replace('/\b(cpf|cnpj|r|rs|reais|real|valor|de|para|pra|a|o|e|nota|emite|emitir|emita|uma|um|fazer|faz|cep)\b/', ' ', $n) ?? $n;

        return trim($n) !== '';
    }
}
