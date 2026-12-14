<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    entity-gallery
');
?>
<entity-gallery :entity="entity" :editable="!disabled" class="mdc-festivity-photos"></entity-gallery>
