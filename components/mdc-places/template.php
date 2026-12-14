<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-status
    mc-tab
    mc-tabs
');
?>
<div class="mdc-places">
    <p v-if="!total" class="mdc-places__empty">{{text('vazio')}}</p>

    <mc-tabs v-else :default-tab="firstTab">
        <mc-tab v-for="(list, tab) in lists" :key="tab" :slug="tab" :label="labelOf(tab)">
            <p v-if="!list.items.length" class="mdc-places__empty">{{text('aba vazia')}}</p>

            <article v-for="place in list.items" :key="place.id" class="mdc-places__place">
                <header class="mdc-places__header">
                    <h2 class="mdc-places__name">{{place.name}}</h2>
                    <mc-status :class="{ 'mdc-places__status--published': place.status > 0 }" :status-name="place.status > 0 ? text('publicado') : text('rascunho')"></mc-status>
                </header>

                <p class="mdc-places__address">{{addressOf(place)}}</p>

                <div class="mdc-places__festivities">
                    <span class="mdc-places__label">{{text('festejos')}}</span>
                    <ul v-if="place.festivities.length">
                        <li v-for="festivity in place.festivities" :key="festivity.id">
                            <a v-if="festivity.registration" :href="editUrl + festivity.registration + '/'" target="_blank" rel="noopener">{{festivity.name}}<span class="sr-only">{{ text('nova aba') }}</span></a>
                            <span v-else>{{festivity.name}}</span>
                        </li>
                    </ul>
                    <p v-else>{{text('sem festejo')}}</p>
                </div>
            </article>

            <div v-if="list.more" class="mdc-places__more">
                <button type="button" class="button button--sm button--primary-outline" :disabled="list.loading" :aria-busy="list.loading" @click="loadMore(tab)">{{ list.loading ? text('carregando') : text('carregar mais') }}</button>
            </div>
        </mc-tab>
    </mc-tabs>
</div>
