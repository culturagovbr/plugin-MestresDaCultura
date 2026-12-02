<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\AddressRegion;
use MDC\Services\MasterAddress;
use MDC\Services\MasterPortfolio;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * O festejo do formulário das mestras pergunta "Onde acontece?" uma vez: no Brasil, estado e cidade pela pergunta de
 * município do core; fora, o país e a cidade. A cidade da mestra segue sendo a dela.
 */
class MasterFestivityPlaceTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: pergunta uma vez onde acontece o festejo da mestra, com a lista de cidades';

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
                    ->createField('cidade', 'municipio', title: 'Estado e cidade', config: ['viewMode' => 'select'])
                    ->createField('festejo', 'select', title: 'Você organiza algum festejo popular?', options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'festivity'])
                    ->createField('nome', 'text', title: 'Qual o nome do festejo popular?', field_condition: 'festejo:Sim', config: [MasterPortfolio::MARK => 'festivityName'])
                    ->createField('pais', 'text', title: 'Onde acontece? País', required: true, field_condition: 'festejo:Sim')
                    ->createField('estado', 'select', title: 'Onde acontece? Estado', field_condition: 'festejo:Sim', options: ['Bahia', 'Ceará'], config: [MasterPortfolio::MARK => 'festivityState'])
                    ->createField('cidadeFestejo', 'text', title: 'Onde acontece? Cidade', required: true, field_condition: 'festejo:Sim', config: [MasterPortfolio::MARK => 'festivityCity'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    private function field(string $name): array
    {
        return $this->app->conn->fetchAssociative('SELECT * FROM registration_field_configuration WHERE id = :id', ['id' => $this->id($name)]);
    }

    /** Cadastro com as respostas gravadas direto, como o core grava. */
    private function registration(array $answers): Registration
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];

        foreach ($answers as $name => $value) {
            $this->app->conn->insert('registration_meta', [
                'id' => $this->app->conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                'object_id' => $registration->id, 'key' => "field_{$this->id($name)}", 'value' => $value,
            ]);
        }

        return $registration;
    }

    /** @return array<string, ?string> pergunta => resposta gravada */
    private function answers(Registration $registration): array
    {
        $result = [];

        foreach (['cidade', 'pais', 'estado', 'cidadeFestejo'] as $name) {
            $value = $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => "field_{$this->id($name)}"]);
            $result[$name] = $value === false ? null : $value;
        }

        return $result;
    }

    function testWhereItHappensIsAskedOnceWithTheCoreCityList()
    {
        $brasil = $this->registration(['cidade' => json_encode('Olinda, PE'), 'festejo' => 'Sim', 'pais' => 'brasil', 'estado' => 'Bahia', 'cidadeFestejo' => 'Cachoeira']);
        $fora = $this->registration(['festejo' => 'Sim', 'pais' => 'Portugal', 'cidadeFestejo' => 'Lisboa']);

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));

        $country = $this->field('pais');
        $this->assertSame(['select', 'Onde acontece?', ['Brasil', 'Outro país'], 'festivityCountry'], [$country['field_type'], $country['title'], json_decode($country['field_options'], true), json_decode($country['config'], true)[MasterPortfolio::MARK]]);

        $place = $this->field('estado');
        $this->assertSame(['municipio', 'Estado e cidade', "field_{$this->id('pais')}", 'Brasil', true, 'festivityPlace'], [$place['field_type'], $place['title'], $place['conditional_field'], $place['conditional_value'], $place['required'], json_decode($place['config'], true)[MasterPortfolio::MARK]]);

        $abroad = $this->field('cidadeFestejo');
        $this->assertSame(['text', 'Informe o país e a cidade', "field_{$this->id('pais')}", 'Outro país', 'festivityAbroad'], [$abroad['field_type'], $abroad['title'], $abroad['conditional_field'], $abroad['conditional_value'], json_decode($abroad['config'], true)[MasterPortfolio::MARK]]);

        $this->assertSame(['viewMode' => 'select', AddressRegion::MARK => MasterAddress::CITY], json_decode($this->field('cidade')['config'], true), 'A cidade da mestra ganha a marca e mantém o resto da configuração');
        $this->assertSame($this->id('cidade'), MasterAddress::cityIdOf($this->opportunity), 'E segue sendo a cidade da mestra');

        $this->assertSame(['cidade' => json_encode('Olinda, PE'), 'pais' => 'Brasil', 'estado' => json_encode('Cachoeira, BA'), 'cidadeFestejo' => null], $this->answers($brasil));
        $this->assertSame(['cidade' => null, 'pais' => 'Outro país', 'estado' => null, 'cidadeFestejo' => 'Portugal, Lisboa'], $this->answers($fora));

        $this->app->em->refresh($this->opportunity);
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity), 'Rodar de novo não reclama');
        $this->assertSame('Portugal, Lisboa', $this->answers($fora)['cidadeFestejo'], 'Nem converte de novo');
    }

    function testTheCountryWithAnotherTitleIsTheFestivityTextLeftUnmarked()
    {
        $this->app->conn->executeStatement("UPDATE registration_field_configuration SET title = 'Em que país?' WHERE id = :id", ['id' => $this->id('pais')]);
        $this->app->em->refresh($this->opportunity);

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(['select', 'festivityCountry'], [$this->field('pais')['field_type'], json_decode($this->field('pais')['config'], true)[MasterPortfolio::MARK]]);
        $this->assertSame('text', $this->field('nome')['field_type'], 'O nome do festejo fica como está');
    }

    function testAFormWithoutTheOldQuestionsStaysAsItIs()
    {
        $this->app->conn->executeStatement('DELETE FROM registration_field_configuration WHERE id = :id', ['id' => $this->id('pais')]);
        $this->app->em->refresh($this->opportunity);

        $this->assertSame(['mdc: lugar do festejo da mestra não ajustado: festivityCountry'], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame('select', $this->field('estado')['field_type']);
    }
}
