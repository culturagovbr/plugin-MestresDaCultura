// Na moderação do programa, o parecer de cada item fica só com Válida, Inválida e a justificativa.
(function () {
    const component = app.component('documentary-evaluation-form');

    if (!component || typeof component.template !== 'string') {
        return;
    }

    component.template = component.template
        .replace(/<label>(\s*<input type="radio" value="" )/, '<label v-if="!mdcModeration">$1')
        .replace(
            /<div class="documentary-evaluation-form__textarea field">(\s*<label>[^<]*<textarea v-model="formData\.data\[fieldId\]\.obsItems")/,
            '<div v-if="!mdcModeration" class="documentary-evaluation-form__textarea field">$1'
        );

    component.mixins = [...(component.mixins ?? []), {
        computed: {
            // Marca da página de avaliação de cadastro do programa.
            mdcModeration() {
                return Boolean($MAPAS.config?.mdcModerationForm);
            },
        },
    }];
})();
