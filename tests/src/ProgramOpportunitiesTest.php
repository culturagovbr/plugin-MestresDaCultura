<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use MDC\Services\ProgramOpportunities;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * As oportunidades do programa: a das mestras e a dos festejos, com as fases de cada uma.
 */
class ProgramOpportunitiesTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RegistrationDirector;
    use UserDirector;

    private Opportunity $masters;

    private Opportunity $festivities;

    private Opportunity $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->masters = $this->createProgramOpportunity();
        $this->festivities = $this->createFestivityOpportunity();
        $this->other = $this->createModeratedOpportunity();
    }

    private function phaseOf(Opportunity $opportunity): Opportunity
    {
        return current(array_filter($opportunity->allPhases, fn ($phase) => $phase->id !== $opportunity->id));
    }

    function testTheProgramIsBothOpportunitiesAndTheirPhases()
    {
        $program = new ProgramOpportunities();

        $this->assertTrue($program->matches($this->masters), 'A das mestras é do programa');
        $this->assertTrue($program->matches($this->festivities), 'A dos festejos é do programa');
        $this->assertTrue($program->matches($this->phaseOf($this->festivities)), 'A fase da dos festejos é do programa');
        $this->assertFalse($program->matches($this->other), 'Outra oportunidade fica de fora');
        $this->assertFalse($program->matches(null));
    }

    function testEachOpportunityIsToldApart()
    {
        $masters = new FixedOpportunity();
        $festivities = new FestivityOpportunity();
        $program = new ProgramOpportunities($masters, $festivities);

        $this->assertSame($festivities, $program->of($this->phaseOf($this->festivities)));
        $this->assertSame($masters, $program->of($this->masters));
        $this->assertSame($masters, $program->of($this->phaseOf($this->masters)), 'A fase da das mestras é do programa');
        $this->assertNull($program->of($this->other));
        $this->assertFalse($masters->matches($this->festivities), '"Das mestras" não vale para a dos festejos');
        $this->assertFalse($festivities->matches($this->masters), '"Dos festejos" não vale para a das mestras');
        $this->assertFalse($festivities->matches($this->phaseOf($this->masters)));
    }

    function testOnlyTheRootIsTheRegistrationPhase()
    {
        $masters = new FixedOpportunity();
        $festivities = new FestivityOpportunity();
        $program = new ProgramOpportunities($masters, $festivities);

        $this->assertSame($festivities, $program->registrationPhaseOf($this->festivities));
        $this->assertSame($masters, $program->registrationPhaseOf($this->masters));
        $this->assertNull($program->registrationPhaseOf($this->phaseOf($this->festivities)), 'A fase final não é a de cadastro');
        $this->assertNull($program->registrationPhaseOf($this->phaseOf($this->masters)), 'Nem a fase das mestras');
        $this->assertNull($program->registrationPhaseOf($this->other));
        $this->assertNull($program->registrationPhaseOf(null));
    }

    function testTheIdsAreThoseOfBothOpportunities()
    {
        $ids = (new ProgramOpportunities)->ids();

        foreach ([...$this->masters->allPhases, ...$this->festivities->allPhases] as $phase) {
            $this->assertContains($phase->id, $ids);
        }

        $this->assertNotContains($this->other->id, $ids);
    }

    function testRegistrationsOfEachOpportunityAreIncluded()
    {
        $program = new ProgramOpportunities();

        $this->assertTrue($program->includes($this->registrationDirector->createDraftRegistrations($this->masters, 1)[0]));
        $this->assertTrue($program->includes($this->registrationDirector->createDraftRegistrations($this->festivities, 1)[0]));
        $this->assertFalse($program->includes($this->registrationDirector->createDraftRegistrations($this->other, 1)[0]));
    }

    function testWithoutTheFestivityKeyOnlyTheMastersOpportunityCounts()
    {
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = null;
        $program = new ProgramOpportunities();

        $this->assertTrue($program->matches($this->masters));
        $this->assertFalse($program->matches($this->festivities));
        $this->assertSame([], (new FestivityOpportunity)->ids());
    }

    function testWithoutAnyKeyNothingIsLogged()
    {
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = null;
        $log = $this->captureLog();
        $program = new ProgramOpportunities();

        $this->assertNull($program->of($this->masters));
        $this->assertSame([], $program->ids());
        $this->assertFalse($program->includes($this->registrationDirector->createDraftRegistrations($this->other, 1)[0]));
        $this->assertSame([], $log->getRecords(), 'Sem as chaves, o programa fica desligado sem escrever no log');
    }
}
