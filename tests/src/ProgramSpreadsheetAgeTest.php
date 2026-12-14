<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Job;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use MDC\Services\RegistrationsSpreadsheet;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/** A coluna de idade entra depois da data de nascimento só na planilha das mestras, pelo job do core. */
class ProgramSpreadsheetAgeTest extends TestCase
{
    use OpportunityBuilder;
    use RegistrationDirector;
    use UserDirector;

    /** @return array{Opportunity, string} a oportunidade e o campo da data de nascimento */
    private function opportunityWithBirthDate(): array
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('nascimento', 'text', title: 'Data de nascimento', config: ['entityField' => 'dataDeNascimento'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        return [$opportunity, $this->opportunityBuilder->getFieldName('nascimento')];
    }

    /** @return string[] as colunas que o job da planilha monta para a oportunidade */
    private function columnsOf(Opportunity $opportunity, string $birth): array
    {
        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();

        $job = $this->app->enqueueOrReplaceJob(RegistrationsSpreadsheet::JOB, [
            'owner' => $registration->opportunity,
            'authenticatedUser' => $this->app->user,
            'extension' => 'csv',
            'entityClassName' => Registration::class,
            'query' => ['@select' => "number,{$birth}", '@opportunity' => $registration->opportunity->id],
        ]);

        return array_keys($this->app->getRegisteredJobType(RegistrationsSpreadsheet::JOB)->getHeader($job));
    }

    function testTheAgeComesOnlyInTheMastersSpreadsheet()
    {
        [$masters, $mastersBirth] = $this->opportunityWithBirthDate();
        [$festivities, $festivitiesBirth] = $this->opportunityWithBirthDate();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $masters->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivities->id;

        $masters = $this->columnsOf($masters, $mastersBirth);
        $this->assertContains('mdcAge', $masters, 'Nas mestras, a idade');
        $this->assertSame(array_search($mastersBirth, $masters, true) + 1, array_search('mdcAge', $masters, true), 'Logo depois do nascimento');
        $this->assertNotContains('mdcAge', $this->columnsOf($festivities, $festivitiesBirth), 'Nos festejos, sem a idade');
    }
}
