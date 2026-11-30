// Uma lista da árvore de atuação; a seleção mora em `mdc-acting-field`.
app.component('mdc-acting-list', {
    template: $TEMPLATES['mdc-acting-list'],

    inject: ['acting'],

    props: {
        // A lista, como em ActingField: `n12` abaixo do item 12; `.t` e `.u` abaixo do texto e do "Não identificado".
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

    computed: {
        idPrefix() {
            return 'mdc-acting-' + this.acting.uid + '-' + this.at.replaceAll('.', '-');
        },

        last() {
            return this.level >= 4;
        },

        unidentified() {
            return this.acting.isUnidentified(this.at);
        },

        written() {
            return this.acting.textAt(this.at);
        },
    },
});
