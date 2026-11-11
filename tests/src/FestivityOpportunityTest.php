<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A oportunidade dos festejos: lida da chave própria, desligada sem aviso quando não configurada e ignorada com aviso
 * quando a configuração não serve ao programa.
 */
class FestivityOpportunityTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use ProgramSubsite;
    use UserDirector;

    private function phaseOf(Opportunity $opportunity): Opportunity
    {
        return current(array_filter($opportunity->allPhases, fn ($phase) => $phase->id !== $opportunity->id));
    }

    // Lê duas vezes com o id dado; devolve a oportunidade e a quantidade de registros no log.
    private function readTwice(mixed $id): array
    {
        $log = $this->captureLog();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $id;
        $service = new FestivityOpportunity();
        $service->get();

        return [$service->get(), count($log->getRecords())];
    }

    function testReadsItsOwnKey()
    {
        $masters = $this->createProgramOpportunity();
        $festivities = $this->createFestivityOpportunity();

        $this->assertSame($festivities->id, (new FestivityOpportunity)->get()?->id, 'A dos festejos é lida da chave dela');
        $this->assertSame($masters->id, (new FixedOpportunity)->get()?->id, 'A das mestras segue lida da chave dela');
    }

    function testWithoutTheKeyItIsOffWithoutLogging()
    {
        $this->createProgramOpportunity();

        [$opportunity, $records] = $this->readTwice(null);

        $this->assertNull($opportunity, 'Sem a chave, não há oportunidade dos festejos');
        $this->assertSame(0, $records, 'Sem a chave, nada vai ao log');
        $this->assertFalse((new FestivityOpportunity)->isConfigured());
    }

    function testAnIdThatDoesNotExistIsIgnoredWithOneWarning()
    {
        $this->createProgramOpportunity();

        [$opportunity, $records] = $this->readTwice(999999999);

        $this->assertNull($opportunity);
        $this->assertSame(1, $records, 'Um aviso só, nas duas leituras');
    }

    function testTheMastersOpportunityIsIgnoredWithOneWarning()
    {
        $masters = $this->createProgramOpportunity();

        [$opportunity, $records] = $this->readTwice($masters->id);

        $this->assertNull($opportunity, 'A das mestras não pode ser também a dos festejos');
        $this->assertSame(1, $records);
    }

    function testAPhaseOfTheMastersOpportunityIsIgnoredWithOneWarning()
    {
        $masters = $this->createProgramOpportunity();

        [$opportunity, $records] = $this->readTwice($this->phaseOf($masters)->id);

        $this->assertNull($opportunity, 'Uma fase da das mestras não pode ser a dos festejos');
        $this->assertSame(1, $records);
    }

    function testAPhaseOfAnotherOpportunityIsIgnoredWithOneWarning()
    {
        $this->createProgramOpportunity();
        $other = $this->createFestivityOpportunity();

        [$opportunity, $records] = $this->readTwice($this->phaseOf($other)->id);

        $this->assertNull($opportunity, 'A dos festejos é uma oportunidade raiz');
        $this->assertSame(1, $records);
    }

    function testAnOpportunityOfAnotherSubsiteIsIgnoredWithOneWarning()
    {
        $masters = $this->createProgramOpportunity();
        $festivities = $this->createFestivityOpportunity();
        $this->putInSubsite('opportunity', $masters->id, $this->createProgramSubsite($masters->owner->id));

        [$opportunity, $records] = $this->readTwice($festivities->id);

        $this->assertNull($opportunity, 'A dos festejos fica no subsite da das mestras');
        $this->assertSame(1, $records);
    }

    function testTheMastersConfiguredAsAPhaseOfTheFestivitiesIsIgnoredWithOneWarning()
    {
        $festivities = $this->createFestivityOpportunity();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->phaseOf($festivities)->id;

        $log = $this->captureLog();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivities->id;

        $this->assertNull((new FestivityOpportunity)->get(), 'A das mestras não pode ser uma fase da dos festejos');
        $this->assertTrue($log->hasWarningThatContains('tem a oportunidade das mestras como fase'), 'O aviso diz o motivo certo');
    }

    function testAnInvalidConfigurationWarnsOncePerRequest()
    {
        $masters = $this->createProgramOpportunity();
        $log = $this->captureLog();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $masters->id;

        foreach (range(1, 3) as $read) {
            $this->assertNull((new FestivityOpportunity)->get());
        }

        $this->assertSame(1, count($log->getRecords()), 'Instâncias novas na mesma requisição não repetem o aviso');
    }

    function testAMissingIdWarnsOncePerRequest()
    {
        $this->createProgramOpportunity();
        $log = $this->captureLog();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = 999999998;

        foreach (range(1, 3) as $read) {
            $this->assertNull((new FestivityOpportunity)->get());
        }

        $this->assertSame(1, count($log->getRecords()));
    }

    function testAMissingMastersOpportunityIsReportedAsSuch()
    {
        $festivities = $this->createFestivityOpportunity();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = 999999997;

        $log = $this->captureLog();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivities->id;

        $this->assertNull((new FestivityOpportunity)->get());
        $this->assertTrue($log->hasWarningThatContains('sem a oportunidade das mestras'), 'O aviso diz o motivo certo');
    }

    function testInTheMastersSubsiteItIsValid()
    {
        $masters = $this->createProgramOpportunity();
        $festivities = $this->createFestivityOpportunity();
        $subsite = $this->createProgramSubsite($masters->owner->id);
        $this->putInSubsite('opportunity', $masters->id, $subsite);
        $this->putInSubsite('opportunity', $festivities->id, $subsite);

        [$opportunity, $records] = $this->readTwice($festivities->id);

        $this->assertSame($festivities->id, $opportunity?->id);
        $this->assertSame(0, $records);
        $this->assertSame($subsite, FixedOpportunity::configuredSubsiteId(), 'O subsite do programa segue o da das mestras');
        $this->assertSame($masters->id, (new FixedOpportunity)->get()?->id);
    }

    function testWithoutTheMastersOpportunityItDoesNotTurnTheProgramOn()
    {
        $festivities = $this->createFestivityOpportunity();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;

        [$opportunity, $records] = $this->readTwice($festivities->id);

        $this->assertNull($opportunity, 'Só a dos festejos configurada não liga o programa');
        $this->assertSame(1, $records);
        $this->assertFalse(FixedOpportunity::configuredSubsiteId(), 'O subsite do programa segue sendo o da das mestras');
    }
}
