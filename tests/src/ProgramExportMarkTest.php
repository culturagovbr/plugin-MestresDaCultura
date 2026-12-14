<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A exportação da fase de avaliação das duas oportunidades do programa leva a marca; a importação com a marca a aplica
 * sem depender da configuração.
 */
class ProgramExportMarkTest extends TestCase
{
    use OpportunityBuilder;
    use ProgramOpportunity;
    use UserDirector;

    private const MARK = 'mdcOpportunity';

    private function export(Opportunity $opportunity): array
    {
        $configuration = $this->app->repo('Opportunity')->find($opportunity->id)->evaluationMethodConfiguration;

        return $configuration->evaluationMethod->export($configuration);
    }

    function testTheExportOfEachProgramOpportunityCarriesTheMark()
    {
        $masters = $this->createProgramOpportunity();
        $festivities = $this->createFestivityOpportunity();
        $third = $this->createModeratedOpportunity();

        $flow = ['isContinuousFlow' => false, 'hasEndDate' => false];
        $this->assertSame($flow, $this->export($masters)[self::MARK] ?? null, 'A das mestras leva a marca, com o fluxo');
        $this->assertSame($flow, $this->export($festivities)[self::MARK] ?? null, 'A dos festejos leva a marca, com o fluxo');
        $this->assertArrayNotHasKey(self::MARK, $this->export($third), 'Uma terceira oportunidade não leva');
    }

    function testTheImportWithTheMarkDoesNotDependOnTheConfiguration()
    {
        $this->createProgramOpportunity();
        $festivities = $this->createFestivityOpportunity();
        $festivities->firstPhase->isContinuousFlow = true;
        $festivities->firstPhase->hasEndDate = true;
        $festivities->firstPhase->save(true);
        $exported = $this->export($festivities);

        $target = $this->createModeratedOpportunity();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = null;

        $configuration = $this->app->repo('Opportunity')->find($target->id)->evaluationMethodConfiguration;
        $this->app->disableAccessControl();
        $configuration->evaluationMethod->import($configuration, $exported);
        $this->app->enableAccessControl();

        $this->app->em->clear();
        $imported = $this->app->repo('Opportunity')->find($target->id);
        $this->assertTrue((bool) $imported->isContinuousFlow, 'O fluxo contínuo marcado chega à oportunidade importada');
        $this->assertTrue((bool) $imported->hasEndDate, 'E a data de término marcada');
    }
}
