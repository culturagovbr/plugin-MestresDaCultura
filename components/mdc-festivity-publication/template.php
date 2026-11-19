<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-card
    mc-icon
    mc-status
');
?>
<div class="mdc-moderation-notice mdc-festivity-publication">
    <mc-card class="mdc-moderation-notice__card">
        <template #title>
            <h3>{{ text('título') }}</h3>
            <mc-status :status-name="text(state.situacao)"></mc-status>
        </template>

        <template #content>
            <p ref="status" tabindex="-1" class="mdc-festivity-publication__state">{{ message }}</p>
            <p v-if="error" class="field__error" role="alert">{{ error }}</p>

            <footer v-if="failed" class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ text('nota falha') }}</p>
                <button type="button" class="button button--primary button--icon" :disabled="sending" @click="republish">
                    <mc-icon name="sync"></mc-icon> {{ sending ? text('publicando') : text('publicar de novo') }}
                </button>
            </footer>
        </template>
    </mc-card>
</div>
