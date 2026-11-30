// O "?" nas perguntas dos formulários do programa, ao lado do título ou do texto da caixa de marcar.
import { BUTTON, NOTE, REQUIRED, patchHelp } from './lib/registration-help';

patchHelp('entity-field', [
    REQUIRED,
    [/(<span>\s*<slot>\{\{label \|\| description\.label\}\}<\/slot>)/, `$1${BUTTON}`],
    [/<small class="field__description" v-if="/g, `<small class="field__description" ${NOTE}`],
], (vm) => Boolean(vm.registrationFieldConfiguration && (vm.fieldDescription || vm.description?.description)), (vm) => vm.propId);
