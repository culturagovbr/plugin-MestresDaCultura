<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use Tests\Builders\PhasePeriods\ConcurrentEndingAfter;
use Tests\Builders\PhasePeriods\Open;
use Tests\Enums\EvaluationMethods;

/**
 * Cria e configura as oportunidades do programa, com a moderação documental na raiz: a das mestras e a dos festejos.
 * O construtor fica na última criada. Requer o OpportunityBuilder e o UserDirector.
 */
trait ProgramOpportunity
{
    private function createProgramOpportunity(): Opportunity
    {
        $fixed = $this->createModeratedOpportunity();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $fixed->id;

        return $fixed;
    }

    private function createFestivityOpportunity(): Opportunity
    {
        $festivities = $this->createModeratedOpportunity();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivities->id;

        return $festivities;
    }

    private function createModeratedOpportunity(): Opportunity
    {
        $superAdmin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($superAdmin);

        $this->opportunityBuilder
            ->reset(owner: $superAdmin->profile, owner_entity: $superAdmin->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->addEvaluationPhase(EvaluationMethods::documentary)
                ->setEvaluationPeriod(new ConcurrentEndingAfter)
                ->save()
                ->done();

        return $this->opportunityBuilder->refresh()->getInstance();
    }
}
