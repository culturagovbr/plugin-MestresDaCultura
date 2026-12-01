<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\MasterPortfolio;
use MDC\Services\Moderation;
use MDC\Services\PrizeId;
use MDC\Services\RecognitionStep;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * Quem não localiza o ID do prêmio do Ministério da Cultura envia o comprovante da premiação: obrigatório, visto pela
 * comissão, com o botão do comprovante e reaberto junto com o ID.
 */
class MasterPrizeProofTest extends TestCase
{
    use CapturesLog;
    use MastersAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: pede o comprovante da premiação do Ministério da Cultura a quem não localizou o ID';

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
                ->createStep('Premiações e Benefícios', 1)
                    ->createField('premiado', 'select', title: 'Você já foi premiado(a) em algum edital do Ministério da Cultura?', required: true, options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'minc'])
                    ->createField('id', 'text', title: 'Informe o seu ID', field_condition: 'premiado:Sim', config: ['mdcRole' => PrizeId::ROLE_ID])
                    ->createField('semId', 'checkbox', title: 'Não localizei o meu ID', field_condition: 'premiado:Sim', config: ['mdcRole' => PrizeId::ROLE_NOT_FOUND])
                    ->createField('estado', 'select', title: 'Você já foi premiado(a) em algum edital promovido pelo seu Estado/Distrito Federal?', options: ['Sim', 'Não'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        foreach (['premiado' => 1, 'id' => 2, 'semId' => 3, 'estado' => 4] as $name => $order) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order, 'id' => substr($this->fieldName($name), 6)]);
        }

        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', ['fields' => json_encode([$this->fieldName('id') => 'true']), 'id' => $this->opportunity->id]);
        $this->useAsProgram($this->opportunity->id);
    }

    private function fieldName(string $name): string
    {
        return $this->opportunityBuilder->getFieldName($name, $this->opportunity);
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
        return $this->runUpdate(self::UPDATE, $this->opportunity);
    }

    function testWithoutTheIdTheProofIsRequiredSeenByTheCommissionAndReopenedWithTheId()
    {
        $this->assertSame([], $this->update());

        $expected = ['Você já foi premiado(a) em algum edital do Ministério da Cultura?', 'Informe o seu ID', 'Não localizei o meu ID', 'Comprovação premiação', 'Você já foi premiado(a) em algum edital promovido pelo seu Estado/Distrito Federal?'];
        $this->assertSame($expected, $this->form());

        $file = $this->app->conn->fetchAssociative('SELECT * FROM registration_file_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]);
        $this->assertSame(
            [true, true, $this->fieldName('semId'), '1', '(ex.: certificado ou resultado publicado do edital)'],
            [(bool) $file['required'], (bool) $file['conditional'], $file['conditional_field'], $file['conditional_value'], $file['description']]
        );
        $this->assertSame(
            ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'image/jpeg', 'image/png'],
            json_decode((string) $file['allowed_file_types'], true)
        );

        $group = "rfc_{$file['id']}";
        $visible = json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $this->opportunity->id]), true);
        $this->assertSame('true', $visible[$group] ?? null, 'A comissão vê o comprovante');

        $this->app->em->clear();
        $opportunity = $this->app->repo('Opportunity')->find($this->opportunity->id);
        $this->assertSame([$group], RecognitionStep::proofGroups($opportunity), 'Com o botão do comprovante');

        $together = [$this->fieldName('id'), $this->fieldName('semId'), $group];
        $this->assertEqualsCanonicalizing($together, Moderation::fieldsToReopen($opportunity, [$group]), 'O comprovante recusado reabre o ID');
        $this->assertEqualsCanonicalizing($together, Moderation::fieldsToReopen($opportunity, [$this->fieldName('id')]), 'O ID recusado reabre o comprovante');

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame($expected, $this->form());
    }
}
