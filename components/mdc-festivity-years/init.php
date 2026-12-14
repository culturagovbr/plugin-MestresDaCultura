<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MDC\Services\FestivityFields;

// A marca do ano da primeira realização, o mínimo e o ano atual pelo relógio do servidor.
$this->jsObject['config']['mdcFestivityYears'] = [
    'firstYearKey' => FestivityFields::FIRST_YEAR,
    'min' => FestivityFields::FIRST_YEAR_MIN,
    'current' => (int) date('Y'),
];
