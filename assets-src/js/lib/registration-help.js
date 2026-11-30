// O "?" que abre e fecha a nota de uma pergunta ou de um anexo nos formulários do programa.
const button = `<button v-if="mdcHelp" type="button" class="mdc-help" :aria-expanded="mdcHelpOpen ? 'true' : 'false'"`
    + ` :aria-controls="mdcHelpId" :title="mdcHelp.label" :aria-label="mdcHelp.label" @click.prevent.stop="mdcHelpOpen = !mdcHelpOpen">?</button>`;

// A nota só aparece aberta quando há o "?".
const note = `:class="{ 'mdc-help-text': mdcHelp }" :id="mdcHelp ? mdcHelpId : null" v-if="(!mdcHelp || mdcHelpOpen) && `;

export const REQUIRED = [/(class="required">[^<]*<\/span>)/g, `$1${button}`];

export const BUTTON = button;

export const NOTE = note;

// Troca os trechos do template do componente e acrescenta o estado do "?", uma vez só.
export function patchHelp(name, replacements, hasNote, idOf) {
    const component = app.component(name);

    if (!component || typeof component.template !== 'string' || component.mdcHelpPatched) {
        return;
    }

    for (const [from, to] of replacements) {
        component.template = component.template.replace(from, to);
    }

    component.mixins = [...(component.mixins ?? []), {
        data() {
            return { mdcHelpOpen: false };
        },

        computed: {
            // A configuração do "?"; null fora dos formulários do programa ou sem nota.
            mdcHelp() {
                return ($MAPAS.config.mdcFieldHelp && hasNote(this)) ? $MAPAS.config.mdcFieldHelp : null;
            },

            mdcHelpId() {
                return `${idOf(this)}-ajuda`;
            },
        },
    }];
    component.mdcHelpPatched = true;
}
