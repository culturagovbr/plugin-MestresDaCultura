<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-accordion
    mc-alert
    mc-icon
    mdc-selected-tree
    mc-loading
');
?>
<div class="mdc-festivity-classification mdc-festivity-choices" role="group" :aria-label="fieldLabel || undefined">
    <p class="mdc-festivity-choices__hint">{{text('como')}}</p>

    <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
    <mc-alert v-if="failed" type="danger">{{text('falha')}}</mc-alert>
    <mc-alert v-if="removed.length" type="warning">{{format('removidos', removed.join(', '))}}</mc-alert>
    <mc-alert v-if="moved.length" type="warning">{{format('movidos', moved.join(', '))}}</mc-alert>

    <template v-if="tree">
        <div class="mdc-festivity-choices__selected">
            <span class="mdc-festivity-choices__selected-title">{{text('selecionados')}}</span>
            <mdc-selected-tree :items="selected" :empty="text('nenhum')" :disabled="disabled"></mdc-selected-tree>
        </div>

        <!-- Um segmento só, pelo rádio; a chave muda com a escolha, e o acordeão abre junto. -->
        <mc-accordion v-for="(item, index) in tree" :key="item.id + (segment === item.id ? '-marcado' : '')" :open="segment === item.id" class="mdc-festivity-choices__segment">
            <template #title>
                <label class="mdc-festivity-choices__segment-title" @click.stop>
                    <input type="radio" :name="'mdc-festivity-segment-' + uid" :ref="'segment-' + item.id" :checked="segment === item.id" :disabled="disabled" @change="chooseSegment(item)">
                    {{index + 1}}. {{item.name}}
                </label>
            </template>
            <template #content>
                <div v-if="segment === item.id" class="mdc-festivity-choices__list">
                    <p class="mdc-festivity-choices__hint">{{text('ate duas')}}</p>
                    <label v-for="typology in item.children" :key="typology.id" class="check-row" :class="{ selected: typologies.includes(typology.id) }">
                        <input type="checkbox" :checked="typologies.includes(typology.id)" :disabled="disabled || (isFull && !typologies.includes(typology.id))" @change="toggle(typology.id)">
                        {{typology.name}}
                    </label>
                    <div class="field">
                        <label :for="'mdc-festivity-typology-other-' + uid">{{text('outra')}}</label>
                        <input type="text" :id="'mdc-festivity-typology-other-' + uid" :value="other" :maxlength="otherMaxLength" :disabled="disabled || (isFull && !other)" :placeholder="text('outra ajuda')" @change="setOther($event.target.value)">
                    </div>
                </div>
                <p v-else class="mdc-festivity-choices__empty">{{format('fechado', item.children.length)}}</p>
            </template>
        </mc-accordion>
    </template>
</div>
