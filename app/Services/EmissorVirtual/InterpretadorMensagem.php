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
    /**
     * Despedida (etapa 6a): a mensagem inteira é feita de agradecimentos, "seria isso", "tchau" e cumprimentos.
     * "Bom dia", "boa tarde" e "boa noite" sozinhos continuam sendo cumprimento (SAUDACAO vem antes).
     */
    private const DESPEDIDA = '/^(?:(?:ok|certo|show|beleza|blz|perfeito|otimo|top|combinado|entendi|ta bom|ta|muito|mt|mto|obrigad[oa]s?|obg|obgd[oa]?|brigad[oa]|valeu|vlw|grat[oa]|(?:era|e|seria|sera|foi) (?:so )?isso|so isso|por (?:hoje|enquanto|ora)(?: e (?:so|isso))?|(?:e|era|seria) (?:so|tudo)|tchau|ate (?:mais|logo|breve|amanha|a proxima)|falou|flw|abracos?|abs|bom dia|boa tarde|boa noite|tenha (?:um bom dia|uma boa (?:tarde|noite))|pessoal|equipe|gente)[\s,!.]*)+$/';

    /** Ao menos uma palavra que fecha a conversa: "ok" ou "certo" sozinhos não encerram. */
    private const FECHO = '/\b(obrigad\w*|obg\w*|brigad\w*|valeu|vlw|grat[oa]|isso|so|tudo|tchau|ate|falou|flw|abracos?|abs|por hoje|por enquanto|por ora)\b/';

    /** "Preciso de uma nota", "quero emitir uma nota", "nova nota": pedido de nota sem nenhum dado (atalho da etapa 6c). */
    private const PEDIDO_SEM_DADOS = '/^(?:(?:oi|ola|bom dia|boa tarde|boa noite)[\s,]+)?(?:eu )?(?:(?:preciso|quero|queria|gostaria|vou precisar)(?: de)?(?: (?:emitir|fazer|gerar|tirar))?|(?:pode|poderia|consegue|da pra) (?:emitir|fazer|gerar|tirar)|emitir|emite|emita|fazer|faz|gerar|gera|tirar)? ?(?:uma|a|mais uma|outra|nova|1)? ?(?:nota|nf|nfs-?e|nfse)(?: fiscal)?(?: (?:pra mim|para mim|por favor|pf|pfv))?[\s,]*$/';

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
        if ($this->pedidoCancelamento($texto) !== null) {
            return 'cancelar_nota';
        }
        if ($this->pedidoPdf($texto) !== null) {
            return 'pdf';
        }
        if ($this->consultaNotas($texto) !== null) {
            return 'consulta_notas';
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
     * Mensagens que não são pedido de nota: despedida (agradecimento, "seria isso"), ajuda, atendimento humano, situação do pedido e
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
        // Pergunta sobre notas que a consulta não entendeu (período sem data clara): não vira pedido de nota.
        if (preg_match('/\b(ontem|semana|mes|periodo|ano|total|quanto (eu )?(faturei|emiti|vendi)|faturamento|quantas notas|ultimas notas)\b/', $n)
            && preg_match('/\b(notas|nfs-?es|emiti|emitid\w*|faturei|faturamento|vendi|total|quantas)\b/', $n)
            && ! preg_match('/\b(emit[ae]|emitir|faz|faca|fazer|gera|gerar)\b/', $n)) {
            return 'consulta_periodo';
        }
        if (preg_match('/^(?:(?:ok|certo|show|beleza|blz|perfeito|otimo|top|massa|combinado|entendi|ta|ta bom)[\s,!.]+)?(?:muito |mt |mto )?(obrigad[oa]s?|obg|obgd[oa]?|brigad[oa]|valeu|vlw|agradec\w*|grat[oa])\b/', $n)
            && ! preg_match('/\d|\bemit/', $n) && strlen($n) <= 80) {
            return 'despedida';
        }
        if (preg_match(self::DESPEDIDA, $n) && preg_match(self::FECHO, $n)) {
            return 'despedida';
        }
        if (! preg_match('/\d/', $n) && preg_match('/\b(saiu|sairam|ja saiu|cade|status|situacao|andamento|ja (?:foi )?emitid\w*|foi emitid\w*|ja emitiu|emitiu|deu certo)\b/', $n)
            && (preg_match('/\b(notas?|lista|pedido|nfs-?e|ela|isso)\b/', $n) || preg_match('/^(e ai[, ]+)?(ja )?(saiu|sairam|deu certo|foi emitid\w*|emitiu)\b/', $n))) {
            return 'situacao';
        }
        if (preg_match('/^(ajuda|menu|opcoes|comandos|help|duvida|socorro|instrucoes)$|\bcomo (funciona|faco|faz|uso|usar|eu (faco|peco|emito|consigo))\b|\bo que (voce|vc|voces|da pra|eu posso|posso)\b|\b(me ajuda|preciso de ajuda|tenho uma duvida|quais as opcoes)\b/', $n)) {
            return 'ajuda';
        }

        return null;
    }

    public const MESES = ['janeiro', 'fevereiro', 'marco', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /** Consultas alcançam até 12 meses para trás (D-27). */
    public const MESES_CONSULTA = 12;

    /**
     * "Canceladas" como filtro da consulta, e não pedido de cancelamento: "sem as canceladas" (sem), "quais notas foram
     * canceladas" (so), "com as canceladas" (todas). Null sem a palavra ou quando se pede para cancelar ("precisam ser canceladas").
     */
    private function filtroCanceladas(string $n): ?string
    {
        $termo = '(?:canceladas|anuladas|cancelamentos)\b';
        if (! preg_match('/\b'.$termo.'/', $n) || preg_match('/\b(?:ser|serem|sejam|deixar|deixe|quero|queria)\s+(?:todas\s+)?(?:as\s+)?(?:notas\s+)?(?:canceladas|anuladas)\b/', $n)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/\b(?:sem|exceto|menos|fora|tirando|tirar|descontando|excluindo|desconsiderando|ignorando|nao)\b[^.?!;]{0,30}\b'.$termo.'/', $n) => 'sem',
            (bool) preg_match('/\b(?:com|incluindo|inclusive|contando|mais)\b[^.?!;]{0,20}\b'.$termo.'/', $n) => 'todas',
            default => 'so',
        };
    }

    /**
     * Consulta de notas emitidas: período (hoje, ontem, semana, mês, mês pelo nome, últimos N dias, datas),
     * total ("quanto faturei") ou última nota. Pedido de emissão nunca é lido como consulta.
     *
     * @return array{tipo: string, inicio: ?\Illuminate\Support\Carbon, fim: ?\Illuminate\Support\Carbon, rotulo: string, um_dia: bool, total: bool, fora_limite: bool, cliente: ?string, documento: ?string, cliente_certo: bool, canceladas: string}|null
     */
    public function consultaNotas(string $texto, ?\Illuminate\Support\Carbon $agora = null): ?array
    {
        $n = self::normalizar($texto);
        $agora ??= now();
        $alvo = $this->clienteConsulta($texto);
        if ($alvo['documento'] !== null) {
            $n = $this->semDocumentos($n);
        }
        // Envio (PDF, reenvio) e cancelamento têm leitura própria; "me manda a lista" e "faz um relatório" são consulta.
        $filtro = $this->filtroCanceladas($n);
        $semFiltro = $filtro === null ? $n : (string) preg_replace('/\b(?:canceladas|anuladas|cancelamentos)\b/', ' ', $n);
        $semFiltro = (string) preg_replace('/\b(?:mand|envi|faz|faca|ger)\w*\s+(?:me\s+|(?:pra|para)\s+mim\s+)?(?:a\s+|o\s+|uma?\s+)?(?=(?:lista|listagem|relacao|relatorio|resumo|total)\b)/', ' ', $semFiltro);
        if ($n === '' || preg_match('/\b(emit[ae]|emitir|emita|faz|faca|fazer|gera|gerar|cancel\w*|anul\w*|reenvi\w*|manda\w*|mande|envia\w*|envie|pdf|segunda via|2a via)\b|\b(preciso|quero|queria) (de )?(uma|a) nota\b/', $semFiltro)) {
            return null;
        }
        $base = ['inicio' => null, 'fim' => null, 'rotulo' => '', 'um_dia' => false, 'total' => false, 'fora_limite' => false, 'cliente' => null, 'documento' => null, 'cliente_certo' => false, 'canceladas' => $filtro ?? 'validas'];
        if (preg_match('/\bultima (?:nota|nfs-?e)\b/', $n) && ! preg_match('/\bnotas\b/', $n)) {
            $cliente = null;
            if (preg_match('/\bultima (?:nota|nfs-?e)\s+(?:emitida\s+)?(?:d[aoe]s?|para|pra|do cliente|da cliente)\s+(.{3,})$/', $n, $m)) {
                $cliente = trim($m[1]);
            }

            return ['tipo' => 'ultima', 'cliente' => $cliente] + $base;
        }
        $sobreNotas = $filtro !== null || preg_match('/\b(notas|nfs-?es|emiti|emitidas|faturei|faturamento|faturou|vendi|quantas|quanto|total|resumo|relatorio|relacao|lista|listar|listagem)\b/', $n);
        $periodo = $this->periodo($n, $agora);
        if (! $sobreNotas) {
            return null;
        }
        // Notas de um cliente, sem período ("notas da Maria"): todo o alcance da consulta. "Notas para a Maria" pode ser um pedido.
        $doCliente = ($alvo['documento'] !== null || $alvo['cliente_certo'])
            && preg_match('/\b(?:notas|nfs-?es)(?:\s+(?:fiscais|emitidas|validas|canceladas))*\s+d[aoe]s?\b|\b(?:cliente|tomador|tomadora)\b/', $n);
        // Sem período: a pergunta precisa ser claramente uma consulta, e vale o mês corrente.
        if ($periodo === null) {
            if ($filtro === null && ! $doCliente && ! preg_match('/\b(quais|quantas|quanto|faturei|faturamento|faturou|emiti|resumo|relatorio|relacao|listar|lista|listagem|minhas notas)\b/', $n)) {
                return null;
            }
            $periodo = $alvo['documento'] !== null || $alvo['cliente'] !== null ? $this->periodo('ultimos '.self::MESES_CONSULTA.' meses', $agora) : $this->periodo('este mes', $agora);
        }
        // O que sobra depois do período não pode ter número: "notas 350" não é consulta.
        if (preg_match('/\d/', $this->semPeriodo($n))) {
            return null;
        }
        [$inicio, $fim, $rotulo, $umDia] = $periodo;
        $limite = $agora->copy()->subMonthsNoOverflow(self::MESES_CONSULTA)->startOfMonth();
        $fim = $fim->greaterThan($agora) ? $agora->copy() : $fim;

        return array_merge($base, [
            'tipo' => 'periodo', 'inicio' => $inicio, 'fim' => $fim, 'rotulo' => $rotulo, 'um_dia' => $umDia,
            'total' => (bool) preg_match('/\b(quanto|total|quantas|faturei|faturamento|faturou|soma|somou|vendi)\b/', $n),
            'fora_limite' => $inicio->lessThan($limite) || $inicio->greaterThan($agora),
        ], $alvo);
    }

    private const PALAVRAS_CONSULTA = ['a', 'o', 'as', 'os', 'um', 'uma', 'e', 'de', 'da', 'do', 'das', 'dos', 'em', 'no', 'na', 'nos', 'nas', 'para', 'pra', 'pro', 'ao', 'com', 'que', 'me', 'mim',
        'oi', 'ola', 'bom', 'boa', 'dia', 'dias', 'tarde', 'noite', 'por', 'favor', 'pf', 'pfv', 'obrigado', 'obrigada', 'gentileza', 'preciso', 'precisava', 'quero', 'queria', 'gostaria', 'pode', 'poderia', 'consegue',
        'saber', 'ver', 'consultar', 'consulta', 'mostra', 'mostrar', 'mostre', 'passa', 'passar', 'passe', 'manda', 'mandar', 'mande', 'envia', 'enviar', 'envie', 'lista', 'liste', 'listar', 'listagem', 'relacao', 'relatorio',
        'resumo', 'total', 'totais', 'soma', 'somou', 'valor', 'valores', 'quanto', 'quantas', 'quantos', 'quais', 'qual', 'nota', 'notas', 'nf', 'nfs', 'nfse', 'nfs-e', 'nfs-es', 'nfses', 'fiscal', 'fiscais', 'servico', 'servicos',
        'emitida', 'emitidas', 'emitido', 'emiti', 'emitimos', 'emissao', 'faturei', 'faturamos', 'faturamento', 'faturou', 'faturado', 'faturados', 'vendi', 'vendas', 'foi', 'foram', 'deu', 'tem', 'tenho', 'temos', 'teve', 'houve', 'sairam', 'eu', 'nos',
        'ja', 'so', 'somente', 'apenas', 'todas', 'todos', 'toda', 'todo', 'minha', 'minhas', 'meu', 'meus', 'nossa', 'nossas', 'validas', 'ativas', 'geral', 'completa', 'completo', 'data', 'periodo', 'empresa', 'escritorio',
        'cliente', 'clientes', 'tomador', 'tomadora', 'cpf', 'cnpj', 'ate', 'agora', 'aqui', 'entre', 'faz', 'faca', 'fazer', 'gera', 'gerar', 'sem', 'mas', 'tambem', 'tudo'];

    /**
     * Cliente citado na consulta ("notas da Pioneira em dezembro"), pelo documento ou pelo que sobra sem o período e as
     * palavras da pergunta. `cliente_certo`: veio depois de "da", "para" ou "cliente"; sem isso, só vale se existir no cadastro.
     *
     * @return array{cliente: ?string, documento: ?string, cliente_certo: bool}
     */
    private function clienteConsulta(string $texto): array
    {
        $documentos = $this->extrair($texto)['documentos'];
        if (count($documentos) === 1) {
            return ['cliente' => null, 'documento' => $documentos[0], 'cliente_certo' => true];
        }
        $n = $this->semPeriodo(self::normalizar($texto));
        $n = preg_replace('/\b(?:(?:sem|exceto|menos|fora|tirando|tirar|descontando|excluindo|desconsiderando|ignorando|incluindo|inclusive|contando|mais|nao|com|contar|incluir|as|notas|que|foram|estao|estejam)\s+)*(?:canceladas|anuladas|cancelamentos)\b/', ' ', $n) ?? $n;
        $palavras = preg_split('/[\s,;:?!."]+/', $n, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $antes = [];
        while ($palavras && in_array($palavras[0], self::PALAVRAS_CONSULTA, true)) {
            $antes[] = array_shift($palavras);
        }
        while ($palavras && in_array(end($palavras), self::PALAVRAS_CONSULTA, true)) {
            array_pop($palavras);
        }
        $nome = implode(' ', $palavras);
        if (strlen($nome) < 3 || preg_match('/\d/', $nome) || preg_match('/^(?:conferir|conferencia|fechar|fechamento|declarar|declaracao|contador|contadora|contabilidade|imposto|impostos|controle|gente|voces?)\b/', $nome)) {
            return ['cliente' => null, 'documento' => null, 'cliente_certo' => false];
        }
        while (in_array(end($antes), ['a', 'o', 'as', 'os'], true)) {
            array_pop($antes);
        }

        return ['cliente' => $nome, 'documento' => null,
            'cliente_certo' => in_array(end($antes), ['da', 'de', 'do', 'das', 'dos', 'para', 'pra', 'pro', 'ao', 'cliente', 'clientes', 'tomador', 'tomadora', 'empresa'], true)];
    }

    private function semDocumentos(string $n): string
    {
        return trim(preg_replace('/\d[\d.\/\-]{9,16}\d/', ' ', $n) ?? $n);
    }

    /** O texto sem as expressões de período que `periodo()` reconhece. */
    private function semPeriodo(string $n): string
    {
        $p = '\b(?:(?:de|do|da|dos|das|em|no|na|nos|nas|entre|desde|a partir d[eo]|os|o|durante)\s+)*';
        $dm = '\d{1,2}\/\d{1,2}(?:\/\d{2,4})?(?![\d\/])';
        $ate = '\s+(?:a|ao|ate|e)(?:\s+o)?(?:\s+dia)?\s+';
        $mes = '(?:'.implode('|', self::MESES).')\b(?:\s*(?:de|\/)?\s*20\d{2}\b)?';
        $mesRelativo = '(?:(?:deste|desse|este|esse|do|no)\s+)?mes(?:\s+(?:passado|atual|anterior))?\b';

        return trim((string) preg_replace([
            '/'.$p.'(?:dias?\s+)?'.$dm.'(?:'.$ate.$dm.')?/',
            '/'.$p.'\d{1,2}\/20\d{2}\b/',
            '/'.$p.'dias?\s+\d{1,2}o?\b(?:'.$ate.'\d{1,2}\b)?(?:\s+(?:de\s+'.$mes.'|'.$mesRelativo.'))?/',
            '/'.$p.'\d{1,2}o?'.$ate.'\d{1,2}\s+(?:de\s+'.$mes.'|'.$mesRelativo.')/',
            '/'.$p.'\d{1,2}o?\s+de\s+'.$mes.'/',
            '/'.$p.'ultim[oa]s\s+\d{1,3}\s+(?:dias|meses)\b/',
            '/'.$p.$mes.'(?:\s+(?:a|ate|e)\s+'.$mes.')?/',
            '/'.$p.'(?:(?:este|esse|esta|essa|neste|nesse|deste|desse|nesta|nessa|desta|dessa)\s+)?(?:ultim[oa]\s+)?(?:semana|mes|ano)\b(?:\s+(?:passad[oa]|atual|anterior)\b)?/',
            '/'.$p.'(?:hoje|ontem|anteontem)\b/',
            '/'.$p.'20\d{2}\b/',
        ], ' ', $n));
    }

    /**
     * Consulta de notas com o período lido pela IA (etapa 6c): datas AAAA-MM-DD, início até o fim. Fora do formato
     * ou invertido, devolve null e vale a leitura das regras. Fora dos 12 meses (D-27), marca fora_limite.
     */
    public function consultaPorPeriodo(?string $inicio, ?string $fim, string $texto, ?\Illuminate\Support\Carbon $agora = null): ?array
    {
        $agora ??= now();
        $data = fn (?string $d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))
            ? \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $d, $agora->getTimezone()) : null;
        $i = $data($inicio);
        $f = $data($fim ?? $inicio);
        if (! $i || ! $f || $i->greaterThan($f)) {
            return null;
        }
        $i = $i->startOfDay();
        $f = $f->endOfDay();
        $umDia = $i->isSameDay($f);
        $mesInteiro = $i->day === 1 && $i->isSameMonth($f) && ($f->isSameDay($f->copy()->endOfMonth()) || $f->isSameDay($agora));
        $rotulo = match (true) {
            $umDia => 'em '.$i->format('d/m/Y'),
            $mesInteiro => 'em '.ReferenciaDescricao::nomeMes($i->month).'/'.$i->year,
            default => 'de '.$i->format('d/m/Y').' a '.$f->format('d/m/Y'),
        };
        $limite = $agora->copy()->subMonthsNoOverflow(self::MESES_CONSULTA)->startOfMonth();

        return [
            'tipo' => 'periodo', 'inicio' => $i, 'fim' => $f->greaterThan($agora) ? $agora->copy() : $f, 'rotulo' => $rotulo, 'um_dia' => $umDia,
            'total' => (bool) preg_match('/\b(quanto|total|quantas|faturei|faturamento|faturou|soma|somou|vendi)\b/', self::normalizar($texto)),
            'fora_limite' => $i->lessThan($limite) || $i->greaterThan($agora),
            'canceladas' => $this->filtroCanceladas(self::normalizar($texto)) ?? 'validas',
        ] + $this->clienteConsulta($texto);
    }

    /** @return array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon, 2: string, 3: bool}|null */
    private function periodo(string $n, \Illuminate\Support\Carbon $agora): ?array
    {
        $dia = fn ($d, string $nome) => [$d->copy()->startOfDay(), $d->copy()->endOfDay(), $nome.' ('.$d->format('d/m').')', true];
        $intervalo = fn ($i, $f, string $nome) => [$i->copy()->startOfDay(), $f->copy()->endOfDay(), $nome, false];
        $nomeMes = fn ($d) => ReferenciaDescricao::nomeMes($d->month).'/'.$d->year;
        $mes = fn ($d) => $intervalo($d->copy()->startOfMonth(), $d->copy()->endOfMonth(), 'em '.$nomeMes($d));
        $seg = \Carbon\CarbonInterface::MONDAY;
        $dom = \Carbon\CarbonInterface::SUNDAY;
        $de = '(?:este|esse|neste|nesse|deste|desse|do|no|nesta|nessa|desta|dessa|da|na|esta|essa)';
        $entre = fn ($i, $f) => $i && $f && $i->lessThanOrEqualTo($f) ? $intervalo($i, $f, 'de '.$i->format('d/m/Y').' a '.$f->format('d/m/Y')) : null;
        $ate = ' (?:a|ao|ate|e)(?: o)?(?: dia)? ';
        $nomes = implode('|', self::MESES);
        if (preg_match('/(?<![\d\/])(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?'.$ate.'(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?(?![\d\/])/', $n, $m)) {
            $i = $this->data((int) $m[1], (int) $m[2], $m[3] ?? '', $agora);
            $f = $this->data((int) $m[4], (int) $m[5], $m[6] ?? '', $agora);
            if ($i && $f && ($m[6] ?? '') === '' && $f->lessThan($i)) {
                $f = $f->addYear(); // "de 01/12 a 31/12" no dia 30: o fim ainda não chegou.
            }

            return $entre($i, $f);
        }
        // Dias do mês: "dia 15", "de 1 a 15 de dezembro", "do dia 10 ao dia 20 do mês passado". Sem mês, o mais recente.
        $doMes = '(?: (?:de (?<mes>'.$nomes.')(?:\s*(?:de|\/)?\s*(?<ano>20\d{2}))?|(?<passado>do (?:mes passado|ultimo mes|mes anterior))))?\b(?!\/)';
        $faixa = preg_match('/(?:\b(?:dias?|entre|de) )(?<d1>\d{1,2})o?'.$ate.'(?<d2>\d{1,2})o?'.$doMes.'/', $n, $m);
        if ($faixa || preg_match('/\bdia (?<d1>\d{1,2})o?'.$doMes.'/', $n, $m) || preg_match('/(?<![\d\/])(?<d1>\d{1,2})o? de (?<mes>'.$nomes.')\b(?:\s*(?:de|\/)?\s*(?<ano>20\d{2}))?/', $n, $m)) {
            $base = match (true) {
                ($m['mes'] ?? '') !== '' => $this->mesDoAno(array_search($m['mes'], self::MESES, true) + 1, $m['ano'] ?? '', $agora),
                ($m['passado'] ?? '') !== '' || (int) $m['d1'] > $agora->day => $agora->copy()->startOfMonth()->subMonth(),
                default => $agora->copy()->startOfMonth(),
            };
            $noMes = fn ($d) => (int) $d >= 1 && (int) $d <= $base->daysInMonth ? $base->copy()->startOfMonth()->addDays((int) $d - 1) : null;
            $i = $noMes($m['d1']);
            if ($faixa) {
                return $entre($i, $noMes($m['d2']));
            }

            return $i ? [$i->copy()->startOfDay(), $i->copy()->endOfDay(), 'em '.$i->format('d/m/Y'), true] : null;
        }
        if (preg_match('/\b('.$nomes.')(?:\s*(?:de|\/)?\s*(20\d{2}))? (?:a|ate|e) ('.$nomes.')\b(?:\s*(?:de|\/)?\s*(20\d{2}))?/', $n, $m)) {
            [$m1, $m2] = [array_search($m[1], self::MESES, true) + 1, array_search($m[3], self::MESES, true) + 1];
            $f = $this->mesDoAno($m2, $m[4] ?? '', $agora);
            $i = $this->mesDoAno($m1, $m[2] !== '' ? $m[2] : (string) ($m1 <= $m2 ? $f->year : $f->year - 1), $agora);

            return $i->lessThanOrEqualTo($f) ? $intervalo($i, $f->copy()->endOfMonth(), 'de '.$nomeMes($i).' a '.$nomeMes($f)) : null;
        }
        if (preg_match('/\b(?:desde|a partir d[eo])(?: o)?(?: dia)? (?:(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?(?![\d\/])|('.$nomes.')\b(?:\s*(?:de|\/)?\s*(20\d{2}))?)/', $n, $m)) {
            $i = ($m[4] ?? '') !== '' ? $this->mesDoAno(array_search($m[4], self::MESES, true) + 1, $m[5] ?? '', $agora) : $this->data((int) $m[1], (int) $m[2], $m[3] ?? '', $agora);

            return $entre($i, $agora->copy());
        }
        if (preg_match('/\bultimos (\d{1,2}) meses\b/', $n, $m) && (int) $m[1] >= 1) {
            return $intervalo($agora->copy()->subMonthsNoOverflow((int) $m[1]), $agora, 'nos últimos '.(int) $m[1].' meses');
        }

        return match (true) {
            (bool) preg_match('/\bhoje\b|^(resumo|relatorio) do dia$/', $n) => $dia($agora, 'hoje'),
            (bool) preg_match('/\banteontem\b/', $n) => $dia($agora->copy()->subDays(2), 'anteontem'),
            (bool) preg_match('/\bontem\b/', $n) => $dia($agora->copy()->subDay(), 'ontem'),
            (bool) preg_match('/\bsemana passada\b|\bultima semana\b/', $n) => $intervalo($agora->copy()->subWeek()->startOfWeek($seg), $agora->copy()->subWeek()->endOfWeek($dom),
                'na semana passada ('.$agora->copy()->subWeek()->startOfWeek($seg)->format('d/m').' a '.$agora->copy()->subWeek()->endOfWeek($dom)->format('d/m').')'),
            (bool) preg_match('/\b'.$de.' semana\b|\bsemana atual\b/', $n) => $intervalo($agora->copy()->startOfWeek($seg), $agora,
                'nesta semana ('.$agora->copy()->startOfWeek($seg)->format('d/m').' a '.$agora->format('d/m').')'),
            (bool) preg_match('/\bultimos (\d{1,3}) dias\b/', $n, $m) => $intervalo($agora->copy()->subDays(max(1, (int) $m[1]) - 1), $agora, 'nos últimos '.(int) $m[1].' dias'),
            (bool) preg_match('/\bmes passado\b|\bultimo mes\b|\bmes anterior\b/', $n) => $mes($agora->copy()->startOfMonth()->subMonth()),
            (bool) preg_match('/\b'.$de.' mes\b|\bmes atual\b/', $n) => $intervalo($agora->copy()->startOfMonth(), $agora, 'em '.$nomeMes($agora)),
            (bool) preg_match('/\bano passado\b/', $n) => $intervalo($agora->copy()->subYear()->startOfYear(), $agora->copy()->subYear()->endOfYear(), 'em '.($agora->year - 1)),
            (bool) preg_match('/\b'.$de.' ano\b|\bano atual\b/', $n) => $intervalo($agora->copy()->startOfYear(), $agora, 'em '.$agora->year),
            (bool) preg_match('/\b('.implode('|', self::MESES).')\b(?:\s*(?:de|\/)?\s*(20\d{2}))?/', $n, $m) => $mes($this->mesDoAno(array_search($m[1], self::MESES, true) + 1, $m[2] ?? '', $agora)),
            (bool) preg_match('/(?<![\d\/])(\d{1,2})\/(20\d{2})\b/', $n, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12 => $mes($this->mesDoAno((int) $m[1], $m[2], $agora)),
            (bool) preg_match('/(?<![\d\/])(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?(?![\d\/])/', $n, $m) && ($d = $this->data((int) $m[1], (int) $m[2], $m[3] ?? '', $agora)) !== null
                => [$d->copy()->startOfDay(), $d->copy()->endOfDay(), 'em '.$d->format('d/m/Y'), true],
            default => null,
        };
    }

    /** Mês sem ano: o mais recente que não está no futuro. */
    private function mesDoAno(int $mes, string $ano, \Illuminate\Support\Carbon $agora): \Illuminate\Support\Carbon
    {
        $a = $ano !== '' ? (int) $ano : ($mes > $agora->month ? $agora->year - 1 : $agora->year);

        return $agora->copy()->setDate($a, $mes, 1)->startOfDay();
    }

    /** Data sem ano: a mais recente que não está no futuro. */
    private function data(int $dia, int $mes, string $ano, \Illuminate\Support\Carbon $agora): ?\Illuminate\Support\Carbon
    {
        $a = $ano === '' ? $agora->year : ((int) $ano < 100 ? 2000 + (int) $ano : (int) $ano);
        if (! checkdate($mes, $dia, $a)) {
            return null;
        }
        $d = $agora->copy()->setDate($a, $mes, $dia)->startOfDay();

        return $ano === '' && $d->greaterThan($agora) ? $d->subYear() : $d;
    }

    /** A mensagem tem algo de pedido de nota: dado fiscal reconhecido ou termo de emissão. */
    /**
     * Atalho (etapa 6c, D-34): a regra reconhece a mensagem inteira e a IA não é chamada. Frases do dicionário,
     * respostas exatas ao que está pendente, pedido de nota sem nenhum dado e mensagem só com CPF/CNPJ, valor e CEP. Comandos, consultas e conversa,
     * que não casam a mensagem inteira, só valem até 8 palavras: além disso, pode haver mais de um pedido.
     *
     * @param  list<string>  $rotulosOpcoes
     */
    public function atalho(string $texto, ?string $intencao, ?string $aguardando, array $rotulosOpcoes = []): bool
    {
        $n = self::normalizar($texto);
        if ($n === '' || in_array($intencao, ['confirmar', 'cancelar', 'confirmacao_informal', 'saudacao'], true)) {
            return true;
        }
        if ($intencao !== null) {
            return count(explode(' ', $n)) <= 8;
        }
        $bruto = trim($texto);
        $exata = match ($aguardando) {
            'valor' => $this->canonico(trim(str_ireplace(['r$', 'reais'], '', $bruto))) !== null,
            'documento' => (bool) preg_match('/^[\d.\/\-\s]+$/', $bruto) && in_array(strlen((string) preg_replace('/\D/', '', $bruto)), [11, 14], true),
            'cep' => (bool) preg_match('/^\d{5}-?\d{3}$/', $bruto),
            'numero_endereco' => (bool) preg_match('/^(\d{1,6}[a-z]?|s\/?n)$/', $n),
            'tomador', 'servico' => (bool) preg_match('/^\d{1,2}$/', $n)
                || ($rotulosOpcoes !== [] && ($this->escolhaOpcao($texto, $rotulosOpcoes)['resto'] ?? null) === '')
                || count(array_keys(array_map(self::normalizar(...), $rotulosOpcoes), $n, true)) === 1,
            'referencia' => (bool) preg_match('/^\d{1,2}$/', $n),
            default => false,
        };

        // Só dados que as regras leem por inteiro ("CPF 529.982.247-25, 350"): nada sobra para a IA interpretar.
        return $exata || (bool) preg_match(self::PEDIDO_SEM_DADOS, $n) || ! $this->temTextoLivre($texto);
    }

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
     * @return array{numero: ?string, documento: ?string, nome: ?string, ultima: bool}|null
     */
    public function pedidoPdf(string $texto): ?array
    {
        $n = self::normalizar($texto);
        $pdf = (bool) preg_match('/\b(pdf|segunda via|2a via|danfse)\b/', $n);
        $envio = (bool) preg_match('/\b(reenvi\w*|manda\w*|mande|envia\w*|envie)\b.*\bnota\b/', $n);
        if (! $pdf && ! $envio) {
            return null;
        }
        // "Me manda a última nota da Maria": a mais recente dela, sem perguntar qual.
        $ultima = (bool) preg_match('/\bultima\b/', $n);
        $e = $this->extrair($texto);
        if (count($e['documentos']) === 1) {
            return ['numero' => null, 'documento' => $e['documentos'][0], 'nome' => null, 'ultima' => $ultima];
        }
        // "manda a nota do João 350": parece pedido de emissão, não de PDF.
        if (! $pdf && $e['valores'] !== [] && ! preg_match('/\b(numero|n[o.])\s*\d/', $n)) {
            return null;
        }
        if (preg_match('/\b(?:nota|nfs-?e|numero|n[o.]?)\s*(?:numero\s*|n[o.]?\s*)?(\d{1,13})\b/', $n, $m)
            || preg_match('/\b(?:pdf|via|danfse)\s+(?:da\s+|do\s+)?(?:nota\s*)?(\d{1,13})$/', $n, $m)) {
            return ['numero' => $m[1], 'documento' => null, 'nome' => null, 'ultima' => false];
        }
        if (preg_match('/\b(?:cliente|tomador|tomadora)\s+(.{3,})$/', $n, $m)
            || preg_match('/\b(?:nota|pdf|via|danfse)\s+(?:d[aoe]s?|para|pra)\s+(?!ultima\b|nota\b|novo\b|hoje\b)(.{3,})$/', $n, $m)) {
            $nome = trim(preg_replace('/\b(de novo|novamente|por favor|pf|pfv)\b/', '', $m[1]) ?? '');
            if (mb_strlen($nome) >= 3) {
                return ['numero' => null, 'documento' => null, 'nome' => $nome, 'ultima' => $ultima];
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
            'valores' => $this->valores(ReferenciaDescricao::semReferencias($this->semTempo($resto))),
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

    /** "Pra hoje", "pra mim", "pra ela": o que vem depois de "para" não é o cliente. */
    private const NAO_E_CLIENTE = '(?:(?:o|a|os|as)\s+)?(?:(?:mim|n[oó]s|ela|ele|elas|eles|voc[eê]s?|vcs?|isso|isto|gente|ter|ser|estar|dar|ficar|pegar|sair|l[aá]|c[aá]|que|emitir|fazer|cancelar|corrigir|mandar|enviar|ver|saber|conferir)(?!\pL)'
        .'|(?:hoje|amanh[aã]|ontem|agora|j[aá]|depois|(?:segunda|ter[cç]a|quarta|quinta|sexta)(?:-|\s)feira)(?=\s*(?:$|[,.;!?\n]|(?:de|cedo|ainda|mesmo|sem falta|por|para|pra|uma?|[aà]s?)\s)))';

    public function nome(string $texto): ?string
    {
        if (! preg_match('/\b(?:para|pra|p\/)\s+(?!'.self::NAO_E_CLIENTE.')(?:(?:o|a|os|as)\s+)?(?:(?:sr|sra|dr|dra)\.?\s+)?(.+)/iu', $texto, $m)) {
            return null;
        }
        $extenso = 'um|uma|dois|duas|tres|três|quatro|cinco|seis|sete|oito|nove|dez|onze|doze|quinze|vinte|trinta|quarenta|cinquenta|sessenta|setenta|oitenta|noventa|cem|cento|duzentos|trezentos|quatrocentos|quinhentos|seiscentos|setecentos|oitocentos|novecentos|mil';
        $nome = preg_split('/[\d,;:\n\/]|r\$|\s(?:de|no|na|pelo|pela|no valor|valor|referente|ref|cpf|cnpj|reais|'.$extenso.')\b/iu', $m[1])[0] ?? '';
        $nome = trim($nome, " \t-.");

        return mb_strlen($nome) >= 2 && preg_match('/\pL/u', $nome) ? mb_substr($nome, 0, 80) : null;
    }

    /** Palavras que não aparecem em nome de cliente: com uma delas, o texto solto é conversa. */
    private const FORA_DE_NOME = '/\b(?:oi+|ola|opa|alo|dia|tarde|noite|sim|nao|ok|certo|beleza|blz|obrigad[oa]|valeu|teste|testando|k{2,}|(?:ha){2,}|(?:rs){2,}|hm+|'
        .'eu|voce|vc|voces|vcs|ele|ela|eles|elas|isso|isto|aquilo|esse|essa|este|esta|aquele|aquela|meu|minha|nosso|nossa|me|mim|te|lhe|nos|'
        .'que|qual|quais|quem|quando|onde|como|quanto|quantos|quantas|porque|pois|mas|se|sem|com|em|no|na|nas|por|pelo|pela|ate|sobre|'
        .'sei|sabe|sabem|tenho|tem|temos|ter|tinha|foi|era|ser|sou|estou|esta|estao|to|ta|vou|vai|vamos|ir|pode|posso|podem|poderia|consegue|consigo|'
        .'quero|queria|quer|preciso|precisa|gostaria|faz|fazer|faca|fiz|manda|mandar|mande|envia|enviar|envie|enviei|mandei|ver|vi|veja|olha|espera|aguarda|aguarde|'
        .'emit\w*|cancel\w*|troca\w*|muda\w*|corrig\w*|errad[oa]|errei|erro|igual|mesm[oa]|ultim[oa]|outr[oa]s?|nenhum|nenhuma|nada|tudo|algo|alguem|algum|alguma|'
        .'ainda|agora|hoje|ontem|amanha|depois|antes|ja|aqui|ali|la|muito|mais|menos|so|tambem|entao|talvez|semana|mes|ano|'
        .'janeiro|fevereiro|marco|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro|'
        .'rua|avenida|av|bairro|apto|apartamento|telefone|celular|email|endereco|notas?|boletos?|guias?|impostos?|foto|audio|pdf|pix|'
        .'um|uma|dois|duas|tres|cem|cento|duzentos|trezentos|quatrocentos|quinhentos|seiscentos|setecentos|oitocentos|novecentos|mil)\b/';

    /**
     * Nome de cliente escrito sem "para": "Valdecir", "Valdecir Dal Ongaro 350", "nota Valdecir". Só vale quando, tirados
     * os dados reconhecidos e os termos do pedido, sobra apenas o nome; na dúvida, null.
     *
     * @param  list<string>  $ignorar  nomes e apelidos de serviços, que não fazem parte do nome
     */
    public function nomeSolto(string $texto, array $ignorar = []): ?string
    {
        if (str_contains($texto, '?')) {
            return null;
        }
        $t = preg_replace('/[^\s,;]+@[^\s,;]+/u', ' ', $texto) ?? $texto;
        $t = preg_replace('/r\$/iu', ' ', $t) ?? $t;
        $t = preg_replace('/\(?\d[\d.,\/()-]*(?:\s*(?:reais|real|rs)\b)?/iu', ' ', $t) ?? $t;
        foreach ($ignorar as $termo) {
            if (trim($termo) !== '') {
                $t = preg_replace('/(?<!\pL)'.preg_quote(trim($termo), '/').'(?!\pL)/iu', ' ', $t) ?? $t;
            }
        }
        $t = preg_replace('/(?<!\pL)(?:(?:emite|emita|emitir|faz|fazer|faça|gera|gerar)\s+)?(?:(?:a|uma)\s+)?(?:nota(?:\s+fiscal)?|nfs-?e|nf)(?!\pL)|(?<!\pL)(?:cpf|cnpj|cep|valor|reais|por favor|pfv?)(?!\pL)/iu', ' ', $t) ?? $t;
        foreach (preg_split('/[,;:\n]|\s-\s/', $t) ?: [] as $parte) {
            $parte = trim(preg_replace('/\s+/u', ' ', $parte) ?? '', " \t.!-");
            $parte = preg_replace('/^(?:(?:é|eh|o|a|os|as|nome|cliente|tomador|tomadora|sr|sra|dr|dra|dona|seu)\.?\s+)+/iu', '', $parte) ?? $parte;
            if ($parte === '') {
                continue;
            }
            $n = self::normalizar($parte);
            $valido = mb_strlen($parte) >= 3 && mb_strlen($parte) <= 80 && preg_match("/^\pL[\pL\s.&'-]*$/u", $parte)
                && count(explode(' ', $n)) <= 8 && ! preg_match('/^(?:d[aeo]s?|e|para|pra|cliente|tomador|nome)\b|^(?:antig[oa]|nov[oa]|velh[oa]|cadastrad[oa])$/', $n) && ! preg_match(self::FORA_DE_NOME, $n)
                && $this->pareceNomeOuLugar($parte);

            return $valido ? $parte : null;
        }

        return null;
    }

    /** "Não sei o CPF dele", "não tenho aqui": resposta à pergunta do documento, sem nenhum dado. */
    public function semDocumento(string $texto): bool
    {
        $n = self::normalizar($texto);

        return ! preg_match('/\d/', $n) && (bool) preg_match('/\b(?:nao (?:\w+ )?(?:sei|tenho|lembro|achei|encontrei|consegui|possuo)|sem)\b.*\b(?:cpf|cnpj|documento)\b'
            .'|^(?:(?:eu|ainda|agora) )*nao (?:sei|tenho|lembro)(?: (?:ele|isso|agora|aqui|ainda|comigo|de cabeca|no momento))*$/', $n);
    }

    private const TIPO_LOGRADOURO = '(?:rua|r\.|avenida|av\.?|travessa|tv\.?|estrada|rodovia|rod\.?|alameda|praça|praca|beco|linha|servidão|servidao|largo|via|br-?|rs-?)';

    /**
     * Resposta à pergunta da rua ou do bairro. "Rua Sete de Setembro, 120, Centro" traz também o número e o bairro.
     * Null quando a mensagem trata de outro dado (CEP, documento, valor) ou não parece um endereço.
     *
     * @return array<string, string>|null
     */
    public function enderecoDigitado(string $texto, string $campo): ?array
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto, " .,;");
        $e = $this->extrair($texto);
        if (mb_strlen($texto) > 200 || ! preg_match('/\pL{2}/u', $texto) || str_contains($texto, '?') || $e['cep'] || $e['documentos'] || $e['documentos_invalidos'] || $e['email']
            || (! $this->comecaComLogradouro($texto) && ! preg_match('/^(?:(?:é|e|fica)\s+)?(?:(?:o|no)\s+)?bairro\b/iu', $texto) && ! $this->pareceNomeOuLugar($texto))
            || preg_match('/^(?:nao|sim|ok|oi|ajuda|errei|corrig\w*|troc\w*|na verdade|quero|queria|preciso)\b|r\$|\b(?:valor|cep|cpf|cnpj|reais|nota)\b/', self::normalizar($texto))) {
            return null;
        }
        if ($campo === 'bairro') {
            $bairro = trim(preg_replace('/^(?:(?:é|e|fica)\s+)?(?:(?:o|no)\s+)?bairro\s*(?:é\s+|:\s*)?/iu', '', $texto) ?? $texto);

            return $bairro === '' || mb_strlen($bairro) > 60 ? null : ['bairro' => self::nomeParaCadastro($bairro)];
        }
        $partes = array_values(array_filter(array_map('trim', preg_split('/\s*,\s*|\s+-\s+/u', $texto) ?: [])));
        $rua = array_shift($partes);
        $dados = [];
        $numero = '(?:n[º°o.]*\s*|número\s*|numero\s*)?(\d{1,6}\s?[a-z]?|s\/?n)';
        if (preg_match('/^(.+?)\s+(?:n[º°o.]+|número|numero)\s*(\d{1,6}\s?[a-z]?)$/iu', (string) $rua, $m)
            // "Avenida Rio Branco 1234" traz o número; em "Rua 15" e "Rodovia BR 287" ele é parte do nome.
            || (preg_match('/^(\S+\s+\S+\s+.*\S)\s+(\d{1,6})$/u', (string) $rua, $m) && ! preg_match('/(?:^|\s)(?:km|br|rs|quadra|lote|linha|rua|avenida|de)$/iu', $m[1]))) {
            [$rua, $dados['numero']] = [$m[1], $m[2]];
        }
        foreach ($partes as $parte) {
            if (! isset($dados['numero']) && preg_match('/^'.$numero.'$/iu', $parte, $m)) {
                $dados['numero'] = mb_strtoupper($m[1]);
            } elseif (preg_match('/^(?:apto|apartamento|ap|sala|bloco|casa|fundos|loja|andar|conjunto)\b/iu', $parte)) {
                $dados['complemento'] = mb_substr(trim(($dados['complemento'] ?? '').' '.$parte), 0, 156);
            } elseif (! isset($dados['bairro']) && preg_match('/^\pL/u', $parte)) {
                $dados['bairro'] = mb_substr(self::nomeParaCadastro(trim(preg_replace('/^bairro\s+/iu', '', $parte) ?? $parte)), 0, 60);
            }
        }

        return mb_strlen((string) $rua) < 3 || mb_strlen((string) $rua) > 156 ? null : ['logradouro' => self::nomeParaCadastro((string) $rua)] + $dados;
    }

    /** A mensagem começa como um endereço ("Rua 7 de Setembro"): "setembro" e "7" não são mês nem valor. */
    public function comecaComLogradouro(string $texto): bool
    {
        return (bool) preg_match('/^\s*'.self::TIPO_LOGRADOURO.'\s*\S/iu', $texto);
    }

    /**
     * Correção no resumo: "a rua é Sete de Setembro", "bairro: Camobi".
     *
     * @return array<string, string>|null
     */
    public function correcaoEndereco(string $texto): ?array
    {
        if (! preg_match('/^\s*(?:o |a )?(rua|avenida|bairro)(?: cert[ao]| corret[ao])?\s*(?:é|:)\s*(.+)$/isu', $texto, $m)) {
            return null;
        }
        $campo = mb_strtolower($m[1]) === 'bairro' ? 'bairro' : 'logradouro';
        $valor = $campo === 'logradouro' && ! $this->comecaComLogradouro($m[2]) ? mb_convert_case($m[1], MB_CASE_TITLE).' '.self::nomeParaCadastro($m[2]) : $m[2];

        return $this->enderecoDigitado($valor, $campo);
    }

    /** Nome digitado todo em minúsculas ganha iniciais maiúsculas para o cadastro; com alguma maiúscula, fica como escrito. */
    public static function nomeParaCadastro(string $nome): string
    {
        $nome = trim(preg_replace('/\s+/u', ' ', $nome) ?? $nome);
        if ($nome === '' || mb_strtolower($nome) !== $nome) {
            return $nome;
        }
        $palavras = explode(' ', $nome);
        $ultima = count($palavras) - 1;
        foreach ($palavras as $i => $p) {
            $palavras[$i] = match (true) {
                $i > 0 && in_array($p, ['da', 'de', 'do', 'das', 'dos', 'e'], true) => $p,
                in_array(rtrim($p, '.'), ['epp', 'mei', 'eireli', 's/a'], true), $i > 0 && $i === $ultima && in_array($p, ['me', 'sa'], true) => mb_strtoupper($p),
                default => mb_convert_case($p, MB_CASE_TITLE),
            };
        }

        return implode(' ', $palavras);
    }

    /** Frases de quem reclama, pergunta ou se refere ao que já disse. Curta de propósito: razão social pode ter quase qualquer palavra. */
    private const FRASE_NAO_NOME = '/\?|\b(?:eu|voce|vc|voces|vcs|isso|ja|nao|passei|falei|disse|informei|mandei|enviei|escrevi|coloquei|respondi|qual|quem|porque|quero|queria|preciso|tenho|sei|acima|anterior|antes|cadastro|nome)\b|^(?:e )?o mesmo\b/';

    /** Resposta a "qual é o nome completo?": só o nome, sem "o nome é"; null quando a mensagem é uma frase, e não um nome. */
    public function nomeRespondido(string $texto): ?string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto, " \t.,;!");
        $t = trim(preg_replace('/^(?:(?:o|a)\s+)?(?:nome|raz[aã]o social)(?!\pL)(?:\s+(?:completo|completa|correto|certo|dele|dela|d[oa] cliente|da empresa))*\s*(?::|-|é\s|eh\s)?\s*|^(?:é|eh)\s+(?:(?:o|a)\s+)?/iu', '', $t) ?? $t);
        if (mb_strlen($t) < 2 || ! preg_match('/\pL{2}/u', $t)) {
            return null;
        }
        if (preg_match('/^\s*(?:nome|raz[aã]o social)\s*:/iu', $texto)) {
            return mb_substr($t, 0, 255); // "Nome: Já Vou Lanches": dito expressamente, não se discute.
        }
        $n = self::normalizar($t);
        $empresa = (bool) preg_match('/\b(?:ltda|eireli|epp|mei|s\/a|s\.a\.?|sa)$/', $n);

        return ! $empresa && (preg_match(self::FRASE_NAO_NOME, $n) || str_contains($texto, '?') || ! $this->pareceNomeOuLugar($texto) || ! $this->pareceNomeOuLugar($t)) ? null : mb_substr($t, 0, 255);
    }

    /** "O nome é Luiz Augusto Ferro", "corrige o nome para X": correção do nome do cliente novo no resumo. */
    public function correcaoNome(string $texto): ?string
    {
        if (! preg_match('/^(?:(?:não|nao|na verdade|corrig\w*|corrij\w*|troc\w*|mud\w*|alter\w*|está errado|ta errado)[\s,.:]+)*(?:o\s+)?nome(?:\s+(?:completo|correto|certo|dele|dela|d[oa] cliente|do tomador|está errado|esta errado))*[\s,.]*(?::|é\s|eh\s|para\s|pra\s)\s*(.+)$/iu', trim($texto), $m)) {
            return null;
        }
        $nome = $this->nomeRespondido($m[1]);

        return $nome !== null && self::nomeCompleto($nome) ? $nome : null;
    }

    /** Nome e sobrenome, ou razão social: ao menos duas palavras além de "da", "de", "dos". */
    public static function nomeCompleto(string $nome): bool
    {
        return count(array_filter(explode(' ', self::normalizar($nome)), fn ($p) => strlen($p) >= 2 && ! in_array($p, ['da', 'de', 'do', 'das', 'dos'], true))) >= 2;
    }

    /** O nome cadastrado é parecido com o digitado ("Valdeci Dalongaro" e "Valdecir Dal Ongaro")? Serve só para sugerir. */
    public static function nomeParecido(string $digitado, string $cadastrado): bool
    {
        $palavras = fn (string $s) => array_values(array_filter(explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', self::normalizar($s)) ?? '')),
            fn ($p) => strlen($p) >= 2 && ! in_array($p, ['da', 'de', 'do', 'das', 'dos'], true)));
        $a = $palavras($digitado);
        $b = $palavras($cadastrado);
        $perto = fn (string $x, string $y) => str_starts_with($y, $x)
            || levenshtein($x, $y) <= match (true) { strlen($x) >= 8 => 2, strlen($x) >= 4 => 1, default => 0 };
        if ($a === [] || $b === []) {
            return false;
        }
        // "Dal Ongaro" e "Dalongaro": compara também as palavras vizinhas juntas.
        $junto = implode('', $a);
        if (strlen($junto) >= 6 && $perto($junto, substr(implode('', $b), 0, max(strlen($junto), 1)))) {
            return true;
        }
        $alvos = $b;
        for ($i = 0; $i < count($b) - 1; $i++) {
            $alvos[] = $b[$i].$b[$i + 1];
        }
        foreach ($a as $palavra) {
            if (array_filter($alvos, fn ($alvo) => $perto($palavra, $alvo)) === []) {
                return false;
            }
        }

        return true;
    }

    /** Pedido expresso de emissão ("emite uma nota para João", "nova nota", "nota para Ana, 200"). */
    public function pedidoDeEmissao(string $texto): bool
    {
        $n = self::normalizar($texto);

        return (bool) preg_match('/\b(?:emit[ae]|emitir|faz|faca|fazer|gera|gerar|tira|tirar|preciso de|quero|nova|outra)\b.{0,20}\b(?:nota|nf|nfs-?e)\b(?!\s+(?:errad|incorret|duplicad|repetid|cert|corret))|^(?:uma\s+)?nota (?:para|pra)\b/', $n)
            && ! preg_match('/\b(?:vou|vamos|porque|pois|cancel\w*|substitu\w*|no lugar)\b/', $n);
    }

    public function complemento(string $texto): ?string
    {
        if (! preg_match('/\b(?:referente|ref\.?)\s+(?:(?:a|ao|aos|as|à|às)\s+)?(.+)$/iu', $texto, $m)) {
            return null;
        }
        $c = trim(preg_split('/\n/', $m[1])[0] ?? '', " \t.");

        return $c !== '' && $this->conversa($c) === null ? mb_substr($c, 0, 300) : null;
    }

    /**
     * Número da casa: "45", "nº 120, apto 302", "km 12", "S/N", "não tem número". Null quando a resposta não é um número de endereço.
     */
    public function numeroEndereco(string $texto): ?string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $this->semTempo($texto)) ?? $texto, " .,;!");
        $n = self::normalizar($t);
        if (preg_match('/^(?:(?:e|eh|esta|ta|fica|casa|endereco|o|la)\s+)*(?:s\/?n|s\. ?n|sem (?:o )?numero|nao (?:tem|ha|possui|existe)(?: (?:o )?numero)?(?: (?:la|nao|na casa|no endereco))?)$/', $n)) {
            return 'S/N';
        }
        if (! preg_match('/^(?:(?:é|eh|o|a|na|no|casa|número|numero|n[º°o]?\.?)\s*:?\s*)*((?:km\s*)?\d{1,6}(?:[.,]\d{1,3})?(?:\s?[a-z](?!\pL))?)((?:\s*[,-]?\s*(?:apto|apartamento|ap|sala|bloco|bl|casa|fundos|frente|loja|andar|conjunto|cj|térreo|terreo|lote|quadra|box|torre)\b\.?\s*[\pL\d]{0,6}){0,3})$/iu', $t, $m)) {
            return null;
        }

        return mb_substr(trim($m[1].$m[2]), 0, 30);
    }

    /** Tira prazos, horas e contagens ("em 10 minutos", "às 15h", "3 vezes"): não são valor da nota. */
    private function semTempo(string $texto): string
    {
        return preg_replace([
            '/(?<![\d.,$])(?<!\$\s)\d{1,3}\s*(?:min|minuti?n?h?os?|h|hs|hrs?|horas?|h\s?\d{2}|dias?|semanas?|m[eê]s|meses|anos?|vez|vezes|segundos?|vias?)(?!\pL)|(?<![\d.,$])\d{1,3}\s*%/iu',
            '/(?<!\pL)(?:às|ás|dias?)\s+\d{1,2}(?::\d{2})?(?![\d.,]*\d)/iu',
            '/(?<![\d.,:])\d{1,2}:\d{2}(?![\d:])/',
        ], ' ', $texto) ?? $texto;
    }

    /** Frases que respondem, reclamam ou adiam, sem trazer o dado pedido. Testadas sobre o texto normalizado, na ordem. */
    private const CONVERSA = [
        'pergunta' => '/^(?:como assim|por ?que|(?:pra|para) que|qual|quais|quem|quando|onde|o que)\b/',
        'espera' => '/^(?:(?:so|por favor|ok|calma|ta|ei|opa|entao|mas|e)\s+)*(?:(?:espera|pera|perai|aguarda|aguarde|calma)(?:\s+(?:ai|um|so|que|por|uns)\b.*)?|(?:um|uns)\s+(?:minut|moment|instant|segund|pouc)\w*\b.*|(?:depois|mais tarde|amanha|daqui|ja ja|ja (?:volto|vejo|retorno|respondo))\b.*)$'
            .'|\b(?:vou|vamos|deixa eu|deixe eu|deixa me|tenho que|preciso)\s+(?:ver|verificar|perguntar|conferir|confirmar|procurar|pegar|buscar|consultar|olhar|pedir|achar|ligar|falar com)\b'
            .'|\b(?:te|lhe|ja)\s+(?:mando|passo|envio|aviso|falo|digo|respondo|retorno|confirmo)\b|\bvai (?:te|lhe) \w+r\b|\b(?:mando|envio|passo) (?:depois|daqui|ja|em|mais tarde)\b/',
        'irritacao' => '/^(?:poxa|putz|eita|credo|afe|aff+|caramba|oxe|ixi|vixe)\b|^(?:nossa|puxa|ah+|hein|ops|meu deus|pelo amor de deus)$|\b(?:esperando|aguardando)\b.*\b(?:faz|ha|desde)\b|\b(?:faz|ha)\b.*\b(?:esperando|aguardando|tentando)\b|\b(?:ta|esta|so pode ser) (?:de )?(?:brincadeira|brincando)\b'
            .'|^(?:(?:nossa|ai|mas)\s+)*que (?:demora|dificil|saco|absurdo|chato|ruim|horror)\b|\b(?:e|sou|com) (?:um |uma )?(?:robo|maquina)\b|\b(?:voce|vc|vcs|voces|sistema|robo)\s+(?:\w+\s+)?nao\s+(?:\w+\s+)?(?:entend\w*|funciona\w*|ouviu|leu|le|esta|ta|e)\b'
            .'|^(?:bom|bem|entao|olha|sem condicoes|repete\b.*)$|^nao (?:e|era|foi) (?:isso|esse|essa|este|esta|assim|nada disso)\b/',
        'nao_sei' => '/\bnao (?:(?:\w+ )?(?:sei|lembro)|faco (?:a )?(?:\w+ )?ideia|entendi|entendo)\b|^(?:(?:eu|ainda|agora) )*nao (?:tenho|achei|encontrei|consegui|consigo)\b|^(?:sei la|nem ideia|sem ideia)\b/',
        'ja_informado' => '/\b(?:ja|te|lhe|eu)\s+(?:(?:te|lhe|eu|ja|tinha|havia)\s+)*(?:passei|falei|disse|informei|mandei|enviei|escrevi|respondi|coloquei|digitei|expliquei|dei|passado|falado|informado|mandado|enviado|falo isso|digo isso)\b'
            .'|\bacabei de \w+r\b|^(?:(?:ta|esta|e|olha|ve|veja|le|leia|vide|o|a|os|as|na|no|da|do|ao|que|conforme)\s+)*(?:mensagem|audio|foto|conversa|print|imagem|texto|documento|arquivo|nota|vez|pedido)s?\s+(?:ai\s+|la\s+)?(?:acima|anterior(?:es)?|de cima|passad[oa])$'
            .'|^(?:ali |ai |la )?(?:acima|em cima)$|^(?:(?:e|seria|pode ser|usa|usar|coloca)\s+)*(?:(?:o|a|os|as)\s+)?mesm[oa]s?(?:$|\s+(?:de|da|do|que|coisa|cliente|valor|nome|endereco|dado)\b)|^(?:e |foi )?igual\b|\bde sempre$'
            .'|\b(?:ta|esta|tem|consta|ja e)\s+(?:ai\s+)?(?:(?:no|na|em)\s+(?:seu\s+|meu\s+)?(?:cadastro|sistema|audio|mensagem|conversa|foto|pdf|planilha|documento|arquivo)|cadastr\w*)\b|^cliente (?:antig[oa]|velh[oa]|cadastrad[oa])$|^(?:usa|use|usar|pega|pegue|puxa|puxe|copia|copie)\s+(?:o|a|os|as|d[aoe]s?|ali|ai)\b|^(?:(?:o|a) )?(?:de sempre|outra vez|de novo)\b/',
        'reclamacao' => '/^(?:(?:isso|isto|esta|ta|tudo|ainda|ai|o|a|valor|nome|endereco|servico|cliente|resumo|dado)\s+)*(?:errad[oa]s?|incorret[oa]s?|errei)$|\bme confundi\b/',
        'sem_dado' => '/^(?:nenhum[a]?|nada|isso ai|tanto faz|qualquer(?: (?:um|uma|coisa|dado))?|pode deixar|(?:pode )?deixar? (?:assim|como esta|em branco|vazi[oa]|sem|isso)\b.*|nao (?:precisa|quero|tem|ha|existe|possui)\b.*|sem (?:complemento|descricao|nada|isso|observac\w*)|conforme (?:o )?combinado|como (?:sempre|combinado)|vazi[oa]|em branco|padrao|normal|nao se aplica)$/',
        'conversa' => '/^(?:k{2,}|(?:ha|he|rs|hua){2,}\w*|h+m+|aff+|ue|tudo (?:certo|bem|ok)|certinho|entendi|legal|(?:eu )?(?:quero|queria|preciso|precisava|gostaria|consegue|pode|poderia|da pra)\b.*)$/',
        // Quem conversa fala de si ou com o atendente; nome, endereço e descrição não trazem estas palavras.
        'frase' => '/\b(?:eu|voce|voces|vc|vcs|te|lhe|estou|to|tou|vou|vamos|sei|acho|quero|queria|preciso|mandei|falei|passei|informei|disse|enviei|escrevi|coloquei|respondi|entendeu|entendi|viu)\b/',
    ];

    /**
     * Tipo de conversa quando a mensagem não responde ao que foi perguntado ("já passei isso", "não sei", "te mando em 10
     * minutos"); null quando pode ser um dado. Nenhum campo da nota aceita um texto destes.
     */
    public function conversa(string $texto): ?string
    {
        $n = trim(preg_replace('/[.,;:!]+(?=\s|$)/', '', self::normalizar($texto)) ?? '');
        if ($n === '' || ! preg_match('/[a-z0-9]/', $n)) {
            return 'pergunta'; // "?", "...", figurinhas em texto.
        }
        if (str_contains($texto, '?')) {
            return 'pergunta';
        }
        foreach (self::CONVERSA as $tipo => $padrao) {
            if (preg_match($padrao, $n)) {
                return $tipo;
            }
        }

        return null;
    }

    /**
     * Separa conversa de dado: "já te falei, é 350" fica "é 350". Devolve o texto aproveitável (vazio se tudo for conversa)
     * e o tipo da conversa encontrada. Trecho com documento, CEP, e-mail, número, cliente ou mês nunca é descartado.
     *
     * @return array{texto: string, tipo: ?string}
     */
    public function semConversa(string $texto, bool $soInicio = false): array
    {
        $partes = array_values(array_filter(preg_split('/(?<=\?)\s+|[,.;!]+(?=\s|$)|\n+/u', trim($texto)) ?: [], fn ($p) => trim($p) !== ''));
        $tipo = null;
        $uteis = [];
        foreach ($partes ?: [$texto] as $parte) {
            $t = $soInicio && $uteis !== [] ? null : $this->conversa($parte);
            if ($t !== null && ! $this->trazDado($parte)) {
                $tipo ??= $t;
            } else {
                $uteis[] = trim($parte);
            }
        }

        return ['texto' => $tipo === null ? $texto : implode(', ', $uteis), 'tipo' => $tipo];
    }

    /** Não há nome de cliente, rua ou bairro com estas palavras: com uma delas, a resposta é conversa. */
    private const NAO_E_NOME_NEM_LUGAR = '/\b(?:isso|isto|aquilo|aquel[ea]s?|ess[ea]s?|est[ea]s?|nao|que|quem|qual|quando|onde|como|porque|ja|el[ea]s?|gente|mim|tem|tenho|temos|ter|foi|era|ta|ai|deu|ver|ve|vem|hoje|ontem|amanha|agora|ainda|aqui|tambem|'
        .'nada|algum\w*|ninguem|alguem|pega|pegar|usa|usar|manda|mandar|ligar?|olha|olhar|procura|procurar|erro|errad[oa]|anterior|ultim[oa]|dados|sera|seria|fica|ficou|podia|acabou|falta|faltou|demora\w*|complicado|dificil|consegui\w*|chama|chamar|inventa\w*|perdi|perdeu|estava\w*|sabe|sabem|pergunta|perguntar|repete|repetir|volto|volta|chego|favor|qualquer|mesm[oa]|outra vez|saiu|sumiu|esqueci|esqueceu|pediu|disse|falou)\b/';

    /** Começo típico de conversa, e não da descrição de um serviço. */
    private const NAO_E_DESCRICAO = '/^(?:el[ea]s?|isso|isto|aquilo|aquel[ea]s?|ess[ea]s?|ja|nao|tem|ta|esta|estava|deu|inventa|perdi|esqueci|pergunta|repete|volto|chego|outra vez|sem condicoes|ve|ver|usa|usar|pega|pegar|liga|ligar|chama|manda|olha|procura|acho|so|ninguem|alguem|fica|falta|foi|era|seria|sera)\b|\b(?:isso|disso|nisso|aqui|ai|aquilo|a gente|comigo|contigo|sabe|sabem|nao informou)\b/';

    public function pareceNomeOuLugar(string $texto): bool
    {
        return $this->conversa($texto) === null && ! preg_match(self::NAO_E_NOME_NEM_LUGAR, self::normalizar($texto));
    }

    public function pareceDescricao(string $texto): bool
    {
        return $this->conversa($texto) === null && ! preg_match(self::NAO_E_DESCRICAO, self::normalizar($texto));
    }

    /** O motivo fala do cliente e da nota ("ele não quis pagar", "errei o valor"): só recusa o que claramente não explica nada. */
    public function pareceMotivo(string $texto): bool
    {
        $n = self::normalizar($texto);
        if (preg_match('/^(?:isso ai|aquel[ea]s?|usa|pega|ve|ver|tem que|liga|chama|olha|procura|falta|ja volto|volto|repete|pergunta|inventa|sei nao|voce|voces|vc|outra vez|a de sempre|o de sempre|nao (?:vou|faco))\b/', $n)) {
            return false;
        }
        $tipo = $this->conversa($texto);
        if ($tipo !== 'pergunta' && preg_match('/\b(?:errei|errad[oa]s?|incorret[oa]s?|duplicad[oa]|engano|enganei)\b/', $n)) {
            return true; // "Eu digitei o CPF errado" explica o cancelamento.
        }

        return in_array($tipo, [null, 'reclamacao', 'frase'], true) || preg_match('/^nao (?:precis|quer|tem|ha|exist)/', $n);
    }

    /** Nenhum documento, CEP, número, cliente ou mês no texto. */
    public function semDado(string $texto): bool
    {
        return ! $this->trazDado($texto);
    }

    private function trazDado(string $texto): bool
    {
        if (preg_match('/^\s*(?:nome|raz[aã]o social|bairro|rua|descri[cç][aã]o|motivo)\b[^:]{0,20}:/iu', $texto)) {
            return true;
        }
        $e = $this->extrair($texto);

        return $e['documentos'] || $e['documentos_invalidos'] || $e['cep'] || $e['email'] || $e['nome'] || ReferenciaDescricao::mencoes($texto) !== []
            || preg_match('/\d/', $this->semTempo($texto));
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
        // O nome inteiro vale antes do ordinal: "Segunda Empresa Ltda" não é a segunda opção.
        $inteiros = array_keys(array_map(self::normalizar(...), array_values($rotulos)), $n, true);
        if (count($inteiros) === 1) {
            return ['indice' => $inteiros[0] + 1, 'resto' => ''];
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
