app.component('mdc-festivity-video', {
    template: $TEMPLATES['mdc-festivity-video'],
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
    },

    setup() {
        const text = Utils.getTexts('mdc-festivity-video');

        return { text };
    },

    data() {
        return { draft: { value: '', title: '' }, editing: null };
    },

    computed: {
        videos() {
            const videos = this.entity[this.prop];

            return Array.isArray(videos) ? videos.filter((video) => video?.value) : [];
        },
    },

    methods: {
        // A miniatura do YouTube ou do Vimeo, como na galeria de vídeo do core.
        thumbnail(video) {
            const url = video.value || '';
            const youtube = url.match(/(youtu.*be.*)\/(watch\?v=|embed\/|v|shorts|)(.*?((?=[&#?])|$))/);
            const vimeo = url.match(/vimeo\.com\/(?:.*\/)?(\d+)/i);

            if (/youtube|youtu\.be/.test(url) && youtube) {
                return `https://img.youtube.com/vi/${youtube[3]}/0.jpg`;
            }

            return vimeo ? `https://vumbnail.com/${vimeo[1]}.jpg` : null;
        },

        // Abre o rascunho: o vídeo da posição dada, ou um novo.
        edit(index) {
            this.editing = index;
            this.draft = index === null ? { value: '', title: '' } : { ...this.videos[index] };
        },

        // Grava o vídeo com endereço e título; o servidor confere se é do YouTube ou do Vimeo.
        save(popover) {
            const value = (this.draft.value || '').trim();
            const title = (this.draft.title || '').trim();

            if (!value || !title) {
                useMessages().error(this.text('preencha todos os campos'));
                return;
            }

            const videos = [...this.videos];

            if (this.editing === null) {
                videos.push({ value, title });
            } else {
                videos[this.editing] = { value, title };
            }

            this.$emit('change', videos);
            popover.close();
        },

        remove(index) {
            this.$emit('change', this.videos.filter((video, position) => position !== index));
        },
    },
});
