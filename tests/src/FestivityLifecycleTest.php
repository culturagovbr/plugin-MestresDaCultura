<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MDC\Services\FestivityField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O festejo acompanha a inscrição: fora de aprovada, sai do ar com o certificado guardado e fechado; de volta a
 * aprovada, volta com a versão aprovada guardada; excluída a inscrição, vai para a lixeira sem o selo.
 */
class FestivityLifecycleTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
    }

    private function setStatus(int $status, ?int $registrationId = null): void
    {
        $this->app->em->clear();
        $registration = $this->app->repo('Registration')->find($registrationId ?? $this->registrationId);
        $method = [
            Registration::STATUS_DRAFT => 'setStatusToDraft',
            Registration::STATUS_SENT => 'setStatusToSent',
            Registration::STATUS_INVALID => 'setStatusToInvalid',
            Registration::STATUS_NOTAPPROVED => 'setStatusToNotApproved',
            Registration::STATUS_WAITLIST => 'setStatusToWaitlist',
        ][$status];
        $this->app->disableAccessControl();

        try {
            $registration->$method();
        } finally {
            $this->app->enableAccessControl();
        }
    }

    private function certificateStatus(int $relationId, string $page = 'sealRelation'): int
    {
        $this->login($this->userDirector->createUser());
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('seal', $page, [$relationId]), false);

        return $this->app->response->getStatusCode();
    }

    private function profileOf(Event $event): array
    {
        return (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($event);
    }

    function testLeavingApprovedTakesTheEventOffTheAirAndKeepsTheCertificate()
    {
        $this->approve();
        $event = $this->event();
        $relation = $this->sealRelationOf($event)->id;
        $since = $event->{FestivityFields::FIRST_PUBLISHED};

        $statuses = ['enviada' => Registration::STATUS_SENT, 'inválida' => Registration::STATUS_INVALID, 'não selecionada' => Registration::STATUS_NOTAPPROVED, 'suplente' => Registration::STATUS_WAITLIST, 'rascunho' => Registration::STATUS_DRAFT];

        foreach ($statuses as $which => $status) {
            $this->setStatus($status);

            $this->assertSame(Event::STATUS_DRAFT, $this->event()->status, "Como {$which}, o evento sai do ar");
            $this->assertSame($relation, $this->sealRelationOf($this->event())?->id, "Como {$which}, o vínculo do selo fica");
            $this->assertSame(404, $this->certificateStatus($relation), "Como {$which}, o certificado não abre");
            $this->assertSame(404, $this->certificateStatus($relation, 'printSealRelation'), 'Nem a impressão');
            $this->assertNull($this->profileOf($this->event())['certificateUrl'], 'A página do festejo não leva ao certificado');

            $this->approveWithoutEvaluation();

            $this->assertSame(Event::STATUS_ENABLED, $this->event()->status, "De {$which} a aprovada, volta ao ar");
            $this->assertSame($relation, $this->sealRelationOf($this->event())?->id, 'Com o mesmo certificado');
            $this->assertSame(200, $this->certificateStatus($relation), 'Que volta a abrir');
            $this->assertNotNull($this->profileOf($this->event())['certificateUrl'], 'E volta à página do festejo');
            $this->assertSame($since, $this->event()->{FestivityFields::FIRST_PUBLISHED}, 'E a mesma data "No Calendário desde"');
        }
    }

    // De volta a aprovada pelo setStatus do core, que grava sem flush, o festejo volta ao ar.
    function testBackToApprovedWithoutFlushRepublishes()
    {
        $this->approve();
        $this->setStatus(Registration::STATUS_SENT);
        $this->app->em->clear();
        $registration = $this->app->repo('Registration')->find($this->registrationId);
        $this->app->disableAccessControl();

        try {
            $registration->setStatus(Registration::STATUS_APPROVED);
            $registration->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame(Event::STATUS_ENABLED, $this->event()->status);
    }

    function testBackToApprovedRepublishesTheStoredVersion()
    {
        $this->approve();
        $this->setStatus(Registration::STATUS_SENT);
        $this->fill($this->festivityName, 'Outro nome');

        $this->approveWithoutEvaluation();

        $this->assertSame(Event::STATUS_ENABLED, $this->event()->status);
        $this->assertSame(self::NAME, $this->event()->name, 'Com a versão aprovada guardada');
        $this->assertSame(1, $this->linkedEvents(), 'O mesmo evento');
    }

    function testRemovingTheRegistrationTrashesTheEventWithoutTheSeal()
    {
        $this->approve();
        $event = $this->event();
        $owner = $event->owner->user;
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->delete(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $event = $this->event() ?? $this->app->repo('Event')->find($event->id);
        $this->assertSame(Event::STATUS_TRASH, $event->status, 'O evento vai para a lixeira');
        $this->assertNull($this->sealRelationOf($event), 'Sem o selo');

        $this->login($this->app->repo('User')->find($owner->id));
        $event = $this->app->repo('Event')->find($event->id);
        $this->assertFalse($event->canUser('undelete'), 'O dono não restaura');
        $this->assertFalse($event->canUser('modify'), 'Nem altera');
        $this->assertFalse($event->canUser('destroy'), 'Nem apaga de vez');

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->assertTrue($this->app->repo('Event')->find($event->id)->canUser('undelete'), 'O saasSuperAdmin restaura');
    }

    function testTheFinalPhaseCopyDoesNotTakeTheEventOffTheAir()
    {
        $this->approve();
        $this->runJobs();
        $copy = (int) $this->app->conn->fetchOne('SELECT id FROM registration WHERE number = (SELECT number FROM registration WHERE id = ?) AND id <> ?', [$this->registrationId, $this->registrationId]);
        $this->assertGreaterThan(0, $copy, 'A cópia na fase final existe');

        $this->setStatus(Registration::STATUS_NOTAPPROVED, $copy);

        $this->assertSame(Event::STATUS_ENABLED, $this->event()->status, 'O evento segue no ar');
    }

    function testTheMastersFieldShowsTheFestivityLeftTheCalendar()
    {
        $this->approve();
        $id = (string) $this->event()->id;
        $this->assertSame(self::NAME, FestivityField::toText($id), 'No ar, o nome do festejo');

        $this->setStatus(Registration::STATUS_SENT);

        $this->assertStringContainsString('fora do Calendário', FestivityField::toText($id), 'Fora do ar, saiu do Calendário');
        $this->assertFalse(FestivityField::isValid($id), 'E não pode ser escolhido');
    }
}
