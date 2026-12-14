<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */
?>
<div class="mdc-festivity-period" role="group" :aria-label="fieldLabel || undefined">
    <div class="field__group">
        <label v-for="item in config.periodicities" :key="item.key" class="input__label input__radioLabel">
            <input type="radio" :name="name" :value="item.key" :checked="periodicity === item.key" :disabled="disabled" @change="choose(item.key)"> {{item.label}}
        </label>
    </div>
    <div v-for="index in count" :key="index" class="field">
        <label class="field__title" :for="`${name}-${index}`">{{monthLabel(index - 1)}}</label>
        <select :id="`${name}-${index}`" :value="month(index - 1)" :disabled="disabled" @change="setMonth(index - 1, $event.target.value)">
            <option value="">{{text('escolha')}}</option>
            <option v-for="(label, number) in config.months" :key="number" :value="number" :disabled="taken(index - 1, number)">{{label}}</option>
        </select>
    </div>
</div>
