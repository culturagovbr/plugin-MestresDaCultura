<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-card
    mc-confirm-button
    mc-status
    mc-tab
    mc-tabs
');
?>
<?php // Em "Meus festejos", uma aba por situação; em "Meus cadastros", uma lista só. ?>
<p v-if="tabbed && !total" class="mdc-my-festivities__empty">{{ text('sem festejos') }}</p>
<component v-else :is="tabbed ? 'mc-tabs' : 'div'" class="mdc-my-festivities" v-bind="tabbed ? { defaultTab: firstTab } : {}">
    <component :is="tabbed ? 'mc-tab' : 'div'" v-for="(list, tab) in lists" :key="tab" v-bind="tabbed ? { slug: tab, label: labelOf(tab) } : {}">
        <mc-card v-if="list.items.length > 0">
            <div v-for="festivity in list.items" :key="festivity.id" class="registro-row registro-row--festivity" :class="{ 'registro-row--pending': festivity.pending > 0, 'registro-row--published': festivity.eventUrl }">
                <div>
                    <div class="registro-row__title">{{ festivity.title }}</div>
                    <div class="registro-row__meta">{{ updatedOf(festivity) }}</div>
                </div>
                <div class="registro-row__actions">
                    <mc-status :status-name="statusOf(festivity)"></mc-status>
                    <a v-if="festivity.eventUrl" :href="festivity.eventUrl" target="_blank" rel="noopener" class="button button--sm button--text">{{ text('ver festejo') }}<span class="sr-only">{{ text('nova aba') }}</span></a>
                    <mc-confirm-button v-if="festivity.draft" @confirm="remove(festivity, tab)">
                        <template #button="modal">
                            <button type="button" class="button button--sm button--text button--text-danger" :aria-label="`${text('excluir')}: ${festivity.title}`" @click="modal.open()">{{ text('excluir') }}</button>
                        </template>
                        <template #message>
                            {{ text('confirmar exclusão').replace('%s', () => festivity.title) }}
                        </template>
                    </mc-confirm-button>
                    <a :href="festivity.editUrl" target="_blank" rel="noopener" class="button button--sm button--primary-outline">{{ text('abrir cadastro') }}<span class="sr-only">{{ text('nova aba') }}</span></a>
                </div>
            </div>
            <div v-if="list.more" class="mdc-my-festivities__more">
                <button type="button" class="button button--sm button--primary-outline" :disabled="list.loading" :aria-busy="list.loading" @click="loadMore(tab)">{{ list.loading ? text('carregando') : text('carregar mais') }}</button>
            </div>
        </mc-card>
        <p v-else class="mdc-my-festivities__empty">{{ text(tabbed ? 'aba vazia' : 'sem festejos') }}</p>
    </component>
</component>
