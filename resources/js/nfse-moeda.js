// Máscara dos inputs monetários do Eficere (digitação de pedidos/títulos):
// cada dígito entra pela direita. "1" → "0,01"; "1000" → "10,00".
(function (root) {
    function parseNumero(value) {
        if (value == null || value === '') return 0
        if (typeof value === 'number') return Number.isFinite(value) ? value : 0
        const texto = String(value).trim()
        if (!texto) return 0
        const limpo = texto.replace(/[^\d,.-]/g, '')
        const milhar = /^-?\d{1,3}(\.\d{3})+$/.test(limpo)
        const normalizado = limpo.includes(',') || milhar
            ? limpo.replace(/\./g, '').replace(',', '.')
            : limpo
        const n = Number.parseFloat(normalizado)
        return Number.isFinite(n) ? n : 0
    }

    function formatarDigitos(digits) {
        const padded = digits.padStart(3, '0')
        const decimal = padded.slice(-2)
        let inteiro = padded.slice(0, -2).replace(/^0+(?=\d)/, '') || '0'
        inteiro = inteiro.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
        return inteiro + ',' + decimal
    }

    function mascara(anterior, bruto) {
        const cruAnterior = String(anterior || '').replace(/\D/g, '')
        const cruNovo = String(bruto || '').replace(/\D/g, '')
        let digits
        if (cruNovo.length < cruAnterior.length && cruAnterior.startsWith(cruNovo)) {
            const removidos = cruAnterior.length - cruNovo.length
            digits = cruAnterior.slice(0, cruAnterior.length - removidos).replace(/^0+/, '')
        } else {
            digits = cruNovo.replace(/^0+/, '')
        }
        if (digits.length > 13) digits = digits.slice(0, 13)
        if (!digits) return ''
        return formatarDigitos(digits)
    }

    function centavos(valor) {
        const n = parseNumero(valor)
        if (!Number.isFinite(n) || n === 0) return 0
        return Math.round(Math.abs(n) * 100)
    }

    function texto(valor) {
        if (valor == null || valor === '') return ''
        const total = centavos(valor)
        if (total === 0) return ''
        return formatarDigitos(String(total))
    }

    function canonico(valor) {
        if (valor == null || valor === '') return ''
        const total = centavos(valor)
        if (total === 0) return ''
        const decimal = String(total % 100).padStart(2, '0')
        return Math.floor(total / 100) + '.' + decimal
    }

    root.NfseMoeda = { mascara: mascara, texto: texto, canonico: canonico, parseNumero: parseNumero }
})(typeof globalThis !== 'undefined' ? globalThis : window)
