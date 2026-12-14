// Mesmo limite de FestivityChoiceListField::OTHER_MAX_LENGTH, no servidor.
const MDC_CHECKLIST_OTHER_MAX_LENGTH = 255;

app.component('mdc-festivity-checklist', {
    template: $TEMPLATES['mdc-festivity-checklist'],
    emits: ['change'],

    props: {
        entity: {
            type: Entity,
            required: true,
        },
        prop: {
            type: String,
            required: true,
        },
        // A lista: 'accessibility' ou 'shelter'.
        list: {
            type: String,
            required: true,
        },
        disabled: {
            type: Boolean,
            default: false,
        },
        // O rótulo do `entity-field`, que nomeia o grupo.
        fieldLabel: {
            type: String,
            default: '',
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-festivity-checklist');
        const uid = Vue.useId();

        // substitui cada `%s` do texto pelo próximo argumento
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));

        return { text, format, uid };
    },

    data() {
        const value = this.entity[this.prop] || {};
        const groups = $MAPAS.config.mdcFestivityChecklist[this.list] || [];
        const items = value.items || [];

        return {
            groups,
            items,
            other: value.other || '',
            otherMaxLength: MDC_CHECKLIST_OTHER_MAX_LENGTH,

            // Os grupos abertos, para o aria-expanded do título: nascem abertos os que já têm item marcado.
            opened: new Set(groups.filter(group => group.label && group.items.some(item => items.includes(item))).map(group => group.label)),
        };
    },

    computed: {
        // O "Selecionados" em árvore (mdc-selected-tree): o x desmarca.
        selected() {
            const selected = [];

            // Os marcados de cada grupo com nome embaixo dele; os de grupo sem nome, em linhas à parte.
            this.groups.forEach((group, index) => {
                const chosen = group.items.filter(item => this.items.includes(item));

                if (chosen.length && group.label) {
                    selected.push({ key: 'g' + index, label: group.label, parent: null });
                }

                for (const item of chosen) {
                    selected.push({ key: 'i' + item, label: item, parent: group.label ? 'g' + index : null, plain: !group.label, remove: () => this.toggle(item) });
                }
            });

            for (const item of this.items.filter(item => !this.groups.some(group => group.items.includes(item)))) {
                selected.push({ key: 'i' + item, label: item, parent: null, plain: true, remove: () => this.toggle(item) });
            }

            if (this.other) {
                selected.push({ key: 'o', label: this.format('outro etiqueta', this.other), parent: null, plain: true, remove: () => this.setOther('') });
            }

            return selected;
        },
    },

    methods: {
        countIn(group) {
            return group.items.filter(item => this.items.includes(item)).length;
        },

        toggle(item) {
            if (this.disabled) {
                return;
            }

            this.items = this.items.includes(item) ? this.items.filter(chosen => chosen !== item) : [...this.items, item];
            this.emit();
        },

        setOther(value) {
            if (this.disabled) {
                return;
            }

            this.other = value.trim().slice(0, this.otherMaxLength);
            this.emit();
        },

        emit() {
            this.$emit('change', this.items.length || this.other ? { items: this.items, other: this.other } : null);
        },
    },
});
