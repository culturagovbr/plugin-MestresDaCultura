<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-card
    mc-icon
    mc-modal
    mc-status
');
?>
<div v-if="approved" class="mdc-moderation-notice">
    <mc-card class="mdc-moderation-notice__card">
        <template #title>
            <h3>{{ say('seu cadastro') }}</h3>
            <mc-status :status-name="say('status aprovado')"></mc-status>
        </template>

        <template #content>
            <p class="mdc-moderation-notice__approved">{{ say('aprovado texto') }}</p>
            <p v-if="moderation.updatedAt" class="mdc-moderation-notice__note">{{ say('última atualização aprovada') }} {{ moderation.updatedAt }}.</p>

            <footer class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('certificado nota') }}</p>
                <a class="button button--primary button--icon" :href="moderation.certificateUrl" target="_blank" rel="noopener">
                    <mc-icon name="print"></mc-icon> {{ say('ver certificado') }}
                    <span class="sr-only">{{ text('nova aba') }}</span>
                </a>
            </footer>

            <footer v-if="moderation.cardUrl" class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('carteirinha nota') }}</p>
                <a class="button button--primary-outline button--icon" :href="moderation.cardUrl" target="_blank" rel="noopener">
                    <mc-icon name="mdc-id-card"></mc-icon> {{ say('gerar carteirinha') }}
                    <span class="sr-only">{{ text('nova aba') }}</span>
                </a>
            </footer>

            <footer v-if="moderation.portfolioUrl" class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('portfólio nota') }}</p>
                <a class="button button--primary-outline button--icon" :href="moderation.portfolioUrl" target="_blank" rel="noopener">
                    <mc-icon name="agent-1"></mc-icon> {{ say('gerar portfólio') }}
                    <span class="sr-only">{{ text('nova aba') }}</span>
                </a>
            </footer>

            <div v-if="moderation.refusedChange" class="mdc-moderation-notice__refused" role="note">
                <p><strong>{{ say('alteração reprovada') }} {{ moderation.refusedChange.at }}.</strong> {{ say('alteração reprovada texto') }}</p>
                <ul>
                    <li v-for="reason in moderation.refusedChange.reasons" :key="reason.campo"><strong>{{ reason.titulo }}</strong><template v-if="reason.motivo">: {{ reason.motivo }}</template></li>
                </ul>
            </div>

            <footer v-if="update" class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">
                    {{ say(`atualização ${update.situation}`) }}
                    <template v-if="update.situation === 'closed' && update.opensAt"> {{ say('atualização abre em') }} {{ update.opensAt }}.</template>
                    <template v-else-if="update.situation === 'closed' && update.closedAt"> {{ say('atualização fechou em') }} {{ update.closedAt }}.</template>
                </p>
                <div v-if="update.situation === 'open'" class="mdc-moderation-notice__actions">
                    <a class="button button--primary-outline" :href="update.editUrl">{{ say('continuar atualização') }}</a>
                    <mc-modal :title="say('descartar título')" @close="error = ''">
                        <template #default>
                            <p>{{ say('descartar texto') }}</p>
                        </template>
                        <template #actions="modal">
                            <button type="button" class="button button--text" :disabled="discarding" @click="modal.close()">{{ say('cancelar') }}</button>
                            <button type="button" class="button button--primary" :disabled="discarding" @click="discardUpdate()">{{ discarding ? say('descartando') : say('descartar confirmar') }}</button>
                        </template>
                        <template #button="modal">
                            <button type="button" class="button button--text button--text-danger" @click="modal.open()">{{ say('descartar atualização') }}</button>
                        </template>
                    </mc-modal>
                </div>
                <button v-else-if="update.situation === 'available'" type="button" class="button button--primary-outline" :disabled="opening" @click="openUpdate">{{ say('atualizar') }}</button>
            </footer>
            <p v-if="error" class="field__error" role="alert">{{ error }}</p>
        </template>
    </mc-card>
</div>

<div v-else-if="review" class="mdc-moderation-notice">
    <mc-card class="mdc-moderation-notice__card">
        <template #title>
            <h3>{{ say('seu cadastro') }}</h3>
            <mc-status :status-name="say('status em análise')"></mc-status>
        </template>

        <template #content>
            <p class="mdc-moderation-notice__review">{{ say('em análise texto') }}</p>

            <footer class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('enquanto em análise') }}</p>
            </footer>
        </template>
    </mc-card>
</div>

<div v-else-if="refused" class="mdc-moderation-notice">
    <mc-card class="mdc-moderation-notice__card">
        <template #title>
            <h3>{{ say('seu cadastro') }}</h3>
            <mc-status :status-name="say('status recusado')"></mc-status>
        </template>

        <template #content>
            <div class="mdc-moderation-notice__refusal">
                <p>{{ moderation.refusal ? say('recusado em').replace('%s', moderation.refusal.at) : say('recusado texto') }}</p>
                <p v-if="moderation.refusal?.reason"><strong>{{ say('motivo') }}</strong> {{ moderation.refusal.reason }}</p>
            </div>

            <footer class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('recusado nota') }}</p>
            </footer>
        </template>
    </mc-card>
</div>

<div v-else class="mdc-moderation-notice mdc-moderation-notice--pending">
    <div class="mdc-moderation-notice__alert" role="status">
        <mc-icon name="exclamation"></mc-icon>
        <p><strong>{{ say('aviso título') }}</strong> {{ say('aviso texto') }}</p>
    </div>

    <mc-card class="mdc-moderation-notice__card">
        <template #title>
            <h3>{{ say('seu cadastro') }}</h3>
            <mc-status :status-name="say('pendente de moderação')"></mc-status>
        </template>

        <template #content>
            <ul class="mdc-moderation-notice__fields">
                <li v-for="field in fields" :key="field.name" class="mdc-moderation-notice__field" :class="'mdc-moderation-notice__field--' + field.result">
                    <mc-icon :name="field.result === 'invalid' ? 'mdc-not-proven' : 'circle-checked'"></mc-icon>
                    <div class="mdc-moderation-notice__field-body">
                        <p class="mdc-moderation-notice__field-title">
                            {{ title(field) }} — {{ field.result === 'invalid' ? say('não comprovado') : say('aprovado') }}
                        </p>
                        <p v-if="field.result === 'invalid' && field.section" class="mdc-moderation-notice__field-label">{{ field.label }}</p>
                        <p v-if="field.result === 'invalid' && field.obs" class="mdc-moderation-notice__field-obs">{{ field.obs }}</p>
                    </div>
                </li>
            </ul>

            <footer class="mdc-moderation-notice__footer">
                <p class="mdc-moderation-notice__note">{{ say('enquanto pendente') }}</p>
                <a v-if="moderation.editUrl" class="button button--primary button--icon" :href="moderation.editUrl">
                    {{ say('corrigir') }} <mc-icon name="arrow-right"></mc-icon>
                </a>
            </footer>
        </template>
    </mc-card>
</div>
