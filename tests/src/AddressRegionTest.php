<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\AddressRegion;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * A região antes de "Estado e cidade" no formulário das mestras: criada uma vez, preenchida pela UF nos cadastros que
 * já têm cidade e conferida com a cidade no envio.
 */
class AddressRegionTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: cria a pergunta da região no formulário das mestras';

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
                    ->createField('secao', 'section', title: 'Onde você vive')
                    ->createField('pais', 'select', title: 'País', options: ['Brasil', 'Outro (informar)'])
                    ->createField('outroPais', 'text', title: 'Informe o país', field_condition: 'pais:Outro (informar)')
                    ->createField('cidade', 'municipio', title: 'Estado e cidade', field_condition: 'pais:Brasil')
                    ->createField('territorio', 'select', title: 'Território', options: ['Urbano', 'Rural'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        // A ordem do formulário, que o montador não grava.
        foreach (['secao', 'pais', 'outroPais', 'cidade', 'territorio'] as $position => $name) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $position + 1, 'id' => $this->id($name)]);
        }
        $this->refresh();
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    private function refresh(): void
    {
        $this->app->em->refresh($this->opportunity);
        array_map(fn ($field) => $this->app->em->refresh($field), $this->opportunity->registrationFieldConfigurations);
    }

    private function order(int $id): int
    {
        return (int) $this->app->conn->fetchOne('SELECT display_order FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
    }

    /** Cadastro em rascunho com as respostas dadas, gravadas direto. */
    private function registration(array $answers): Registration
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];

        foreach ($answers as $field => $value) {
            $this->app->conn->insert('registration_meta', [
                'id' => $this->app->conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                'object_id' => $registration->id,
                'key' => $field,
                'value' => $value,
            ]);
        }

        return $registration;
    }

    private function answer(Registration $registration, int $field): ?string
    {
        return $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => "field_{$field}"]) ?: null;
    }

    // A pergunta da região, achada pela marca.
    private function region(): ?int
    {
        foreach ($this->app->conn->fetchAllKeyValue('SELECT id, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id', ['id' => $this->opportunity->id]) as $id => $config) {
            if ((json_decode((string) $config, true)[AddressRegion::MARK] ?? null) === AddressRegion::REGION) {
                return (int) $id;
            }
        }

        return null;
    }

    function testTheRegionIsCreatedOnceBeforeTheCity()
    {
        $this->runUpdate(self::UPDATE, $this->opportunity);
        $region = $this->region();
        $row = $this->app->conn->fetchAssociative('SELECT * FROM registration_field_configuration WHERE id = :id', ['id' => $region]);

        $this->assertSame(['Região', 'select', true, true, "field_{$this->id('pais')}", 'Brasil'], [$row['title'], $row['field_type'], $row['required'], $row['conditional'], $row['conditional_field'], $row['conditional_value']]);
        $this->assertSame(AddressRegion::REGIONS, json_decode($row['field_options'], true));
        $this->assertSame([AddressRegion::MARK => AddressRegion::REGION], json_decode($row['config'], true));
        $this->assertSame([4, 5, 6], [$this->order($region), $this->order($this->id('cidade')), $this->order($this->id('territorio'))], 'A região toma o lugar da cidade, que desce com o que vem depois');
        $this->assertSame([2, 3], [$this->order($this->id('pais')), $this->order($this->id('outroPais'))]);

        $this->refresh();
        $this->runUpdate(self::UPDATE, $this->opportunity);
        $this->assertSame($region, $this->region(), 'Rodar de novo não cria outra');
        $this->assertSame(6, (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration_field_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]));
    }

    function testTheRegionOfRegistrationsWithACityComesFromTheState()
    {
        $city = "field_{$this->id('cidade')}";
        $crato = $this->registration([$city => json_encode('Crato, CE')]);
        $abroad = $this->registration(["field_{$this->id('pais')}" => 'Outro (informar)']);

        $this->runUpdate(self::UPDATE, $this->opportunity);
        $region = $this->region();
        $this->assertSame(['Nordeste', null], [$this->answer($crato, $region), $this->answer($abroad, $region)]);

        $curitiba = $this->registration([$city => json_encode('Curitiba, PR'), "field_{$region}" => 'Sul']);
        $fortaleza = $this->registration([$city => json_encode('Fortaleza, CE')]);
        $this->refresh();
        $this->runUpdate(self::UPDATE, $this->opportunity);

        $this->assertSame(['Sul', 'Nordeste'], [$this->answer($curitiba, $region), $this->answer($fortaleza, $region)], 'Só o cadastro com cidade e sem região');
        $this->assertSame(1, (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $crato->id, 'key' => "field_{$region}"]), 'Rodar de novo não grava de novo');
    }

    function testTheSendRefusesACityOutsideTheRegion()
    {
        $this->runUpdate(self::UPDATE, $this->opportunity);
        $region = $this->region();
        $this->refresh();
        $answers = ["field_{$this->id('pais')}" => 'Brasil', "field_{$this->id('cidade')}" => json_encode('Crato, CE')];

        $wrong = $this->registration($answers + ["field_{$region}" => 'Sul']);
        $right = $this->registration($answers + ["field_{$region}" => 'Nordeste']);

        // Relidos do banco, com a pergunta nova no formulário.
        $this->app->em->clear();
        [$wrong, $right] = array_map(fn ($registration) => $this->app->repo('Registration')->find($registration->id), [$wrong, $right]);
        $wrong->registerFieldsMetadata();
        $right->registerFieldsMetadata();
        $this->assertSame([AddressRegion::mismatch()], $wrong->getSendValidationErrors()["field_{$region}"] ?? null);
        $this->assertArrayNotHasKey("field_{$region}", $right->getSendValidationErrors());
        $this->assertArrayNotHasKey('', $right->getSendValidationErrors(), 'Sem erro vazio quando a cidade é da região');
    }
}
