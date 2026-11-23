// Mesmo limite de TreeMirror::OTHER_MAX_LENGTH, no servidor.
const MDC_CLASSIFICATION_OTHER_MAX_LENGTH = 255;

// Mesmo limite de FestivityClassificationField::MAX_TYPOLOGIES, no servidor.
const MDC_CLASSIFICATION_MAX_TYPOLOGIES = 2;

app.component('mdc-festivity-classification', {
    template: $TEMPLATES['mdc-festivity-classification'],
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
        const text = Utils.getTexts('mdc-festivity-classification');
        const uid = Vue.useId();

        // substitui cada `%s` do texto pelo próximo argumento
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));

        return { text, format, uid };
    },

    data() {
        const value = this.entity[this.prop] || {};
        const nodes = value.nodes || [];
        const segment = nodes.find(node => node.parent === null);

        return {
            tree: null,
            loading: true,
            failed: false,
            otherMaxLength: MDC_CLASSIFICATION_OTHER_MAX_LENGTH,

            // Até o envio, a árvore atual manda; depois dele, a resposta é o espelho gravado.
            sent: Number(this.entity.status || 0) !== 0,

            // id => entrada do espelho gravado ({id, parent, name})
            stored: Object.fromEntries(nodes.map(node => [node.id, node])),
            segment: segment?.id ?? null,
            typologies: nodes.filter(node => node.parent !== null).map(node => node.id),
            other: value.others?.[0]?.text || '',

            // segmento => {typologies, other}: o que estava marcado em cada um, só na tela
            kept: {},

            // nomes que saíram da lista, desmarcados ao abrir o rascunho
            removed: [],
            moved: [],
        };
    },

    computed: {
        segmentNode() {
            return this.tree?.find(node => node.id === this.segment) || null;
        },

        // Até duas, e a outra tipologia escrita conta como uma.
        isFull() {
            return this.typologies.length + (this.other ? 1 : 0) >= MDC_CLASSIFICATION_MAX_TYPOLOGIES;
        },

        // O "Selecionados" em árvore (mdc-selected-tree): o x desmarca (no segmento, desmarca tudo).
        selected() {
            if (this.segment === null) {
                return [];
            }

            return [
                { key: 's', label: this.nameOf(this.segment), parent: null, remove: () => this.clear() },
                ...this.typologies.map(id => ({ key: 't' + id, label: this.nameOf(id), parent: 's', remove: () => this.toggle(id) })),
                ...(this.other ? [{ key: 'o', label: this.format('outra etiqueta', this.other), parent: 's', remove: () => this.setOther('') }] : []),
            ];
        },
    },

    async created() {
        try {
            const url = Utils.createUrl('mdc', 'tree', { tree: $MAPAS.config.mdcFestivityClassification.tree });
            const response = await fetch(url, { headers: { Accept: 'application/json' } });

            if (!response.ok) {
                throw new Error(response.status);
            }

            this.tree = await response.json();

            if (!this.sent && this.dropRemovedFromTree()) {
                this.emit();
            }
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },

    methods: {
        // Rascunho segue a lista atual: o que saiu dela é desmarcado, com aviso; sem o segmento, sai tudo.
        dropRemovedFromTree() {
            if (this.segment === null) {
                return false;
            }

            if (!this.segmentNode) {
                this.removed = [
                    this.stored[this.segment]?.name,
                    ...this.typologies.map(id => this.stored[id]?.name),
                    this.other && this.format('outra etiqueta', this.other),
                ].filter(Boolean);
                this.segment = null;
                this.typologies = [];
                this.other = '';

                return true;
            }

            const current = this.segmentNode.children.map(node => node.id);
            const gone = this.typologies.filter(id => !current.includes(id));
            // A que segue na lista em outro segmento mudou de segmento; a outra saiu.
            const elsewhere = new Set(this.tree.flatMap(segment => segment.children.map(node => node.id)));

            this.moved = gone.filter(id => elsewhere.has(id)).map(id => this.stored[id]?.name).filter(Boolean);
            this.removed = gone.filter(id => !elsewhere.has(id)).map(id => this.stored[id]?.name).filter(Boolean);
            this.typologies = this.typologies.filter(id => current.includes(id));

            return gone.length > 0;
        },

        // Pelo rádio: guarda o que estava marcado no segmento anterior e devolve o do escolhido.
        chooseSegment(segment) {
            if (this.disabled) {
                return;
            }

            if (this.segment !== null) {
                this.kept[this.segment] = { typologies: this.typologies, other: this.other };
            }

            const kept = this.kept[segment.id] || { typologies: [], other: '' };
            this.segment = segment.id;
            this.typologies = kept.typologies;
            this.other = kept.other;
            this.emit();
            this.$nextTick(() => this.$refs['segment-' + segment.id]?.[0]?.focus());
        },

        // Pelo x do segmento: desmarca de vez, inclusive o guardado.
        clear() {
            if (this.disabled) {
                return;
            }

            delete this.kept[this.segment];
            this.segment = null;
            this.typologies = [];
            this.other = '';
            this.emit();
        },

        toggle(id) {
            if (this.disabled) {
                return;
            }

            if (this.typologies.includes(id)) {
                this.typologies = this.typologies.filter(item => item !== id);
            } else if (!this.isFull) {
                this.typologies = [...this.typologies, id];
            }

            this.emit();
        },

        setOther(value) {
            if (this.disabled) {
                return;
            }

            this.other = value.trim().slice(0, this.otherMaxLength);
            this.emit();
        },

        // Nome da árvore atual; depois do envio, ou fora dela, do espelho gravado.
        nameOf(id) {
            const current = id === this.segment ? this.segmentNode : this.segmentNode?.children.find(node => node.id === id);

            if ((this.sent && this.stored[id]) || !current) {
                return this.stored[id]?.name;
            }

            return current.name;
        },

        emit() {
            if (this.segment === null) {
                this.$emit('change', null);
                return;
            }

            const nodes = [
                { id: this.segment, parent: null, name: this.nameOf(this.segment) },
                ...this.typologies.map(id => ({ id, parent: this.segment, name: this.nameOf(id) })),
            ];

            this.$emit('change', { nodes, others: this.other ? [{ parent: this.segment, text: this.other }] : [] });
        },
    },
});
