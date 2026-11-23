<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-card
    mc-confirm-button
    mc-status
');
?>
<mc-card v-if="items.length > 0" class="mdc-my-festivities">
    <div v-for="festivity in items" :key="festivity.id" class="registro-row registro-row--festivity" :class="{ 'registro-row--pending': festivity.pending > 0, 'registro-row--published': festivity.eventUrl }">
        <div>
            <div class="registro-row__title">{{ festivity.title }}</div>
            <div class="registro-row__meta">{{ updatedOf(festivity) }}</div>
        </div>
        <div class="registro-row__actions">
            <mc-status :status-name="statusOf(festivity)"></mc-status>
            <a v-if="festivity.eventUrl" :href="festivity.eventUrl" class="button button--sm button--text">{{ text('ver festejo') }}</a>
            <mc-confirm-button v-if="festivity.draft" @confirm="remove(festivity)">
                <template #button="modal">
                    <button type="button" class="button button--sm button--text button--text-danger" :aria-label="`${text('excluir')}: ${festivity.title}`" @click="modal.open()">{{ text('excluir') }}</button>
                </template>
                <template #message>
                    {{ text('confirmar exclusão').replace('%s', () => festivity.title) }}
                </template>
            </mc-confirm-button>
            <a :href="festivity.editUrl" class="button button--sm button--primary-outline">{{ text('abrir cadastro') }}</a>
        </div>
    </div>
    <div v-if="hasMore" class="mdc-my-festivities__more">
        <button type="button" class="button button--sm button--primary-outline" :disabled="loadingMore" :aria-busy="loadingMore" @click="loadMore()">{{ loadingMore ? text('carregando') : text('carregar mais') }}</button>
    </div>
</mc-card>
<p v-else class="mdc-my-festivities__empty">{{ text('sem festejos') }}</p>
