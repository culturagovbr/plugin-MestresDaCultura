// O selo das fases da inscrição com a situação da moderação, igual ao do topo da ficha, na carga da página.
(() => {
    const label = $MAPAS.config?.mdcModerationHistory?.label;

    for (const registration of Object.values(label ? $MAPAS.registrationPhases ?? {} : {})) {
        const phase = ($MAPAS.opportunityPhases ?? []).find((item) => item.id == registration.opportunity?.id && item.statusLabels);

        if (phase) {
            phase.statusLabels = { ...phase.statusLabels, [registration.status]: label };
        }
    }
})();

app.component('mdc-moderation-history', {
    template: $TEMPLATES['mdc-moderation-history'],

    setup() {
        const text = Utils.getTexts('mdc-moderation-history');

        return { text };
    },

    computed: {
        // {label, steps: [{step, at, fields?}]} montado pelo plugin (MDC\Services\Moderation::history)
        history() {
            return $MAPAS.config.mdcModerationHistory ?? {};
        },

        steps() {
            return this.history.steps ?? [];
        },

        last() {
            return this.steps[this.steps.length - 1] ?? null;
        },

        // Do mais recente ao mais antigo, sem o último.
        previous() {
            return this.steps.slice(0, -1).reverse();
        },
    },

    methods: {
        describe(step) {
            const fields = step.fields ? ` (${this.text(step.fields === 1 ? 'um campo' : 'campos').replace('%s', step.fields)})` : '';

            return `${this.text(step.step)} ${step.at}${fields}`;
        },
    },
});
