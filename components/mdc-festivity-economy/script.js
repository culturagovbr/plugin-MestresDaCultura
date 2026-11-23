// Mesmo limite de TreeMirror::OTHER_MAX_LENGTH, no servidor.
const MDC_ECONOMY_OTHER_MAX_LENGTH = 255;

app.component('mdc-festivity-economy', {
    template: $TEMPLATES['mdc-festivity-economy'],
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
        const text = Utils.getTexts('mdc-festivity-economy');
        const uid = Vue.useId();

        // substitui cada `%s` do texto pelo próximo argumento
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));

        return { text, format, uid };
    },

    data() {
        const value = this.entity[this.prop] || {};
        const nodes = value.nodes || [];

        return {
            tree: null,
            loading: true,
            failed: false,
            otherMaxLength: MDC_ECONOMY_OTHER_MAX_LENGTH,

            // Até o envio, a árvore atual manda; depois dele, a resposta é o espelho gravado.
            sent: Number(this.entity.status || 0) !== 0,

            // id => entrada do espelho gravado ({id, parent, name})
            stored: Object.fromEntries(nodes.map(node => [node.id, node])),
            activities: nodes.filter(node => node.parent !== null).map(node => node.id),
            other: value.others?.[0]?.text || '',

            // atividade => segmento, e id => nome, da árvore atual
            segmentOf: {},
            nameOfId: {},

            // nomes que saíram da lista, desmarcados ao abrir o rascunho
            removed: [],
            moved: [],

            // os segmentos abertos, para o aria-expanded do título
            opened: new Set(),
        };
    },

    computed: {
        // O "Selecionados" em árvore (mdc-selected-tree), na ordem da árvore; depois a outra atividade.
        selected() {
            const selected = [];

            // Cada segmento uma vez, com as atividades dele embaixo.
            for (const id of this.orderedActivities()) {
                const segment = this.parentOf(id);

                if (!selected.some(item => item.key === 's' + segment)) {
                    selected.push({ key: 's' + segment, label: this.nameOf(segment), parent: null });
                }

                selected.push({ key: 'a' + id, label: this.nameOf(id), parent: 's' + segment, remove: () => this.toggle(id) });
            }

            if (this.other) {
                selected.push({ key: 'o', label: this.format('outra etiqueta', this.other), parent: null, plain: true, remove: () => this.setOther('') });
            }

            return selected;
        },
    },

    async created() {
        try {
            const url = Utils.createUrl('mdc', 'tree', { tree: $MAPAS.config.mdcFestivityEconomy.tree });
            const response = await fetch(url, { headers: { Accept: 'application/json' } });

            if (!response.ok) {
                throw new Error(response.status);
            }

            this.indexTree(await response.json());
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },

    methods: {
        indexTree(tree) {
            for (const segment of tree) {
                this.nameOfId[segment.id] = segment.name;

                for (const activity of segment.children) {
                    this.segmentOf[activity.id] = segment.id;
                    this.nameOfId[activity.id] = activity.name;
                }
            }

            this.tree = tree;
            this.opened = new Set(tree.filter(segment => this.countIn(segment) > 0).map(segment => segment.id));

            if (!this.sent) {
                const dropped = this.dropRemovedFromTree();
                const moved = this.followMovedInTree();

                if (dropped || moved) {
                    this.emit();
                }
            }
        },

        // Rascunho segue a lista atual: a atividade que saiu dela é desmarcada, com aviso.
        dropRemovedFromTree() {
            const gone = this.activities.filter(id => !(id in this.segmentOf));

            this.removed = gone.map(id => this.stored[id]?.name).filter(Boolean);
            this.activities = this.activities.filter(id => id in this.segmentOf);

            return gone.length > 0;
        },

        // Rascunho segue a lista atual: a atividade que mudou de segmento entra no segmento novo, com aviso.
        followMovedInTree() {
            const moved = this.activities.filter(id => this.stored[id] && this.stored[id].parent !== this.segmentOf[id]);

            this.moved = moved.map(id => this.nameOfId[id]).filter(Boolean);

            return moved.length > 0;
        },

        isChecked(id) {
            return this.activities.includes(id);
        },

        countIn(segment) {
            return segment.children.filter(activity => this.isChecked(activity.id)).length;
        },

        toggle(id) {
            if (this.disabled) {
                return;
            }

            this.activities = this.isChecked(id) ? this.activities.filter(item => item !== id) : [...this.activities, id];
            this.emit();
        },

        setOther(value) {
            if (this.disabled) {
                return;
            }

            this.other = value.trim().slice(0, this.otherMaxLength);
            this.emit();
        },

        // Pai e nome da árvore atual; depois do envio, ou fora dela, do espelho gravado.
        parentOf(id) {
            if ((this.sent && this.stored[id]) || !(id in this.segmentOf)) {
                return this.stored[id]?.parent ?? null;
            }

            return this.segmentOf[id];
        },

        nameOf(id) {
            if ((this.sent && this.stored[id]) || !(id in this.nameOfId)) {
                return this.stored[id]?.name;
            }

            return this.nameOfId[id];
        },

        // As atividades na ordem da árvore; o que a árvore atual não alcança vem depois, na ordem gravada.
        orderedActivities() {
            const ordered = (this.tree || []).flatMap(segment => segment.children.map(activity => activity.id)).filter(id => this.isChecked(id));

            return [...ordered, ...this.activities.filter(id => !ordered.includes(id))];
        },

        // Cada segmento entra uma vez, seguido das suas atividades.
        emit() {
            const nodes = [];

            for (const id of this.orderedActivities()) {
                const segment = this.parentOf(id);

                if (!nodes.some(node => node.id === segment)) {
                    nodes.push({ id: segment, parent: null, name: this.nameOf(segment) });
                }

                nodes.push({ id, parent: segment, name: this.nameOf(id) });
            }

            const others = this.other ? [{ parent: null, text: this.other }] : [];

            this.$emit('change', nodes.length || others.length ? { nodes, others } : null);
        },
    },
});
