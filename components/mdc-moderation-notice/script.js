app.component('mdc-moderation-notice', {
    template: $TEMPLATES['mdc-moderation-notice'],

    props: {
        // o resultado da moderação que o plugin monta: em análise, devolvido (MDC\Services\Moderation::pendingView),
        // recusado ou aprovado; `festivity` no festejo, `manager` para a gestão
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
        return { opening: false, discarding: false, error: '' };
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

        // Recusado, com `moderation.refusal` = {at, reason}, ou null sem o passo no histórico.
        refused() {
            return this.moderation.status === 'refused';
        },

        // Os recusados primeiro.
        fields() {
            return [...(this.moderation.fields ?? [])].sort((a, b) => (a.result === 'invalid' ? 0 : 1) - (b.result === 'invalid' ? 0 : 1));
        },
    },

    methods: {
        // A primeira chave que existe: `gestão festejo X`, `festejo X`, `gestão X`, `X`, conforme o festejo e a gestão.
        say(key) {
            const texts = $MAPAS.gettext?.['component:mdc-moderation-notice'] ?? {};
            const own = this.moderation.festivity ? [`festejo ${key}`, key] : [key];
            const keys = this.moderation.manager ? own.flatMap((name) => [`gestão ${name}`, name]) : own;

            return this.text(keys.find((name) => name in texts) ?? key);
        },

        // Abre os campos no servidor e leva ao formulário.
        async openUpdate() {
            this.opening = true;
            this.error = '';

            let body = {};
            let ok = false;

            try {
                const response = await new API().POST(Utils.createUrl('mdc', 'openApprovedUpdate'), { id: this.update.id });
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

        // Descarta a alteração aberta no servidor e recarrega a página.
        async discardUpdate() {
            this.discarding = true;
            this.error = '';

            let body = {};
            let ok = false;

            try {
                const response = await new API().POST(Utils.createUrl('mdc', 'discardApprovedUpdate'), { id: this.update.id });
                body = await response.json().catch(() => ({}));
                ok = response.ok && !body.error;
            } catch {
                ok = false;
            }

            if (ok) {
                window.location.reload();
                return;
            }

            this.discarding = false;
            this.error = body.error && typeof body.data === 'string' ? body.data : this.say('erro descartar');
        },

        title(field) {
            return field.section || field.label;
        },
    },
});
