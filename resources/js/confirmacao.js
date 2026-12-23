/**
 * Confirmação de ações com o modal do sistema, no lugar do confirm() do navegador.
 *
 * - Todo wire:confirm abre o modal <x-confirmacao-acao> e, após confirmar,
 *   mostra o processamento até a resposta do servidor.
 * - Fora do Livewire: `if (await window.confirmarAcao({ mensagem: '...' })) { ... }`.
 *
 * Atributos opcionais no elemento com wire:confirm:
 *   data-confirm-titulo, data-confirm-rotulo, data-confirm-perigo
 */

const PALAVRAS_DE_PERIGO = /\b(excluir|exclus[aã]o|cancelar|cancelamento|descartar|remover|apagar|encerrar|desfazer|revogar)\b/i;

export function confirmarAcao(opcoes = {}) {
    return new Promise((resolve) => {
        window.dispatchEvent(new CustomEvent('ie-confirmacao:abrir', { detail: { ...opcoes, resolve } }));
    });
}

window.confirmarAcao = confirmarAcao;

function textoLimpo(el) {
    return (el?.textContent || '').replace(/\s+/g, ' ').trim();
}

function opcoesDoElemento(el, mensagem) {
    const botao = el.tagName === 'FORM' ? el.querySelector('[type="submit"]') : el;
    const dados = { ...(botao?.dataset || {}), ...el.dataset };
    const classes = `${el.className || ''} ${botao?.className || ''}`;
    const texto = textoLimpo(botao);
    const perigo = dados.confirmPerigo !== undefined
        || /danger|red-/.test(classes)
        || PALAVRAS_DE_PERIGO.test(texto);

    return {
        mensagem,
        perigo,
        rotulo: dados.confirmRotulo || (texto && texto.length <= 40 ? texto : 'Confirmar'),
        titulo: dados.confirmTitulo || (perigo ? 'Confirme esta ação' : 'Confirme para continuar'),
    };
}

function concluir() {
    window.dispatchEvent(new CustomEvent('ie-confirmacao:concluir'));
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('confirmacaoAcao', () => ({
        aberto: false,
        processando: false,
        titulo: '',
        mensagem: '',
        rotulo: 'Confirmar',
        perigo: false,
        aguardar: false,
        resolver: null,

        abrir(detalhe) {
            this.resolver?.(false);
            this.titulo = detalhe.titulo || 'Confirme para continuar';
            this.mensagem = detalhe.mensagem || 'Deseja continuar?';
            this.rotulo = detalhe.rotulo || 'Confirmar';
            this.perigo = !!detalhe.perigo;
            this.aguardar = !!detalhe.aguardar;
            this.resolver = detalhe.resolve;
            this.processando = false;
            this.aberto = true;
            this.$nextTick(() => (this.perigo ? this.$refs.cancelar : this.$refs.confirmar)?.focus());
        },

        cancelar() {
            if (!this.aberto || this.processando) return;
            this.aberto = false;
            const resolver = this.resolver;
            this.resolver = null;
            resolver?.(false);
        },

        confirmar() {
            if (this.processando) return;
            const resolver = this.resolver;
            this.resolver = null;
            if (this.aguardar) {
                this.processando = true;
            } else {
                this.aberto = false;
            }
            resolver?.(true);
        },

        concluir() {
            this.processando = false;
            this.aberto = false;
        },
    }));
});

function registrarNoLivewire() {
    const Livewire = window.Livewire;
    let pendente = null;

    // Roda depois da diretiva nativa e substitui o confirm() do navegador.
    Livewire.hook('directive.init', ({ el, directive }) => {
        if (directive.value !== 'confirm') return;
        const mensagem = (directive.expression || 'Deseja continuar?').replaceAll('\\n', '\n');

        el.__livewire_confirm = (acao, impedir) => {
            impedir();
            const componente = el.closest('[wire\\:id]')?.getAttribute('wire:id');
            confirmarAcao({ ...opcoesDoElemento(el, mensagem), aguardar: true }).then((confirmado) => {
                if (!confirmado) return;
                const atual = { componente, ligado: false };
                pendente = atual;
                acao();
                // Se a ação não gerar requisição, não deixa o modal preso.
                setTimeout(() => {
                    if (pendente === atual && !atual.ligado) {
                        pendente = null;
                        concluir();
                    }
                }, 5000);
            });
        };
    });

    Livewire.hook('commit', ({ component, succeed, fail }) => {
        if (!pendente || pendente.ligado || pendente.componente !== component.id) return;
        pendente.ligado = true;
        pendente = null;
        succeed(() => queueMicrotask(concluir));
        fail(() => concluir());
    });
}

if (window.Livewire?.hook) {
    registrarNoLivewire();
} else {
    document.addEventListener('livewire:init', registrarNoLivewire, { once: true });
}
