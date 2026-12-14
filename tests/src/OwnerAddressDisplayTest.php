<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * No programa, o endereço da cópia do agente feito só de pontuação sai vazio da página; endereço de verdade e outras
 * oportunidades ficam como estão.
 */
class OwnerAddressDisplayTest extends TestCase
{
    use OpportunityBuilder;
    use RegistrationDirector;
    use UserDirector;

    private Opportunity $masters;
    private Opportunity $other;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->masters = $this->opportunity($admin);
        $this->other = $this->opportunity($admin);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->masters->id;
    }

    private function opportunity($admin): Opportunity
    {
        return $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
            ->save()
            ->refresh()
            ->getInstance();
    }

    /** Endereço que a página recebe para uma inscrição com a cópia do agente gravada com o endereço dado. */
    private function shown(Opportunity $opportunity, string $address): array
    {
        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $page = (object) ['controller' => (object) ['requestedEntity' => $registration]];
        $entity = ['agentsData' => ['owner' => ['id' => $registration->owner->id, 'endereco' => $address]]];

        $this->app->applyHookBoundTo($page, 'view.requestedEntity(Registration).result', [&$entity, Registration::class, $registration->id]);

        return [$entity['agentsData']['owner']['endereco'], $registration];
    }

    function testOnlyThePunctuationAddressOfTheProgramIsHidden()
    {
        $this->assertSame('', $this->shown($this->masters, ', ')[0]);
        $this->assertSame('', $this->shown($this->masters, ' - ')[0]);
        $this->assertSame('Rua A, 10', $this->shown($this->masters, 'Rua A, 10')[0]);
        $this->assertSame(', ', $this->shown($this->other, ', ')[0]);
    }
}
