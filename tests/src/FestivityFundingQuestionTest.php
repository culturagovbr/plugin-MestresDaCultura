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
 * A seção Fontes de Fomento do festejo pergunta primeiro se o festejo conta ou já contou com fomento público; as
 * perguntas de cada fonte só aparecem no "Sim".
 */
class FestivityFundingQuestionTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: pergunta antes das fontes de fomento do festejo se ele conta ou já contou com fomento público';

    private const QUESTION = 'O festejo conta ou já contou com fomento público?';

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $builder = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Impacto Cultural, Social e Econômico', 1)
                    ->createField('acolhimento', 'select', title: 'O festejo possui espaços de acolhimento?', options: ['Sim', 'Não'])
                    ->createField('secao', 'section', title: 'Recursos públicos');

        foreach (array_keys(FestivityFields::fundingSources()) as $key) {
            $builder = $builder
                ->createField($key, 'select', title: "Pergunta {$key}", options: ['Sim', 'Não'], config: [FestivityPublication::EVENT_KEY => $key])
                ->createField("{$key}Anos", 'text', title: "Anos {$key}", required: true, field_condition: "{$key}:Sim");
        }

        $this->opportunity = $builder
                ->createStep('Sobre o Realizador', 2)
                    ->createField('realizador', 'text', title: 'Realizador')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $order = 1;

        foreach (['acolhimento', 'secao', ...array_merge(...array_map(fn ($key) => [$key, "{$key}Anos"], array_keys(FestivityFields::fundingSources()))), 'realizador'] as $name) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order++, 'id' => $this->id($name)]);
        }

        $this->useAsProgram($this->opportunity->id);
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    /** @return list<array{string, string, bool, ?string, ?string}> título, tipo, obrigatória, condição e valor, na ordem */
    private function form(): array
    {
        $rows = $this->app->conn->fetchAllAssociative(
            'SELECT id, title, field_type, required, conditional, conditional_field, conditional_value, field_options FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY display_order, id',
            ['id' => $this->opportunity->id]
        );
        $titles = array_column($rows, 'title', 'id');

        return array_map(fn ($row) => [
            $row['title'],
            $row['field_type'],
            (bool) $row['required'],
            $row['conditional'] ? $titles[substr((string) $row['conditional_field'], 6)] ?? $row['conditional_field'] : null,
            $row['conditional'] ? $row['conditional_value'] : null,
        ], $rows);
    }

    private function update(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    function testTheSectionAsksFirstAndTheSourcesOpenOnYes()
    {
        $this->assertSame([], $this->update());

        $expected = [
            ['O festejo possui espaços de acolhimento?', 'select', false, null, null],
            ['Fontes de Fomento', 'section', false, null, null],
            [self::QUESTION, 'select', true, null, null],
        ];

        foreach (array_keys(FestivityFields::fundingSources()) as $key) {
            $expected[] = ["Pergunta {$key}", 'select', false, self::QUESTION, 'Sim'];
            $expected[] = ["Anos {$key}", 'text', true, "Pergunta {$key}", 'Sim'];
        }

        $expected[] = ['Realizador', 'text', false, null, null];
        $this->assertSame($expected, $this->form());
        $this->assertSame(['Sim', 'Não'], json_decode((string) $this->app->conn->fetchOne('SELECT field_options FROM registration_field_configuration WHERE title = :title', ['title' => self::QUESTION]), true));
        $this->assertSame(
            (int) $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE id = :id', ['id' => $this->id('secao')]),
            (int) $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE title = :title', ['title' => self::QUESTION]),
            'Na etapa da seção'
        );

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame($expected, $this->form());
    }

    function testASectionTitleChangedByHandStaysAsItIs()
    {
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id = :id', ['title' => 'Financiamento', 'id' => $this->id('secao')]);

        $this->update();

        $this->assertSame(['Financiamento', 'section', false, null, null], $this->form()[1]);
        $this->assertSame(self::QUESTION, $this->form()[2][0]);
    }
}
