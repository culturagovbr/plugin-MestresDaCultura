<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Exceptions\PermissionDenied;
use MDC\Services\FixedOpportunity;
use MDC\Services\Moderation;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A moderação de ponta a ponta, pelo envio real do parecer: "não ok" devolve o cadastro à mestra com os campos
 * recusados reabertos, e "tudo ok" aprova com o selo e o certificado.
 */
class ModerationFlowTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use RunsJobs;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();

        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->createModeratedRegistration()->id;
    }

    function testANotOkSendsTheRegistrationBackToTheMaster()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();

        $this->assertSame(Registration::STATUS_SENT, $registration->status, 'Pendente, e não inválida');
        $this->assertSame([$this->document], (array) $registration->editableFields, 'Só o campo recusado reabre');
        $this->assertSame(Moderation::NO_DEADLINE, $registration->editableUntil?->format('Y-m-d H:i:s'), 'Sem prazo');
        $this->assertNull($registration->editSentTimestamp);
        $this->assertTrue(Moderation::isPending($registration));

        $this->assertSame([], $this->jobs('SyncPhaseRegistrations'), 'O status não muda de fato: nada a copiar para a fase seguinte');
        $returned = $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_RETURNED . '%');
        $this->assertCount(1, $returned, 'Um e-mail de pendência');
        $this->assertSame([['name' => $this->document, 'label' => 'Documento', 'obs' => 'Não comprova.']], json_decode($returned[0], true)['params']['campos'] ?? null, 'Com o campo e o motivo');
        $this->assertSame(1, (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = :user', ['user' => $registration->owner->user->id]), 'E o aviso no sino da dona');
    }

    function testASecondNotOkAfterAResendReopensTheCorrection()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);

        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->sendEditableFields();
        $this->assertNotNull($this->registration()->editSentTimestamp, 'A mestra reenviou');
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM registration_evaluation WHERE id = ?', [$this->evaluationId]), 'O parecer volta à moderadora');

        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();
        $this->assertNull($registration->editSentTimestamp, 'A correção reabre');
        $this->assertTrue(Moderation::isPending($registration), 'E a mestra pode reenviar de novo');
    }

    // O histórico guarda cada passo da moderação, na ordem.
    function testTheHistoryKeepsEachReturnAndResend()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->sendEditableFields();
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->sendEditableFields();
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);

        $steps = array_column(Moderation::history($this->registration()), 'step');
        $this->assertSame(['sent', 'returned', 'resent', 'returned', 'resent', 'approved'], $steps, 'Cada passo, na ordem');
        $this->assertSame(1, Moderation::history($this->registration())[1]['fields'], 'Com os campos reabertos');
    }

    // Nas inscrições já moderadas, o db-update começa o histórico pelo reenvio e pela aprovação.
    function testTheUpdateStartsTheHistoryOfTheModeratedRegistrations()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();
        $this->login($registration->owner->user);
        $registration->sendEditableFields();
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE key = :key', ['key' => Moderation::HISTORY]);

        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';
        $updates['mdc: grava o histórico da moderação das inscrições já moderadas']();

        $steps = array_column(Moderation::history($this->registration()), 'step');
        $this->assertSame(['sent', 'resent', 'approved'], $steps);
    }

    // Só o documento na lista da comissão.
    private function releaseOnlyTheDocument(): void
    {
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->document => 'true']),
            'id' => $this->registration()->opportunity->id,
        ]);
    }

    // O primeiro "não ok" só num campo fora da lista da comissão devolve esse campo.
    function testANotOkOnAFieldOutsideTheCommitteeListGoesBack()
    {
        $this->releaseOnlyTheDocument();
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $registration = $this->registration();

        $this->assertSame([$this->name], (array) $registration->editableFields);
        $this->assertTrue(Moderation::isPending($registration));
    }

    // Depois de um reenvio, o "não ok" só no campo fora da lista também reabre a correção.
    function testANotOkOutsideTheCommitteeListAfterAResendGoesBack()
    {
        $this->releaseOnlyTheDocument();
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $this->fill($this->document, '123');
        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));

        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $registration = $this->registration();

        $this->assertSame([$this->name], (array) $registration->editableFields, 'O campo fora da lista reabre');
        $this->assertNull($registration->editSentTimestamp, 'A correção reabre');
        $this->assertTrue(Moderation::isPending($registration), 'E a mestra pode reenviar de novo');
    }

    // O "não ok" num campo que saiu do formulário é recusado ao concluir e ao enviar, o do pedido e o gravado.
    function testANotOkTheOwnerCannotFixIsRefused()
    {
        $ok = $this->evaluationItem($this->document, 'Documento', 'valid');
        $blocked = $ok + $this->evaluationItem('field_999999', 'Campo removido', 'invalid');
        $this->assertSame(400, $this->evaluateAs('saveEvaluation', ['status' => 'evaluated'], $blocked), 'Concluir');
        $this->assertStringContainsString('Campo removido', (string) $this->app->response->getBody());

        $this->assertSame(200, $this->evaluateAs('saveEvaluation', [], $ok), 'O rascunho ok grava');
        $this->assertSame(400, $this->evaluateAs('sendEvaluation', [], ['uid' => $this->moderator->id, 'data' => $blocked]), 'Enviar o da tela, com o rascunho ok gravado');

        $this->assertSame(200, $this->evaluateAs('saveEvaluation', [], $blocked), 'O rascunho bloqueado grava');
        $this->assertSame(400, $this->evaluateAs('sendEvaluation'), 'Enviar o gravado');
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus(), 'O parecer não sai');
        $this->assertFalse(Moderation::isPending($this->registration()));
    }

    // Por fora das rotas, como no envio em lote, o parecer bloqueado também não sai.
    function testTheEntityDoesNotSendANotOkTheOwnerCannotFix()
    {
        $this->expectException(PermissionDenied::class);
        $this->moderate([$this->document => 'valid', 'field_999999' => 'invalid']);
    }

    // O selo sai antes do e-mail, que leva o link do certificado.
    function testAllOkApprovesWithTheCertificateLink()
    {
        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $registration = $this->registration();

        $this->assertSame(Registration::STATUS_APPROVED, $registration->status);
        $relation = $this->app->repo('AgentSealRelation')->findOneBy(['seal' => $seal, 'owner' => $registration->owner]);
        $this->assertNotNull($relation, 'A mestra ganha o selo');

        $approved = $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_APPROVED . '%');
        $this->assertCount(1, $approved);
        $this->assertSame($relation->singleUrl, json_decode($approved[0], true)['params']['certificateLink'] ?? null, 'O e-mail leva o certificado');
    }

    // Aprovada, a dona vê na ficha o aviso com o certificado.
    function testTheApprovedOwnerSeesTheCertificateNotice()
    {
        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $registration = $this->registration();
        $relation = $this->app->repo('AgentSealRelation')->findOneBy(['seal' => $seal, 'owner' => $registration->owner]);

        $notice = $this->noticeFor($registration->owner->user);
        $this->assertSame('approved', $notice['status'] ?? null);
        $this->assertSame($relation->singleUrl, $notice['certificateUrl'] ?? null);
        $this->assertFalse($notice['festivity'] ?? null);

        $manager = $this->noticeFor($this->userDirector->createUser('saasSuperAdmin'));
        $this->assertSame(['approved', true, $relation->singleUrl], [$manager['status'] ?? null, $manager['manager'] ?? null, $manager['certificateUrl'] ?? null], 'A gestão vê o certificado');
    }

    // A aprovação chega à fase final (Approval::allowFinalPhaseSync), e a inscrição copiada não manda outro e-mail.
    function testTheApprovalReachesTheFinalPhaseWithASingleMail()
    {
        // Conta os e-mails de aprovação ao rodar o job, pela inscrição de cada um.
        $mails = [];
        $this->app->hook('job(' . SendMailNotification::SLUG . ').execute:before', function () use (&$mails) {
            if ($this->template === Moderation::MAIL_APPROVED) {
                $mails[$this->registrationId] = true;
            }
        });

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->runJobs();
        $registration = $this->registration();

        $copies = (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration WHERE number = :number AND opportunity_id = :last', ['number' => $registration->number, 'last' => $registration->opportunity->lastPhase->id]);
        $this->assertSame(1, $copies, 'A inscrição chega à fase final');
        $this->assertSame([$registration->id], array_keys($mails), 'Um e-mail de aprovação só, o da fase de cadastro');
    }

    // A cópia entre fases de outro edital roda com o controle de acesso ligado; a do programa o desliga até o fim do job.
    function testOnlyTheProgramSyncRunsWithoutAccessControl()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);
        $other = $this->opportunityBuilder
            ->reset(owner: $manager->profile, owner_entity: $manager->profile)
            ->fillRequiredProperties()
            ->save()
            ->getInstance();
        $sync = function ($opportunity) {
            $job = new \stdClass;
            $job->opportunity = $opportunity;
            $this->app->applyHookBoundTo($job, 'job(' . \OpportunityPhases\Jobs\SyncPhaseRegistrations::SLUG . ').execute:before');
        };

        $sync($other);
        $this->assertTrue($this->app->isAccessControlEnabled(), 'Em outro edital, o controle de acesso segue ligado');

        $sync($this->app->repo('Opportunity')->find($this->app->config[FixedOpportunity::CONFIG_KEY]));
        $this->assertFalse($this->app->isAccessControlEnabled(), 'No programa, a cópia roda sem o controle de acesso');

        $this->app->applyHookBoundTo($this->app, 'app.executeJob:after');
        $this->assertTrue($this->app->isAccessControlEnabled(), 'Ao fim do job, o controle de acesso volta');
    }

    // Sem o selo do programa configurado, a aprovação segue e o aviso sai, sem o certificado.
    function testWithoutTheSealTheApprovalMailHasNoCertificate()
    {
        unset($this->app->config[ProgramSeal::CONFIG_KEY]);

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);

        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $approved = $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_APPROVED . '%');
        $this->assertCount(1, $approved, 'O aviso sai');
        $this->assertNull(json_decode($approved[0], true)['params']['certificateLink'] ?? null, 'Sem o link do certificado');
    }

    // A dona e a gestão veem, na ficha, o resultado de cada campo com o motivo, sem o nome de quem avaliou; o caminho
    // para corrigir é só da dona.
    function testTheNoticeGoesToTheOwnerAndTheManagementWithoutTheModeratorName()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $owner = $this->registration()->owner->user;

        $notice = $this->noticeFor($owner);
        $this->assertSame('pending', $notice['status'] ?? null);
        $this->assertSame([[$this->document, 'invalid', 'Não comprova.'], [$this->name, 'valid', '']], array_map(fn ($field) => [$field['name'], $field['result'], $field['obs']], $notice['fields']));
        $this->assertStringContainsString("/{$this->registrationId}/", $notice['editUrl']);
        $this->assertStringNotContainsString($this->moderator->profile->name, json_encode($notice, JSON_UNESCAPED_UNICODE), 'Sem o nome de quem avaliou');

        $this->assertNull($this->noticeFor($this->moderator), 'A moderadora não vê o aviso da dona');
        $this->assertFalse($notice['festivity'] ?? null, 'Com o texto das mestras');
        $this->assertFalse($notice['manager'] ?? null, 'Com o texto da dona');

        $manager = $this->noticeFor($this->userDirector->createUser('saasSuperAdmin'));
        $this->assertSame(['pending', true, $notice['fields']], [$manager['status'] ?? null, $manager['manager'] ?? null, $manager['fields'] ?? null], 'A gestão vê o mesmo resultado');
        $this->assertArrayNotHasKey('editUrl', $manager, 'Sem o caminho para corrigir');
        $this->assertNull($this->noticeFor($this->userDirector->createUser()), 'Outra conta não vê');
    }

    // O reenvio é conferido no servidor: campo reaberto vazio é recusado com o erro dele.
    function testAResendWithAnInvalidReopenedFieldIsRefused()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);

        $this->assertSame(400, $this->resendAs($this->registration()->owner->user));
        $this->assertArrayHasKey($this->document, json_decode((string) $this->app->response->getBody(), true)['data'] ?? []);
        $this->assertNull($this->registration()->editSentTimestamp, 'A correção não foi enviada');
    }

    // Só os campos reabertos contam: o nome, obrigatório, vazio e fechado, não barra a correção.
    function testAValidCorrectionIsSentDespiteAClosedFieldError()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $this->fill($this->document, '123');

        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
        $this->assertNotNull($this->registration()->editSentTimestamp);
    }

    // Quem não pode reenviar recebe a recusa do core, sem os erros do cadastro.
    function testSomeoneElseGetsTheCoreRefusalWithoutTheErrors()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);

        $this->assertNotSame(200, $this->resendAs($this->userDirector->createUser()));
        $this->assertStringNotContainsString($this->document, (string) $this->app->response->getBody());
        $this->assertNull($this->registration()->editSentTimestamp);
    }

    // Na devolução, o dono só grava o campo reaberto, também pelo PUT e pelo POST.
    function testOnlyTheReopenedFieldIsWrittenByAnyRoute()
    {
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $owner = $this->registration()->owner->user;
        $opportunity = $this->registration()->opportunity->id;

        foreach (['PUT', 'POST', 'POST index'] as $door) {
            $this->login($this->app->repo('User')->find($owner->id));
            $data = [$this->document => "Trocado {$door}", $this->name => "Nome {$door}"];
            $this->app->reset();
            $this->app->run(match ($door) {
                'PUT' => $this->requestFactory->PATCH('registration', 'single', [$this->registrationId], $data)->withMethod('PUT'),
                'POST' => $this->requestFactory->POST('registration', 'single', [$this->registrationId], $data),
                default => $this->requestFactory->POST('registration', 'index', [$this->registrationId], ['opportunityId' => $opportunity] + $data),
            }, false);

            $registration = $this->registration();
            $this->assertSame(['123', "Nome {$door}"], [$registration->getMetadata($this->document), $registration->getMetadata($this->name)], $door);
        }
    }

    // Validar a inscrição enviada não altera os campos fechados, com a correção aberta ou não.
    function testValidatingDoesNotChangeWhatIsClosed()
    {
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $owner = $this->registration()->owner->user;

        foreach (['em análise', 'devolvida'] as $situation) {
            if ($situation === 'devolvida') {
                $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
            }

            foreach (['validateEntity', 'validateProperties'] as $action) {
                $this->login($this->app->repo('User')->find($owner->id));
                $this->app->reset();
                $this->app->run($this->requestFactory->POST('registration', $action, [$this->registrationId], [$this->document => 'Trocado', 'category' => 'x']), false);
                $this->app->disableAccessControl();
                $this->app->em->flush();
                $this->app->enableAccessControl();

                $registration = $this->registration();
                $this->assertSame('123', $registration->getMetadata($this->document), "{$action}, {$situation}");
                $this->assertEmpty($registration->category, "{$action}, {$situation}");
            }
        }
    }
}
