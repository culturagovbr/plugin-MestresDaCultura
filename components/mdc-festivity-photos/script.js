app.component('mdc-festivity-photos', {
    template: $TEMPLATES['mdc-festivity-photos'],
    emits: ['change'],

    props: {
        entity: {
            type: Entity,
            required: true,
        },
        disabled: {
            type: Boolean,
            default: false,
        },
    },

    computed: {
        ids() {
            return (this.entity.files?.gallery || []).map((photo) => photo.id);
        },
    },

    watch: {
        // A lista de ids a cada foto enviada ou removida; o servidor grava o retrato da galeria.
        ids(ids, before) {
            if (ids.join() !== before.join()) {
                this.$emit('change', ids.length ? ids : null);
            }
        },
    },
});
