export type CamposNotaVisualizada = {
    emitenteDocumento: string;
    tomadorDocumento: string;
    endereco: string;
};

function decodificar(valor: string): string {
    return valor
        .replace(/&#x([0-9a-f]+);/gi, (_, hex: string) => String.fromCodePoint(Number.parseInt(hex, 16)))
        .replace(/&#(\d+);/g, (_, dec: string) => String.fromCodePoint(Number(dec)))
        .replace(/&nbsp;/gi, ' ')
        .replace(/&quot;/gi, '"')
        .replace(/&apos;|&#39;/gi, "'")
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&amp;/gi, '&')
        .replace(/\s+/g, ' ')
        .trim();
}

function texto(html: string): string {
    return decodificar(html.replace(/<[^>]+>/g, ''));
}

function digitos(valor: string): string {
    return valor.replace(/\D/g, '');
}

function paineis(html: string): Map<string, string> {
    const mapa = new Map<string, string>();
    const partes = html.split(/<h[1-6]\b[^>]*panel-title[^>]*>/i).slice(1);
    for (const parte of partes) {
        const fim = parte.search(/<\/h[1-6]>/i);
        if (fim < 0) continue;
        const titulo = texto(parte.slice(0, fim));
        if (titulo) mapa.set(titulo, parte.slice(fim));
    }
    return mapa;
}

function campos(corpo: string): Map<string, string> {
    const mapa = new Map<string, string>();
    const re =
        /<label\b[^>]*>((?:(?!<\/?label\b)[\s\S])*?)<\/label>\s*(?:<!--[\s\S]*?-->\s*)*(?:<div\b[^>]*input-group[^>]*>\s*<span\b[^>]*input-group-addon[^>]*>([\s\S]*?)<\/span>\s*)?<(span|p|div)\b[^>]*form-control-static[^>]*>((?:(?!<label\b)[\s\S])*?)<\/\3>/gi;
    for (const item of corpo.matchAll(re)) {
        const rotulo = texto(item[1] ?? '').replace(/:\s*$/, '').trim();
        const valor = [texto(item[2] ?? ''), texto(item[4] ?? '')].filter(Boolean).join(' ');
        if (rotulo && !mapa.has(rotulo)) mapa.set(rotulo, valor);
    }
    return mapa;
}

function documento(mapa: Map<string, string>, rotulos: string[]): string {
    for (const rotulo of rotulos) {
        const valor = mapa.get(rotulo);
        if (!valor || valor === '-') continue;
        const doc = digitos(valor);
        if (doc.length === 11 || doc.length === 14) return doc;
    }
    return '';
}

/** Lê emitente, tomador e a linha de endereço da página Visualizar da NFS-e. */
export function camposDaVisualizacao(html: string, chave: string): CamposNotaVisualizada | null {
    if (!/^[A-Za-z0-9]{50}$/.test(chave) || html.length === 0 || html.length > 2_000_000 || !html.includes(chave)) {
        return null;
    }
    const blocos = paineis(html);
    const emitente = campos([...blocos.entries()].find(([titulo]) => /^(?:Emitente|Prestador\/Fornecedor|Prestador de Serviços)$/i.test(titulo))?.[1] ?? '');
    const tomador = campos([...blocos.entries()].find(([titulo]) => /^(?:Tomador|Tomador\/Adquirente)$/i.test(titulo))?.[1] ?? '');
    const emitenteDocumento = documento(emitente, ['CNPJ', 'CPF', 'CPF/CNPJ']);
    const tomadorDocumento = documento(tomador, ['CPF', 'CNPJ', 'CPF/CNPJ']);
    const endereco =
        [...tomador.entries()].find(([rotulo]) => rotulo.startsWith('Endereço'))?.[1]?.slice(0, 500) ?? '';
    if (!emitenteDocumento || !tomadorDocumento || !endereco) return null;
    return { emitenteDocumento, tomadorDocumento, endereco };
}

export type SecaoDanfse = { titulo: string; campos: { rotulo: string; valor: string }[] };

/** Conserva os rótulos e valores do documento visualizado, sem inferir valores fiscais. */
export function dadosDanfseDaVisualizacao(html: string, chave: string): {
    emitenteDocumento: string;
    secoes: SecaoDanfse[];
} | null {
    if (!/^[A-Za-z0-9]{50}$/.test(chave) || !html || html.length > 2_000_000 || !html.includes(chave)) return null;
    const blocos = paineis(html);
    const emitentePainel = [...blocos.entries()].find(([titulo]) => /^(?:emitente|prestador(?:\/fornecedor| de servi[çc]os?)?)(?: da NFS-e)?$/i.test(titulo.trim()));
    const emitente = campos(emitentePainel?.[1] ?? '');
    const emitenteDocumento = documento(emitente, ['CNPJ', 'CPF', 'CPF/CNPJ', 'CNPJ/CPF', 'CNPJ / CPF', 'CPF / CNPJ']);
    if (!emitenteDocumento) return null;
    const secoes: SecaoDanfse[] = [];
    // Metadados da nota podem aparecer antes dos painéis de pessoas.
    const inicio = html.search(/<h[1-6]\b[^>]*panel-title[^>]*>/i);
    const cabecalho = inicio > 0 ? campos(html.slice(0, inicio)) : new Map<string, string>();
    const meta = [...cabecalho.entries()].filter(([r]) =>
        /chave|n[úu]mero|n[º°o.]\s|compet[êe]ncia|emiss[ãa]o|situa[çc][ãa]o|finalidade|ambiente|s[ée]rie|DPS/i.test(r));
    if (meta.length) secoes.push({ titulo: 'Identificação da NFS-e', campos: meta.map(([rotulo, valor]) => ({ rotulo, valor })) });
    for (const [titulo, corpo] of blocos) {
        if (!/nota|nfs.?e|dps|emitente|prestador|fornecedor|tomador|adquirente|destinat[áa]rio|intermedi[áa]rio|servi[çc]o|tribut|iss|ibs|cbs|valor|reten|informa[çc]|observa|apura|identifica|dados gerais|total|compet[êe]ncia/i.test(titulo)) continue;
        const itens = [...campos(corpo).entries()].map(([rotulo, valor]) => ({ rotulo, valor }));
        if (itens.length) secoes.push({ titulo, campos: itens });
    }
    if (secoes.length > 50 || secoes.some(s => s.campos.length > 150 ||
        s.titulo.length > 250 || s.campos.some(c => c.rotulo.length > 250 || c.valor.length > 20000))) return null;
    return { emitenteDocumento, secoes };
}
