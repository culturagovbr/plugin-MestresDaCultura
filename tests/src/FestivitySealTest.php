<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Seal;
use MDC\Services\FestivityFields;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// O selo dos festejos e a data da primeira publicação vêm só da inscrição aprovada; a data é sempre a do servidor, e
// quem não é admin vê o selo e abre o certificado.
class FestivitySealTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    // O selo vem do BuildsFestivities.
    private function relation(Event $event)
    {
        return $this->app->repo('EventSealRelation')->findOneBy(['seal' => $this->festivitySeal(), 'owner' => $event]);
    }

    private function storedFirstPublished(Event $event): ?string
    {
        return $this->app->conn->fetchOne('SELECT value FROM event_meta WHERE object_id = ? AND key = ?', [$event->id, FestivityFields::FIRST_PUBLISHED]) ?: null;
    }

    // Sem a inscrição aprovada, nem o saasSuperAdmin publica: o festejo fica em rascunho, sem o selo e sem a data.
    function testWithoutTheRegistrationTheFestivityGetsNoSeal()
    {
        $event = $this->draft();
        $this->complete($event);
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->repo('Event')->find($event->id)->publish(true);

        $this->assertSame(Event::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$event->id]), 'Não publica');
        $this->assertNull($this->relation($event), 'Nem ganha o selo');
        $this->assertNull($this->storedFirstPublished($event), 'Nem a data');

        $this->publishThroughApproval($event);
        $this->assertNotNull($this->relation($event), 'Pela inscrição aprovada, publica e ganha o selo');
        $this->assertSame(substr($this->storedFirstPublished($event), 0, 10), $this->relation($event)->createTimestamp->format('Y-m-d'), 'E conta desde a data');
    }

    function testTheFirstPublicationDateIsTheServers()
    {
        $event = $this->draft();
        $this->complete($event);
        $event = $this->publishThroughApproval($event);
        $since = $this->storedFirstPublished($event);
        $this->assertNotNull($since);
        $this->login($this->userDirector->createUser('saasSuperAdmin'));

        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH_entity($event, [FestivityFields::FIRST_PUBLISHED => '2000-01-01 00:00:00', 'name' => 'Samba de Roda']), false);
        $this->assertSame($since, $this->storedFirstPublished($event), 'A data enviada é descartada');
        $this->assertSame('Samba de Roda', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$event->id]), 'O resto da edição segue');

        $draft = $this->draft();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH_entity($draft, [FestivityFields::FIRST_PUBLISHED => '2000-01-01 00:00:00']), false);
        $this->assertNull($this->storedFirstPublished($draft), 'Nem o rascunho guarda uma data vinda de fora');

        // Fora da rota, a gravação também mantém a data gravada.
        $event = $this->app->repo('Event')->find($event->id);
        $event->{FestivityFields::FIRST_PUBLISHED} = '2000-01-01 00:00:00';
        $this->asSystem(fn () => $event->save(true));
        $this->assertSame($since, $this->storedFirstPublished($event), 'A gravação direta também é descartada');
    }

    // Com o filtro de selos ligado, quem não é admin vê o selo dos festejos e abre o certificado.
    function testWhoIsNotAdminSeesTheSealAndTheCertificate()
    {
        $event = $this->draft();
        $this->complete($event);
        $event = $this->publishThroughApproval($event);
        $relation = $this->relation($event);
        $this->app->config[ProgramSeal::CONFIG_KEY] = (new SealBuilder)->reset($event->owner)->fillRequiredProperties()->save()->getInstance()->id;

        $this->login($this->userDirector->createUser());
        $seals = (new ApiQuery(Seal::class, ['@select' => 'id']))->find();
        $this->assertContains($this->festivitySeal()->id, array_column($seals, 'id'), 'Quem não é admin vê o selo dos festejos');

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('seal', 'sealRelation', [$relation->id]), false);
        $this->assertSame(200, $this->app->response->getStatusCode(), 'O certificado abre');
    }
}
