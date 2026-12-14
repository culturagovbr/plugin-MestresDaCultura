<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-alert
    mc-loading
    mc-tab
    mc-tabs
    mdc-tree-list
    mdc-tree-map
    mdc-tree-node-panel
    mdc-tree-others
    mdc-tree-search
');
?>
<div class="mdc-tree-curation">
    <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
    <mc-alert v-if="failed" type="danger">{{text('falha')}}</mc-alert>

    <mc-tabs v-if="tree" ref="tabs" class="mdc-tree-curation__tabs">
        <mc-tab :label="text('aba mapa')" slug="mapa" cache>
            <div class="mdc-tree-curation__toolbar">
                <div class="mdc-tree-curation__row">
                    <mdc-tree-search :tree="tree" @select="focus" @matches="matches = $event"></mdc-tree-search>

                    <div class="mdc-tree-curation__actions">
                        <div class="mdc-tree-curation__views" role="group" :aria-label="text('visualizacao')">
                            <button type="button" class="mdc-tree-curation__view" :aria-pressed="view === 'mapa'" @click="view = 'mapa'">{{text('ver mapa')}}</button>
                            <button type="button" class="mdc-tree-curation__view" :aria-pressed="view === 'lista'" @click="view = 'lista'">{{text('ver lista')}}</button>
                        </div>
                        <a class="button button--sm button--primary-outline" :href="exportUrl" :download="definition.file" :title="format('exportar dica', definition.file)">{{text('exportar')}}</a>
                    </div>
                </div>

                <div class="mdc-tree-curation__filters">
                    <label class="mdc-tree-curation__check"><input type="checkbox" v-model="showDisabled"> {{text('mostrar desativados')}}</label>
                    <label class="mdc-tree-curation__check"><input type="checkbox" v-model="showDuplicates"> {{text('destacar duplicatas')}}</label>
                </div>
            </div>

            <div ref="work" class="mdc-tree-curation__work" :class="{ 'mdc-tree-curation__work--full': fullscreen }">
                <div class="mdc-tree-curation__stage">
                    <template v-if="view === 'mapa'">
                        <mdc-tree-map ref="map" :tree="tree" :selected="selected" :show-disabled="showDisabled" :show-duplicates="showDuplicates" :highlight="matches" @select="selected = $event"></mdc-tree-map>

                        <!-- Ações do mapa, no canto do quadro. -->
                        <div class="mdc-tree-curation__map-tools">
                            <button type="button" class="button button--sm button--primary-outline" :disabled="!current || !current.node.children.length" @click="$refs.map.openBranch(selected)">{{text('abrir ramo')}}</button>
                            <button type="button" class="button button--sm button--primary-outline" @click="$refs.map.closeAll()">{{text('fechar tudo')}}</button>
                            <button type="button" class="button button--sm button--primary-outline" @click="$refs.map.fit()">{{text('enquadrar')}}</button>
                            <button v-if="canFullscreen" type="button" class="button button--sm button--primary-outline" :aria-pressed="fullscreen" @click="toggleFullscreen()">{{fullscreen ? text('sair da tela cheia') : text('tela cheia')}}</button>
                        </div>
                    </template>
                    <mdc-tree-list v-else ref="list" :tree="tree" :selected="selected" :show-disabled="showDisabled" :show-duplicates="showDuplicates" :highlight="matches" @select="selected = $event"></mdc-tree-list>
                </div>

                <aside class="mdc-tree-curation__panel" aria-live="polite">
                    <p v-if="!current" class="mdc-tree-curation__hint">{{text('escolha')}}</p>
                    <mdc-tree-node-panel v-else :node="current.node" :parent="current.parent" :path="current.path" :busy="busy" @select="focus"></mdc-tree-node-panel>
                </aside>
            </div>
        </mc-tab>

        <mc-tab v-if="definition.queue" :label="format('aba fila', pendingOthers)" slug="nao-encontrou" cache>
            <mdc-tree-others @count="pendingOthers = $event"></mdc-tree-others>
        </mc-tab>
    </mc-tabs>
</div>
