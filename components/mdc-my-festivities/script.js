app.component('mdc-my-festivities', {
    template: $TEMPLATES['mdc-my-festivities'],

    props: {
        // Com a lista, uma só lista paginada; sem ela, as abas de "Meus festejos" que o servidor entrega.
        festivities: {
            type: Array,
            default: null,
        },

        more: {
            type: Boolean,
            default: false,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-my-festivities');
        const messages = useMessages();
        return { text, messages };
    },

    data() {
        const config = $MAPAS.config.mdcMyFestivities ?? {};
        const tabbed = this.festivities === null;
        const listOf = (page) => ({ items: [...(page?.festivities ?? [])], more: !!page?.more, loading: false });
        const lists = tabbed
            ? Object.fromEntries(Object.entries(config.tabs ?? {}).map(([tab, page]) => [tab, listOf(page)]))
            : { all: listOf({ festivities: this.festivities, more: this.more }) };

        return { tabbed, lists, counts: { ...(config.counts ?? {}) } };
    },

    computed: {
        total() {
            return Object.values(this.counts).reduce((sum, count) => sum + count, 0);
        },

        // A primeira aba com festejo.
        firstTab() {
            return Object.keys(this.lists).find((tab) => this.counts[tab] > 0) ?? Object.keys(this.lists)[0];
        },
    },

    methods: {
        // A situação na moderação e, devolvido, quantos campos corrigir.
        statusOf(festivity) {
            return festivity.pending > 0 ? `${festivity.situation} · ${this.text('a corrigir').replace('%s', festivity.pending)}` : festivity.situation;
        },

        updatedOf(festivity) {
            return festivity.updated ? `${this.text('última edição em')} ${new McDate(festivity.updated).date('2-digit year')}` : '';
        },

        labelOf(tab) {
            return `${this.text(`aba ${tab}`)} (${this.counts[tab] ?? 0})`;
        },

        // A página seguinte da aba, a partir de quantos já estão nela.
        async loadMore(tab) {
            const list = this.lists[tab];
            list.loading = true;

            try {
                const args = tab === 'all' ? { offset: list.items.length } : { offset: list.items.length, tab };
                const response = await fetch(Utils.createUrl('mdc', 'myFestivitiesPage', args), { headers: { Accept: 'application/json' } });
                const page = await response.json();
                const known = new Set(list.items.map((festivity) => festivity.id));

                list.items.push(...page.festivities.filter((festivity) => !known.has(festivity.id)));
                list.more = page.more;
            } catch {
                this.messages.error(this.text('falha ao carregar'));
            }

            list.loading = false;
        },

        // Exclui o rascunho, pela regra de exclusão de inscrição do core, e o tira da lista.
        async remove(festivity, tab) {
            try {
                const registration = new Entity('registration', festivity.id);
                registration.disableMessages();
                await registration.delete(true);
                this.lists[tab].items = this.lists[tab].items.filter((item) => item.id !== festivity.id);

                if (this.counts[tab]) {
                    this.counts[tab]--;
                }

                this.messages.success(this.text('rascunho excluído'));
            } catch {
                this.messages.error(this.text('erro ao excluir'));
            }
        },
    },
});
