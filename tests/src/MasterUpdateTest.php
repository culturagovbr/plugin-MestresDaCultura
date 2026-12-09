<?php

namespace Tests\MDC;

use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\User;
use MDC\Services\ApprovedChange;
use MDC\Services\ApprovedUpdate;
use MDC\Services\FixedOpportunity;
use MDC\Services\Moderation;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A atualização do cadastro aprovado da mestra, como a do festejo: abre só as respostas liberadas para a comissão,
 * sem os campos do perfil, dentro da janela da gestão, e volta à moderação no reenvio.
 */
class MasterUpdateTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use RunsDbUpdate;
    use RunsJobs;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private string $biography;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();
        $opportunity = $this->createModeratedRegistration();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $opportunity->id;

        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $this->app->config[ProgramSeal::CONFIG_KEY] = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance()->id;

        $opportunity = $this->registration()->opportunity;
        $field = new RegistrationFieldConfiguration;
        $field->owner = $opportunity;
        $field->step = $opportunity->registrationSteps[0];
        $field->title = 'Mini-biografia';
        $field->fieldType = 'agent-owner-field';
        $field->config = ['entityField' => 'longDescription'];
        $this->app->disableAccessControl();

        try {
            $field->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $this->biography = $field->fieldName;
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->document => 'true', $this->name => 'true', $this->biography => 'true']),
            'id' => $opportunity->id,
        ]);

        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
    }

    /** @return string[] os modelos dos e-mails agendados para a inscrição */
    private function queuedTemplates(): array
    {
        $metadata = $this->app->conn->fetchFirstColumn('SELECT metadata::text FROM job WHERE name = :name AND metadata::text LIKE :id', [
            'name' => \MailNotification\JobTypes\SendMailNotification::SLUG,
            'id' => '%"registrationId":' . $this->registrationId . '%',
        ]);

        return array_map(fn ($row) => json_decode($row, true)['template'] ?? '', $metadata);
    }

    function testTheUpdateMailsAreRendered()
    {
        $params = ['userName' => 'Ana', 'valuerName' => 'Bia', 'registrationNumber' => 'on-1', 'registrationLink' => 'https://x.test', 'evaluationLink' => 'https://x.test', 'campos' => [['titulo' => 'Nome', 'motivo' => 'Não comprova.']]];

        foreach ([Moderation::MAIL_UPDATE_RECEIVED, Moderation::MAIL_UPDATE_TO_REVIEW, Moderation::MAIL_UPDATE_APPROVED, Moderation::MAIL_UPDATE_REFUSED] as $template) {
            $message = $this->app->renderMailerTemplate($template, $params);
            $this->assertStringContainsString('alteração', mb_strtolower($message['title']), $template);
            $this->assertStringContainsString('Olá', $message['body'], $template);
        }

        $this->assertStringContainsString('Nome</strong>: Não comprova.', $this->app->renderMailerTemplate(Moderation::MAIL_UPDATE_REFUSED, $params)['body']);
    }

    private function openAs(User $user): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'openApprovedUpdate', payload: ['id' => $this->registrationId]), false);

        return $this->app->response->getStatusCode();
    }

    function testTheApprovedMasterOpensOnlyTheReleasedAnswers()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(ApprovedUpdate::AVAILABLE, $this->noticeFor($owner)['update']['situation'] ?? null, 'A ficha oferece a atualização');

        $this->assertSame(200, $this->openAs($owner));

        $this->assertEqualsCanonicalizing([$this->document, $this->name], (array) $this->registration()->editableFields, 'Sem o campo do perfil');
        $this->assertSame(ApprovedUpdate::OPEN, ApprovedUpdate::situationOf($this->registration()));
    }

    function testOpeningSendingAndApprovingRecordTheMarkOfTheUpdate()
    {
        $owner = $this->registration()->owner->user;
        $mark = fn () => json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, 'mdcAlteracao']), true);
        $this->assertNull($mark(), 'O primeiro cadastro aprovado não tem marca');

        $this->assertSame(200, $this->openAs($owner));
        $this->assertSame('aberta', $mark()['situacao'] ?? null);

        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
        $this->assertSame('enviada', $mark()['situacao'] ?? null);
        $this->assertTrue(ApprovedChange::isChange([$this->registrationId])[$this->registrationId], 'A moderação vê a alteração');
        $row = ['status' => 10, 'editableFields' => [$this->name], 'editSentTimestamp' => '2026-12-09'];
        $this->assertSame('Aprovado', \MDC\Services\RegistrationsTable::label($row));
        $this->assertSame('Em análise', \MDC\Services\RegistrationsTable::changeLabel($mark(), $row));
        $this->assertContains(Moderation::MAIL_UPDATE_RECEIVED, $this->queuedTemplates(), 'O dono recebe "alteração recebida"');

        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, \MDC\Services\ApprovedVersion::MASTER]
        );
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->assertSame('aprovada', $mark()['situacao'] ?? null);
        $this->assertSame(sprintf('Aprovada em %s', date('d/m/Y')), \MDC\Services\RegistrationsTable::changeLabel($mark(), []));
        $this->assertContains(Moderation::MAIL_UPDATE_APPROVED, $this->queuedTemplates());
        $this->assertCount(1, array_keys($this->queuedTemplates(), Moderation::MAIL_APPROVED), 'Sem "você agora faz parte da Rede" de novo');
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($this->registration()));
        $steps = array_column(Moderation::history($this->registration()), 'step');
        $this->assertSame([Moderation::STEP_UPDATED, Moderation::STEP_UPDATE_APPROVED], array_slice($steps, -2), 'O histórico diz "alteração aprovada"');
    }

    function testTheDbUpdateClosesTheUpdatesOpenedBeforeTheMark()
    {
        $this->app->conn->executeStatement("UPDATE registration SET editable_fields = :fields WHERE id = :id", ['fields' => json_encode([$this->name]), 'id' => $this->registrationId]);

        $this->runUpdate('mdc: fecha as alterações abertas antes da marca da alteração', $this->registration()->opportunity);

        $this->assertEmpty((array) $this->registration()->editableFields);
    }

    private function discardAs(User $user): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'discardApprovedUpdate', payload: ['id' => $this->registrationId]), false);

        return $this->app->response->getStatusCode();
    }

    // Antes de enviar, o dono descarta a alteração e o cadastro volta como foi aprovado; enviada, não descarta.
    function testTheOwnerDiscardsTheOpenUpdateBeforeSending()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(404, $this->discardAs($this->userDirector->createUser()), 'Só o dono');

        $this->assertSame(200, $this->discardAs($owner));

        $this->app->em->clear();
        $this->assertSame('Celina', $this->registration()->{$this->name});
        $this->assertEmpty((array) $this->registration()->editableFields);
        $this->assertSame(ApprovedUpdate::MARK_DISCARDED, ApprovedUpdate::markOf($this->registrationId)['situacao'] ?? null);
        $steps = array_column((array) json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, Moderation::HISTORY]), true), 'step');
        $this->assertSame(Moderation::STEP_UPDATE_DISCARDED, end($steps));

        $this->assertSame(200, $this->openAs($owner));
        $this->assertSame(200, $this->resendAs($owner));
        $this->assertSame(409, $this->discardAs($owner), 'Enviada, fica com a moderação');
    }

    function testTheDbUpdateDiscardsTheUpdatesWithoutTheKeptApproval()
    {
        $this->assertSame(200, $this->openAs($this->registration()->owner->user));
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, \MDC\Services\ApprovedUpdateCopy::META]);

        $this->runUpdate('mdc: descarta as alterações em andamento sem a guarda do cadastro aprovado', $this->registration()->opportunity);

        $this->app->em->clear();
        $this->assertEmpty((array) $this->registration()->editableFields);
        $this->assertSame(ApprovedUpdate::MARK_DISCARDED, ApprovedUpdate::markOf($this->registrationId)['situacao'] ?? null);
    }

    function testTheResentUpdateGoesBackToTheModeratorAndTheApprovalClosesIt()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');

        $this->assertSame(200, $this->resendAs($owner));
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM registration_evaluation WHERE id = ?', [$this->evaluationId]), 'O parecer volta à moderadora');
        $this->assertSame(ApprovedUpdate::SENT, ApprovedUpdate::situationOf($this->registration()));

        // A versão guardada fica mais velha que o parecer novo, como na aprovação de dias depois.
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, \MDC\Services\ApprovedVersion::MASTER]
        );
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->assertEmpty((array) $this->registration()->editableFields, 'Aprovada, os campos fecham');
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($this->registration()));
    }

    function testTheManagementClosesTheMastersUpdate()
    {
        $this->configureUpdate([ApprovedUpdate::OPEN_KEY => '0']);

        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
    }

    function testTheMastersUpdateFollowsThePeriodOfTheManagement()
    {
        $this->configureUpdate([ApprovedUpdate::FROM_KEY => '2099-03-01 08:00', ApprovedUpdate::UNTIL_KEY => null]);
        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()), 'Antes do início');

        $this->configureUpdate([ApprovedUpdate::FROM_KEY => '2020-01-01 00:00', ApprovedUpdate::UNTIL_KEY => '2021-06-30 18:00']);
        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()), 'Depois do fim');

        $this->configureUpdate([ApprovedUpdate::UNTIL_KEY => '2099-12-31 23:59']);
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($this->registration()), 'Dentro do período');
        $this->assertSame(200, $this->openAs($this->registration()->owner->user));
    }

    function testAnOpenMastersUpdateGoesOnAfterTheClosing()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->configureUpdate([ApprovedUpdate::OPEN_KEY => '0']);

        $this->assertSame(ApprovedUpdate::OPEN, ApprovedUpdate::situationOf($this->registration()));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
    }

    function testTheProfileFieldIsNotWrittenDuringTheUpdate()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $agent = $this->registration()->owner;
        $before = $agent->longDescription;

        $this->patchAs($owner, [$this->biography => 'Biografia sem moderação', $this->name => 'Celina de Oxum']);

        $this->app->em->clear();
        $this->assertSame($before, $this->app->repo('Agent')->find($agent->id)->longDescription, 'O perfil não muda');
        $this->assertNull($this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, $this->biography]) ?: null, 'A resposta do perfil não é gravada');
        $this->assertSame('Celina de Oxum', $this->registration()->{$this->name}, 'O campo liberado é gravado');
    }

    // Apaga a versão guardada da mestra aprovada.
    private function forgetTheVersion(): void
    {
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, \MDC\Services\ApprovedVersion::MASTER]);
        ApprovedUpdate::forget($this->registrationId);
        $this->app->em->clear();
    }

    function testAnApprovedMasterWithoutTheVersionDoesNotOpenTheUpdate()
    {
        $this->forgetTheVersion();

        $this->assertNull(ApprovedUpdate::situationOf($this->registration()));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
    }

    function testTheDbUpdateStoresTheVersionOfTheMastersAlreadyApproved()
    {
        $this->forgetTheVersion();
        $opportunity = $this->registration()->opportunity;
        $opportunity->unregisterRegistrationMetadata();

        $this->runUpdate('mdc: guarda a versão aprovada das mestras já aprovadas', $opportunity);

        $version = \MDC\Services\ApprovedVersion::read($this->registrationId, \MDC\Services\ApprovedVersion::MASTER);
        $this->assertSame('Celina', $version['answers'][$this->name] ?? null);
        $this->assertNotNull($version['evaluatedAt'] ?? null);
        $this->assertNull($version['updatedAt'] ?? null);
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($this->registration()));
    }

    function testTheDbUpdateThatClosesLeftoverFieldsKeepsAnOpenUpdate()
    {
        $this->assertSame(200, $this->openAs($this->registration()->owner->user));

        $this->runUpdate('mdc: fecha os campos reabertos que ficaram nos cadastros aprovados das mestras', $this->registration()->opportunity);

        $this->assertSame(ApprovedUpdate::OPEN, ApprovedUpdate::situationOf($this->registration()));
    }

    function testAQuestionAddedAfterTheApprovalDoesNotBlockTheUpdate()
    {
        $opportunity = $this->registration()->opportunity;
        $question = new RegistrationFieldConfiguration;
        $question->owner = $opportunity;
        $question->step = $opportunity->registrationSteps[0];
        $question->title = 'Pergunta nova';
        $question->fieldType = 'text';
        $question->required = true;
        $this->app->disableAccessControl();

        try {
            $question->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');

        $this->assertSame(200, $this->resendAs($owner), 'Só os campos abertos contam no envio');
        $this->assertSame(ApprovedUpdate::SENT, ApprovedUpdate::situationOf($this->registration()));
    }

    /** @return array<string, string> os dados públicos copiados no perfil da mestra */
    private function publicData(): array
    {
        return $this->app->conn->fetchAllKeyValue(
            "SELECT key, value FROM agent_meta WHERE object_id = :agent AND key LIKE 'mdc%' ORDER BY key",
            ['agent' => $this->registration()->owner->id]
        );
    }

    // O "não ok" reprova a alteração inteira: o cadastro segue aprovado como estava e a marca guarda os motivos.
    function testARefusedUpdateKeepsTheApprovedMasterAsItWas()
    {
        $owner = $this->registration()->owner->user;
        $public = $this->publicData();
        $version = \MDC\Services\ApprovedVersion::read($this->registrationId, \MDC\Services\ApprovedVersion::MASTER);
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));

        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);

        $this->app->em->clear();
        $registration = $this->registration();
        $this->assertSame(\MapasCulturais\Entities\Registration::STATUS_APPROVED, $registration->status);
        $this->assertSame('Celina', $registration->{$this->name}, 'A resposta volta à aprovada');
        $this->assertEmpty($registration->editableFields, 'A edição fecha');
        $this->assertSame($version, \MDC\Services\ApprovedVersion::read($this->registrationId, \MDC\Services\ApprovedVersion::MASTER), 'A versão aprovada não muda');
        $this->assertNotNull((new ProgramSeal)->relationOf($registration), 'Segue com o selo da Rede');
        $this->assertSame($public, $this->publicData(), 'Os dados públicos ficam');

        $mark = ApprovedUpdate::markOf($this->registrationId);
        $this->assertSame(ApprovedUpdate::MARK_REFUSED, $mark['situacao'] ?? null);
        $this->assertEquals([['campo' => $this->name, 'titulo' => 'Nome artístico', 'motivo' => 'Não comprova.']], $mark['motivos'] ?? null);
        $this->assertContains(Moderation::MAIL_UPDATE_REFUSED, $this->queuedTemplates(), 'O dono recebe os motivos');
        $this->assertCount(1, array_keys($this->queuedTemplates(), Moderation::MAIL_APPROVED), 'Sem e-mail de aprovação');
        $steps = array_column((array) json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, \MDC\Services\Moderation::HISTORY]), true), 'step');
        $this->assertSame(['updated', 'updateRefused'], array_slice($steps, -2), 'Sem passo de aprovação');

        $this->assertSame(200, $this->openAs($owner));
        $this->assertSame($mark['motivos'], ApprovedUpdate::markOf($this->registrationId)['tentativaAnterior']['motivos'] ?? null, 'A nova tentativa sabe onde falhou');
        $this->assertSame(200, $this->resendAs($owner));
        $evaluation = $this->app->conn->fetchAssociative('SELECT status, evaluation_data FROM registration_evaluation WHERE id = ?', [$this->evaluationId]);
        $this->assertSame(0, (int) $evaluation['status'], 'O parecer volta a rascunho');
        $this->assertSame([], (array) json_decode((string) $evaluation['evaluation_data'], true), 'Sem as marcações anteriores');
    }

    function testAnApprovedUpdateRecordsItsDateForTheMasterAndTheCertificate()
    {
        $owner = $this->registration()->owner->user;
        $this->assertNull($this->noticeFor($owner)['updatedAt'] ?? null, 'Na primeira aprovação, sem data');

        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, \MDC\Services\ApprovedVersion::MASTER]
        );
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);

        $evaluatedAt = \MDC\Services\ApprovedVersion::read($this->registrationId, \MDC\Services\ApprovedVersion::MASTER)['evaluatedAt'] ?? '';
        $date = date('d/m/Y', strtotime($evaluatedAt));
        $this->assertNotSame('01/12/2025', $date, 'A data do parecer novo, não a da versão anterior');
        $this->assertSame($date, $this->noticeFor($owner)['updatedAt'] ?? null);
        $this->assertStringContainsString("Última atualização em {$date}.", (new ProgramSeal)->relationOf($this->registration())->getCertificateText());
    }

    function testAMasterRefusedTwiceInTheUpdateLosesTheSealWhenInvalidated()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);

        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina das Águas');
        $this->assertSame(200, $this->resendAs($owner));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $this->assertNotNull((new ProgramSeal)->relationOf($this->registration()), 'Recusada de novo, segue na Rede');

        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->setStatusToInvalid();
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertNull((new ProgramSeal)->relationOf($this->registration()), 'Invalidada, sai da Rede');
    }

    function testTheSituationReadInTheRequestFollowsTheOpeningAndTheResend()
    {
        $registration = $this->registration();
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($registration));

        $this->assertTrue(ApprovedUpdate::open($registration));
        $this->assertSame(ApprovedUpdate::OPEN, ApprovedUpdate::situationOf($registration), 'Aberta na mesma requisição');

        $this->app->disableAccessControl();

        try {
            $registration->sendEditableFields();
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame(ApprovedUpdate::SENT, ApprovedUpdate::situationOf($registration), 'Reenviada pelo core na mesma requisição');
    }

    // Como a gestão, sem verificação de permissão.
    private function asManagement(callable $change): void
    {
        $this->app->disableAccessControl();

        try {
            $change($this->registration());
        } finally {
            $this->app->enableAccessControl();
        }
    }

    function testTheManagementPuttingAnApprovedMasterBackToPendingTakesHerOffTheNetwork()
    {
        $this->asManagement(fn ($registration) => $registration->setStatusToSent());

        $this->assertNull((new ProgramSeal)->relationOf($this->registration()), 'Pendente à mão, sai da Rede');
        $this->assertSame([], $this->publicData(), 'Sem os dados públicos');
    }

    function testDeletingAMasterWithARefusedUpdateTakesHerOffTheNetwork()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $agent = $this->registration()->owner->id;
        $this->assertNotNull((new ProgramSeal)->relationOf($this->registration()), 'Reprovada a alteração, segue na Rede');

        $this->asManagement(fn ($registration) => $registration->delete(true));

        $this->app->em->clear();
        $this->assertNull((new ProgramSeal)->relationOfAgent($this->app->repo('Agent')->find($agent)), 'Excluída, sai da Rede');
    }

    function testTheMasterFichaNamesThePersonData()
    {
        $body = $this->singlePageFor($this->registration()->owner->user);

        $this->assertStringContainsString('<strong> CPF: </strong>', $body);
        $this->assertStringContainsString('<strong> Data de nascimento: </strong>', $body);
        $this->assertStringContainsString('<strong> Raça/Cor: </strong>', $body);
        $this->assertStringNotContainsString('<strong> CPF ou CNPJ: </strong>', $body);
    }

    function testTheModeratorSeesTheChangeOfTheMasterAboveTheForm()
    {
        $owner = $this->registration()->owner->user;
        $this->assertStringNotContainsString('mdc-approved-change', $this->banner(), 'Sem atualização, sem faixa');

        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));

        $banner = $this->banner();
        $this->assertStringContainsString('Alteração de cadastro', $banner);
        $this->assertStringContainsString('Campos alterados: Nome artístico', $banner);
    }

    // Na atualização, o "não ok" só vai nos campos que a mestra grava nela: o do perfil é recusado.
    function testTheUpdateNotOkOnAProfileFieldIsRefused()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(200, $this->openAs($owner));
        $this->fill($this->name, 'Celina de Oxum');
        $this->assertSame(200, $this->resendAs($owner));

        $this->assertSame(400, $this->evaluateAs('saveEvaluation', ['status' => 'evaluated'], $this->evaluationItem($this->biography, 'Mini-biografia', 'invalid')));
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus(), 'O parecer segue em rascunho');
        $this->assertSame(200, $this->evaluateAs('saveEvaluation', ['status' => 'evaluated'], $this->evaluationItem($this->name, 'Nome artístico', 'invalid')), 'O campo liberado vai');
        $this->assertSame(RegistrationEvaluation::STATUS_EVALUATED, $this->evaluationStatus());
    }
}
