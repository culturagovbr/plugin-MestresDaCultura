<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-alert
    mc-icon
    mc-loading
');
?>
<div class="mdc-festivity-masters" role="group" :aria-label="fieldLabel || undefined">
    <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
    <mc-alert v-if="failed" type="danger">{{text('falha')}}</mc-alert>

    <ul v-if="selected.length" class="mdc-festivity-masters__selected">
        <li v-for="master in selected" :key="master.id" class="mdc-festivity-masters__chip" :class="{ 'mdc-festivity-masters__chip--out': master.unsealed || master.gone }">
            <span>{{labelOf(master)}}</span>
            <button v-if="!disabled" type="button" :ref="'remove-' + master.id" class="mdc-festivity-masters__remove" :aria-label="text('remover') + ' ' + labelOf(master)" @click="remove(master.id)">
                <mc-icon name="close"></mc-icon>
            </button>
        </li>
    </ul>

    <!-- Só depois de ler os escolhidos gravados. -->
    <template v-if="!disabled && !loading && !failed">
        <label class="sr-only" :for="inputId">{{text('buscar rotulo')}}</label>
        <input ref="search" :id="inputId" type="search" v-model="query" :placeholder="text('buscar')" autocomplete="off" @input="search">
    </template>
    <ul v-if="results.length" class="mdc-festivity-masters__results" :aria-label="text('resultados')">
        <li v-for="master in results" :key="master.id">
            <button type="button" class="mdc-festivity-masters__result" @click="add(master)">{{labelOf(master)}}</button>
        </li>
    </ul>
    <!-- Região viva, sempre na página. -->
    <p class="mdc-festivity-masters__empty" role="status">{{searchFailed ? text('falha busca') : (searched && !results.length ? text('nenhum') : '')}}</p>
    <p class="sr-only" role="status">{{announcement}}</p>
</div>
