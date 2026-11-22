<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\Space;
use MDC\Services\FestivityAgenda;
use MDC\Services\FestivityAgendaField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPlace;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A agenda aprovada vira os locais e os períodos do evento: cria os que faltam, mantém os iguais e tira os que saíram.
 */
class FestivityAgendaPublicationTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use UserDirector;

    private string $agenda;

    private int $subsite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->agenda = $this->addFestivityField(FestivityAgendaField::SLUG, visible: true);
        $this->subsite = $this->createProgramSubsite($this->registration()->owner->id);
        $this->putInSubsite('opportunity', $this->app->config[FestivityOpportunity::CONFIG_KEY], $this->subsite);
        $this->putInSubsite('opportunity', $this->masters, $this->subsite);
    }

    private function newPlace(array $changes = []): array
    {
        return $changes + ['chave' => 'n1', 'nome' => 'Terreiro do Bembé', 'cep' => '44300-000', 'logradouro' => 'Rua da Feira', 'numero' => '10', 'bairro' => 'Centro', 'cidade' => 'Cachoeira', 'uf' => 'BA', 'lat' => -12.6, 'lng' => -38.9];
    }

    private function period(array $changes = []): array
    {
        return $changes + ['inicio' => '2026-12-03', 'fim' => '2026-12-05', 'horaInicio' => '18:00', 'horaFim' => '23:00', 'local' => 'n1'];
    }

    private function answer(array $places, array $periods): void
    {
        $this->fill($this->agenda, json_encode(['locais' => $places, 'periodos' => $periods]));
    }

    private function ownPlace(int $status = Space::STATUS_ENABLED): Space
    {
        $space = new Space;
        $space->name = 'Praça da Matriz';
        $space->owner = $this->registration()->owner;
        $space->type = FestivityPlace::type();
        $space->En_Municipio = 'Olinda';
        $space->En_Estado = 'PE';
        $this->app->disableAccessControl();
        $space->save(true);
        $this->app->enableAccessControl();
        $this->putInSubsite('space', $space->id, $this->subsite);
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [$status, $space->id]);
        $this->app->em->clear();

        return $this->app->repo('Space')->find($space->id);
    }

    /** @return list<array{id: int, space: int, starts_on: string}> */
    private function occurrences(): array
    {
        return $this->app->conn->fetchAllAssociative('SELECT o.id, o.space_id AS space, o.starts_on::text FROM event_occurrence o WHERE o.event_id = ? ORDER BY o.starts_on', [$this->event()->id]);
    }

    private function spaceIds(): array
    {
        return $this->app->conn->fetchFirstColumn('SELECT id FROM space ORDER BY id');
    }

    function testTheApprovalCreatesThePlaceAndThePeriods()
    {
        $this->answer([$this->newPlace()], [$this->period(), $this->period(['inicio' => '2026-12-31', 'fim' => null, 'horaFim' => '02:00'])]);

        $this->approve();

        $occurrences = $this->occurrences();
        $this->assertSame(['2026-12-03', '2026-12-31'], array_column($occurrences, 'starts_on'));
        $space = $this->app->repo('Space')->find($occurrences[0]['space']);
        $this->assertSame($occurrences[0]['space'], $occurrences[1]['space'], 'Um só local');
        $this->assertSame(
            ['Terreiro do Bembé', $this->registration()->owner->id, $this->subsite, FestivityPlace::type(), Space::STATUS_ENABLED, 'Cachoeira', 'BA'],
            [$space->name, $space->owner->id, $space->subsite?->id, $space->type->id, $space->status, $space->En_Municipio, $space->En_Estado]
        );
        $event = $this->event();
        $this->assertSame(['44300-000', 'Rua da Feira, 10 - Centro - Cachoeira/BA - CEP: 44300-000'], [$space->En_CEP, $space->endereco]);
        $this->assertSame(['BA', 'Cachoeira'], [$event->{FestivityFields::UF}, $event->{FestivityFields::CITY}]);
        $this->assertStringContainsString('3 a 5 de dezembro', $event->{FestivityFields::AGENDA_SUMMARY});
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao']);
    }

    function testApprovingAgainDoesNotDuplicateAndDropsTheRemovedPeriod()
    {
        $this->answer([$this->newPlace()], [$this->period(), $this->period(['inicio' => '2026-12-31', 'fim' => null])]);
        $this->approve();
        [$kept] = $this->occurrences();
        $spaces = $this->spaceIds();

        $this->answer([$this->newPlace()], [$this->period()]);
        $this->approveAgain();

        $this->assertSame([$kept], $this->occurrences(), 'O igual fica, o que saiu some');
        $this->assertSame($spaces, $this->spaceIds(), 'Nenhum local novo');
    }

    function testAnotherAddressCreatesAnotherPlaceAndTheUnusedGoesBackToDraft()
    {
        $this->answer([$this->newPlace()], [$this->period()]);
        $this->approve();
        $first = $this->occurrences()[0]['space'];

        $this->answer([$this->newPlace(['cidade' => 'Salvador'])], [$this->period()]);
        $this->approveAgain();

        $this->assertNotSame($first, $this->occurrences()[0]['space']);
        $this->assertSame('Cachoeira', $this->app->repo('Space')->find($first)->En_Municipio, 'O antigo não muda');
        $this->assertSame(Space::STATUS_DRAFT, $this->app->repo('Space')->find($first)->status);
        $this->assertSame('Salvador', $this->event()->{FestivityFields::CITY});
    }

    function testTheOwnersPlaceIsReusedWithoutChanging()
    {
        $own = $this->ownPlace();
        $this->answer([['chave' => 'l1', 'id' => $own->id]], [$this->period(['local' => 'l1'])]);
        $spaces = $this->spaceIds();

        $this->approve();

        $this->assertSame($own->id, $this->occurrences()[0]['space']);
        $this->assertSame($spaces, $this->spaceIds());
        $this->assertSame('Olinda', $this->event()->{FestivityFields::CITY});
    }

    function testAPlaceThatIsGoneMarksTheAgendaStep()
    {
        $own = $this->ownPlace();
        $this->answer([['chave' => 'l1', 'id' => $own->id]], [$this->period(['local' => 'l1'])]);
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_TRASH, $own->id]);

        $this->approve();

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['falhou', 'agenda'], [$state['situacao'], $state['passo'] ?? null]);
        $this->assertSame(Event::STATUS_ENABLED, $this->event()->status);
    }

    function testRepublishingAfterThePlaceReturnsFinishesTheAgendaOnce()
    {
        $own = $this->ownPlace();
        $this->answer([$this->newPlace(), ['chave' => 'l1', 'id' => $own->id]], [$this->period(), $this->period(['inicio' => '2026-12-31', 'fim' => null, 'local' => 'l1'])]);
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_TRASH, $own->id]);
        $this->approve();
        $spaces = $this->spaceIds();
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_ENABLED, $own->id]);

        (new FestivityPublication)->republish($this->registration());

        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao']);
        $this->assertSame(['2026-12-03', '2026-12-31'], array_column($this->occurrences(), 'starts_on'));
        $this->assertSame($spaces, $this->spaceIds(), 'O local já criado é reaproveitado');
    }

    function testAnotherPersonsPlaceIsNotUsed()
    {
        $own = $this->ownPlace();
        $this->answer([['chave' => 'l1', 'id' => $own->id]], [$this->period(['local' => 'l1'])]);
        $other = $this->userDirector->createUser()->profile;
        $this->app->conn->executeStatement('UPDATE space SET agent_id = ? WHERE id = ?', [$other->id, $own->id]);

        $this->approve();

        $this->assertSame([], $this->occurrences());
        $this->assertSame('agenda', FestivityPublication::stateOf($this->registrationId)['passo'] ?? null);
    }

    function testChangingTheAgendaLeavesAnotherFestivityAtTheSamePlaceAsItWas()
    {
        $own = $this->ownPlace();
        $this->answer([['chave' => 'l1', 'id' => $own->id]], [$this->period(['local' => 'l1'])]);
        $this->approve();
        $other = new Event;
        $other->name = 'Outro festejo';
        $other->owner = $this->registration()->owner;
        $other->status = Event::STATUS_DRAFT;
        $occurrence = new EventOccurrence;
        $occurrence->event = $other;
        $occurrence->space = $this->app->repo('Space')->find($own->id);
        $occurrence->rule = ['startsOn' => '2026-11-01', 'startsAt' => '10:00', 'duration' => 60, 'frequency' => 'once'];
        $this->app->disableAccessControl();
        $other->save(true);
        $occurrence->save(true);
        $this->app->enableAccessControl();
        $this->app->conn->executeStatement('UPDATE event SET status = ?, subsite_id = ? WHERE id = ?', [Event::STATUS_ENABLED, $this->subsite, $other->id]);
        $row = fn () => $this->app->conn->fetchAllAssociative('SELECT e.*, o.id AS period, o.space_id, o.rule FROM event e JOIN event_occurrence o ON o.event_id = e.id WHERE e.id = ?', [$other->id]);
        $before = $row();

        $this->answer([$this->newPlace()], [$this->period()]);
        $this->approveAgain();

        $this->assertSame($before, $row());
        $this->assertNotSame($own->id, $this->occurrences()[0]['space']);
        $this->assertSame(Space::STATUS_ENABLED, $this->app->repo('Space')->find($own->id)->status, 'Em uso pelo outro, segue publicado');
    }

    function testTheCreatedPlacesNeverComeFromTheRequest()
    {
        $this->answer([$this->newPlace()], [$this->period()]);
        $this->approve();
        $event = $this->event()->id;
        $before = $this->meta('event_meta', $event, FestivityAgenda::PLACES);
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->reset();

        $this->app->run($this->requestFactory->PATCH('event', 'single', [$event], [FestivityAgenda::PLACES => ['x' => 1], 'shortDescription' => 'Samba']), false);

        $this->app->em->clear();
        $this->assertSame('Samba', $this->app->repo('Event')->find($event)->shortDescription, 'A requisição gravou');
        $this->assertSame($before, $this->meta('event_meta', $event, FestivityAgenda::PLACES));
    }

    function testAPendingPeriodDoesNotTakeThePlaceOfTheApprovedOne()
    {
        $own = $this->ownPlace();
        $this->answer([['chave' => 'l1', 'id' => $own->id]], [$this->period(['local' => 'l1'])]);
        $this->approve();
        $this->app->conn->executeStatement('UPDATE event_occurrence SET status = ? WHERE event_id = ?', [EventOccurrence::STATUS_PENDING, $this->event()->id]);

        $this->approveAgain();

        $this->assertSame(1, (int) $this->app->conn->fetchOne('SELECT count(*) FROM event_occurrence WHERE event_id = ? AND status > 0', [$this->event()->id]));
    }
}
