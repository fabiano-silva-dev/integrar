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
    const partes = html.split(/<h3\b[^>]*panel-title[^>]*>/i).slice(1);
    for (const parte of partes) {
        const fim = parte.search(/<\/h3>/i);
        if (fim < 0) continue;
        const titulo = texto(parte.slice(0, fim));
        if (titulo) mapa.set(titulo, parte.slice(fim));
    }
    return mapa;
}

function campos(corpo: string): Map<string, string> {
    const mapa = new Map<string, string>();
    const re =
        /<label\b[^>]*>\s*<span[^>]*>([\s\S]*?)<\/span>\s*<\/label>\s*<span\b[^>]*form-control-static[^>]*>([\s\S]*?)<\/span>/gi;
    for (const item of corpo.matchAll(re)) {
        const rotulo = texto(item[1] ?? '');
        const valor = texto(item[2] ?? '');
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
    if (!/^\d{50}$/.test(chave) || html.length === 0 || html.length > 2_000_000 || !html.includes(chave)) {
        return null;
    }
    const blocos = paineis(html);
    const emitente = campos(blocos.get('Emitente') ?? '');
    const tomador = campos(blocos.get('Tomador') ?? '');
    const emitenteDocumento = documento(emitente, ['CNPJ', 'CPF', 'CPF/CNPJ']);
    const tomadorDocumento = documento(tomador, ['CPF', 'CNPJ', 'CPF/CNPJ']);
    const endereco =
        [...tomador.entries()].find(([rotulo]) => rotulo.startsWith('Endereço'))?.[1]?.slice(0, 500) ?? '';
    if (!emitenteDocumento || !tomadorDocumento || !endereco) return null;
    return { emitenteDocumento, tomadorDocumento, endereco };
}
