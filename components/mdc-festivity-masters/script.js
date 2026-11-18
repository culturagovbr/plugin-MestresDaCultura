app.component('mdc-festivity-masters', {
    template: $TEMPLATES['mdc-festivity-masters'],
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
        const text = Utils.getTexts('mdc-festivity-masters');
        return { text, config: $MAPAS.config.mdcFestivityMasters };
    },

    data() {
        return {
            query: '',
            results: [],
            // Os escolhidos; quem perdeu o selo vem com `unsealed`, e o agente que não abre, com `gone`.
            selected: [],
            searched: false,
            timer: null,
            loading: false,
            failed: false,
            announcement: '',
            // Número da busca em andamento; a resposta de uma anterior, ou depois de escolher, é descartada.
            searchId: 0,
            searchFailed: false,
        };
    },

    computed: {
        // O id da busca, único por campo.
        inputId() {
            return `${this.prop}-busca`;
        },
    },

    // Lê os escolhidos gravados; adicionar e remover vêm depois disso.
    async created() {
        const ids = this.storedIds();

        if (!ids.length) {
            return;
        }

        this.loading = true;

        try {
            const sealed = (await this.find({ id: `IN(${ids.join(',')})` })).map((master) => master.id);
            const agents = await new API('agent').find({ '@select': 'id,name,mdcNomeArtistico,mdcCidade', id: `IN(${ids.join(',')})` });

            this.selected = ids.map((id) => {
                const agent = agents.find((master) => master.id === id);

                if (!agent) {
                    return { id, gone: true };
                }

                agent.unsealed = !sealed.includes(id);

                return agent;
            });
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },

    methods: {
        // A resposta gravada: lista de ids, ou o texto JSON dela.
        storedIds() {
            let value = this.entity[this.prop];

            if (typeof value === 'string') {
                try {
                    value = JSON.parse(value);
                } catch {
                    value = [];
                }
            }

            return (Array.isArray(value) ? value : []).map(Number).filter((id) => id > 0);
        },

        // Só quem tem o selo do programa; a busca por nome procura também o nome artístico.
        find(query) {
            return new API('agent').find({
                '@select': 'id,name,mdcNomeArtistico,mdcCidade',
                '@seals': String(this.config.sealId),
                ...query,
            });
        },

        labelOf(master) {
            if (master.gone) {
                return this.text('removido da rede');
            }

            const name = master.mdcNomeArtistico || master.name;
            const label = master.mdcCidade ? `${name} · ${master.mdcCidade}` : name;

            return master.unsealed ? this.text('sem selo').replace('%s', label) : label;
        },

        search() {
            clearTimeout(this.timer);
            const id = ++this.searchId;
            this.searched = false;
            this.searchFailed = false;

            if (this.query.trim().length < 3) {
                this.results = [];
                return;
            }

            this.timer = setTimeout(async () => {
                try {
                    const found = await this.find({ '@keyword': `%${this.query.trim()}%`, '@limit': 10, '@order': 'name ASC' });

                    if (id === this.searchId) {
                        const ids = this.selected.map((master) => master.id);
                        this.results = found.filter((master) => !ids.includes(master.id));
                        this.searched = true;
                    }
                } catch {
                    if (id === this.searchId) {
                        this.searchFailed = true;
                    }
                }
            }, 300);
        },

        // Os escolhidos, na ordem; sem ninguém, nulo.
        emit() {
            if (this.loading || this.failed) {
                return;
            }

            const ids = this.selected.map((master) => master.id);
            this.$emit('change', ids.length ? ids : null);
        },

        // O foco volta à busca, e o leitor de tela anuncia quem entrou.
        add(master) {
            if (this.disabled) {
                return;
            }

            this.searchId++;
            this.selected.push(master);
            this.emit();
            this.query = '';
            this.results = [];
            this.searched = false;
            this.announcement = this.text('adicionado').replace('%s', this.labelOf(master));
            this.$nextTick(() => this.$refs.search?.focus());
        },

        // O foco vai para o remover vizinho (o seguinte, ou o anterior no fim da lista), ou para a busca na última.
        remove(id) {
            if (this.disabled) {
                return;
            }

            const index = this.selected.findIndex((master) => master.id === id);
            const removed = this.selected[index];
            this.selected = this.selected.filter((master) => master.id !== id);
            this.emit();
            this.announcement = this.text('removido').replace('%s', this.labelOf(removed));

            const next = this.selected[Math.min(index, this.selected.length - 1)];
            this.$nextTick(() => (next ? this.$refs['remove-' + next.id]?.[0] : this.$refs.search)?.focus());
        },
    },
});
