// Mesmo limite de ActingField::OTHER_MAX_LENGTH, no servidor.
const MDC_ACTING_OTHER_MAX_LENGTH = 255;

// Mesmo nível de ActingField::UNIDENTIFIED_FROM_LEVEL, no servidor.
const MDC_ACTING_UNIDENTIFIED_FROM_LEVEL = 2;

// Mesmo nível de ActingField::LAST_LEVEL, no servidor.
const MDC_ACTING_LAST_LEVEL = 4;

app.component('mdc-acting-field', {
    template: $TEMPLATES['mdc-acting-field'],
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
        const text = Utils.getTexts('mdc-acting-field');
        const uid = Vue.useId();

        // substitui cada `%s` do texto pelo próximo argumento
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));

        return { text, format, uid };
    },

    // A lista de cada nível lê e altera a seleção por aqui, sem repassar props nível a nível.
    provide() {
        return { acting: this };
    },

    data() {
        const value = this.entity[this.prop] || {};
        const nodes = value.nodes || [];

        return {
            tree: null,
            loading: true,
            failed: false,
            otherMaxLength: MDC_ACTING_OTHER_MAX_LENGTH,
            unidentifiedFrom: MDC_ACTING_UNIDENTIFIED_FROM_LEVEL,

            // Até o envio, a árvore atual manda; depois dele, a resposta é o espelho gravado.
            sent: Number(this.entity.status || 0) !== 0,

            // id => nó, e id => id do pai, da árvore atual; montados quando ela chega
            nodeOf: {},
            parentOf: {},

            // id => entrada do espelho gravado ({id, parent, name})
            stored: Object.fromEntries(nodes.map(node => [node.id, node])),
            checked: new Set(nodes.map(node => node.id)),
            // id do pai (ou 'null', para o geral) => texto
            others: Object.fromEntries((value.others || []).map(o => [String(o.parent), o.text])),
            // lista (`at`, como em ActingField) => {text} ou {unidentified: true}
            more: Object.fromEntries((value.more || []).map(entry => [
                entry.at, entry.unidentified ? { unidentified: true } : { text: entry.text },
            ])),

            // lista (`at`) => true, com a caixa "Outro (informar)" marcada
            otherOpen: {},

            // nomes que saíram da lista, desmarcados ao abrir o rascunho
            removed: [],
            // o que só a regra antiga aceitava, tirado ao abrir o campo editável
            outdated: [],
            // o que saiu porque um item mudou de lugar na lista, ao abrir o rascunho
            adjusted: [],
        };
    },

    computed: {
        // O "Selecionados" em árvore (mdc-selected-tree), na ordem da árvore, com cada "Outro" no seu ramo.
        selected() {
            const parentKey = id => (this.parentFor(id) === null ? null : 'n' + this.parentFor(id));
            const selected = this.orderedChecked().map(id => ({
                key: 'n' + id,
                label: this.nameOf(id),
                parent: parentKey(id),
                remove: () => this.uncheck(id),
            }));

            // O "Outro" no ramo onde foi escrito; o geral, numa linha à parte.
            for (const [parent, value] of Object.entries(this.others)) {
                selected.push({
                    key: 'o' + parent,
                    label: this.format('outro etiqueta', value),
                    parent: parent === 'null' ? null : 'n' + parent,
                    plain: parent === 'null',
                    remove: () => (parent === 'null' ? this.removeGeneral() : this.setOtherOpen('n' + parent, false)),
                });
            }

            // Os "Não identificado" e os textos abaixo de texto, cada um debaixo do que abriu a sua lista.
            for (const [at, entry] of Object.entries(this.more)) {
                selected.push({
                    key: 'm' + at,
                    label: entry.unidentified ? this.text('nao identificado') : this.format('outro etiqueta', entry.text),
                    parent: this.selectedParentOf(at),
                    remove: () => (entry.unidentified ? this.setUnidentified(at, false) : this.setOtherOpen(at, false)),
                });
            }

            return selected;
        },
    },

    async created() {
        try {
            const response = await fetch(Utils.createUrl('mdc', 'tree'), { headers: { Accept: 'application/json' } });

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
            const visit = (nodes, parent) => {
                for (const node of nodes) {
                    this.nodeOf[node.id] = node;
                    this.parentOf[node.id] = parent;
                    visit(node.children, node.id);
                }
            };

            visit(tree, null);
            this.tree = tree;

            const revised = !this.disabled && this.dropOutdated();

            if (this.sent) {
                revised && this.emit();
                return;
            }

            const dropped = this.dropRemovedFromTree();
            const completed = this.addMovedAncestors();
            const adjusted = this.dropAfterMoves();

            if (revised || dropped || completed || adjusted) {
                this.emit();
            }
        },

        // Rascunho com item que mudou de lugar: sai, com aviso, o pai antigo que só estava marcado por ele e o
        // "Não identificado" ou texto que passaria do último nível.
        dropAfterMoves() {
            const leaving = new Set();
            const hasBelow = id => [...this.checked].some(other => !leaving.has(other) && this.parentFor(other) === id)
                || this.others[String(id)] !== undefined
                || Object.keys(this.more).some(at => this.rootOf(at) === id);
            const movedAway = (child, id) => leaving.has(child.id) || (this.checked.has(child.id) && this.parentFor(child.id) !== id);

            for (let changed = true; changed;) {
                changed = false;

                for (const id of this.checked) {
                    const children = Object.values(this.stored).filter(node => node.parent === id);

                    if (!leaving.has(id) && children.length && !hasBelow(id) && children.every(child => movedAway(child, id))) {
                        leaving.add(id);
                        changed = true;
                    }
                }
            }

            const adjusted = [...leaving].map(id => this.nameOf(id));
            leaving.forEach(id => this.checked.delete(id));

            const depthOf = id => this.ancestorsOf(id).length + 1;

            for (const at of Object.keys(this.more)) {
                if (at in this.more && depthOf(this.rootOf(at)) + at.split('.').length > MDC_ACTING_LAST_LEVEL) {
                    adjusted.push(this.more[at].unidentified ? this.text('nao identificado') : this.format('outro etiqueta', this.more[at].text));
                    this.clearBelow(at);
                }
            }

            for (const [parent, text] of Object.entries(this.others)) {
                if (parent !== 'null' && depthOf(Number(parent)) >= MDC_ACTING_LAST_LEVEL) {
                    adjusted.push(this.format('outro etiqueta', text));
                    delete this.others[parent];
                    this.clearBelow('n' + parent + '.t');
                }
            }

            this.adjusted = adjusted;

            return adjusted.length > 0;
        },

        // Campo editável segue a regra nova: sai o que estava abaixo de "Não identificado" e o "Não identificado"
        // abaixo de texto, com aviso.
        dropOutdated() {
            const outdated = Object.keys(this.more).filter(at => {
                const marks = at.split('.').slice(1);

                return marks.includes('u') || (this.more[at].unidentified && marks.includes('t'));
            });

            this.outdated = outdated
                .map(at => (this.more[at].unidentified ? this.text('nao identificado') : this.format('outro etiqueta', this.more[at].text)));
            outdated.forEach(at => this.clearBelow(at));

            return outdated.length > 0;
        },

        // Rascunho segue a lista atual: o que saiu dela (com o que estava abaixo) é desmarcado, com aviso.
        dropRemovedFromTree() {
            const gone = [...this.checked].filter(id => !(id in this.nodeOf));
            const goneOthers = Object.keys(this.others).filter(parent => parent !== 'null' && !(parent in this.nodeOf));
            const goneMore = Object.keys(this.more).filter(at => !(this.rootOf(at) in this.nodeOf));

            this.removed = [
                ...gone.map(id => this.stored[id].name),
                ...goneOthers.map(parent => this.format('outro etiqueta', this.others[parent])),
                ...goneMore.filter(at => this.more[at].text).map(at => this.format('outro etiqueta', this.more[at].text)),
            ];

            gone.forEach(id => this.checked.delete(id));
            goneOthers.forEach(parent => delete this.others[parent]);
            goneMore.forEach(at => delete this.more[at]);

            return this.removed.length > 0;
        },

        // Item que a curadoria mudou de lugar continua marcado e leva junto o caminho novo.
        addMovedAncestors() {
            const missing = [...this.checked].flatMap(id => this.ancestorsOf(id)).filter(id => !this.checked.has(id));

            missing.forEach(id => this.checked.add(id));

            return missing.length > 0;
        },

        isChecked(node) {
            return this.checked.has(node.id);
        },

        // Marcar traz os pais junto; desmarcar leva o que está abaixo e os "Outro" de dentro. O foco volta ao segmento.
        toggleSegment(segment, on) {
            this.toggle(segment, on);
            this.$nextTick(() => this.$refs['segment-' + segment.id]?.[0]?.focus());
        },

        toggle(node, on) {
            if (!on) {
                this.uncheck(node.id);
                return;
            }

            if (this.disabled) {
                return;
            }

            // Item marcado tira o "Não identificado" da sua lista.
            for (let id = node.id; id !== null; id = this.parentFor(id)) {
                this.checked.add(id);

                if (this.parentFor(id) !== null) {
                    this.dropUnidentified('n' + this.parentFor(id));
                }
            }

            this.emit();
        },

        uncheck(id) {
            if (this.disabled) {
                return;
            }

            this.drop(id);
            this.emit();
        },

        // Desmarca o item com o que está abaixo dele: itens, textos e "Não identificado".
        drop(id) {
            const drop = [id, ...[...this.checked].filter(other => this.ancestorsOf(other).includes(id))];

            drop.forEach(dropped => {
                this.checked.delete(dropped);
                delete this.others[String(dropped)];
                this.clearBelow('n' + dropped);
            });
        },

        // O id do item quando a lista é a de baixo dele (`n12`); null nas listas abaixo de texto ou "Não identificado".
        nodeIdOf(at) {
            const match = /^n(\d+)$/.exec(at);

            return match ? Number(match[1]) : null;
        },

        // O item de onde a lista parte: `n12.t.u` => 12.
        rootOf(at) {
            return Number(at.slice(1).split('.')[0]);
        },

        textAt(at) {
            const id = this.nodeIdOf(at);

            return (id !== null ? this.others[String(id)] : this.more[at]?.text) || '';
        },

        isUnidentified(at) {
            return Boolean(this.more[at]?.unidentified);
        },

        isOtherOpen(at) {
            return Boolean(this.otherOpen[at] || this.textAt(at));
        },

        // A caixa "Outro (informar)": marcada, mostra o campo e tira o "Não identificado"; desmarcada, apaga o texto e
        // o que estava abaixo dele.
        setOtherOpen(at, on) {
            if (this.disabled) {
                return;
            }

            if (on) {
                this.otherOpen[at] = true;

                if (this.isUnidentified(at)) {
                    this.dropUnidentified(at);
                    this.emit();
                }

                return;
            }

            delete this.otherOpen[at];
            this.setText(at, '');
        },

        // O texto da lista `at`; preenchido, tira o "Não identificado" dela; vazio, leva o que estava abaixo dele.
        setText(at, value) {
            if (this.disabled) {
                return;
            }

            const id = this.nodeIdOf(at);
            value = value.trim().slice(0, this.otherMaxLength);

            if (value) {
                this.dropUnidentified(at);
            } else {
                this.clearBelow(at + '.t');
            }

            if (id !== null) {
                value ? (this.others[String(id)] = value) : delete this.others[String(id)];
            } else {
                value ? (this.more[at] = { text: value }) : delete this.more[at];
            }

            this.emit();
        },

        // "Não identificado" fica sozinho na lista: marcado, tira os itens e o texto dela, com o que estava abaixo.
        setUnidentified(at, on) {
            if (this.disabled) {
                return;
            }

            if (on) {
                const id = this.nodeIdOf(at);

                if (id !== null) {
                    [...this.checked].filter(child => this.parentFor(child) === id).forEach(child => this.drop(child));
                    delete this.others[String(id)];
                }

                this.clearBelow(at + '.t');
                delete this.otherOpen[at];
                this.more[at] = { unidentified: true };
            } else {
                this.dropUnidentified(at);
            }

            this.emit();
        },

        dropUnidentified(at) {
            if (this.isUnidentified(at)) {
                delete this.more[at];
                this.clearBelow(at + '.u');
            }
        },

        // Apaga a lista `at` do `more` e as que abrem abaixo dela, com as caixas "Outro" delas.
        clearBelow(at) {
            const within = key => key === at || key.startsWith(at + '.');

            Object.keys(this.more).filter(within).forEach(key => delete this.more[key]);
            Object.keys(this.otherOpen).filter(within).forEach(key => delete this.otherOpen[key]);
        },

        // A chave, no "Selecionados", do que abriu a lista da entrada `at`.
        selectedParentOf(at) {
            const cut = at.lastIndexOf('.');

            if (cut < 0) {
                return at;
            }

            const above = at.slice(0, cut);

            return at.endsWith('.t') && this.nodeIdOf(above) !== null ? 'o' + this.nodeIdOf(above) : 'm' + above;
        },

        // O "Outro" geral antigo só sai; o formulário não o oferece mais.
        removeGeneral() {
            if (this.disabled) {
                return;
            }

            delete this.others.null;
            this.emit();
        },

        // Pai e nome vêm da árvore atual; depois do envio, ou fora dela, do espelho gravado.
        parentFor(id) {
            if ((this.sent && this.stored[id]) || !(id in this.parentOf)) {
                return this.stored[id]?.parent ?? null;
            }

            return this.parentOf[id];
        },

        nameOf(id) {
            if ((this.sent && this.stored[id]) || !(id in this.nodeOf)) {
                return this.stored[id]?.name;
            }

            return this.nodeOf[id].name;
        },

        ancestorsOf(id) {
            const ancestors = [];

            for (let parent = this.parentFor(id); parent !== null; parent = this.parentFor(parent)) {
                ancestors.push(parent);
            }

            return ancestors;
        },

        // Os marcados na ordem da árvore; depois do envio, o que a árvore atual não alcança vem em seguida, na ordem
        // em que foi gravado.
        orderedChecked() {
            const ordered = [];
            const visit = nodes => nodes.forEach(node => {
                if (this.checked.has(node.id)) {
                    ordered.push(node.id);
                    visit(node.children);
                }
            });

            visit(this.tree || []);

            return [...ordered, ...[...this.checked].filter(id => !ordered.includes(id))];
        },

        emit() {
            const nodes = this.orderedChecked().map(id => ({ id, parent: this.parentFor(id), name: this.nameOf(id) }));

            const others = Object.entries(this.others)
                .filter(([, text]) => text)
                .map(([parent, text]) => ({ parent: parent === 'null' ? null : Number(parent), text }));

            const more = Object.entries(this.more).map(([at, entry]) => ({ at, ...entry }));

            this.$emit('change', nodes.length || others.length ? { nodes, others, more } : null);
        },
    },
});
