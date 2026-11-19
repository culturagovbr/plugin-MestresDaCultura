<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MDC\Services\FixedOpportunity;

// O subsite dos locais do festejo, o mesmo que o servidor confere.
$this->jsObject['config']['mdcFestivityAgenda'] = ['subsiteId' => FixedOpportunity::configuredSubsiteId() ?: $app->getCurrentSubsiteId()];
