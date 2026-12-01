<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * Os marcadores sociais do festejo saem da etapa própria e viram um cartão no fim da etapa Sobre o Realizador.
 */
class FestivityMarkersStepTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: leva os marcadores sociais do festejo para o fim da etapa Sobre o Realizador';

    private Opportunity $opportunity;

    private int $file;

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
                ->createStep('Sobre o Realizador', 1)
                    ->createField('tipo', 'select', title: 'Tipo de realizador do festejo', required: true, options: ['Pessoa Física'], config: [FestivityPublication::EVENT_KEY => FestivityFields::PRODUCER])
                    ->createField('contato', 'text', title: 'Telefone')
                ->createStep('Marcadores Sociais', 2)
                    ->createField('secao', 'section', title: 'Marcadores Sociais')
                    ->createField('raca', 'agent-owner-field', title: 'Raça/Cor', options: ['Preta'], config: ['entityField' => 'raca'])
                    ->createField('deficiencia', 'select', title: 'Você é uma pessoa com deficiência?', options: ['Sim', 'Não'])
                ->createStep('Apresentação e LGPD', 3)
                    ->createField('termo', 'checkbox', title: 'Aceito')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        foreach (['tipo' => 1, 'contato' => 2, 'secao' => 3, 'raca' => 4, 'deficiencia' => 6, 'termo' => 7] as $name => $order) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order, 'id' => $this->id($name)]);
        }

        $this->file = (int) $this->app->conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
        $this->app->conn->insert('registration_file_configuration', [
            'id' => $this->file, 'opportunity_id' => $this->opportunity->id, 'title' => 'Anexo dos marcadores', 'description' => '',
            'required' => 'false', 'categories' => '[]', 'display_order' => 5, 'conditional' => 'false',
            'step_id' => $this->stepOf($this->id('raca')),
        ]);

        $this->useAsProgram($this->opportunity->id);
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    private function stepOf(int $field): int
    {
        return (int) $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE id = :id', ['id' => $field]);
    }

    /** @return list<string> as etapas com nome, na ordem; o montador cria uma sem nome */
    private function steps(): array
    {
        return $this->app->conn->fetchFirstColumn("SELECT name FROM registration_step WHERE opportunity_id = :id AND name <> '' ORDER BY display_order, id", ['id' => $this->opportunity->id]);
    }

    /** @return array<string, list<string>> etapa => títulos das perguntas e dos anexos, na ordem */
    private function form(): array
    {
        $rows = $this->app->conn->fetchAllAssociative(
            "SELECT s.name, i.title FROM (
                SELECT step_id, display_order, title FROM registration_field_configuration WHERE opportunity_id = :id
                UNION ALL SELECT step_id, display_order, title FROM registration_file_configuration WHERE opportunity_id = :id
             ) i JOIN registration_step s ON s.id = i.step_id ORDER BY s.display_order, i.display_order",
            ['id' => $this->opportunity->id]
        );
        $form = [];

        foreach ($rows as $row) {
            $form[$row['name']][] = $row['title'];
        }

        return $form;
    }

    private function update(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    function testTheMarkersBecomeACardAtTheEndOfTheProducerStep()
    {
        $this->assertSame([], $this->update());

        $expected = [
            'Sobre o Realizador' => ['Tipo de realizador do festejo', 'Telefone', 'Marcadores Sociais', 'Raça/Cor', 'Anexo dos marcadores', 'Você é uma pessoa com deficiência?'],
            'Apresentação e LGPD' => ['Aceito'],
        ];
        $this->assertSame($expected, $this->form());
        $this->assertSame(['Sobre o Realizador', 'Apresentação e LGPD'], $this->steps());
        $this->assertSame([1, 2], array_map('intval', $this->app->conn->fetchFirstColumn("SELECT display_order FROM registration_step WHERE opportunity_id = :id AND name <> '' ORDER BY display_order", ['id' => $this->opportunity->id])), 'As etapas seguintes sobem uma posição');

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame($expected, $this->form());
    }
}
