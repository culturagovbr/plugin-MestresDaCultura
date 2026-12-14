app.component('mdc-places', {
    template: $TEMPLATES['mdc-places'],

    setup() {
        const text = Utils.getTexts('mdc-places');
        const messages = useMessages();
        return { text, messages };
    },

    data() {
        const config = $MAPAS.config.mdcPlaces;
        const lists = Object.fromEntries(Object.entries(config.tabs ?? {}).map(([tab, page]) => [
            tab, { items: [...(page?.places ?? [])], more: !!page?.more, loading: false },
        ]));

        return { lists, counts: config.counts ?? {}, editUrl: config.editUrl };
    },

    computed: {
        total() {
            return Object.values(this.counts).reduce((sum, count) => sum + count, 0);
        },

        // A primeira aba com local.
        firstTab() {
            return Object.keys(this.lists).find((tab) => this.counts[tab] > 0) ?? Object.keys(this.lists)[0];
        },
    },

    methods: {
        addressOf(place) {
            const city = [place.city, place.uf].filter(Boolean).join('/');

            return [place.address, city, place.cep].filter(Boolean).join(' · ') || this.text('sem endereco');
        },

        labelOf(tab) {
            return `${this.text(`aba ${tab}`)} (${this.counts[tab] ?? 0})`;
        },

        // A página seguinte da aba, a partir de quantos já estão nela.
        async loadMore(tab) {
            const list = this.lists[tab];
            list.loading = true;

            try {
                const url = Utils.createUrl('mdc', 'placesPage', { offset: list.items.length, tab });
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                const page = await response.json();
                const known = new Set(list.items.map((place) => place.id));

                list.items.push(...page.places.filter((place) => !known.has(place.id)));
                list.more = page.more;
            } catch {
                this.messages.error(this.text('falha ao carregar'));
            }

            list.loading = false;
        },
    },
});
