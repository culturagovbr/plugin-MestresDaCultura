// No formulário das mestras, a nota de cada pergunta e de cada anexo fica atrás de um "?" no título, que abre e fecha.
(function () {
    const button = `<button v-if="mdcHelp" type="button" class="mdc-help" :aria-expanded="mdcHelpOpen ? 'true' : 'false'"`
        + ` :aria-controls="mdcHelpId" :title="mdcHelp.label" :aria-label="mdcHelp.label" @click.prevent.stop="mdcHelpOpen = !mdcHelpOpen">?</button>`;

    const mixin = (hasNote, idOf) => ({
        data() {
            return { mdcHelpOpen: false };
        },

        computed: {
            // A configuração do "?"; null fora do formulário das mestras ou sem nota.
            mdcHelp() {
                return ($MAPAS.config.mdcFieldHelp && hasNote(this)) ? $MAPAS.config.mdcFieldHelp : null;
            },

            mdcHelpId() {
                return `${idOf(this)}-ajuda`;
            },
        },
    });

    // Cada trecho do template e a troca dele, uma vez só por componente.
    const patch = (name, replacements, hasNote, idOf) => {
        const component = app.component(name);

        if (!component || typeof component.template !== 'string' || component.mdcHelpPatched) {
            return;
        }

        for (const [from, to] of replacements) {
            component.template = component.template.replace(from, to);
        }

        component.mixins = [...(component.mixins ?? []), mixin(hasNote, idOf)];
        component.mdcHelpPatched = true;
    };

    const note = `:class="{ 'mdc-help-text': mdcHelp }" :id="mdcHelp ? mdcHelpId : null" v-if="(!mdcHelp || mdcHelpOpen) && `;
    const required = /(class="required">[^<]*<\/span>)/g;

    patch('entity-field', [
        [required, `$1${button}`],
        [/(<span>\s*<slot>\{\{label \|\| description\.label\}\}<\/slot>)/, `$1${button}`],
        [/<small class="field__description" v-if="/g, `<small class="field__description" ${note}`],
    ], (vm) => Boolean(vm.registrationFieldConfiguration && (vm.fieldDescription || vm.description?.description)), (vm) => vm.propId);

    patch('entity-file', [
        [required, `$1${button}`],
        [/<small v-if="description" class="field__description">/g, `<small class="field__description" ${note}description">`],
    ], (vm) => Boolean(vm.groupName?.startsWith('rfc_') && vm.description), (vm) => `mdc-${vm.groupName}`);
})();
