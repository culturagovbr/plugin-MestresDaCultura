<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPublication;
use MDC\Services\RecognitionStep;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * O festejo pede, no fim de Quem realiza, o comprovante de que a pessoa ou a instituição é responsável por ele: obrigatório,
 * em PDF ou imagem, visto pela comissão, com o botão do comprovante e fora do evento.
 */
class FestivityResponsibleProofTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: pede no festejo o comprovante de que a pessoa ou a instituição é responsável por ele';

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
                ->createStep('Sobre o Realizador', 1)
                    ->createField('quem', 'section', title: 'Quem realiza')
                    ->createField('tipo', 'select', title: 'Tipo de realizador do festejo', required: true, options: ['Pessoa Física', 'Órgão Público'], config: [FestivityPublication::EVENT_KEY => FestivityFields::PRODUCER])
                    ->createField('orgao', 'text', title: 'Nome do órgão público', field_condition: 'tipo:Órgão Público')
                    ->createField('pessoa', 'section', title: 'Pessoa responsável')
                    ->createField('nome', 'text', title: 'Nome Completo')
                ->createStep('Apresentação e LGPD', 2)
                    ->createField('termo', 'checkbox', title: 'Aceito')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        foreach (['quem' => 1, 'tipo' => 2, 'orgao' => 3, 'pessoa' => 4, 'nome' => 5, 'termo' => 6] as $name => $order) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order, 'id' => $this->id($name)]);
        }

        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', ['fields' => json_encode([$this->fieldName('tipo') => 'true']), 'id' => $this->opportunity->id]);
        $this->useAsProgram($this->opportunity->id);
    }

    private function fieldName(string $name): string
    {
        return $this->opportunityBuilder->getFieldName($name, $this->opportunity);
    }

    private function id(string $name): int
    {
        return (int) substr($this->fieldName($name), 6);
    }

    /** @return list<string> títulos das perguntas e dos anexos, na ordem */
    private function form(): array
    {
        return $this->app->conn->fetchFirstColumn(
            'SELECT title FROM (
                SELECT display_order, title FROM registration_field_configuration WHERE opportunity_id = :id
                UNION ALL SELECT display_order, title FROM registration_file_configuration WHERE opportunity_id = :id
             ) i ORDER BY display_order',
            ['id' => $this->opportunity->id]
        );
    }

    private function update(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    function testTheProofClosesWhoMakesItRequiredSeenByTheCommissionAndOutOfTheEvent()
    {
        $this->assertSame([], $this->update());

        $expected = ['Quem realiza', 'Tipo de realizador do festejo', 'Nome do órgão público', 'Comprovação responsável pelo festejo', 'Pessoa responsável', 'Nome Completo', 'Aceito'];
        $this->assertSame($expected, $this->form());

        $file = $this->app->conn->fetchAssociative('SELECT * FROM registration_file_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]);
        $this->assertSame(
            [true, false, ['application/pdf', 'image/jpeg', 'image/png'], 'Envie um documento que comprove que a pessoa ou a instituição é responsável pelo festejo, em PDF ou imagem (JPG ou PNG).'],
            [(bool) $file['required'], (bool) $file['conditional'], json_decode((string) $file['allowed_file_types'], true), $file['description']]
        );
        $this->assertSame(
            $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE id = :id', ['id' => $this->id('tipo')]),
            $file['step_id'],
            'Na etapa do realizador'
        );

        $group = "rfc_{$file['id']}";
        $visible = json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $this->opportunity->id]), true);
        $this->assertSame([$this->fieldName('tipo') => 'true', $group => 'true'], $visible, 'A comissão vê o comprovante');

        $this->app->em->clear();
        $opportunity = $this->app->repo('Opportunity')->find($this->opportunity->id);
        $this->assertSame([$group], RecognitionStep::proofGroups($opportunity), 'Com o botão do comprovante');
        $this->assertArrayNotHasKey($group, FestivityFiles::marked($opportunity), 'Fora do evento');

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame($expected, $this->form());
    }
}
