<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-accordion
    mc-icon
    mdc-selected-tree
');
?>
<div class="mdc-festivity-checklist mdc-festivity-choices" role="group" :aria-label="fieldLabel || undefined">
    <div class="mdc-festivity-choices__selected">
        <span class="mdc-festivity-choices__selected-title">{{text('selecionados')}}</span>
        <mdc-selected-tree :items="selected" :empty="text('nenhum')" :disabled="disabled"></mdc-selected-tree>
    </div>

    <template v-for="(group, index) in groups" :key="group.label || index">
        <!-- O grupo com nome é um acordeão numerado, aberto se já tem item marcado; o título abre o grupo. -->
        <mc-accordion v-if="group.label" :open="countIn(group) > 0" class="mdc-festivity-choices__segment" @open="opened.add(group.label)" @close="opened.delete(group.label)">
            <template #title>
                <button type="button" class="mdc-festivity-choices__segment-title" :aria-expanded="String(opened.has(group.label))">
                    {{index + 1}}. {{group.label}}
                    <span v-if="countIn(group)" class="mdc-festivity-choices__count">{{countIn(group)}}</span>
                </button>
            </template>
            <template #content>
                <div class="mdc-festivity-choices__list">
                    <label v-for="item in group.items" :key="item" class="check-row" :class="{ selected: items.includes(item) }">
                        <input type="checkbox" :checked="items.includes(item)" :disabled="disabled" @change="toggle(item)">
                        {{item}}
                    </label>
                </div>
            </template>
        </mc-accordion>

        <div v-else class="mdc-festivity-choices__list">
            <label v-for="item in group.items" :key="item" class="check-row" :class="{ selected: items.includes(item) }">
                <input type="checkbox" :checked="items.includes(item)" :disabled="disabled" @change="toggle(item)">
                {{item}}
            </label>
        </div>
    </template>

    <div class="field">
        <label :for="'mdc-festivity-checklist-other-' + uid">{{text('outro')}}</label>
        <input type="text" :id="'mdc-festivity-checklist-other-' + uid" :value="other" :maxlength="otherMaxLength" :disabled="disabled" :placeholder="text('outro ajuda')" @change="setOther($event.target.value)">
    </div>
</div>
