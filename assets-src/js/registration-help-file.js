// O "?" nos anexos dos formulários do programa, ao lado do título.
import { NOTE, REQUIRED, patchHelp } from './lib/registration-help';

patchHelp('entity-file', [
    REQUIRED,
    [/<small v-if="description" class="field__description">/g, `<small class="field__description" ${NOTE}description">`],
], (vm) => Boolean(vm.groupName?.startsWith('rfc_') && vm.description), (vm) => `mdc-${vm.groupName}`);
