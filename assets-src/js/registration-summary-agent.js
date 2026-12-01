// No resumo do proponente do cadastro do programa, a localização só aparece com posição no mapa.
(function () {
    const component = app.component('mc-summary-agent-info');

    if (!component || typeof component.template !== 'string') {
        return;
    }

    component.template = component.template.replace(
        'v-if="owner.location.latitude && owner.location.longitude"',
        'v-if="owner.location.latitude && owner.location.longitude && !(mdcSummary && Number(owner.location.latitude) === 0 && Number(owner.location.longitude) === 0)"'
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
