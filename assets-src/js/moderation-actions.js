// Na moderação do programa, o envio da avaliação diz o que acontece (aprovar e publicar ou pedir ajuste), e o cadastro
// devolvido pode ser recusado com o motivo.
import { patchTemplate } from './lib/patch-template';

const label = '<span v-if="mdcModeration">{{ mdcSend.label }}</span><span v-else>$2</span><';

const refuse = `<div class="grid-12"><div class="col-12" v-if="mdcRefuse">
    <mc-modal :title="mdcRefuse.label" @close="mdcRefuseError = ''">
        <template #default>
            <p id="mdc-refuse-text">{{ mdcRefuse.text }}</p>
            <div class="field">
                <label for="mdc-refuse-reason">{{ mdcRefuse.reason }}</label>
                <textarea id="mdc-refuse-reason" ref="mdcReasonField" v-model="mdcReason" rows="4" maxlength="2000" aria-required="true" :aria-invalid="Boolean(mdcRefuseError)" aria-describedby="mdc-refuse-text mdc-refuse-error"></textarea>
                <small id="mdc-refuse-error" class="field__error" role="alert">{{ mdcRefuseError }}</small>
            </div>
        </template>
        <template #actions="modal">
            <button type="button" class="button button--text" :disabled="mdcRefusing" @click="modal.close()">{{ mdcRefuse.cancel }}</button>
            <button type="button" class="button button--primary" :disabled="mdcRefusing" @click="mdcRefuseRegistration()">{{ mdcRefusing ? mdcRefuse.sending : mdcRefuse.confirm }}</button>
        </template>
        <template #button="modal">
            <button type="button" class="button button--icon button--large button--text-danger evaluation-actions__buttons__refuse" @click="modal.open()">
                <mc-icon name="close"></mc-icon>{{ mdcRefuse.label }}
            </button>
        </template>
    </mc-modal>
</div>`;

patchTemplate('evaluation-actions', [
    [
        '<div class="finish-send-evaluation__text">',
        '<div class="finish-send-evaluation__text"><span v-if="mdcModeration" class="finish-send-evaluation__span">{{ mdcSend.text }}</span>',
    ],
    ['<span class="finish-send-evaluation__span">', '<span v-if="!mdcModeration" class="finish-send-evaluation__span">'],
    [/(@click="finishEvaluationSend\(\); modal\.close\(\)">)([^<]*)</, `$1${label}`],
    [
        '<span v-if="lastRegistration?.registrationid != entity.id">',
        '<span v-if="mdcModeration">{{ mdcSend.label }}</span><span v-if="!mdcModeration && lastRegistration?.registrationid != entity.id">',
    ],
    ['<span v-if="lastRegistration?.registrationid == entity.id">', '<span v-if="!mdcModeration && lastRegistration?.registrationid == entity.id">'],
    [/(evaluation-actions__buttons__send" @click="finishEvaluationSend\(\)">\s*<mc-icon name="send" class="send-icon"><\/mc-icon>)([^<]*)</, `$1${label}`],
    ['<div class="grid-12">', refuse],
], {
    data() {
        return { mdcReason: '', mdcRefuseError: '', mdcRefusing: false };
    },

    computed: {
        // A recusa do cadastro devolvido, quando quem vê a tela pode recusá-lo.
        mdcRefuse() {
            return $MAPAS.config?.mdcModerationForm?.refuse ?? null;
        },

        // Marca da avaliação de cadastro do programa.
        mdcModeration() {
            return Boolean($MAPAS.config?.mdcModerationForm);
        },

        // Rótulo e aviso do envio pelo parecer da tela, o mesmo que vai ao servidor: algum item inválido pede ajuste.
        mdcSend() {
            const texts = $MAPAS.config?.mdcModerationForm ?? {};
            const returns = Object.values(this.formData?.data ?? {}).some((item) => item?.evaluation === 'invalid');

            return returns ? { label: texts.return, text: texts.returnText } : { label: texts.approve, text: texts.approveText };
        },
    },

    methods: {
        // Recusa no servidor, com o motivo, e recarrega a tela.
        async mdcRefuseRegistration() {
            if (!this.mdcReason.trim()) {
                this.mdcRefuseError = this.mdcRefuse.required;
                this.$refs.mdcReasonField?.focus();
                return;
            }

            this.mdcRefusing = true;
            this.mdcRefuseError = '';
            let body = {};
            let ok = false;

            try {
                const response = await new API().POST(Utils.createUrl('mdc', 'refuseRegistration'), { id: this.entity.id, reason: this.mdcReason });
                body = await response.json().catch(() => ({}));
                ok = response.ok && !body.error;
            } catch {
                ok = false;
            }

            if (ok) {
                window.location.reload();
                return;
            }

            this.mdcRefusing = false;
            this.mdcRefuseError = body.error && typeof body.data === 'string' ? body.data : this.mdcRefuse.error;
        },
    },
});
