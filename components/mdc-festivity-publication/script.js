app.component('mdc-festivity-publication', {
    template: $TEMPLATES['mdc-festivity-publication'],

    props: {
        // {id, situacao, texto}: a inscrição e a situação da publicação (MDC\Services\FestivityPublication::view)
        publication: {
            type: Object,
            required: true,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-festivity-publication');

        return { text };
    },

    data() {
        return {
            state: { situacao: this.publication.situacao, texto: this.publication.texto },
            sending: false,
            error: '',
        };
    },

    computed: {
        failed() {
            return this.state.situacao === 'falhou';
        },

        // Na falha, o passo que falhou; nas outras, o que a situação quer dizer.
        message() {
            return this.failed ? this.state.texto : this.text(`texto ${this.state.situacao}`);
        },
    },

    methods: {
        // Refaz a publicação e mostra a situação devolvida, com o foco nela; na falha, o aviso fica no alerta.
        async republish() {
            this.sending = true;
            this.error = '';

            let body = {};
            let ok = false;

            try {
                const response = await new API().POST(Utils.createUrl('mdc', 'republish'), { id: this.publication.id });
                body = await response.json().catch(() => ({}));
                ok = response.ok && !body.error && !!body.situacao;
            } catch {
                ok = false;
            }

            this.sending = false;

            if (ok) {
                this.state = { situacao: body.situacao, texto: body.texto };
                this.$nextTick(() => this.$refs.status?.focus());
            } else {
                // Só a mensagem do servidor em texto; o resto vira o aviso genérico.
                this.error = body.error && typeof body.data === 'string' ? body.data : this.text('erro');
            }
        },
    },
});
