<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * Formulário do festejo: a classificação explica segmentos e tipologias, e o tipo de local vai para a localização,
 * antes do território.
 */
class FestivityPresentationStepTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Apresentação do Festejo', 1)
                    ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                    ->createField('local', 'select', title: 'Onde o festejo é realizado', options: ['Espaço público'], config: ['mdcEventKey' => 'mdcFestejoTipoLocal'])
                ->createStep('Localização e agenda', 2)
                    ->createField('agenda', 'text', title: 'Agenda do festejo')
                    ->createField('territorio', 'select', title: 'Território em que o festejo é realizado', options: ['Urbano'], config: ['mdcEventKey' => 'mdcFestejoTerritorio'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        // A ordem do formulário, que o montador não grava.
        foreach (['classificacao' => 1, 'local' => 2, 'agenda' => 10, 'territorio' => 11] as $name => $order) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order, 'id' => $this->id($name)]);
        }

        $this->useAsProgram($this->opportunity->id);
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    /** @return array{step: string, order: int, description: ?string} */
    private function field(string $name): array
    {
        return $this->app->conn->fetchAssociative(
            'SELECT s.name AS step, f.display_order AS order, f.description FROM registration_field_configuration f JOIN registration_step s ON s.id = f.step_id WHERE f.id = :id',
            ['id' => $this->id($name)]
        );
    }

    function testTheClassificationExplainsSegmentsAndTypologies()
    {
        $this->assertSame([], $this->runUpdate('mdc: explica a classificação do festejo na pergunta', $this->opportunity, FestivityOpportunity::CONFIG_KEY));
        $this->assertStringStartsWith('O Festejo será classificado em Segmentos e Tipologias.', (string) $this->field('classificacao')['description']);
    }

    function testThePlaceTypeGoesToTheLocationBeforeTheTerritory()
    {
        $this->assertSame([], $this->runUpdate('mdc: leva o tipo de local do festejo para a etapa de localização', $this->opportunity, FestivityOpportunity::CONFIG_KEY));

        $this->assertSame(['Localização e agenda', 11], [$this->field('local')['step'], (int) $this->field('local')['order']]);
        $this->assertSame(12, (int) $this->field('territorio')['order'], 'O território desce uma posição');
        $this->assertSame(10, (int) $this->field('agenda')['order'], 'O que vem antes fica');

        $this->assertSame([], $this->runUpdate('mdc: leva o tipo de local do festejo para a etapa de localização', $this->opportunity, FestivityOpportunity::CONFIG_KEY));
        $this->assertSame(12, (int) $this->field('territorio')['order'], 'Rodar de novo não mexe');
    }
}
