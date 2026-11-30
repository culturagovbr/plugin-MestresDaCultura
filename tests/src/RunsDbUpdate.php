<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FixedOpportunity;

/**
 * Roda uma atualização do `db-updates.php` pelo nome, como no deploy, com a oportunidade dada como a do programa.
 * Requer o CapturesLog.
 */
trait RunsDbUpdate
{
    /** @return list<string> os avisos que a atualização deixou no log */
    private function runUpdate(string $name, Opportunity $opportunity, string $configKey = FixedOpportunity::CONFIG_KEY): array
    {
        $this->app->config[$configKey] = $opportunity->id;
        $log = $this->captureLog();
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        $updates[$name]();

        return array_values(array_map(
            fn ($record) => $record['message'],
            array_filter($log->getRecords(), fn ($record) => $record['level_name'] === 'WARNING')
        ));
    }
}
