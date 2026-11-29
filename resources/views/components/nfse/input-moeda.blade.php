@php
    $gravado = data_get($__livewire, (string) $attributes->wire('model'));
    $inicial = '';
    if ($gravado !== null && $gravado !== '') {
        $numero = str_contains((string) $gravado, ',')
            ? (float) str_replace(',', '.', str_replace('.', '', (string) $gravado))
            : (float) $gravado;
        if (round($numero, 2) !== 0.0) {
            $inicial = number_format($numero, 2, ',', '.');
        }
    }
@endphp
<div
    x-data="{
        canonico: @entangle($attributes->wire('model')),
        texto: @js($inicial),
        sincronizar(valor) {
            const formatado = window.NfseMoeda.texto(valor)
            if (formatado !== this.texto) this.texto = formatado
        },
        init() {
            this.sincronizar(this.canonico)
            this.$watch('canonico', (valor) => {
                if (document.activeElement === this.$refs.campo) return
                this.sincronizar(valor)
            })
        },
        aoDigitar(evento) {
            const texto = window.NfseMoeda.mascara(this.texto, evento.target.value)
            this.texto = texto
            evento.target.value = texto
            this.canonico = window.NfseMoeda.canonico(texto)
            const campo = evento.target
            requestAnimationFrame(() => {
                if (document.activeElement === campo) campo.setSelectionRange(texto.length, texto.length)
            })
        },
    }"
>
    <input
        x-ref="campo"
        type="text"
        inputmode="decimal"
        autocomplete="off"
        spellcheck="false"
        :value="texto"
        @input="aoDigitar($event)"
        {{ $attributes->whereDoesntStartWith('wire:model')->merge(['class' => 'w-full rounded-md border-gray-300']) }}
    >
</div>
