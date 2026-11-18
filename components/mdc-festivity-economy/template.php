<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-accordion
    mc-alert
    mc-icon
    mc-loading
');
?>
<div class="mdc-festivity-economy mdc-festivity-choices" role="group" :aria-label="fieldLabel || undefined">
    <p class="mdc-festivity-choices__hint">{{text('como')}}</p>

    <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
    <mc-alert v-if="failed" type="danger">{{text('falha')}}</mc-alert>
    <mc-alert v-if="removed.length" type="warning">{{format('removidos', removed.join(', '))}}</mc-alert>
    <mc-alert v-if="moved.length" type="warning">{{format('movidos', moved.join(', '))}}</mc-alert>

    <template v-if="tree">
        <div class="mdc-festivity-choices__selected" aria-live="polite">
            <span class="mdc-festivity-choices__selected-title">{{text('selecionados')}}</span>
            <p v-if="!tags.length" class="mdc-festivity-choices__empty">{{text('nenhum')}}</p>

            <!-- Marcação do mc-tag-list. -->
            <div v-else class="mc-tag-list">
                <ul class="mc-tag-list__tagList">
                    <li v-for="tag in tags" :key="tag.key" class="mc-tag-list__tag" :class="{ 'mc-tag-list__tag--editable': !disabled }">
                        <span>{{tag.label}}</span>
                        <!-- Botão que tira a etiqueta, também pelo teclado. -->
                        <button v-if="!disabled" type="button" class="mdc-festivity-choices__remove" :aria-label="format('remover', tag.label)" @click="tag.remove()">
                            <mc-icon name="delete"></mc-icon>
                        </button>
                    </li>
                </ul>
            </div>
        </div>

        <!-- Um acordeão por segmento, aberto se já tem atividade marcada. -->
        <mc-accordion v-for="(segment, index) in tree" :key="segment.id" :open="countIn(segment) > 0" class="mdc-festivity-choices__segment" @open="opened.add(segment.id)" @close="opened.delete(segment.id)">
            <template #title>
                <button type="button" class="mdc-festivity-choices__segment-title" :aria-expanded="String(opened.has(segment.id))">
                    {{index + 1}}. {{segment.name}}
                    <span v-if="countIn(segment)" class="mdc-festivity-choices__count">{{countIn(segment)}}</span>
                </button>
            </template>
            <template #content>
                <div class="mdc-festivity-choices__list">
                    <label v-for="activity in segment.children" :key="activity.id" class="check-row" :class="{ selected: isChecked(activity.id) }">
                        <input type="checkbox" :checked="isChecked(activity.id)" :disabled="disabled" @change="toggle(activity.id)">
                        {{activity.name}}
                    </label>
                </div>
            </template>
        </mc-accordion>

        <div class="field">
            <label :for="'mdc-festivity-economy-other-' + uid">{{text('outra')}}</label>
            <input type="text" :id="'mdc-festivity-economy-other-' + uid" :value="other" :maxlength="otherMaxLength" :disabled="disabled" :placeholder="text('outra ajuda')" @change="setOther($event.target.value)">
        </div>
    </template>
</div>
