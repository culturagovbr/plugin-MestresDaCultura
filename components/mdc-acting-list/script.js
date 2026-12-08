// Uma lista da árvore de atuação; a seleção mora em `mdc-acting-field`.
app.component('mdc-acting-list', {
    template: $TEMPLATES['mdc-acting-list'],

    inject: ['acting'],

    props: {
        // A lista, como em ActingField: `n12` abaixo do item 12; `.t` abaixo do texto.
        at: {
            type: String,
            required: true,
        },
        // 2 Tipologia, 3 Subtipologia, 4 Atividade.
        level: {
            type: Number,
            required: true,
        },
        // O nome do que abriu a lista, no título.
        label: {
            type: String,
            required: true,
        },
        // Os itens da árvore nesta lista (`{id, name, children}`, como vem de `GET mdc/tree`).
        items: {
            type: Array,
            default: () => [],
        },
    },

    data() {
        return { helpOpen: false };
    },

    methods: {
        // Marcar "Outro (informar)" leva o foco ao campo.
        setOther(on) {
            this.acting.setOtherOpen(this.at, on);

            if (on) {
                this.$nextTick(() => this.$refs.other?.focus());
            }
        },
    },

    computed: {
        idPrefix() {
            return 'mdc-acting-' + this.acting.uid + '-' + this.at.replaceAll('.', '-');
        },

        last() {
            return this.level >= 4;
        },

        otherOpen() {
            return this.acting.isOtherOpen(this.at);
        },

        written() {
            return this.acting.textAt(this.at);
        },
    },
});
