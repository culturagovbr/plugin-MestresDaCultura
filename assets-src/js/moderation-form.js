// Na moderação do programa, o parecer de cada item fica só com Válida, Inválida e a justificativa.
import { patchTemplate } from './lib/patch-template';

patchTemplate('documentary-evaluation-form', [
    [/<label>(\s*<input type="radio" value="" )/, '<label v-if="!mdcModeration">$1'],
    [
        /<div class="documentary-evaluation-form__textarea field">(\s*<label>[^<]*<textarea v-model="formData\.data\[fieldId\]\.obsItems")/,
        '<div v-if="!mdcModeration" class="documentary-evaluation-form__textarea field">$1',
    ],
], {
    computed: {
        // Marca da página de avaliação de cadastro do programa.
        mdcModeration() {
            return Boolean($MAPAS.config?.mdcModerationForm);
        },
    },
});
