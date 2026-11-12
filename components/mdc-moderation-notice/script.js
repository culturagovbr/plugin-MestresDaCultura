// Os textos que têm versão própria no festejo.
const FESTIVITY_TEXTS = ['seu cadastro', 'aviso título', 'aviso texto', 'em análise texto', 'enquanto em análise', 'enquanto pendente', 'aprovado texto', 'certificado nota'];

app.component('mdc-moderation-notice', {
    template: $TEMPLATES['mdc-moderation-notice'],

    props: {
        // o resultado da moderação que o plugin monta: em análise, devolvido (MDC\Services\Moderation::pendingView) ou aprovado; `festivity` no festejo
        moderation: {
            type: Object,
            required: true,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-moderation-notice');

        return { text };
    },

    computed: {
        approved() {
            return this.moderation.status === 'approved';
        },

        review() {
            return this.moderation.status === 'review';
        },

        // Os recusados primeiro.
        fields() {
            return [...(this.moderation.fields ?? [])].sort((a, b) => (a.result === 'invalid' ? 0 : 1) - (b.result === 'invalid' ? 0 : 1));
        },
    },

    methods: {
        say(key) {
            return this.text(this.moderation.festivity && FESTIVITY_TEXTS.includes(key) ? `festejo ${key}` : key);
        },

        title(field) {
            return field.section || field.label;
        },
    },
});
