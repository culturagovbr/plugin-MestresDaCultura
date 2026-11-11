<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityForm;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPublication;
use Monolog\Handler\TestHandler;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O festejo aprovado vira evento publicado do mesmo dono, no subsite do programa, escrito da versão aprovada, com o
 * selo e a data do Calendário; inscrição e evento apontam um para o outro.
 */
class FestivityPublicationTest extends TestCase
{
    use BuildsFestivities;
    use CapturesLog;
    use ModeratedRegistration;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use ProgramSubsite;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    private const NAME = 'Samba de Roda de Santa Bárbara';
    private const ABOUT = 'As sambadeiras do Recôncavo saem em louvor a Santa Bárbara.';

    private TestHandler $log;
    private int $masters;
    private string $festivityName;
    private string $about;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = $this->captureLog();

        $this->festivitySeal();
        $this->masters = $this->createProgramOpportunity()->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->createModeratedRegistration(eventFields: true)->id;
        $this->festivityName = $this->opportunityBuilder->getFieldName('festejo');
        $this->about = $this->opportunityBuilder->getFieldName('sobre');
        $this->fill($this->festivityName, self::NAME);
        $this->fill($this->about, self::ABOUT);
    }

    private function approve(): void
    {
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
    }

    private function meta(string $table, int $id, string $key): string|false
    {
        return $this->app->conn->fetchOne("SELECT value FROM {$table} WHERE object_id = ? AND key = ?", [$id, $key]);
    }

    private function event(): ?Event
    {
        $this->app->em->clear();
        $id = $this->meta('registration_meta', $this->registrationId, FestivityPublication::EVENT);

        return $id ? $this->app->repo('Event')->find((int) $id) : null;
    }

    private function approvedVersion(): ?array
    {
        $version = $this->meta('registration_meta', $this->registrationId, FestivityPublication::APPROVED);

        return $version ? json_decode($version, true) : null;
    }

    private function sealRelationOf(Event $event): mixed
    {
        return $this->app->repo('EventSealRelation')->findOneBy(['seal' => $this->festivitySeal(), 'owner' => $event]);
    }

    private function linkedEvents(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM event_meta WHERE key = ?', [FestivityPublication::REGISTRATION]);
    }

    private function approveWithoutEvaluation(): void
    {
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->setStatusToApproved();
        } finally {
            $this->app->enableAccessControl();
        }
    }

    function testTheApprovalPublishesTheFestivityFromTheApprovedVersion()
    {
        $this->approve();
        $registration = $this->registration();
        $event = $this->event();

        $this->assertSame(Registration::STATUS_APPROVED, $registration->status);
        $this->assertNotNull($event, 'A inscrição aponta o evento');
        $this->assertSame(Event::STATUS_ENABLED, $event->status, 'Publicado');
        $this->assertSame($registration->owner->id, $event->owner->id, 'Do mesmo dono');
        $this->assertSame(self::NAME, $event->name);
        $this->assertSame(self::ABOUT, $event->longDescription);
        $this->assertSame((string) $this->registrationId, $this->meta('event_meta', $event->id, FestivityPublication::REGISTRATION), 'O evento aponta a inscrição');
        $this->assertNotNull($this->sealRelationOf($event), 'Com o selo do Calendário');
        $this->assertNotEmpty($event->{FestivityFields::FIRST_PUBLISHED}, 'Com a data "No Calendário desde"');
        $this->assertSame(['name' => self::NAME, 'longDescription' => self::ABOUT], $this->approvedVersion()['fields'] ?? null, 'A versão aprovada guarda o que foi ao evento');
    }

    function testTheVersionAndTheLinkAreNotPublic()
    {
        foreach ([Registration::class => [FestivityPublication::APPROVED, FestivityPublication::EVENT], Event::class => [FestivityPublication::REGISTRATION]] as $class => $keys) {
            foreach ($keys as $key) {
                $this->assertTrue((bool) $this->app->getRegisteredMetadataByMetakey($key, $class)?->private, "{$key} é privado");
            }
        }

        $this->approve();
        $event = $this->event();
        $this->login($this->userDirector->createUser());
        $found = (new ApiQuery(Event::class, ['id' => "EQ({$event->id})", '@select' => 'id,' . FestivityPublication::REGISTRATION]))->findOne();

        $this->assertSame($event->id, $found['id'] ?? null, 'O evento publicado sai na API');
        $this->assertNull($found[FestivityPublication::REGISTRATION] ?? null, 'Sem o vínculo com a inscrição');
    }

    function testSavingTheApprovalAgainWithoutANewEvaluationChangesNothing()
    {
        $this->approve();
        $version = $this->approvedVersion();
        $this->fill($this->festivityName, 'Outro nome');

        $this->approveWithoutEvaluation();

        $this->assertSame($version, $this->approvedVersion(), 'A versão aprovada fica');
        $this->assertSame(self::NAME, $this->event()->name, 'O evento segue a versão aprovada');
    }

    function testApprovingAgainWithoutAnyEvaluationChangesNothing()
    {
        $this->approveWithoutEvaluation();
        $this->assertSame(self::NAME, $this->event()?->name, 'A primeira aprovação, sem parecer, publica');
        $this->fill($this->festivityName, 'Outro nome');

        $this->approveWithoutEvaluation();

        $this->assertSame(self::NAME, $this->event()->name, 'A segunda não muda o evento');
    }

    function testANewApprovalUpdatesTheSameEventAndKeepsTheDate()
    {
        $this->approve();
        $event = $this->event();

        // A versão aprovada e a primeira publicação ficam com data de 2025.
        $this->app->conn->executeStatement("UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?", [$this->registrationId, FestivityPublication::APPROVED]);
        $this->app->conn->executeStatement('UPDATE event_meta SET value = ? WHERE object_id = ? AND key = ?', ['2025-12-01 10:00:00', $event->id, FestivityFields::FIRST_PUBLISHED]);
        $this->app->conn->executeStatement("UPDATE seal_relation SET create_timestamp = '2025-12-01 10:00:00' WHERE object_id = ? AND object_type = ?", [$event->id, Event::class]);
        $this->fill($this->festivityName, 'Samba de Roda Filhas do Recôncavo');

        $this->approve();
        $updated = $this->event();

        $this->assertSame($event->id, $updated->id, 'O mesmo evento');
        $this->assertSame(1, $this->linkedEvents(), 'Nenhum evento a mais');
        $this->assertSame('Samba de Roda Filhas do Recôncavo', $updated->name, 'Com a nova versão aprovada');
        $this->assertSame('2025-12-01 10:00:00', $updated->{FestivityFields::FIRST_PUBLISHED}, 'A data "No Calendário desde" fica');
        $this->assertSame('2025-12-01', $this->sealRelationOf($updated)->createTimestamp->format('Y-m-d'), 'A data do selo fica');
    }

    function testOnlyTheLinkedEventSkipsTheSixSteps()
    {
        $this->approve();
        $linked = $this->event();

        $this->assertNotEmpty(FestivityForm::missing($linked), 'Faltam etapas ao evento montado');
        $this->assertSame([], array_intersect_key($linked->validationErrors, FestivityForm::missing($linked)), 'Sem a cobrança das etapas');

        // Um festejo de fora, com o vínculo gravado só do lado do evento, segue cobrado.
        $other = $this->draft();
        $this->app->conn->executeStatement('INSERT INTO event_meta (id, object_id, key, value) VALUES (nextval(\'event_meta_id_seq\'), ?, ?, ?)', [$other->id, FestivityPublication::REGISTRATION, (string) $this->registrationId]);
        $this->app->em->refresh($other);
        $other->publish(true);

        $this->assertSame(Event::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$other->id]), 'Sem as 6 etapas, fica em rascunho');
        $this->assertNull($this->sealRelationOf($other), 'E sem o selo');
    }

    // A inscrição que aponta um evento que não aponta de volta para ela ganha evento próprio.
    function testAnotherOwnersEventIsNotWritten()
    {
        $other = $this->draft();
        $this->app->conn->executeStatement('INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval(\'registration_meta_id_seq\'), ?, ?, ?)', [$this->registrationId, FestivityPublication::EVENT, (string) $other->id]);

        $this->approve();
        $event = $this->event();

        $this->assertNotSame($other->id, $event?->id, 'Um evento novo');
        $this->assertSame('Samba de Roda de Santa Bárbara', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$other->id]), 'O de fora fica como estava');
        $this->assertSame(Event::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$other->id]), 'E em rascunho');
    }

    // O evento passado a outro dono não é escrito: a nova aprovação monta outro.
    function testATransferredEventIsNotWritten()
    {
        $this->approve();
        $transferred = $this->event();
        $this->app->conn->executeStatement('UPDATE event SET agent_id = ? WHERE id = ?', [$this->userDirector->createUser()->profile->id, $transferred->id]);
        $this->app->conn->executeStatement("UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?", [$this->registrationId, FestivityPublication::APPROVED]);
        $this->fill($this->festivityName, 'Samba de Roda Filhas do Recôncavo');

        $this->approve();

        $this->assertNotSame($transferred->id, $this->event()->id, 'Um evento novo');
        $this->assertSame(self::NAME, $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$transferred->id]), 'O transferido fica como estava');
    }

    function testANameLongerThanTheEventAllowsIsLogged()
    {
        $this->fill($this->festivityName, str_repeat('a', FestivityPublication::NAME_LIMIT + 1));

        $this->approve();

        $this->assertNull($this->event(), 'Sem evento');
        $this->assertTrue($this->app->em->isOpen(), 'O banco segue em uso');
        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status, 'A inscrição fica aprovada');
        $this->assertTrue($this->log->hasErrorThatContains("inscrição {$this->registrationId}"), 'O motivo vai ao log');
    }

    function testTheRequestDoesNotWriteTheLink()
    {
        $event = $this->draft();

        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('event', 'single', [$event->id], ['name' => 'Novo nome', FestivityPublication::REGISTRATION => (string) $this->registrationId]), false);

        $this->assertSame('Novo nome', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$event->id]), 'O resto do pedido grava');
        $this->assertFalse($this->meta('event_meta', $event->id, FestivityPublication::REGISTRATION), 'O vínculo não vem da requisição');
    }

    function testTheRequestDoesNotWriteTheVersionNorTheLinkOfTheRegistration()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$this->registrationId], [
            $this->festivityName => 'Novo nome',
            FestivityPublication::APPROVED => ['evaluatedAt' => '2099-01-01 00:00:00', 'fields' => ['name' => 'Forjado']],
            FestivityPublication::EVENT => '1',
        ]), false);

        $this->assertSame('Novo nome', $this->meta('registration_meta', $this->registrationId, $this->festivityName), 'O resto do pedido grava');
        $this->assertFalse($this->meta('registration_meta', $this->registrationId, FestivityPublication::APPROVED), 'Sem a versão');
        $this->assertFalse($this->meta('registration_meta', $this->registrationId, FestivityPublication::EVENT), 'Sem o vínculo');
    }

    // Aprovada sem ninguém logado, como num job, e fora do subsite do programa, o evento sai igual.
    function testTheEventIsTheSameWithoutAUserAndOutsideTheSubsite()
    {
        $subsite = $this->createProgramSubsite($this->registration()->owner->id);
        $this->putInSubsite('opportunity', $this->app->config[FestivityOpportunity::CONFIG_KEY], $subsite);
        $this->putInSubsite('opportunity', $this->masters, $subsite);
        $this->logout();

        $this->approveWithoutEvaluation();
        $event = $this->event();

        $this->assertNull($this->app->getCurrentSubsiteId(), 'Aprovada no site principal');
        $this->assertSame($subsite, $event?->subsite?->id, 'O evento fica no subsite do programa');
    }

    function testTheEventStaysInTheProgramSubsiteWhenAnotherIsCurrent()
    {
        $subsite = $this->createProgramSubsite($this->registration()->owner->id);
        $this->putInSubsite('opportunity', $this->app->config[FestivityOpportunity::CONFIG_KEY], $subsite);
        $this->putInSubsite('opportunity', $this->masters, $subsite);
        $this->app->conn->executeStatement("INSERT INTO subsite (id, name, create_timestamp, status, agent_id, url, namespace) VALUES (901, 'Outro', now(), 1, ?, 'outro.test', 'BaseV2')", [$this->registration()->owner->id]);
        $current = new \ReflectionProperty($this->app, 'subsite');
        $current->setValue($this->app, $this->app->repo('Subsite')->find(901));

        try {
            $this->approve();
        } finally {
            $current->setValue($this->app, null);
        }

        $event = $this->event();
        $this->assertSame($subsite, $event?->subsite?->id, 'O evento fica no subsite do programa');
        $this->assertSame(Event::STATUS_ENABLED, $event->status);
        $this->assertNotNull($this->sealRelationOf($event), 'Com o selo');
    }

    function testTheFinalPhaseCopyDoesNotPublishAnotherEvent()
    {
        $this->approve();
        $this->runJobs();
        $copy = (int) $this->app->conn->fetchOne('SELECT id FROM registration WHERE number = (SELECT number FROM registration WHERE id = ?) AND id <> ?', [$this->registrationId, $this->registrationId]);
        $this->assertGreaterThan(0, $copy, 'A cópia na fase final existe');

        $this->app->disableAccessControl();
        try {
            $this->app->repo('Registration')->find($copy)->setStatusToApproved();
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame(1, $this->linkedEvents(), 'Só o evento da fase de cadastro');
        $this->assertFalse($this->meta('registration_meta', $copy, FestivityPublication::EVENT), 'A cópia não aponta evento');
        $this->assertFalse($this->meta('registration_meta', $copy, FestivityPublication::APPROVED), 'Nem guarda versão');
        $this->assertFalse($this->log->hasErrorThatContains("inscrição {$copy}"), 'A cópia não passa pela montagem');
    }

    function testTheApprovalClosesTheReopenedFields()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $this->assertNotEmpty((array) $this->registration()->editableFields, 'O documento reabriu');
        $this->fill($this->document, '123');
        $this->resendAs($this->registration()->owner->user);

        $this->approve();

        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $this->assertEmpty((array) $this->registration()->editableFields, 'Aprovada, nada fica reaberto');
    }

    function testAFailureIsLoggedAndTheApprovalStays()
    {
        $armed = true;
        $this->app->hook('entity(Event).save:before', function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('falha simulada');
            }
        });

        try {
            $this->approve();
        } finally {
            $armed = false;
        }

        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status, 'A inscrição fica aprovada');
        $this->assertTrue($this->app->isAccessControlEnabled(), 'O controle de acesso volta');
        $this->assertTrue($this->log->hasErrorThatContains("inscrição {$this->registrationId}"), 'A falha vai ao log');

        // Aprovar de novo monta o evento.
        $this->approveWithoutEvaluation();
        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status, 'A nova aprovação publica');
    }

    function testWithoutTheNameNoEventIsBuilt()
    {
        $this->fill($this->festivityName, '  ');

        $this->approve();

        $this->assertNull($this->event(), 'Sem evento');
        $this->assertTrue($this->log->hasErrorThatContains("inscrição {$this->registrationId}"), 'O motivo vai ao log');
    }
}
