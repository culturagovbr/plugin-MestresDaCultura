// Os textos que têm versão própria no festejo.
const FESTIVITY_TEXTS = [
    'seu cadastro', 'aviso título', 'aviso texto', 'em análise texto', 'enquanto em análise', 'enquanto pendente', 'aprovado texto', 'certificado nota',
    'atualização available', 'atualização open', 'atualização sent', 'atualização closed', 'atualizar',
    'no ar enquanto em análise', 'no ar enquanto pendente', 'no ar aviso título', 'no ar aviso texto',
];

// Os textos que têm versão própria para a gestão, já com o prefixo do festejo quando há.
const MANAGER_TEXTS = [
    'seu cadastro', 'aviso título', 'aviso texto', 'aprovado texto', 'em análise texto', 'enquanto em análise', 'enquanto pendente',
    'carteirinha nota', 'gerar carteirinha', 'portfólio nota', 'gerar portfólio', 'festejo aviso título', 'festejo aviso texto', 'festejo em análise texto',
    'no ar aviso título', 'no ar aviso texto', 'festejo no ar aviso título', 'festejo no ar aviso texto',
];

app.component('mdc-moderation-notice', {
    template: $TEMPLATES['mdc-moderation-notice'],

    props: {
        // o resultado da moderação que o plugin monta: em análise, devolvido (MDC\Services\Moderation::pendingView) ou aprovado; `festivity` no festejo, `manager` para a gestão
        moderation: {
            type: Object,
            required: true,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-moderation-notice');

        return { text };
    },

    data() {
        return { opening: false, error: '' };
    },

    computed: {
        // A atualização do cadastro aprovado: {id, situation: 'available' | 'open' | 'sent' | 'closed', editUrl}.
        update() {
            return this.moderation.update;
        },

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
            const own = this.moderation.festivity && FESTIVITY_TEXTS.includes(key) ? `festejo ${key}` : key;

            return this.text(this.moderation.manager && MANAGER_TEXTS.includes(own) ? `gestão ${own}` : own);
        },

        // Abre os campos no servidor e leva ao formulário.
        async openUpdate() {
            this.opening = true;
            this.error = '';

            let body = {};
            let ok = false;

            try {
                const response = await new API().POST(Utils.createUrl('mdc', 'openFestivityUpdate'), { id: this.update.id });
                body = await response.json().catch(() => ({}));
                ok = response.ok && !body.error && !!body.editUrl;
            } catch {
                ok = false;
            }

            if (ok) {
                window.location.href = body.editUrl;
                return;
            }

            this.opening = false;
            this.error = body.error && typeof body.data === 'string' ? body.data : this.text('erro atualização');
        },

        title(field) {
            return field.section || field.label;
        },
    },
});
