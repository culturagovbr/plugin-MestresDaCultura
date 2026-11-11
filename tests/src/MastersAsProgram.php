<?php

namespace Tests\MDC;

use MDC\Services\FixedOpportunity;

/** A oportunidade em teste vira a das mestras; as subclasses dos festejos trocam pelo FestivityAsProgram. */
trait MastersAsProgram
{
    protected function useAsProgram(int $opportunityId): void
    {
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $opportunityId;
    }
}
