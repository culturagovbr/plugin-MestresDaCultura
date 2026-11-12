app.component('mdc-my-festivities', {
    template: $TEMPLATES['mdc-my-festivities'],

    props: {
        // Sem a prop, a lista de "Meus festejos" que o servidor entrega.
        festivities: {
            type: Array,
            default: () => $MAPAS.config.mdcMyFestivities?.festivities ?? [],
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-my-festivities');
        return { text };
    },

    methods: {
        // A situação na moderação e, devolvido, quantos campos corrigir.
        statusOf(festivity) {
            return festivity.pending > 0 ? `${festivity.situation} · ${this.text('a corrigir').replace('%s', festivity.pending)}` : festivity.situation;
        },

        updatedOf(festivity) {
            return festivity.updated ? `${this.text('última edição em')} ${new McDate(festivity.updated).date('2-digit year')}` : '';
        },
    },
});
