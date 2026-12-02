<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\User;
use MDC\Services\AddressRegion;
use MDC\Services\FestivityAgendaField;
use MDC\Services\MasterAddress;
use MDC\Services\RegistrationsSpreadsheet;
use MDC\Services\RegistrationsTable;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A lista da gestão dos festejos traz o nome de cada um e a cidade respondida na Localização.
 */
class FestivityManagementListTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private function rowsAs(User $user, Opportunity $opportunity): array
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run(new ServerRequest(method: 'GET', uri: '/api/opportunity/findRegistrations', queryParams: [
            '@opportunity' => $opportunity->id,
            '@select' => 'id,number,status,editableFields,editSentTimestamp,updateTimestamp',
        ]), false);

        return array_column(json_decode((string) $this->app->response->getBody(), true) ?: [], null, 'id');
    }

    function testTheListBringsTheNameAndTheCityOfEachFestivity()
    {
        $this->createFestivityRegistration();
        $agenda = $this->addFestivityField(FestivityAgendaField::SLUG, visible: true);
        $city = $this->addFestivityField(MasterAddress::TYPE, visible: true, config: [AddressRegion::MARK => MasterAddress::CITY]);
        $this->fill($this->festivityName, '<b>Samba</b>');
        $this->fill($agenda, json_encode([
            'locais' => [['chave' => 'a', 'nome' => 'Praça', 'cidade' => 'Olinda', 'uf' => 'PE'], ['chave' => 'b', 'nome' => 'Largo', 'cidade' => 'Cachoeira', 'uf' => 'BA']],
            'periodos' => [['inicio' => '2026-12-10', 'horaInicio' => '18:00', 'local' => 'a'], ['inicio' => '2026-12-03', 'horaInicio' => '18:00', 'local' => 'b']],
        ]));
        $festivities = $this->registration()->opportunity;
        $admin = $this->userDirector->createUser('saasSuperAdmin');

        $this->assertSame('', $this->rowsAs($admin, $festivities)[$this->registrationId][RegistrationsTable::CITY] ?? null, 'Sem a resposta da Localização, vazia, mesmo com a agenda');

        $this->fill($city, 'Salvador, BA');
        $rows = $this->rowsAs($admin, $festivities);

        $this->assertSame(
            ['&lt;b&gt;Samba&lt;/b&gt;', 'Salvador, BA'],
            [$rows[$this->registrationId][RegistrationsTable::FESTIVITY] ?? null, $rows[$this->registrationId][RegistrationsTable::CITY] ?? null],
            'O nome escapado e a cidade respondida em Estado e cidade'
        );

        $this->assertArrayNotHasKey(RegistrationsTable::FESTIVITY, $this->rowsAs($this->registration()->owner->user, $festivities)[$this->registrationId] ?? [], 'Só para quem controla a oportunidade');

        $header = ['number' => 'Inscrição', RegistrationsTable::FESTIVITY => 'Festejo', RegistrationsTable::CITY => 'Cidade'];
        (new RegistrationsSpreadsheet)->removeEmptyColumns($festivities, $header);
        $this->assertSame(['number'], array_keys($header), 'Na planilha, o formulário já traz os dois');
    }

    function testTheListBringsTheDateOfTheLastApprovedUpdate()
    {
        $this->createFestivityRegistration();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->approve();
        $admin = $this->userDirector->createUser('admin');
        $festivities = $this->registration()->opportunity;

        $this->assertSame('', $this->rowsAs($admin, $festivities)[$this->registrationId][RegistrationsTable::UPDATED] ?? null, 'Sem atualização aprovada, vazia');

        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{updatedAt}', '\"2026-12-05 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, \MDC\Services\FestivityPublication::APPROVED]
        );
        $this->assertSame('05/12/2026', $this->rowsAs($admin, $festivities)[$this->registrationId][RegistrationsTable::UPDATED] ?? null);
    }
}
