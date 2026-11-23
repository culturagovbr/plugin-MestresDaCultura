<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Space;
use MapasCulturais\Entities\Subsite;
use MDC\Services\FestivityPlace;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// O local do festejo é só leitura para o dono; os espaços seguem sem busca, painel nem página no subsite dos Mestres.
class FestivityPlaceTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    // O local do festejo, sem descrição curta e sem tipo.
    private const PLACE = [
        'name' => 'Praça da Aclamação',
        'En_CEP' => '44300-000',
        'En_Nome_Logradouro' => 'Praça da Aclamação',
        'En_Num' => 's/n',
        'En_Bairro' => 'Centro',
        'En_Municipio' => 'Cachoeira',
        'En_Estado' => 'BA',
        'location' => ['latitude' => -12.6181, 'longitude' => -38.9558],
    ];

    /** @return array{0: int, 1: mixed} status e corpo (JSON decodificado) */
    private function call(ServerRequestInterface $request): array
    {
        $this->app->reset();
        $this->app->run($request, false);
        $body = (string) $this->app->response->getBody();

        return [$this->app->response->getStatusCode(), json_decode($body, true) ?? $body];
    }

    // O local de quem está na sessão.
    private function createPlace(): Space
    {
        $space = new Space;
        $space->owner = $this->app->user->profile;
        FestivityPlace::fillType($space);

        foreach (self::PLACE as $key => $value) {
            $space->$key = $value;
        }

        $this->asSystem(fn () => $space->save(true));

        return $space;
    }

    function testTheOwnerDoesNotWriteThePlaceByTheRoutes()
    {
        $this->login($this->userDirector->createUser());
        $place = $this->createPlace();
        $count = fn (): int => (int) $this->app->conn->fetchOne('SELECT count(*) FROM space');
        $before = $count();

        $this->assertStatus404($this->requestFactory->POST('space', 'index', payload: self::PLACE), 'Não cria');
        $this->assertStatus404($this->requestFactory->PATCH_entity($place, ['name' => 'Outro nome']), 'Não edita');
        $this->assertStatus404($this->requestFactory->PATCH_entity($place, ['name' => 'Outro nome'])->withMethod('PUT'), 'Nem pelo PUT');
        $this->assertStatus404($this->requestFactory->createServerRequest('DELETE', 'space', 'single', [$place->id]), 'Não exclui');

        $this->app->em->clear();
        $stored = $this->app->repo('Space')->find($place->id);
        $this->assertSame([self::PLACE['name'], Space::STATUS_DRAFT, $before], [$stored->name, $stored->status, $count()]);
    }

    // A regra é da entidade: vale também fora do subsite dos Mestres.
    function testOnlyTheSaasSuperAdminWritesThePlace()
    {
        $owner = $this->userDirector->createUser();
        $this->login($owner);
        $place = $this->createPlace();
        $admin = $this->userDirector->createUser('admin');
        $super = $this->userDirector->createUser('saasSuperAdmin');

        foreach (['modify', 'remove', 'destroy', 'publish', 'unpublish', 'archive', 'changeOwner', 'createAgentRelation'] as $action) {
            $this->assertFalse($place->canUser($action, $owner), "O dono: {$action}");
            $this->assertFalse($place->canUser($action, $admin), "A gestão do subsite: {$action}");
        }

        $this->assertTrue($place->canUser('modify', $super));
        $this->assertTrue($place->canUser('view', $owner), 'O dono lê');
    }

    function testTheOwnerDoesNotAskAnAgentRelationForThePlace()
    {
        $owner = $this->userDirector->createUser();
        $this->login($owner);
        $place = $this->createPlace();
        $agent = $this->userDirector->createUser()->profile->id;
        $this->login($this->app->repo('User')->find($owner->id));

        [$status] = $this->call($this->requestFactory->POST('space', 'createAgentRelation', [$place->id], ['group' => 'equipe', 'agentId' => $agent]));

        $this->assertContains($status, [403, 404]);
        $this->assertSame(0, (int) $this->app->conn->fetchOne("SELECT count(*) FROM agent_relation WHERE object_id = ? AND object_type = 'MapasCulturais\\Entities\\Space'", [$place->id]));
    }

    function testASpaceOutsideTheProgramSubsiteIsNotLocked()
    {
        $owner = $this->userDirector->createUser();
        $this->login($owner);
        $place = $this->createPlace();
        $this->app->conn->executeStatement("INSERT INTO subsite (id, name, create_timestamp, status, agent_id, url, namespace) VALUES (902, 'Outro', now(), 1, ?, 'outro2.test', 'BaseV2')", [$owner->profile->id]);
        $this->app->conn->executeStatement('UPDATE space SET subsite_id = 902 WHERE id = ?', [$place->id]);
        $this->app->em->clear();

        $this->assertTrue($this->app->repo('Space')->find($place->id)->canUser('modify', $this->app->repo('User')->find($owner->id)));
    }

    function testThePlaceHasNoScreenOfItsOwn()
    {
        $this->login($this->userDirector->createUser());
        $place = $this->createPlace();

        $this->assertStatus404($this->requestFactory->GET('space', 'single', [$place->id]), 'A página do espaço não abre nem para a dona');
        $this->assertStatus404($this->requestFactory->GET('space', 'edit', [$place->id]), 'A edição do core não abre');
        $this->assertStatus404($this->requestFactory->GET('panel', 'spaces'), 'O painel segue sem espaços');

        $this->logout();
        $this->assertStatus404($this->requestFactory->GET('space', 'single', [$place->id]), 'Nem para o visitante');
        $this->assertStatus404($this->requestFactory->POST('space', 'index', payload: self::PLACE), 'O visitante não grava');
    }

    // O local nasce em rascunho, é publicado quando um festejo publicado o usa e volta a rascunho quando nenhum usa
    // mais.
    function testThePlaceFollowsTheFestivity()
    {
        $this->login($this->userDirector->createUser());
        $place = $this->createPlace();
        // Lê a situação direto no banco, sem limpar o EntityManager.
        $status = fn (): int => (int) $this->app->conn->fetchOne('SELECT status FROM space WHERE id = ?', [$place->id]);

        $this->assertSame(Space::STATUS_DRAFT, $status(), 'Nasce em rascunho');

        $event = $this->draft($this->app->repo('Space')->find($place->id)->owner->user);
        $this->complete($event, false);
        $occurrence = $this->period($event, $this->app->repo('Space')->find($place->id));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'O festejo em rascunho não publica o local');

        $this->publishThroughApproval($this->app->repo('Event')->find($event->id));
        $this->assertSame(Space::STATUS_ENABLED, $status(), 'Publicado com o festejo');

        $this->asSystem(fn () => $this->app->repo('Event')->find($event->id)->unpublish(true));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'Volta a rascunho com ele');

        // O único período do festejo publicado não sai, nem pelo saasSuperAdmin.
        $this->publishThroughApproval($this->app->repo('Event')->find($event->id));
        $this->assertSame(Space::STATUS_ENABLED, $status(), 'Publicado de novo');
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        try {
            $this->app->repo('EventOccurrence')->find($occurrence->id)->delete(true);
            $this->fail('O último período do festejo publicado não sai');
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
        }
        // O festejo publicado na lixeira ou apagado de vez devolve o local a rascunho.
        $this->asSystem(fn () => $this->app->repo('Event')->find($event->id)->delete(true));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'O festejo na lixeira devolve o local a rascunho');

        $other = $this->draft($this->app->repo('Space')->find($place->id)->owner->user);
        $this->complete($other, false);
        $this->period($other, $this->app->repo('Space')->find($place->id));
        $this->publishThroughApproval($this->app->repo('Event')->find($other->id));
        $this->assertSame(Space::STATUS_ENABLED, $status());
        $this->asSystem(fn () => $this->app->repo('Event')->find($other->id)->destroy(true));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'O festejo apagado de vez também: o endereço não fica no Mapa sem festejo');
    }

    // O espaço de um evento de outro subsite não segue a regra dos locais, nem quando o evento é apagado pelo domínio
    // dos Mestres.
    function testAnEventOfAnotherSubsiteDoesNotMoveItsSpace()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $space = $this->createPlace();
        $event = $this->draft($user);
        $this->period($event, $this->app->repo('Space')->find($space->id));

        $this->app->disableAccessControl();
        $subsite = new Subsite;
        $subsite->name = 'Outro site';
        $subsite->url = 'outro.localhost';
        $subsite->namespace = 'BaseV2';
        $subsite->owner = $user->profile;
        $subsite->save(true);
        $this->app->enableAccessControl();
        $this->app->conn->executeStatement('UPDATE event SET subsite_id = ?, status = ? WHERE id = ?', [$subsite->id, Event::STATUS_ENABLED, $event->id]);
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_ENABLED, $space->id]);
        $this->app->em->clear();

        $this->login($this->app->repo('User')->find($user->id));
        $this->asSystem(fn () => $this->app->repo('Event')->find($event->id)->destroy(true));

        $this->assertSame(Space::STATUS_ENABLED, (int) $this->app->conn->fetchOne('SELECT status FROM space WHERE id = ?', [$space->id]), 'O espaço segue publicado');
    }

    function testAPlaceInUseIsNotDeleted()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $place = $this->createPlace();
        $event = $this->draft($user);
        $occurrence = $this->period($event, $this->app->repo('Space')->find($place->id));
        $delete = fn () => $this->call($this->requestFactory->createServerRequest('DELETE', 'space', 'single', [$place->id]));

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        [$status, $body] = $delete();
        $this->assertSame(400, $status, 'Em uso por um festejo, não sai');
        $this->assertStringContainsString($event->name, json_encode($body, JSON_UNESCAPED_UNICODE), 'O erro diz qual festejo usa o local');
        $this->app->em->clear();
        $this->assertSame(Space::STATUS_DRAFT, $this->app->repo('Space')->find($place->id)->status);

        // O festejo na lixeira não prende o local.
        $this->asSystem(fn () => $this->app->repo('Event')->find($event->id)->delete(true));
        [$status] = $delete();
        $this->assertContains($status, [200, 302], 'Com o festejo na lixeira, o saasSuperAdmin exclui (fora do AJAX o core redireciona)');
        $this->app->em->clear();
        $this->assertSame(Space::STATUS_TRASH, $this->app->repo('Space')->find($place->id)->status);
    }

    // "Meus locais" lista só os locais da pessoa fora da lixeira, com os festejos que os usam.
    function testMyPlacesListsOnlyMyPlacesWithTheirFestivities()
    {
        $user = $this->userDirector->createUser();
        $event = $this->draft($user);
        $used = $this->place($event, 'Cachoeira', 'BA');
        $this->period($event, $used);
        $free = $this->place($event, 'Recife', 'PE');
        $trashed = $this->place($event, 'Natal', 'RN');
        $this->asSystem(fn () => $trashed->delete(true));

        $other = $this->draft();
        $this->place($other, 'Belém', 'PA');

        $places = array_column(FestivityPlace::ofUser($this->app->repo('User')->find($user->id)), null, 'id');

        $this->assertEqualsCanonicalizing([$used->id, $free->id], array_keys($places), 'Só os da pessoa, fora da lixeira');
        $this->assertSame([['id' => $event->id, 'name' => $event->name, 'status' => Event::STATUS_DRAFT, 'registration' => null]], $places[$used->id]['festivities']);
        $this->assertSame([], $places[$free->id]['festivities']);
        $this->assertSame('Recife', $places[$free->id]['city']);
    }

    // As abas de "Meus locais" separam publicados e rascunhos, com a quantidade de cada uma.
    function testMyPlacesComeInTabsByStatus()
    {
        $user = $this->userDirector->createUser();
        $event = $this->draft($user);
        $draft = $this->place($event, 'Recife', 'PE');
        $published = $this->place($event, 'Cachoeira', 'BA');
        $this->asSystem(function () use ($published) {
            $published->status = Space::STATUS_ENABLED;
            $published->save(true);
        });
        $owner = $this->app->repo('User')->find($user->id);

        $this->assertSame([$published->id], array_column(FestivityPlace::pageOfUser($owner, 'publish')['places'], 'id'));
        $this->assertSame([$draft->id], array_column(FestivityPlace::pageOfUser($owner, 'draft')['places'], 'id'));
        $this->assertFalse(FestivityPlace::pageOfUser($owner, 'draft')['more']);
        $this->assertSame(['publish' => 1, 'draft' => 1], FestivityPlace::countsOfUser($owner));

        $this->login($owner);
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'placesPage', [], ['tab' => 'outra']), false);
        $this->assertSame(400, $this->app->response->getStatusCode(), 'Aba desconhecida é recusada');
    }

    function testMyPlacesNeedsAnAccount()
    {
        $this->assertStatus401($this->requestFactory->GET('mdc', 'placesPage', [], ['tab' => 'draft']), 'Nem a página seguinte');

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'places'), false);
        $this->assertContains($this->app->response->getStatusCode(), [302, 401], 'Sem conta, vai para o login');

        $this->login($this->userDirector->createUser());
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'places'), false);
        $this->assertSame(200, $this->app->response->getStatusCode());
    }

    // O local de outra pessoa não entra na agenda, e o período pendente nele não publica nem prende o local.
    function testAnotherPersonsPlaceStaysOutOfTheAgenda()
    {
        $owner = $this->userDirector->createUser();
        $this->login($owner);
        $place = $this->createPlace();

        $event = $this->draft();
        $occurrence = new \MapasCulturais\Entities\EventOccurrence;
        $occurrence->event = $event;
        $occurrence->space = $this->app->repo('Space')->find($place->id);
        $occurrence->rule = ['startsOn' => '2026-12-03', 'startsAt' => '18:00', 'duration' => 300, 'frequency' => 'once'];
        $this->assertArrayHasKey('space', $occurrence->getValidationErrors(), 'Só o próprio local');

        $this->app->disableAccessControl();
        $occurrence->status = \MapasCulturais\Entities\EventOccurrence::STATUS_PENDING;
        $occurrence->save(true);
        $this->app->enableAccessControl();
        $this->publishThroughApproval($this->app->repo('Event')->find($event->id));

        $status = fn (): int => (int) $this->app->conn->fetchOne('SELECT status FROM space WHERE id = ?', [$place->id]);
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'O pendente não publica o local');
        $this->assertSame([], FestivityPlace::eventsAt($place->id), 'Nem prende a exclusão');
    }

    // A situação do local não muda pelo PATCH nem pelo PUT, em qualquer caixa de letra; o resto da edição segue.
    function testTheStatusIsNotEditedDirectly()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $place = $this->createPlace();
        $this->period($this->draft($user), $this->app->repo('Space')->find($place->id));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $status = fn (): int => (int) $this->app->conn->fetchOne('SELECT status FROM space WHERE id = ?', [$place->id]);

        $this->call($this->requestFactory->PATCH_entity($place, ['status' => Space::STATUS_TRASH]));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'PATCH não manda o local em uso para a lixeira');

        $this->call($this->requestFactory->PATCH_entity($place, ['status' => Space::STATUS_ENABLED, 'name' => 'Praça nova']));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'Nem o publica sem festejo');

        $this->call($this->requestFactory->PATCH_entity($place, ['status' => Space::STATUS_ENABLED])->withMethod('PUT'));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'Nem pelo PUT');

        $this->call($this->requestFactory->PATCH_entity($place, ['STATUS' => Space::STATUS_ENABLED]));
        $this->assertSame(Space::STATUS_DRAFT, $status(), 'Nem com a chave em outra caixa');
        $this->assertSame('Praça nova', $this->app->conn->fetchOne('SELECT name FROM space WHERE id = ?', [$place->id]), 'O resto da edição segue');
    }
}

