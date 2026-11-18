<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MDC\Services\FestivityPeriodField;

// As periodicidades, com os meses que cada uma pede, e os nomes dos meses.
$labels = FestivityPeriodField::periodicityLabels();

$this->jsObject['config']['mdcFestivityPeriod'] = [
    'periodicities' => array_map(
        fn ($key, $months) => ['key' => $key, 'label' => $labels[$key], 'months' => $months],
        array_keys(FestivityPeriodField::PERIODICITIES),
        FestivityPeriodField::PERIODICITIES
    ),
    'months' => FestivityPeriodField::monthNames(),
];
