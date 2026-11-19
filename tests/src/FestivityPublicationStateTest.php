<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Event;
use MDC\Services\FestivityPublication;
use MDC\Services\Moderation;
use MDC\Services\ProgramMails;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A situação da publicação do festejo, gravada na inscrição: "publicada" só quando todos os passos concluem; na falha,
 * o passo e um texto fixo, com a mensagem do erro só no log.
 */
class FestivityPublicationStateTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
    }

    // Arma uma falha no gancho dado enquanto `$step` roda.
    private function failingOn(string $hook, callable $step): void
    {
        $armed = true;
        $this->app->hook($hook, function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('falha simulada com CNPJ 12.345.678/0001-90');
            }
        });

        try {
            $step();
        } finally {
            $armed = false;
        }
    }

    function testAConcludedPublicationIsMarkedPublished()
    {
        $this->approve();

        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status);
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);
    }

    function testAFailureKeepsTheStepAndAFixedTextWithTheErrorOnlyInTheLog()
    {
        $this->failingOn('entity(Event).save:before', fn () => $this->approve());

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['falhou', 'evento'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
        $this->assertStringNotContainsString('CNPJ', json_encode($state, JSON_UNESCAPED_UNICODE), 'A mensagem crua não vai para a situação');
        $this->assertSame('O evento do festejo não foi gravado ou não ficou no ar.', FestivityPublication::stepText($state['passo']), 'Texto fixo do passo');
        $this->assertTrue($this->log->hasErrorThatContains('falha simulada'), 'A mensagem crua vai ao log');

        $this->approveWithoutEvaluation();
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null, 'Concluída, deixa de ser falha');
    }

    function testAnInvalidNameIsAFailureOfItsStep()
    {
        $this->fill($this->festivityName, '  ');

        $this->approve();

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertNull($this->event());
        $this->assertSame(['falhou', 'nome'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testAFailedPublicationStillClosesTheReopenedFields()
    {
        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->about]), $this->registrationId]);
        $this->fill($this->festivityName, '  ');

        $this->approve();

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertEmpty((array) $this->registration()->editableFields, 'Aprovada, nada fica reaberto');
        $this->assertSame(['falhou', 'nome'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testTheApprovalAndTheClosedFieldsAreStoredBeforeTheEventIsWritten()
    {
        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->about]), $this->registrationId]);
        $seen = null;
        $conn = $this->app->conn;
        $id = $this->registrationId;
        $this->app->hook('entity(Event).save:before', function () use (&$seen, $conn, $id) {
            $seen ??= $conn->fetchAssociative('SELECT status, editable_fields FROM registration WHERE id = ?', [$id]);
        });

        $this->approve();

        $this->assertSame(\MapasCulturais\Entities\Registration::STATUS_APPROVED, (int) ($seen['status'] ?? 0), 'A aprovação já está gravada');
        $this->assertSame([], json_decode((string) ($seen['editable_fields'] ?? 'null'), true), 'Os campos reabertos já estão fechados');
    }

    function testAFailedNoticeIsAFailureOfItsStep()
    {
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status, 'O festejo fica no ar');
        $this->assertSame(['falhou', 'aviso'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testAnUnexpectedStepHasAGenericText()
    {
        $this->assertSame('Erro inesperado; veja o log do servidor.', FestivityPublication::stepText('inesperado'));
    }

    private function toDraft(): void
    {
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->setStatusToDraft();
        } finally {
            $this->app->enableAccessControl();
        }
    }

    private function noticesOf(int $userId): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = ?', [$userId]);
    }

    function testOutOfApprovedTheStateLeavesWithTheFestivity()
    {
        $this->approve();
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);

        $this->toDraft();

        $this->assertSame(Event::STATUS_DRAFT, $this->event()?->status, 'A saída do ar rodou');
        $this->assertNull(FestivityPublication::stateOf($this->registrationId), 'Fora do ar, sem situação');
    }

    function testAFailureToLeaveTheAirIsAFailureOfItsStep()
    {
        $this->approve();

        $this->failingOn('entity(Event).save:before', fn () => $this->toDraft());

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['falhou', 'saida'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
        $this->assertSame('O festejo não saiu do ar.', FestivityPublication::stepText('saida'));
    }

    private function approvalMails(): int
    {
        return count($this->jobs(SendMailNotification::SLUG, '%' . ProgramMails::FESTIVITY_TEMPLATES[Moderation::MAIL_APPROVED] . '%'));
    }

    function testTheApprovalNoticeGoesOnceEvenAfterItFailed()
    {
        $owner = $this->registration()->owner->user->id;
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());
        $before = $this->noticesOf($owner);
        $this->assertSame(0, $this->approvalMails(), 'Sem o sino, sem o e-mail');

        $this->approveWithoutEvaluation();
        $this->assertSame($before + 1, $this->noticesOf($owner), 'A repetição manda o aviso que faltou');
        $this->assertSame(1, $this->approvalMails(), 'Um e-mail só');
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);

        $this->approveWithoutEvaluation();
        $this->assertSame([$before + 1, 1], [$this->noticesOf($owner), $this->approvalMails()], 'E não manda de novo');
    }

    function testAPendingNoticeSurvivesLeavingTheAir()
    {
        $owner = $this->registration()->owner->user->id;
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());

        $this->failingOn('entity(Event).save:before', fn () => $this->toDraft());
        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['saida', false], [$state['passo'] ?? null, $state['avisado'] ?? null], 'A saída falha e o aviso segue pendente');

        $this->toDraft();
        $this->assertSame(['avisado' => false], array_diff_key((array) FestivityPublication::stateOf($this->registrationId), ['em' => true]), 'Fora do ar, só a pendência do aviso');

        $before = $this->noticesOf($owner);
        $this->approveWithoutEvaluation();
        $this->assertSame($before + 1, $this->noticesOf($owner), 'O aviso que faltava sai na volta');
    }

    function testAFailureOnlyInTheFieldsOrTheNoticeDoesNotRewriteTheEvent()
    {
        $this->approve();
        $writes = 0;
        $this->app->hook('entity(Event).save:before', function () use (&$writes) {
            $writes++;
        });

        foreach (['campos', 'aviso'] as $step) {
            $this->app->conn->executeStatement(
                'UPDATE registration_meta SET value = ? WHERE object_id = ? AND key = ?',
                [json_encode(['situacao' => 'falhou', 'passo' => $step, 'avisado' => true, 'gestao' => true]), $this->registrationId, FestivityPublication::STATE]
            );
            $this->approveWithoutEvaluation();
        }

        $this->assertSame(0, $writes);
    }

    function testAFailureToLeaveTheAirDoesNotSendTheApprovalNoticeAgain()
    {
        $owner = $this->registration()->owner->user->id;
        $this->approve();
        $this->failingOn('entity(Event).save:before', fn () => $this->toDraft());
        $before = $this->noticesOf($owner);

        $this->approveWithoutEvaluation();

        $this->assertSame($before, $this->noticesOf($owner), 'Já avisado, não avisa de novo');
        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status);
    }

    function testLeavingTheAirAndComingBackDoesNotSendTheApprovalNoticeAgain()
    {
        $owner = $this->registration()->owner->user->id;
        $this->approve();
        $this->toDraft();
        $before = $this->noticesOf($owner);

        $this->approveWithoutEvaluation();

        $this->assertSame($before, $this->noticesOf($owner));
    }

    function testAPublishedFestivityIsNotWrittenAgainWithoutANewEvaluation()
    {
        $this->approve();
        $writes = 0;
        $this->app->hook('entity(Event).save:before', function () use (&$writes) {
            $writes++;
        });

        $this->approveWithoutEvaluation();

        $this->assertSame(0, $writes, 'Publicada e no ar, nada a refazer');
    }

    function testAFailedStepIsRedoneEvenWithTheFestivityOnTheAir()
    {
        $this->approve();
        $this->app->conn->executeStatement(
            'UPDATE registration_meta SET value = ? WHERE object_id = ? AND key = ?',
            [json_encode(['situacao' => 'falhou', 'passo' => 'arquivos', 'avisado' => true]), $this->registrationId, FestivityPublication::STATE]
        );
        $writes = 0;
        $this->app->hook('entity(Event).save:before', function () use (&$writes) {
            $writes++;
        });

        $this->approveWithoutEvaluation();

        $this->assertGreaterThan(0, $writes, 'Com falha, a publicação é refeita');
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);
    }

    function testTheManagementIsWarnedOnceOfAFailure()
    {
        $manager = $this->userDirector->createUser('admin');
        $before = $this->noticesOf($manager->id);

        $this->failingOn('entity(Event).save:before', fn () => $this->approve());
        $this->assertSame($before + 1, $this->noticesOf($manager->id), 'A gestão é avisada no sino');

        $this->failingOn('entity(Event).save:before', fn () => $this->approveWithoutEvaluation());
        $this->assertSame($before + 1, $this->noticesOf($manager->id), 'A mesma falha não avisa de novo');
    }

    function testFestivitiesAlreadyOnTheAirAreMarkedPublishedOnce()
    {
        $this->approve();
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, FestivityPublication::STATE]);

        $this->assertSame(1, FestivityPublication::markExistingPublications());
        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['publicada', true], [$state['situacao'] ?? null, $state['avisado'] ?? null], 'No ar e já avisada');

        $this->assertSame(0, FestivityPublication::markExistingPublications(), 'A que já tem situação fica');
    }

    function testAFailedStateIsKept()
    {
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());
        $before = FestivityPublication::stateOf($this->registrationId);

        $this->assertSame(0, FestivityPublication::markExistingPublications());
        $this->assertSame($before, FestivityPublication::stateOf($this->registrationId));
    }

    function testAnApprovedFestivityOffTheAirIsNotMarked()
    {
        $this->approve();
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, FestivityPublication::STATE]);
        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_DRAFT, $this->event()->id]);

        $this->assertSame(0, FestivityPublication::markExistingPublications());
        $this->assertNull(FestivityPublication::stateOf($this->registrationId));
    }

    function testTheStatesComeOnlyForRegistrationsWithAValidOne()
    {
        $this->approve();

        $states = FestivityPublication::statesOf([$this->registrationId, 999999]);
        $this->assertSame([$this->registrationId], array_keys($states), 'Só as que têm situação');
        $this->assertSame('publicada', $states[$this->registrationId]['situacao'] ?? null);
        $this->assertSame([], FestivityPublication::statesOf([]));

        $this->app->conn->executeStatement('UPDATE registration_meta SET value = ? WHERE object_id = ? AND key = ?', ['não é JSON', $this->registrationId, FestivityPublication::STATE]);
        $this->assertSame([], FestivityPublication::statesOf([$this->registrationId]), 'Situação ilegível fica de fora');
    }

    function testTheStateIsNotAFieldOfTheRegistration()
    {
        $this->approve();

        $this->assertNull($this->app->getRegisteredMetadataByMetakey(FestivityPublication::STATE, \MapasCulturais\Entities\Registration::class), 'Fora dos metadados: não sai pela API nem pela ficha');
        $this->assertArrayNotHasKey(FestivityPublication::STATE, (array) $this->registration()->jsonSerialize());
    }
}
