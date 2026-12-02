<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

// Importado por `mdc-acting-field`; a recursão usa o registro global do componente.
?>
<div class="mdc-acting-list" role="group" :aria-labelledby="idPrefix + '-titulo'">
    <span class="mdc-acting-list__title">
        <span :id="idPrefix + '-titulo'">{{acting.format('titulo nivel ' + level, label)}}</span>
        <button type="button" class="mdc-help" :aria-expanded="helpOpen ? 'true' : 'false'" :aria-controls="idPrefix + '-ajuda'"
            :title="acting.text('ver explicacao')" :aria-label="acting.text('ver explicacao')" @click.prevent.stop="helpOpen = !helpOpen">?</button>
    </span>
    <p v-if="helpOpen" :id="idPrefix + '-ajuda'" class="field__description mdc-help-text">{{acting.text('ajuda nivel ' + level)}}</p>

    <template v-for="node in items" :key="node.id">
        <label class="check-row" :class="{ selected: acting.isChecked(node) }">
            <input type="checkbox" :checked="acting.isChecked(node)" :disabled="acting.disabled" @change="acting.toggle(node, $event.target.checked)">
            {{node.name}}
        </label>

        <div v-if="acting.isChecked(node) && !last" class="subtipologia-box">
            <mdc-acting-list :at="'n' + node.id" :level="level + 1" :label="node.name" :items="node.children"></mdc-acting-list>
        </div>
    </template>

    <template v-if="level >= 3">
        <label class="check-row" :class="{ selected: unidentified }">
            <input type="checkbox" :checked="unidentified" :disabled="acting.disabled" @change="acting.setUnidentified(at, $event.target.checked)">
            {{acting.text('nao identificado')}}
        </label>

        <div v-if="unidentified && !last" class="subtipologia-box">
            <mdc-acting-list :at="at + '.u'" :level="level + 1" :label="acting.text('nao identificado')"></mdc-acting-list>
        </div>
    </template>

    <div class="field">
        <label :for="idPrefix + '-outro'">{{acting.text('informe nivel ' + level)}}</label>
        <input type="text" :id="idPrefix + '-outro'" :value="written" :maxlength="acting.otherMaxLength" :disabled="acting.disabled" @change="acting.setText(at, $event.target.value)">
    </div>

    <div v-if="written && !last" class="subtipologia-box">
        <mdc-acting-list :at="at + '.t'" :level="level + 1" :label="written"></mdc-acting-list>
    </div>
</div>
