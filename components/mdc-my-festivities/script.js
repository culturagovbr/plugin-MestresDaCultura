app.component('mdc-my-festivities', {
    template: $TEMPLATES['mdc-my-festivities'],

    props: {
        // Sem a prop, a primeira página de "Meus festejos" que o servidor entrega.
        festivities: {
            type: Array,
            default: () => $MAPAS.config.mdcMyFestivities?.festivities ?? [],
        },

        more: {
            type: Boolean,
            default: () => $MAPAS.config.mdcMyFestivities?.more ?? false,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-my-festivities');
        const messages = useMessages();
        return { text, messages };
    },

    data() {
        return {
            items: [...this.festivities],
            hasMore: this.more,
            loadingMore: false,
        };
    },

    methods: {
        // A situação na moderação e, devolvido, quantos campos corrigir.
        statusOf(festivity) {
            return festivity.pending > 0 ? `${festivity.situation} · ${this.text('a corrigir').replace('%s', festivity.pending)}` : festivity.situation;
        },

        updatedOf(festivity) {
            return festivity.updated ? `${this.text('última edição em')} ${new McDate(festivity.updated).date('2-digit year')}` : '';
        },

        // A página seguinte, a partir de quantos já estão na lista.
        async loadMore() {
            this.loadingMore = true;

            try {
                const url = Utils.createUrl('mdc', 'myFestivitiesPage', { offset: this.items.length });
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                const page = await response.json();
                const known = new Set(this.items.map((festivity) => festivity.id));

                this.items.push(...page.festivities.filter((festivity) => !known.has(festivity.id)));
                this.hasMore = page.more;
            } catch {
                this.messages.error(this.text('falha ao carregar'));
            }

            this.loadingMore = false;
        },

        // Exclui o rascunho, pela regra de exclusão de inscrição do core, e o tira da lista.
        async remove(festivity) {
            try {
                const registration = new Entity('registration', festivity.id);
                registration.disableMessages();
                await registration.delete(true);
                this.items = this.items.filter((item) => item.id !== festivity.id);
                this.messages.success(this.text('rascunho excluído'));
            } catch {
                this.messages.error(this.text('erro ao excluir'));
            }
        },
    },
});
