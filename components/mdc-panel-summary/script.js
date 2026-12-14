app.component('mdc-panel-summary', {
    template: $TEMPLATES['mdc-panel-summary'],

    props: {
        // os blocos de cada oportunidade para o papel de quem abre o painel (MDC\Services\PanelSummary::for)
        summary: {
            type: Object,
            required: true,
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-panel-summary');

        return { text };
    },

    methods: {
        // Na ordem do caminho do cadastro, como a coluna da lista (MDC\Services\Moderation::SITUATIONS).
        situationsOf(management) {
            return Object.entries(management.labels ?? {}).map(([slug, label]) => ({ slug, label, count: management.counts[slug] ?? 0 }));
        },
    },
});
