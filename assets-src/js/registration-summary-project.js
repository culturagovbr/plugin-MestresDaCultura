// No cadastro do programa, sem o cartão do nome do projeto.
(function () {
    const component = app.component('mc-summary-project');

    if (!component || typeof component.template !== 'string') {
        return;
    }

    component.template = component.template.replace(
        '<mc-card v-if="opportunity && canSee(\'agentsSummary\')"',
        '<mc-card v-if="!mdcSummary && opportunity && canSee(\'agentsSummary\')"'
    );

    component.mixins = [...(component.mixins ?? []), {
        computed: {
            // Marca da avaliação e da impressão de cadastro do programa.
            mdcSummary() {
                return Boolean($MAPAS.config?.mdcProgramSummary);
            },
        },
    }];
})();
