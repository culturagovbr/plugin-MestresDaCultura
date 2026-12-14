<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

// Os grupos de cada lista, do arquivo do festejo.
$this->jsObject['config']['mdcFestivityChecklist'] = [
    'accessibility' => \MDC\Services\FestivityAccessibilityField::groups(),
    'shelter' => \MDC\Services\FestivityShelterField::groups(),
];
