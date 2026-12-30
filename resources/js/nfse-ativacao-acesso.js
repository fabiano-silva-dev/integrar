document.addEventListener('alpine:init', () => {
    window.Alpine.data('nfseAtivacaoAcesso', () => ({
        etapa: null,
        segundos: 0,
        falha: false,
        cronometro: null,
        inicio: 0,
        removerHook: null,

        init() {
            this.removerHook = window.Livewire.hook('commit', ({ component, commit, fail }) => {
                if (component.id !== this.$wire.$id || !commit.calls.some(({ method }) =>
                    ['confirmarAtivacaoAcessoNfse', 'liberarAcessoNfseDoCadastro'].includes(method))) return;

                fail(() => this.registrarFalha());
            });
        },

        destroy() {
            clearInterval(this.cronometro);
            this.removerHook?.();
        },

        get tempoDecorrido() {
            const minutos = Math.floor(this.segundos / 60);
            return `${minutos}:${String(this.segundos % 60).padStart(2, '0')}`;
        },

        async ativar() {
            if (this.etapa) return;

            this.falha = false;
            this.inicio = performance.now();
            this.segundos = 0;
            this.cronometro = setInterval(() => this.atualizarTempo(), 1000);
            const acessoSalvo = this.$wire.acessoNfseCadastroSalvo;
            this.etapa = acessoSalvo ? 'sefin' : 'acesso';
            this.$nextTick(() => this.$refs.andamento?.focus());

            try {
                if (!acessoSalvo && await this.$wire.confirmarAtivacaoAcessoNfse() !== true) return;

                this.etapa = 'sefin';
                await this.$wire.liberarAcessoNfseDoCadastro();
            } catch {
                this.registrarFalha();
            } finally {
                this.encerrar();
            }
        },

        atualizarTempo() {
            this.segundos = Math.floor((performance.now() - this.inicio) / 1000);
        },

        registrarFalha() {
            this.falha = true;
            this.encerrar();
        },

        encerrar() {
            if (!this.etapa) return;

            clearInterval(this.cronometro);
            this.atualizarTempo();
            this.etapa = null;
            this.$nextTick(() => this.$refs.resumo?.focus());
        },
    }));
});
