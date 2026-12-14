<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */
?>
<div class="mdc-portfolio-pages" hidden>
    <vue-qrcode :value="profileUrl" :options="{ width: 240, margin: 0, color: { dark: '#141c2e', light: '#f4edc6' } }" tag="svg" @ready="arrange"></vue-qrcode>
</div>
