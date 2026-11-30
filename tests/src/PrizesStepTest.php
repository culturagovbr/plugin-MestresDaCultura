<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\MasterPortfolio;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A etapa de premiações e benefícios do formulário das mestras: o exemplo nos editais e o complemento da legenda do
 * benefício social.
 */
class PrizesStepTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RunsDbUpdate;

    private const UPDATE = 'mdc: dá exemplo aos editais e completa a legenda do benefício social';

    private const CALL_NOTE = 'Exemplo: Edital de Mestres da Cultura – 2009.';
    use UserDirector;

    private const SOCIAL = 'Previdenciário: trata-se do recebimento de aposentadorias. Social: trata-se do recebimento de benefícios gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS).';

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
                    ->createField('estado', 'select', title: 'Premiado pelo Estado?', options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'state'])
                    ->createField('estadoEdital', 'text', title: 'Qual o nome e ano do edital?', field_condition: 'estado:Sim', config: [MasterPortfolio::MARK => 'stateCall'])
                    ->createField('municipio', 'select', title: 'Premiado pelo Município?', options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'city'])
                    ->createField('municipioEdital', 'text', title: 'Qual o nome e ano do edital?', field_condition: 'municipio:Sim', config: [MasterPortfolio::MARK => 'cityCall'])
                    ->createField('tipo', 'select', title: 'Qual tipo?', options: ['Previdenciário', 'Social'])
                    ->createField('outra', 'text', title: 'Outra')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->describe('tipo', self::SOCIAL);
        $this->app->em->refresh($this->opportunity);
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    private function describe(string $name, string $text): void
    {
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET description = :text WHERE id = :id', ['text' => $text, 'id' => $this->id($name)]);
    }

    /** @return array<string,string> identificador => descrição gravada */
    private function descriptions(array $names): array
    {
        return array_combine($names, array_map(
            fn ($name) => (string) $this->app->conn->fetchOne('SELECT description FROM registration_field_configuration WHERE id = :id', ['id' => $this->id($name)]),
            $names
        ));
    }

    function testTheCallsGetTheExampleAndTheSocialLegendTheComplement()
    {
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame([
            'estadoEdital' => self::CALL_NOTE,
            'municipioEdital' => self::CALL_NOTE,
            'tipo' => 'Previdenciário: trata-se do recebimento de aposentadorias. Social: trata-se do recebimento de benefícios gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS), como por exemplo: Bolsa Família, BPC, entre outros.',
            'outra' => '',
        ], $this->descriptions(['estadoEdital', 'municipioEdital', 'tipo', 'outra']));

        $this->app->em->refresh($this->opportunity);
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity), 'Rodar de novo não reclama nem repete o complemento');
        $this->assertStringEndsWith('BPC, entre outros.', $this->descriptions(['tipo'])['tipo']);
    }

    function testANoteWrittenByHandStaysAsItIs()
    {
        $this->describe('estadoEdital', 'Nota própria');
        $this->describe('tipo', 'Legenda própria');
        $this->app->em->refresh($this->opportunity);

        $this->assertSame(['mdc: etapa de premiações não ajustada: stateCall', 'mdc: etapa de premiações não ajustada: socialLegend'], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(['estadoEdital' => 'Nota própria', 'tipo' => 'Legenda própria', 'municipioEdital' => self::CALL_NOTE], $this->descriptions(['estadoEdital', 'tipo', 'municipioEdital']));
    }
}
