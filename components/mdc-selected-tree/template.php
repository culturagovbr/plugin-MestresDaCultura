<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-icon
');
?>
<div class="mdc-selected-tree" aria-live="polite">
    <p v-if="!items.length" class="mdc-selected-tree__empty">{{ empty }}</p>

    <div v-for="box in boxes" :key="box.root.key" class="mdc-selected-tree__segment">
        <div class="mdc-selected-tree__title">
            <span>{{ box.root.label }}</span>
            <button v-if="box.root.remove && !disabled" type="button" class="mdc-selected-tree__remove" :aria-label="format('remover', box.root.label)" @click="box.root.remove()">
                <mc-icon name="delete"></mc-icon>
            </button>
        </div>

        <ul v-if="box.rows.length" class="mdc-selected-tree__list">
            <li v-for="row in box.rows" :key="row.item.key" class="mdc-selected-tree__item" :style="{ '--mdc-level': row.level }">
                <span>{{ row.item.label }}</span>
                <button v-if="row.item.remove && !disabled" type="button" class="mdc-selected-tree__remove" :aria-label="format('remover', row.item.label)" @click="row.item.remove()">
                    <mc-icon name="delete"></mc-icon>
                </button>
            </li>
        </ul>
    </div>

    <p v-for="item in plain" :key="item.key" class="mdc-selected-tree__plain">
        <span>{{ item.label }}</span>
        <button v-if="item.remove && !disabled" type="button" class="mdc-selected-tree__remove" :aria-label="format('remover', item.label)" @click="item.remove()">
            <mc-icon name="delete"></mc-icon>
        </button>
    </p>
</div>
