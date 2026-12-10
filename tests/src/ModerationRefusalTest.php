<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MDC\Plugin;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use MDC\Services\Moderation;
use MDC\Services\ModerationRefusal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A recusa do cadastro devolvido, pelo moderador designado ou pela gestão (POST mdc/refuseRegistration): status 3,
 * edição fechada, parecer enviado, histórico com quem recusou e o motivo, e o aviso ao dono.
 */
class ModerationRefusalTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RequestFactory;
    use RunsDbUpdate;
    use RunsJobs;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();
    }

    private function createMasters(): void
    {
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->createModeratedRegistration()->id;
    }

    private function createFestivities(): void
    {
        $this->createProgramOpportunity();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->createModeratedRegistration()->id;
    }

    // Devolvido: o documento não ok volta ao dono.
    private function returnToOwner(): void
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
    }

    // O dono reenvia a correção, e o parecer volta a rascunho.
    private function resend(): void
    {
        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->sendEditableFields();
    }

    /** A recusa pela rota do plugin, como `$user`; devolve o status da resposta. */
    private function refuseAs(User $user, string $reason = 'Não comprovou a atuação.', ?int $id = null): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'refuseRegistration', payload: ['id' => $id ?? $this->registrationId, 'reason' => $reason]), false);

        return $this->app->response->getStatusCode();
    }

    private function owner(): User
    {
        return $this->registration()->owner->user;
    }

    private function manager(): User
    {
        return $this->registration()->opportunity->owner->user;
    }

    /** @return ?array o último passo guardado do histórico, lido no banco */
    private function lastStoredStep(): ?array
    {
        $value = $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $this->registrationId, 'key' => Moderation::HISTORY]);
        $steps = json_decode((string) $value, true) ?: [];

        return $steps ? end($steps) : null;
    }

    function testTheModeratorRefusesTheReturnedRegistration()
    {
        $this->createMasters();
        $this->returnToOwner();

        $this->assertSame(200, $this->refuseAs($this->moderator, '  Não comprovou a atuação.  '));

        $registration = $this->registration();
        $this->assertSame(Registration::STATUS_NOTAPPROVED, $registration->status);
        $this->assertSame([], (array) $registration->editableFields, 'A edição fecha');
        $this->assertSame(RegistrationEvaluation::STATUS_SENT, $this->evaluationStatus(), 'O parecer segue enviado');
        $this->assertSame([], $this->jobs('SyncPhaseRegistrations'), 'Nada vai para a fase seguinte');

        $step = $this->lastStoredStep();
        $this->assertSame(Moderation::STEP_REFUSED, $step['step'] ?? null);
        $this->assertSame($this->moderator->id, $step['by'] ?? null, 'Quem recusou');
        $this->assertSame('Não comprovou a atuação.', $step['reason'] ?? null, 'Com o motivo, sem os espaços');
        $shown = Moderation::history($registration);
        $this->assertSame(['step' => Moderation::STEP_REFUSED], array_intersect_key(end($shown), ['step' => 1, 'by' => 1, 'reason' => 1]), 'O histórico mostrado não leva quem recusou nem o motivo');

        $mails = $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_REFUSED . '%');
        $this->assertCount(1, $mails, 'Um e-mail de recusa');
        $this->assertSame('Não comprovou a atuação.', json_decode($mails[0], true)['params']['motivo'] ?? null, 'Com o motivo');
        $this->assertSame(2, (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = :user', ['user' => $this->owner()->id]), 'A devolução e a recusa no sino');

        $this->assertSame(403, $this->resendAs($this->owner()), 'O dono não reenvia mais');
        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status);
    }

    function testTheResentRegistrationIsRefusedWithTheEvaluationSent()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->resend();
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus());

        $this->assertSame(200, $this->refuseAs($this->moderator));

        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status);
        $this->assertSame(RegistrationEvaluation::STATUS_SENT, $this->evaluationStatus(), 'O parecer volta a enviado');
        $this->assertSame(403, $this->evaluateAs('sendEvaluation'), 'O parecer não é enviado de novo');
        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status, 'E o status fica');
    }

    // Um envio de parecer da inscrição recusada é barrado mesmo sem passar pela rota.
    function testNoEvaluationIsSentOnARefusedRegistration()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));
        $this->app->conn->executeStatement('UPDATE registration_evaluation SET status = :draft WHERE id = :id', ['draft' => RegistrationEvaluation::STATUS_DRAFT, 'id' => $this->evaluationId]);

        $this->expectException(\MapasCulturais\Exceptions\PermissionDenied::class);
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
    }

    // O reenvio que chega depois da recusa não volta o cadastro à moderação.
    function testTheResendAfterTheRefusalDoesNotReopenTheModeration()
    {
        $this->createMasters();
        $this->returnToOwner();
        $stale = $this->registration();

        $this->assertSame(200, $this->refuseAs($this->moderator));

        $this->app->disableAccessControl();
        $stale->sendEditableFields();
        $this->app->enableAccessControl();

        $this->assertSame(Moderation::STEP_REFUSED, $this->lastStoredStep()['step'] ?? null);
        $this->assertSame(RegistrationEvaluation::STATUS_SENT, $this->evaluationStatus(), 'O parecer segue enviado');
    }

    function testTheManagementRefusesToo()
    {
        $this->createMasters();
        $this->returnToOwner();

        $this->assertSame(200, $this->refuseAs($this->manager()));
        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status);
        $this->assertSame($this->manager()->id, $this->lastStoredStep()['by'] ?? null);
    }

    function testOnlyTheModeratorOrTheManagementRefusesAReturnedRegistration()
    {
        $this->createMasters();
        $stranger = $this->userDirector->createUser();

        $this->assertSame(403, $this->refuseAs($this->moderator), 'Primeiro envio, sem devolução');

        $this->returnToOwner();
        $this->assertSame(403, $this->refuseAs($stranger), 'Quem não modera');
        $this->assertSame(403, $this->refuseAs($this->owner()), 'O dono');
        $this->assertSame(400, $this->refuseAs($this->moderator, '   '), 'Sem motivo');
        $this->assertSame(400, $this->refuseAs($this->moderator, str_repeat('a', 2001)), 'Motivo longo demais');
        $this->assertSame(404, $this->refuseAs($this->moderator, id: 0), 'Sem cadastro');
        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status, 'Nada muda');
    }

    function testTheUpdateOfAnApprovedRegistrationIsNotRefused()
    {
        $this->createMasters();
        $this->returnToOwner();
        ApprovedVersion::store($this->registrationId, ApprovedVersion::MASTER, ['answers' => []]);

        $this->assertSame(403, $this->refuseAs($this->moderator));
        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
    }

    function testTheStatusRouteDoesNotRefuseInTheProgram()
    {
        $this->createMasters();
        $this->login($this->app->repo('User')->find($this->manager()->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$this->registrationId], ['status' => Registration::STATUS_NOTAPPROVED]), false);
        $this->assertSame(403, $this->app->response->getStatusCode(), 'Nem pela edição do cadastro');

        $this->returnToOwner();
        $this->login($this->app->repo('User')->find($this->manager()->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', 'setStatusTo', [$this->registrationId], ['status' => Registration::STATUS_NOTAPPROVED]), false);

        $this->assertSame(403, $this->app->response->getStatusCode());
        $this->assertStringContainsString('recusado pela moderação', json_decode((string) $this->app->response->getBody(), true)['data'] ?? '');

        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
    }

    private function setStatusAs(User $user, int $status): array
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', 'setStatusTo', [$this->registrationId], ['status' => $status]), false);

        return [$this->app->response->getStatusCode(), json_decode((string) $this->app->response->getBody(), true)['data'] ?? null];
    }

    private function noticesOf(User $user): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = :user', ['user' => $user->id]);
    }

    private function newRegistrationOfTheOwner(): Registration
    {
        $this->app->disableAccessControl();

        try {
            $refused = $this->registration();
            $other = new Registration;
            $other->opportunity = $refused->opportunity;
            $other->owner = $refused->owner;
            $other->save(true);

            return $other;
        } finally {
            $this->app->enableAccessControl();
        }
    }

    // O cadastro novo da Mestra recusada traz o número, a data e o motivo da recusa anterior; o recusado não.
    function testTheNewRegistrationKnowsThePreviousRefusal()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator, 'Faltou o documento.'));
        $new = $this->newRegistrationOfTheOwner();

        $previous = (new ModerationRefusal)->previousOf($new);

        $this->assertSame($this->registration()->number, $previous['number'] ?? null);
        $this->assertSame('Faltou o documento.', $previous['reason'] ?? null);
        $this->assertSame(date('d/m/Y'), $previous['at'] ?? null);
        $this->assertNull((new ModerationRefusal)->previousOf($this->registration()), 'O próprio recusado não tem aviso');
    }

    // O cadastro recusado traz a data e o motivo da última recusa; sem recusa, nada.
    function testTheRefusedRegistrationKnowsItsRefusal()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertNull((new ModerationRefusal)->refusalOf($this->registration()), 'Sem recusa');

        $this->assertSame(200, $this->refuseAs($this->moderator, 'Faltou o documento.'));

        $this->assertSame(['at' => date('d/m/Y'), 'reason' => 'Faltou o documento.'], (new ModerationRefusal)->refusalOf($this->registration()));
    }

    // Sem outro cadastro da pessoa, a gestão desfaz a recusa pela lista.
    function testTheManagementUndoesTheRefusalWithoutAnotherRegistration()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));

        [$code] = $this->setStatusAs($this->manager(), Registration::STATUS_APPROVED);

        $this->assertSame(200, $code);
        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $this->assertSame(RegistrationEvaluation::STATUS_SENT, $this->evaluationStatus(), 'O parecer segue enviado');
        $this->assertContains(Moderation::STEP_UNREFUSED, array_column(Moderation::history($this->registration()), 'step'));
    }

    // Desfeita para "Em análise", a recusa volta o parecer ao moderador e fica no histórico.
    function testTheUndoneRefusalGoesBackToTheModerator()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));
        $notices = $this->noticesOf($this->moderator);

        [$code] = $this->setStatusAs($this->manager(), Registration::STATUS_SENT);

        $this->assertSame(200, $code);
        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus(), 'O parecer volta ao moderador');
        $this->assertSame($notices, $this->noticesOf($this->moderator), 'Sem o aviso de reenvio ao moderador');
        $steps = array_column(Moderation::history($this->registration()), 'step');
        $this->assertSame([Moderation::STEP_REFUSED, Moderation::STEP_UNREFUSED], array_slice($steps, -2));
    }

    private function lastNoticeOf(User $user): string
    {
        return (string) $this->app->conn->fetchOne('SELECT message FROM notification WHERE user_id = :user ORDER BY id DESC LIMIT 1', ['user' => $user->id]);
    }

    // Desfeita para Em análise, o dono é avisado de que o cadastro voltou para análise.
    function testTheOwnerIsToldWhenTheRefusalIsUndone()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));
        $notices = $this->noticesOf($this->owner());

        $this->assertSame(200, $this->setStatusAs($this->manager(), Registration::STATUS_SENT)[0]);

        $this->assertSame($notices + 1, $this->noticesOf($this->owner()));
        $this->assertStringContainsString('voltou para análise', $this->lastNoticeOf($this->owner()));
        $this->assertCount(1, $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_UNREFUSED . '%'));
    }

    // Desfeita para Rascunho, o dono edita e envia de novo, e o parecer espera o moderador.
    function testTheRefusalUndoneToDraftGoesBackToTheModeratorOnTheNewSend()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));

        $this->assertSame(200, $this->setStatusAs($this->manager(), Registration::STATUS_DRAFT)[0]);
        $this->assertStringContainsString('voltou para você', $this->lastNoticeOf($this->owner()));

        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->send();

        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus(), 'O parecer espera o moderador');
    }

    // Desfeita para Rascunho e reenviada, o histórico segue a ordem das datas, com o novo envio no fim.
    function testTheNewSendAfterTheUndoneRefusalEndsTheHistory()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));
        $this->assertSame(200, $this->setStatusAs($this->manager(), Registration::STATUS_DRAFT)[0]);

        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->send();

        $steps = array_column(Moderation::history($this->registration()), 'step');
        $this->assertSame(
            [Moderation::STEP_RETURNED, Moderation::STEP_REFUSED, Moderation::STEP_UNREFUSED, Moderation::STEP_SENT],
            array_slice($steps, -4),
            'O reenvio fica depois da recusa desfeita'
        );
        $this->assertSame(1, count(array_keys(array_column(Moderation::stored($registration->id), 'step'), Moderation::STEP_SENT)), 'O envio fica guardado');

        // Sem o envio guardado, o último envio entra pela data.
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = (SELECT jsonb_agg(step) FROM jsonb_array_elements(value::jsonb) step WHERE step ->> 'step' <> :sent)
              WHERE object_id = :id AND key = :key",
            ['sent' => Moderation::STEP_SENT, 'id' => $registration->id, 'key' => Moderation::HISTORY]
        );
        $this->app->conn->executeStatement("UPDATE registration SET sent_timestamp = sent_timestamp + interval '1 minute' WHERE id = :id", ['id' => $registration->id]);
        $this->app->em->clear();
        $this->assertSame(Moderation::STEP_SENT, array_slice(array_column(Moderation::history($this->registration()), 'step'), -1)[0] ?? null, 'O último envio no fim');
    }

    // Desfeita para Aprovado, vale o e-mail da aprovação, sem o da recusa desfeita.
    function testTheRefusalUndoneToApprovedSendsOnlyTheApproval()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));

        $this->assertSame(200, $this->setStatusAs($this->manager(), Registration::STATUS_APPROVED)[0]);

        $this->assertCount(0, $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_UNREFUSED . '%'));
        $this->assertCount(1, $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_APPROVED . '%'));
    }

    // Com outro cadastro da pessoa, a recusa não se desfaz: nem pela lista, nem por dentro.
    function testTheRefusalStaysWhenThePersonHasAnotherRegistration()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));

        $this->newRegistrationOfTheOwner();

        foreach ([Registration::STATUS_SENT, Registration::STATUS_APPROVED] as $status) {
            [$code, $message] = $this->setStatusAs($this->manager(), $status);
            $this->assertSame(403, $code, "Pela lista, para {$status}");
            $this->assertStringContainsString('já tem outro cadastro', (string) $message);
        }

        $this->app->disableAccessControl();
        try {
            $this->registration()->setStatusToSent();
            $this->fail('Por dentro, a troca é barrada');
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status);
    }

    // Nas Mestras e Mestres, o limite por pessoa e os selos por proponente do core saem da oportunidade e das fases.
    function testTheDbUpdateLeavesTheLimitAndTheSealToThePlugin()
    {
        $opportunity = $this->createProgramOpportunity();
        $ids = array_map('intval', $this->app->conn->fetchFirstColumn('SELECT id FROM opportunity WHERE id = :id OR parent_id = :id', ['id' => $opportunity->id]));
        $this->assertGreaterThan(1, count($ids), 'Com fase filha');

        foreach ($ids as $id) {
            foreach (['registrationLimitPerOwner' => '1', 'proponentSeals' => '{"default":[2]}', 'categorySeals' => '{"a":[2]}'] as $key => $value) {
                $this->app->conn->executeStatement(
                    "INSERT INTO opportunity_meta (id, object_id, key, value) VALUES (nextval('opportunity_meta_id_seq'), :id, :key, :value)
                     ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
                    ['id' => $id, 'key' => $key, 'value' => $value]
                );
            }
        }

        $this->runUpdate('mdc: nomeia o cadastro recusado e deixa com o plugin o limite e o selo das Mestras e Mestres', $opportunity);

        $left = $this->app->conn->fetchOne(
            "SELECT count(*) FROM opportunity_meta WHERE object_id IN (:ids) AND key IN ('registrationLimitPerOwner', 'proponentSeals', 'categorySeals')",
            ['ids' => $ids], ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );
        $this->assertSame(0, (int) $left);
    }

    // O dono que também controla a oportunidade não recusa o próprio cadastro.
    function testTheOwnerWithControlDoesNotRefuse()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->app->conn->executeStatement('UPDATE registration SET agent_id = :agent WHERE id = :id', ['agent' => $this->manager()->profile->id, 'id' => $this->registrationId]);

        $this->assertSame(403, $this->refuseAs($this->manager()));
    }

    function testTheRefusedMasterCanStartANewRegistration()
    {
        $this->createMasters();
        $this->returnToOwner();
        $this->assertSame(200, $this->refuseAs($this->moderator));

        $owner = $this->owner();
        $this->assertSame([], (new FixedOpportunity)->registrationsOf($owner), 'O recusado não conta');

        $registration = new Registration;
        $registration->opportunity = $this->registration()->opportunity;
        $registration->owner = $owner->profile;
        $this->assertTrue(Plugin::isTheOnlyRegistrationOfTheUser($registration));
    }

    function testTheFestivityIsRefusedWithItsOwnMail()
    {
        $this->createFestivities();
        $this->returnToOwner();

        $this->assertSame(200, $this->refuseAs($this->moderator));
        $this->assertSame(Registration::STATUS_NOTAPPROVED, $this->registration()->status);
        $this->assertCount(1, $this->jobs(SendMailNotification::SLUG, '%mdc_festejo_recusado%'));
    }
}
