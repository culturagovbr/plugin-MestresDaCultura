<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityAgendaField;
use MDC\Services\RegistrationsSpreadsheet;
use MDC\Services\RegistrationsTable;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A lista da gestão dos festejos traz o nome e a cidade de cada um.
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
        $this->fill($this->festivityName, '<b>Samba</b>');
        $this->fill($agenda, json_encode([
            'locais' => [['chave' => 'a', 'nome' => 'Praça', 'cidade' => 'Olinda', 'uf' => 'PE'], ['chave' => 'b', 'nome' => 'Largo', 'cidade' => 'Cachoeira', 'uf' => 'BA']],
            'periodos' => [['inicio' => '2026-12-10', 'horaInicio' => '18:00', 'local' => 'a'], ['inicio' => '2026-12-03', 'horaInicio' => '18:00', 'local' => 'b']],
        ]));
        $festivities = $this->registration()->opportunity;
        $rows = $this->rowsAs($this->userDirector->createUser('saasSuperAdmin'), $festivities);

        $this->assertSame(
            ['&lt;b&gt;Samba&lt;/b&gt;', 'Cachoeira/BA'],
            [$rows[$this->registrationId][RegistrationsTable::FESTIVITY] ?? null, $rows[$this->registrationId][RegistrationsTable::CITY] ?? null],
            'O nome escapado e a cidade do primeiro período'
        );

        $this->assertArrayNotHasKey(RegistrationsTable::FESTIVITY, $this->rowsAs($this->registration()->owner->user, $festivities)[$this->registrationId] ?? [], 'Só para quem controla a oportunidade');

        $header = ['number' => 'Inscrição', RegistrationsTable::FESTIVITY => 'Festejo', RegistrationsTable::CITY => 'Cidade'];
        (new RegistrationsSpreadsheet)->removeEmptyColumns($festivities, $header);
        $this->assertSame(['number'], array_keys($header), 'Na planilha, o formulário já traz os dois');
    }
}
