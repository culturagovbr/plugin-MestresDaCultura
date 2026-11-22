app.component('mdc-places', {
    template: $TEMPLATES['mdc-places'],

    setup() {
        const text = Utils.getTexts('mdc-places');
        return { text };
    },

    data() {
        const config = $MAPAS.config.mdcPlaces;

        return {
            places: config.places,
            editUrl: config.editUrl,
        };
    },

    methods: {
        addressOf(place) {
            const city = [place.city, place.uf].filter(Boolean).join('/');

            return [place.address, city, place.cep].filter(Boolean).join(' · ') || this.text('sem endereco');
        },
    },
});
