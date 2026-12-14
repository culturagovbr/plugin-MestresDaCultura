<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventFile;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\MetaList;
use MestresDaCultura\Hooks\Festivities;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * No evento do festejo, só o saasSuperAdmin escreve, por qualquer porta do core e no que pende do evento; evento criado
 * direto não vai ao ar, e a tela de eventos do painel é só dele.
 */
class FestivityOwnerLockTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $event = $this->draft();
        $this->complete($event);
        $this->event = $this->publishThroughApproval($event);
    }

    private function as(string $role): void
    {
        $user = match ($role) {
            'dono' => $this->event->owner->user,
            'gestor' => $this->userDirector->createUser('admin'),
            'saasSuperAdmin' => $this->userDirector->createUser('saasSuperAdmin'),
        };
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($user->id));
    }

    private function fresh(): Event
    {
        return $this->app->repo('Event')->find($this->event->id);
    }

    static function actions(): array
    {
        return array_combine(Festivities::LOCKED_ACTIONS, array_map(fn ($action) => [$action], Festivities::LOCKED_ACTIONS));
    }

    /** @dataProvider actions */
    function testOnlyTheSaasSuperAdminPassesTheDoor(string $action)
    {
        $this->as('dono');
        $this->assertFalse($this->fresh()->canUser($action), "O dono não passa em {$action}");

        $this->as('gestor');
        $this->assertFalse($this->fresh()->canUser($action), "Nem a gestão do subsite");

        $this->as('saasSuperAdmin');
        $this->assertTrue($this->fresh()->canUser($action), "O saasSuperAdmin passa em {$action}");
    }

    function testTheOwnerRequestsAreRefused()
    {
        $this->as('dono');
        $status = function ($request) {
            $this->app->reset();
            $this->app->run($request, false);

            return $this->app->response->getStatusCode();
        };

        $this->assertSame(403, $status($this->requestFactory->PATCH('event', 'single', [$this->event->id], ['name' => 'Outro nome'])), 'PATCH');
        $this->assertSame(403, $status($this->requestFactory->POST('event', 'unpublish', [$this->event->id])), 'Despublicar');
        $this->assertSame(403, $status($this->requestFactory->createServerRequest('DELETE', 'event', 'single', [$this->event->id])), 'Lixeira');
        $this->assertSame('Samba de Roda de Santa Bárbara', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$this->event->id]), 'Nada muda');
        $this->assertSame(Event::STATUS_ENABLED, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$this->event->id]));
    }

    private function request($request): int
    {
        $this->app->reset();
        $this->app->run($request, false);

        return $this->app->response->getStatusCode();
    }

    private function rowsOf(string $sql, array $params = []): int
    {
        return (int) $this->app->conn->fetchOne($sql, $params);
    }

    // O dono não troca o dono nem grava pelo pedido de aprovação do core.
    function testTheOwnerDoesNotWriteThroughAnApprovalRequest()
    {
        $other = new Agent;
        $other->name = 'Outro agente da dona';
        $other->type = 1;
        $other->owner = $this->event->owner;
        $this->asSystem(fn () => $other->save(true));
        $requests = fn () => $this->rowsOf('SELECT count(*) FROM request');
        $before = $requests();

        $this->as('dono');
        $this->assertSame(403, $this->request($this->requestFactory->PATCH('event', 'single', [$this->event->id], ['name' => 'Outro nome', 'ownerId' => $other->id])), 'Trocar o dono');
        $this->assertSame(403, $this->request($this->requestFactory->PATCH('event', 'single', [$this->event->id], ['name' => 'Outro nome', 'status' => Event::STATUS_DRAFT])), 'Tirar do ar');

        $this->assertSame('Samba de Roda de Santa Bárbara', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$this->event->id]), 'Nada grava');
        $this->assertSame($this->event->owner->id, (int) $this->app->conn->fetchOne('SELECT agent_id FROM event WHERE id = ?', [$this->event->id]), 'O dono fica');
        $this->assertSame(Event::STATUS_ENABLED, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$this->event->id]));
        $this->assertSame($before, $requests(), 'Sem pedido de aprovação');
    }

    // Fora das rotas, a gravação do dono também é recusada, sem virar pedido de aprovação.
    function testTheOwnerSaveIsRefusedOutsideTheRoutes()
    {
        $other = new Agent;
        $other->name = 'Outro agente da dona';
        $other->type = 1;
        $other->owner = $this->event->owner;
        $this->asSystem(fn () => $other->save(true));
        $requests = $this->rowsOf('SELECT count(*) FROM request');

        $this->as('dono');
        $event = $this->fresh();
        $event->name = 'Outro nome';
        $event->owner = $this->app->repo('Agent')->find($other->id);

        try {
            $event->save(true);
            $this->fail('A gravação passa');
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
        }

        $this->app->em->clear();
        $this->assertSame('Samba de Roda de Santa Bárbara', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$this->event->id]));
        $this->assertSame($requests, $this->rowsOf('SELECT count(*) FROM request'), 'Sem pedido de aprovação');
    }

    function testThePeriodRoutesRefuseWhoIsNotSaasSuperAdmin()
    {
        $occurrence = $this->app->repo('EventOccurrence')->findOneBy(['event' => $this->fresh()]);
        $rule = ['eventId' => $this->event->id, 'spaceId' => $occurrence->space->id, 'startsOn' => '2026-12-20', 'startsAt' => '18:00', 'duration' => 60, 'frequency' => 'once', 'description' => 'Outro dia'];
        $periods = fn () => $this->rowsOf('SELECT count(*) FROM event_occurrence WHERE event_id = ?', [$this->event->id]);
        $before = $periods();

        foreach (['dono', 'gestor'] as $role) {
            $this->as($role);
            $this->assertSame(403, $this->request($this->requestFactory->POST('eventoccurrence', 'index', [], $rule)), "Criar, como {$role}");
            $this->assertSame(403, $this->request($this->requestFactory->PATCH('eventoccurrence', 'single', [$occurrence->id], $rule)), "Alterar, como {$role}");
        }

        $this->assertSame($before, $periods(), 'Nenhum período a mais');
        $this->assertSame(EventOccurrence::STATUS_ENABLED, (int) $this->app->conn->fetchOne('SELECT status FROM event_occurrence WHERE id = ?', [$occurrence->id]), 'O período fica como estava');

        $this->as('gestor');
        $new = new EventOccurrence;
        $new->event = $this->fresh();
        $new->space = $this->app->repo('Space')->find($occurrence->space->id);
        $this->assertFalse($new->canUser('create'), 'A gestão também não cria pelo atalho do core');
    }

    // O id de outra ocorrência na URL não abre a criação no festejo.
    function testAnotherOccurrenceInTheUrlDoesNotOpenTheFestivity()
    {
        $own = $this->app->repo('EventOccurrence')->findOneBy(['event' => $this->fresh()]);
        $space = $own->space->id;
        $foreign = $this->foreignOccurrence();
        $rule = ['eventId' => $this->event->id, 'spaceId' => $space, 'startsOn' => '2026-12-21', 'startsAt' => '18:00', 'duration' => 60, 'frequency' => 'once', 'description' => 'Por fora', 'price' => ''];
        $count = fn () => $this->rowsOf('SELECT count(*) FROM event_occurrence WHERE event_id = ?', [$this->event->id]);
        $before = $count();
        $requests = $this->rowsOf('SELECT count(*) FROM request');

        $this->as('dono');
        $this->assertSame(403, $this->request($this->requestFactory->POST('eventoccurrence', 'create', [$foreign], $rule)));
        $this->assertSame([$before, $requests], [$count(), $this->rowsOf('SELECT count(*) FROM request')]);
    }

    function testTheRelationRoutesRefuseWhoIsNotSaasSuperAdmin()
    {
        $relations = fn () => $this->rowsOf('SELECT count(*) FROM agent_relation WHERE object_id = ? AND object_type = ?', [$this->event->id, Event::class])
            + $this->rowsOf('SELECT count(*) FROM seal_relation WHERE object_id = ? AND object_type = ?', [$this->event->id, Event::class]);
        $before = $relations();

        $this->as('dono');
        $this->assertSame(403, $this->request($this->requestFactory->POST('event', 'createAgentRelation', [$this->event->id], ['agentId' => $this->event->owner->id, 'group' => 'Apoio', 'has_control' => 1])), 'Relacionar agente');

        $sealOwner = $this->userDirector->createUser();
        $this->login($sealOwner);
        $seal = (new SealBuilder)->reset($sealOwner->profile)->fillRequiredProperties()->save()->getInstance();
        $this->assertSame(403, $this->request($this->requestFactory->POST('event', 'createSealRelation', [$this->event->id], ['sealId' => $seal->id])), 'Quem controla outro selo não o liga ao festejo');

        $this->assertSame($before, $relations(), 'Nenhuma relação a mais');
    }

    // O evento ligado a uma inscrição que deixou de estar aprovada não volta ao ar, nem pelo saasSuperAdmin.
    function testALinkedEventWithoutTheApprovalStaysOffTheAir()
    {
        $registration = (int) $this->app->conn->fetchOne('SELECT value FROM event_meta WHERE object_id = ? AND key = ?', [$this->event->id, \MDC\Services\FestivityPublication::REGISTRATION]);
        $this->app->conn->executeStatement('UPDATE registration SET status = 1 WHERE id = ?', [$registration]);
        $this->asSystem(fn () => $this->fresh()->unpublish(true));

        $this->as('saasSuperAdmin');
        $this->fresh()->publish(true);

        $this->assertSame(Event::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$this->event->id]));
    }

    function testTheEventDependentsFollowTheLock()
    {
        $dependents = function () {
            $event = $this->fresh();
            $occurrence = new EventOccurrence;
            $occurrence->event = $event;
            $occurrence->space = $this->app->repo('EventOccurrence')->findOneBy(['event' => $event])->space;
            $file = new EventFile(['name' => 'lei.pdf', 'type' => 'application/pdf', 'tmp_name' => __FILE__, 'error' => 0, 'size' => 1]);
            $file->owner = $event;
            $list = new MetaList;
            $list->owner = $event;

            return ['período' => $occurrence, 'arquivo' => $file, 'link' => $list];
        };

        $this->as('dono');
        foreach ($dependents() as $which => $entity) {
            $this->assertFalse($entity->canUser('create'), "O dono não cria {$which}");
        }

        $this->as('saasSuperAdmin');
        foreach ($dependents() as $which => $entity) {
            $this->assertTrue($entity->canUser('create'), "O saasSuperAdmin cria {$which}");
        }
    }

    function testAnEventCreatedDirectlyDoesNotGoOnTheAir()
    {
        $this->as('dono');
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('event', 'index', [], ['name' => 'Festa nova', 'shortDescription' => 'Festa', 'status' => Event::STATUS_ENABLED]), false);
        $this->assertFalse($this->app->conn->fetchOne("SELECT id FROM event WHERE name = 'Festa nova'"), 'O dono não cria');

        // Gravado completo e publicado pelo saasSuperAdmin, fica em rascunho e sem o selo.
        $this->as('saasSuperAdmin');
        $event = $this->draft($this->app->auth->authenticatedUser);
        $this->complete($event);
        $event = $this->app->repo('Event')->find($event->id);
        $event->status = Event::STATUS_ENABLED;
        $event->save(true);

        $this->assertSame(Event::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$event->id]), 'Sem a inscrição, fica em rascunho');
        $this->assertSame(0, (int) $this->app->conn->fetchOne('SELECT count(*) FROM seal_relation WHERE object_id = ? AND object_type = ?', [$event->id, Event::class]), 'E sem o selo');
    }

    function testTheEventsScreenOfThePanelIsOnlyForTheSaasSuperAdmin()
    {
        $status = function (string $role): int {
            $this->as($role);
            $this->app->reset();
            $this->app->run($this->requestFactory->GET('panel', 'events'), false);

            return $this->app->response->getStatusCode();
        };

        $this->assertSame(404, $status('dono'), 'O dono não abre');
        $this->assertSame(404, $status('gestor'), 'Nem a gestão');
        $this->assertSame(200, $status('saasSuperAdmin'), 'O saasSuperAdmin abre');
    }

    // Uma ocorrência de um evento de outro subsite.
    private function foreignOccurrence(): int
    {
        $owner = $this->userDirector->createUser()->profile;
        $this->app->conn->executeStatement("INSERT INTO subsite (id, name, create_timestamp, status, agent_id, url, namespace) VALUES (903, 'Outro', now(), 1, ?, 'outro3.test', 'BaseV2')", [$owner->id]);
        $event = new Event;
        $event->name = 'Evento de fora';
        $event->owner = $owner;
        $this->asSystem(fn () => $event->save(true));
        $space = $this->place($event, 'Recife', 'PE');
        $occurrence = $this->period($event, $space);
        $this->app->conn->executeStatement('UPDATE event SET subsite_id = 903 WHERE id = ?', [$event->id]);
        $this->app->em->clear();

        return $occurrence->id;
    }
}
