<?php

namespace Tests\MDC;

use MDC\Services\FestivityOpportunity;
use Tests\Builders\OpportunityBuilder;

/**
 * Nas subclasses dos testes do programa, a oportunidade em teste vira a dos festejos, com uma das mestras ao lado,
 * montada num construtor à parte. Volta ao usuário logado. Requer o OpportunityBuilder e o UserDirector.
 */
trait FestivityAsProgram
{
    use ProgramOpportunity;

    protected function useAsProgram(int $opportunityId): void
    {
        $authenticated = $this->app->auth->authenticatedUser;
        $builder = $this->opportunityBuilder;
        $this->opportunityBuilder = new OpportunityBuilder();

        try {
            $this->createProgramOpportunity();
        } finally {
            $this->opportunityBuilder = $builder;
        }

        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $opportunityId;
        $this->login($authenticated);
    }
}
