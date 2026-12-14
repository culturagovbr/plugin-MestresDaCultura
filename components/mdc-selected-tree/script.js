app.component('mdc-selected-tree', {
    template: $TEMPLATES['mdc-selected-tree'],

    props: {
        // [{key, label, parent, plain, remove}]: `parent` é a chave do item de cima; `plain`, a linha solta fora dos
        // quadros; `remove`, o que o x faz.
        items: {
            type: Array,
            required: true,
        },
        empty: {
            type: String,
            default: '',
        },
        disabled: {
            type: Boolean,
            default: false,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-selected-tree');

        // substitui cada `%s` do texto pelo próximo argumento
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));

        return { text, format };
    },

    computed: {
        // Um quadro por item de cima, com os de baixo em ordem e o nível de cada um.
        boxes() {
            const keys = new Set(this.items.map(item => item.key));
            const childrenOf = {};

            for (const item of this.items) {
                const parent = item.parent !== null && item.parent !== undefined && keys.has(item.parent) ? item.parent : null;
                (childrenOf[parent] ??= []).push(item);
            }

            const rowsOf = (key, level) => (childrenOf[key] || []).flatMap(item => [{ item, level }, ...rowsOf(item.key, level + 1)]);

            return (childrenOf[null] || []).filter(item => !item.plain).map(root => ({ root, rows: rowsOf(root.key, 0) }));
        },

        plain() {
            return this.items.filter(item => item.plain);
        },
    },
});
