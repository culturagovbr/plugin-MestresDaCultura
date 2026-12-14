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
 * A pergunta "A instituição é Ponto de Cultura?" fica só na pessoa jurídica sem fins lucrativos e no grupo ou coletivo.
 */
class FestivityProducerPointTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: tira a pergunta do Ponto de Cultura da pessoa jurídica com fins lucrativos e do órgão público';

    private const TYPES = ['Pessoa Jurídica com fins lucrativos', 'Pessoa Jurídica sem fins lucrativos', 'Grupo/Coletivo Cultural', 'Órgão Público'];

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
                ->createStep('Sobre o Realizador', 1)
                    ->createField('tipo', 'select', title: 'Tipo de realizador do festejo', required: true, options: ['Pessoa Física', ...self::TYPES, 'Comunidade (Festeiro)'], config: [FestivityPublication::EVENT_KEY => FestivityFields::PRODUCER])
                    ->createField('outra', 'select', title: 'A instituição é Ponto de Cultura?', options: ['Sim', 'Não']);

        foreach (self::TYPES as $position => $type) {
            $builder = $builder
                ->createField("nome{$position}", 'text', title: 'Nome', required: true, field_condition: "tipo:{$type}", config: [FestivityPublication::EVENT_KEY => FestivityFields::INSTITUTION])
                ->createField("ponto{$position}", 'select', title: 'A instituição é Ponto de Cultura?', options: ['Sim', 'Não'], field_condition: "tipo:{$type}", config: [FestivityPublication::EVENT_KEY => FestivityFields::INSTITUTION_IS_POINT]);
        }

        $this->opportunity = $builder
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->useAsProgram($this->opportunity->id);
    }

    /** @return list<string> o tipo de realizador de cada pergunta do Ponto de Cultura que sobrou */
    private function points(): array
    {
        return $this->app->conn->fetchFirstColumn(
            'SELECT conditional_value FROM registration_field_configuration WHERE opportunity_id = :id AND config::jsonb ->> :key = :point ORDER BY id',
            ['id' => $this->opportunity->id, 'key' => FestivityPublication::EVENT_KEY, 'point' => FestivityFields::INSTITUTION_IS_POINT]
        );
    }

    private function titled(string $title): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration_field_configuration WHERE opportunity_id = :id AND title = :title', ['id' => $this->opportunity->id, 'title' => $title]);
    }

    function testThePointStaysOnlyForTheNonProfitAndTheGroup()
    {
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY));

        $this->assertSame(['Pessoa Jurídica sem fins lucrativos', 'Grupo/Coletivo Cultural'], $this->points());
        $this->assertSame(4, $this->titled('Nome'), 'Os nomes ficam');
        $this->assertSame(3, $this->titled('A instituição é Ponto de Cultura?'), 'A pergunta sem a chave do evento fica');

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY), 'Rodar de novo não muda nada');
        $this->assertSame(['Pessoa Jurídica sem fins lucrativos', 'Grupo/Coletivo Cultural'], $this->points());
    }
}
