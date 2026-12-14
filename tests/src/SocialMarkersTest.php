<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * As perguntas dos marcadores sociais do formulário das mestras ficam obrigatórias.
 */
class SocialMarkersTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RunsDbUpdate;

    private const UPDATE = 'mdc: torna obrigatórias as perguntas dos marcadores sociais';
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
                ->createStep('Etapa 1', 1)
                    ->createField('secao', 'section', title: 'Marcadores Sociais')
                    ->createField('genero', 'agent-owner-field', title: 'Gênero', config: ['entityField' => 'genero'])
                    ->createField('orientacao', 'agent-owner-field', title: 'Orientação sexual', config: ['entityField' => 'orientacaoSexual'])
                    ->createField('raca', 'agent-owner-field', title: 'Raça/Cor', config: ['entityField' => 'raca'])
                    ->createField('pcd', 'select', title: 'Você é uma pessoa com deficiência?', options: ['Sim', 'Não'])
                    ->createField('deficiencia', 'agent-owner-field', title: 'Tipo', field_condition: 'pcd:Sim', config: ['entityField' => 'pessoaDeficiente'])
                    ->createField('povos', 'select', title: 'Povos ou comunidades tradicionais?', options: ['Sim', 'Não'])
                    ->createField('comunidade', 'agent-owner-field', title: 'Qual', field_condition: 'povos:Sim', config: ['entityField' => 'comunidadesTradicional'])
                    ->createField('outra', 'select', title: 'Outra pergunta', options: ['Sim', 'Não'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
    }

    /** @return array<string,bool> identificador => obrigatória */
    private function required(array $names): array
    {
        $result = [];

        foreach ($names as $name) {
            $id = (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
            $result[$name] = (bool) $this->app->conn->fetchOne('SELECT required FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
        }

        return $result;
    }

    function testTheMarkersBecomeRequired()
    {
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(
            ['genero' => true, 'orientacao' => true, 'raca' => true, 'pcd' => true, 'povos' => true, 'outra' => false, 'deficiencia' => false],
            $this->required(['genero', 'orientacao', 'raca', 'pcd', 'povos', 'outra', 'deficiencia'])
        );
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity), 'Rodar de novo não reclama');
    }

    function testAMarkerWithoutTheYesOrNoBecomesRequired()
    {
        $id = (int) substr($this->opportunityBuilder->getFieldName('comunidade', $this->opportunity), 6);
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET conditional = FALSE, conditional_field = NULL, conditional_value = NULL WHERE id = :id', ['id' => $id]);

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(['comunidade' => true, 'povos' => false, 'pcd' => true], $this->required(['comunidade', 'povos', 'pcd']));
    }

    function testAMissingMarkerIsReported()
    {
        $id = (int) substr($this->opportunityBuilder->getFieldName('comunidade', $this->opportunity), 6);
        $this->app->conn->executeStatement('DELETE FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
        $this->app->em->refresh($this->opportunity);

        $this->assertSame(['mdc: pergunta de marcador social não achada: comunidadesTradicional'], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(['povos' => false, 'genero' => true], $this->required(['povos', 'genero']));
    }
}
