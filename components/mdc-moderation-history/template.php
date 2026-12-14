<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */
?>
<div v-if="last" class="mdc-moderation-history">
    <p class="mdc-moderation-history__last">{{ describe(last) }}</p>

    <details v-if="previous.length" class="mdc-moderation-history__previous">
        <summary>{{ text('ver histórico') }} ({{ previous.length }})</summary>
        <ul>
            <li v-for="(step, index) in previous" :key="index">{{ describe(step) }}</li>
        </ul>
    </details>
</div>
