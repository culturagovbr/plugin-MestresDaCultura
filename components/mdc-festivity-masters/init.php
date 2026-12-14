<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

// O selo do programa, que a busca exige.
$this->jsObject['config']['mdcFestivityMasters'] = ['sealId' => (new \MDC\Services\ProgramSeal)->configuredId() ?? 0];
