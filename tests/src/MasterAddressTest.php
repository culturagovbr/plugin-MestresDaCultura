<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\AddressRegion;
use MDC\Services\MasterAddress;
use MDC\Services\ProgramFields;
use MDC\Services\ProgramOpportunities;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A cidade da mestra é a pergunta de município marcada; sem marca, a única do formulário. Outra pergunta de município
 * (a do festejo) não se confunde com ela.
 */
class MasterAddressTest extends TestCase
{
    use OpportunityBuilder;
    use UserDirector;

    private function opportunity(array $cities): Opportunity
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $step = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Etapa 1', 1)
                    ->createField('texto', 'text', title: 'Pergunta comum');

        foreach ($cities as $name => $config) {
            $step->createField($name, 'municipio', title: $name, config: $config);
        }

        return $step->done()->save()->refresh()->getInstance();
    }

    private function id(Opportunity $opportunity, string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $opportunity), 6);
    }

    function testTheMarkedCityWinsOverTheOthers()
    {
        $opportunity = $this->opportunity(['festejo' => [], 'mestra' => [AddressRegion::MARK => MasterAddress::CITY]]);

        $this->assertSame($this->id($opportunity, 'mestra'), MasterAddress::cityIdOf($opportunity));
        $this->assertSame($this->id($opportunity, 'mestra'), MasterAddress::cityFieldOf($opportunity)?->id);
    }

    function testWithoutTheMarkOnlyASingleCityCounts()
    {
        $single = $this->opportunity(['mestra' => []]);
        $this->assertSame($this->id($single, 'mestra'), MasterAddress::cityIdOf($single), 'A única é a da mestra');

        $two = $this->opportunity(['mestra' => [], 'festejo' => []]);
        $this->assertNull(MasterAddress::cityIdOf($two), 'Com duas e sem marca, nenhuma é escolhida às cegas');
        $this->assertNull(MasterAddress::markCity($two), 'Nem marcada');
    }

    function testMarkingTheSingleCityKeepsTheRestOfTheConfig()
    {
        $opportunity = $this->opportunity(['mestra' => ['viewMode' => 'select']]);
        $id = $this->id($opportunity, 'mestra');

        $this->assertSame($id, MasterAddress::markCity($opportunity));
        $this->assertSame(['viewMode' => 'select', AddressRegion::MARK => MasterAddress::CITY], json_decode($this->app->conn->fetchOne('SELECT config FROM registration_field_configuration WHERE id = :id', ['id' => $id]), true));
        $this->assertSame($id, MasterAddress::markCity($opportunity), 'Marcar de novo não muda nada');
    }

    function testOnlyTheMastersCityIsProtectedInTheForm()
    {
        $opportunity = $this->opportunity(['festejo' => [], 'mestra' => [AddressRegion::MARK => MasterAddress::CITY]]);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $opportunity->id;
        $this->app->em->refresh($opportunity);
        $fields = new ProgramFields(new ProgramOpportunities);
        $byName = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $byName[$field->title] = $field;
        }

        $this->assertSame('cidade do perfil', $fields->fieldReason($byName['mestra']));
        $this->assertNull($fields->fieldReason($byName['festejo']), 'A do festejo é pergunta comum');
    }
}
