// Na moderação do programa, o envio da avaliação diz o que acontece: aprovar e publicar ou pedir ajuste.
import { patchTemplate } from './lib/patch-template';

const label = '<span v-if="mdcModeration">{{ mdcSend.label }}</span><span v-else>$2</span><';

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
], {
    computed: {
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
});
