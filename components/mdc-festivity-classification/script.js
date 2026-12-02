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
        const others = value.others || [];
        const segment = nodes.find(node => node.parent === null);
        const typologies = nodes.filter(node => segment && node.parent === segment.id).map(node => node.id);
        const below = {};

        // Abaixo de cada tipologia: as subtipologias marcadas, o texto e o "Não identificado".
        for (const id of typologies) {
            below[id] = {
                ids: nodes.filter(node => node.parent === id).map(node => node.id),
                text: others.find(other => other.parent === id)?.text || '',
                unidentified: (value.more || []).some(entry => entry.at === 'n' + id && entry.unidentified),
            };
        }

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
            typologies,
            other: others.find(other => segment && other.parent === segment.id)?.text || '',
            below,

            // tipologia => explicação aberta
            helpOpen: {},

            // segmento => {typologies, other, below}: o que estava marcado em cada um, só na tela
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

            const below = this.typologies.flatMap(typology => {
                const choice = this.choiceOf(typology);

                return [
                    ...choice.ids.map(id => ({ key: 'b' + id, label: this.nameOf(id), parent: 't' + typology, remove: () => this.toggleBelow(typology, id) })),
                    ...(choice.text ? [{ key: 'bt' + typology, label: this.format('outra subtipologia etiqueta', choice.text), parent: 't' + typology, remove: () => this.setBelowText(typology, '') }] : []),
                    ...(choice.unidentified ? [{ key: 'bu' + typology, label: this.text('nao identificado'), parent: 't' + typology, remove: () => this.setUnidentified(typology, false) }] : []),
                ];
            });

            return [
                { key: 's', label: this.nameOf(this.segment), parent: null, remove: () => this.clear() },
                ...this.typologies.map(id => ({ key: 't' + id, label: this.nameOf(id), parent: 's', remove: () => this.toggle(id) })),
                ...(this.other ? [{ key: 'o', label: this.format('outra etiqueta', this.other), parent: 's', remove: () => this.setOther('') }] : []),
                ...below,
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
            // A que segue na lista em outro lugar mudou de lugar; a outra saiu.
            const elsewhere = new Set(this.tree.flatMap(segment => segment.children.flatMap(node => [node.id, ...(node.children || []).map(child => child.id)])));
            const goneBelow = [];

            for (const typology of this.typologies.filter(id => current.includes(id))) {
                const children = (this.childrenOf(typology)).map(node => node.id);
                const choice = this.belowOf(typology);

                goneBelow.push(...choice.ids.filter(id => !children.includes(id)));
                choice.ids = choice.ids.filter(id => children.includes(id));
            }

            this.moved = [...gone, ...goneBelow].filter(id => elsewhere.has(id)).map(id => this.stored[id]?.name).filter(Boolean);
            this.removed = [...gone, ...goneBelow].filter(id => !elsewhere.has(id)).map(id => this.stored[id]?.name).filter(Boolean);
            gone.forEach(id => delete this.below[id]);
            this.typologies = this.typologies.filter(id => current.includes(id));

            return gone.length + goneBelow.length > 0;
        },

        // Pelo rádio: guarda o que estava marcado no segmento anterior e devolve o do escolhido.
        chooseSegment(segment) {
            if (this.disabled) {
                return;
            }

            if (this.segment !== null) {
                this.kept[this.segment] = { typologies: this.typologies, other: this.other, below: this.below };
            }

            const kept = this.kept[segment.id] || { typologies: [], other: '', below: {} };
            this.segment = segment.id;
            this.typologies = kept.typologies;
            this.other = kept.other;
            this.below = kept.below;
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
            this.below = {};
            this.emit();
        },

        toggle(id) {
            if (this.disabled) {
                return;
            }

            if (this.typologies.includes(id)) {
                this.typologies = this.typologies.filter(item => item !== id);
                delete this.below[id];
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

        // As subtipologias ativas da tipologia, pela árvore atual.
        childrenOf(typology) {
            return this.segmentNode?.children.find(node => node.id === typology)?.children || [];
        },

        // O que está marcado abaixo da tipologia, só para ler.
        choiceOf(typology) {
            return this.below[typology] || { ids: [], text: '', unidentified: false };
        },

        // O que está marcado abaixo da tipologia; cria a entrada vazia na primeira vez.
        belowOf(typology) {
            this.below[typology] ??= { ids: [], text: '', unidentified: false };

            return this.below[typology];
        },

        // Subtipologia marcada tira o "Não identificado" da tipologia.
        toggleBelow(typology, id) {
            if (this.disabled) {
                return;
            }

            const choice = this.belowOf(typology);
            choice.ids = choice.ids.includes(id) ? choice.ids.filter(item => item !== id) : [...choice.ids, id];
            choice.unidentified = choice.ids.length ? false : choice.unidentified;
            this.emit();
        },

        setBelowText(typology, value) {
            if (this.disabled) {
                return;
            }

            const choice = this.belowOf(typology);
            choice.text = value.trim().slice(0, this.otherMaxLength);
            choice.unidentified = choice.text ? false : choice.unidentified;
            this.emit();
        },

        // "Não identificado" fica sozinho: desmarca as subtipologias e apaga o texto da tipologia.
        setUnidentified(typology, on) {
            if (this.disabled) {
                return;
            }

            const choice = this.belowOf(typology);
            choice.unidentified = on;

            if (on) {
                choice.ids = [];
                choice.text = '';
            }

            this.emit();
        },

        // Nome da árvore atual; depois do envio, ou fora dela, do espelho gravado.
        nameOf(id) {
            const children = this.segmentNode?.children || [];
            const current = id === this.segment ? this.segmentNode : children.find(node => node.id === id) || children.flatMap(node => node.children || []).find(node => node.id === id);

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

            const below = this.typologies.map(typology => [typology, this.choiceOf(typology)]);
            const nodes = [
                { id: this.segment, parent: null, name: this.nameOf(this.segment) },
                ...this.typologies.map(id => ({ id, parent: this.segment, name: this.nameOf(id) })),
                ...below.flatMap(([typology, choice]) => choice.ids.map(id => ({ id, parent: typology, name: this.nameOf(id) }))),
            ];
            const others = [
                ...(this.other ? [{ parent: this.segment, text: this.other }] : []),
                ...below.filter(([, choice]) => choice.text).map(([typology, choice]) => ({ parent: typology, text: choice.text })),
            ];
            const more = below.filter(([, choice]) => choice.unidentified).map(([typology]) => ({ at: 'n' + typology, unidentified: true }));

            this.$emit('change', more.length ? { nodes, others, more } : { nodes, others });
        },
    },
});
