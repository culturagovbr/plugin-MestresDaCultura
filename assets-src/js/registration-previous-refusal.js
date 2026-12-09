// No cadastro novo da Mestra recusada, o aviso da recusa anterior com o motivo, acima do formulário.
import { patchTemplate } from './lib/patch-template';

const anchor = '<registration-info :registration="entity" classes="col-12"></registration-info>';

patchTemplate('registration-edition', [
    [anchor, `<div v-if="mdcPreviousRefusal" class="col-12" role="status">
        <mc-alert type="warning">
            <strong>{{ mdcPreviousRefusal.title }}</strong>
            {{ mdcPreviousRefusal.text }}
            <template v-if="mdcPreviousRefusal.reason"><br>{{ mdcPreviousRefusal.reasonLabel }} {{ mdcPreviousRefusal.reason }}</template>
        </mc-alert>
    </div>
    ${anchor}`],
], {
    computed: {
        mdcPreviousRefusal() {
            return $MAPAS.config.mdcPreviousRefusal ?? null;
        },
    },
});
