<?php

namespace Tests\MDC;

use MDC\Services\FestivityOpportunity;

/**
 * Nas subclasses dos testes do programa, a oportunidade em teste vira a dos festejos, com uma das mestras ao lado.
 * Chamar depois de montar a oportunidade em teste: reinicia o construtor e volta ao usuário logado. Requer o
 * OpportunityBuilder e o UserDirector.
 */
trait FestivityAsProgram
{
    use ProgramOpportunity;

    protected function useAsProgram(int $opportunityId): void
    {
        $authenticated = $this->app->auth->authenticatedUser;
        $this->createProgramOpportunity();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $opportunityId;
        $this->login($authenticated);
    }
}
