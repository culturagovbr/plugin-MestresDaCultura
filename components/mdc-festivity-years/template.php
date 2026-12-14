<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */
?>
<div class="mdc-festivity-years" role="group" :aria-label="fieldLabel || undefined">
    <div class="mdc-festivity-years__options">
        <button v-for="year in years" :key="year" type="button" class="mdc-festivity-years__year" :class="{ 'mdc-festivity-years__year--selected': selected.includes(year) }" :aria-pressed="selected.includes(year) ? 'true' : 'false'" :disabled="disabled" @click="toggle(year)">
            {{year}}
        </button>
        <button v-if="hasEarlier" type="button" class="button button--text button--sm" @click="shown *= 2">{{text('anteriores')}}</button>
    </div>
</div>
