<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-card
    mc-status
');
?>
<mc-card v-if="festivities.length > 0" class="mdc-my-festivities">
    <div v-for="festivity in festivities" :key="festivity.id" class="registro-row registro-row--festivity" :class="{ 'registro-row--pending': festivity.pending > 0, 'registro-row--published': festivity.eventUrl }">
        <div>
            <div class="registro-row__title">{{ festivity.title }}</div>
            <div class="registro-row__meta">{{ updatedOf(festivity) }}</div>
        </div>
        <div class="registro-row__actions">
            <mc-status :status-name="statusOf(festivity)"></mc-status>
            <a v-if="festivity.eventUrl" :href="festivity.eventUrl" class="button button--sm button--text">{{ text('ver festejo') }}</a>
            <a :href="festivity.editUrl" class="button button--sm button--primary-outline">{{ text('abrir cadastro') }}</a>
        </div>
    </div>
</mc-card>
<p v-else class="mdc-my-festivities__empty">{{ text('sem festejos') }}</p>
