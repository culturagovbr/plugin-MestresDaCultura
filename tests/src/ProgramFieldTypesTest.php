<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\ActingField;
use MestresDaCultura\Hooks\ProgramForm;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/** O editor do formulário oferece os tipos de campo do programa só nas oportunidades do programa. */
class ProgramFieldTypesTest extends TestCase
{
    use MastersAsProgram;
    use OpportunityBuilder;
    use UserDirector;

    private function opportunity(bool $withActing = false): Opportunity
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $builder = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save();

        if ($withActing) {
            $builder->firstPhase()
                ->createStep('Etapa', 1)
                    ->createField('atuacao', ActingField::SLUG, title: 'Atuação')
                ->done()
                ->save();
        }

        return $builder->refresh()->getInstance();
    }

    /** @return string[] os tipos oferecidos no editor da oportunidade */
    private function offered(Opportunity $opportunity): array
    {
        $types = array_values($this->app->getRegisteredRegistrationFieldTypes());

        return array_map(fn ($type) => $type->slug, ProgramForm::offeredTypes($this->app->plugins['MDC'], $types, $opportunity));
    }

    function testAnotherOpportunityDoesNotOfferTheProgramTypes()
    {
        $offered = $this->offered($this->opportunity());

        $this->assertNotContains(ActingField::SLUG, $offered);
        $this->assertContains('select', $offered, 'Os do core seguem');
    }

    function testAFieldAlreadyThereKeepsItsType()
    {
        $this->assertContains(ActingField::SLUG, $this->offered($this->opportunity(withActing: true)), 'O campo que já existe segue editável');
    }

    function testTheProgramOpportunityOffersThem()
    {
        $opportunity = $this->opportunity();
        $this->useAsProgram($opportunity->id);

        $this->assertContains(ActingField::SLUG, $this->offered($opportunity));
    }
}
