<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityPublication;
use MDC\Services\ApprovedUpdate;
use MDC\Services\ApprovedVersion;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A atualização do festejo aprovado pelo caminho da correção: no ar com a versão aprovada até o "ok"; com o "não ok",
 * fora do ar e de volta ao dono.
 */
class FestivityUpdateTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    private const UPDATED = 'Samba de Roda atualizado';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->releaseToCommittee($this->festivityName);
        $this->approve();
    }

    // O PATCH do dono no cadastro; devolve o status da resposta.
    private function patchAs(User $user, array $data): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$this->registrationId], $data), false);

        return $this->app->response->getStatusCode();
    }

    private function answer(string $field): ?string
    {
        return $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, $field]) ?: null;
    }

    // Abre a atualização pela rota, como `$user`; devolve o status da resposta.
    private function openAs(User $user): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'openFestivityUpdate', payload: ['id' => $this->registrationId]), false);

        return $this->app->response->getStatusCode();
    }

    private function open(): void
    {
        $this->assertSame(200, $this->openAs($this->registration()->owner->user));
    }

    // O nome do festejo alterado e reenviado pelo dono.
    private function resendUpdated(): int
    {
        $this->open();
        $this->fill($this->festivityName, self::UPDATED);

        return $this->resendAs($this->registration()->owner->user);
    }

    private function evaluationStatus(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT status FROM registration_evaluation WHERE id = ?', [$this->evaluationId]);
    }

    function testTheResentUpdateKeepsTheApprovedVersionOnTheAir()
    {
        $event = $this->event()->id;

        $this->assertSame(200, $this->resendUpdated());

        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, $this->evaluationStatus(), 'O parecer volta ao moderador');
        $this->assertSame([$event, Event::STATUS_ENABLED, self::NAME], [$this->event()->id, $this->event()->status, $this->event()->name]);
    }

    function testAnApprovedUpdateChangesTheSameEvent()
    {
        $event = $this->event()->id;
        $this->assertSame(200, $this->resendUpdated());

        $this->approveAgain();

        $this->assertSame([$event, Event::STATUS_ENABLED, self::UPDATED], [$this->event()->id, $this->event()->status, $this->event()->name]);
        $this->assertEmpty((array) $this->registration()->editableFields);
    }

    function testARefusedUpdateKeepsTheApprovedFestivityOnTheAirAndGoesBackToTheOwner()
    {
        $this->assertSame(200, $this->resendUpdated());

        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);

        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
        $this->assertContains($this->name, (array) $this->registration()->editableFields);
        $this->assertSame([Event::STATUS_ENABLED, self::NAME], [$this->event()->status, $this->event()->name], 'No ar com a versão aprovada');
        $this->assertTrue($this->noticeFor($this->registration()->owner->user)['onTheAir'] ?? false, 'O aviso diz que segue no ar');

        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
        $this->approveAgain();

        $this->assertSame([Event::STATUS_ENABLED, self::UPDATED], [$this->event()->status, $this->event()->name]);
    }

    function testTheOpenUpdateSurvivesTheManagementReapplyingTheApproval()
    {
        $this->open();
        $this->fill($this->festivityName, self::UPDATED);

        $this->approveWithoutEvaluation();

        $this->assertSame(self::NAME, $this->event()->name, 'Sem parecer novo, a página não muda');
        $this->assertNotEmpty((array) $this->registration()->editableFields, 'A atualização segue aberta');
    }

    function testTheOwnerSeesTheEditScreenWithTheFestivityApproved()
    {
        $this->open();
        $this->login($this->registration()->owner->user);
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'registrationEdit', [$this->registrationId]), false);

        $this->assertSame(200, $this->app->response->getStatusCode());
    }

    function testOnlyTheOwnerOpensTheUpdate()
    {
        $this->assertSame(404, $this->openAs($this->userDirector->createUser()));
        $this->assertSame(404, $this->openAs($this->userDirector->createUser('admin')), 'A gestão não abre');

        $this->logout();
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'openFestivityUpdate', payload: ['id' => $this->registrationId]), false);
        $this->assertSame(401, $this->app->response->getStatusCode());

        $this->assertEmpty((array) $this->registration()->editableFields);
    }

    function testOpeningTwiceKeepsOneUpdateAndASentOneIsNotReopened()
    {
        $this->open();
        $fields = $this->registration()->editableFields;
        $this->assertEqualsCanonicalizing([$this->document, $this->name, $this->festivityName], $fields, 'Só o que a comissão vê');
        $this->open();
        $this->assertSame($fields, $this->registration()->editableFields);

        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user), 'Reenviada, espera a comissão');
        $this->assertSame(ApprovedUpdate::SENT, ApprovedUpdate::situationOf($this->registration()));
    }

    function testOnlyAnApprovedFestivityOnTheAirIsUpdated()
    {
        $owner = $this->registration()->owner->user;

        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_DRAFT, $this->event()->id]);
        $this->assertSame(409, $this->openAs($owner), 'Fora do ar');

        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_ENABLED, $this->event()->id]);
        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $this->registrationId]);
        $this->app->em->clear();
        $this->assertSame(409, $this->openAs($owner), 'Em análise');
    }

    function testAFailedPublicationDoesNotOfferTheUpdate()
    {
        $this->app->conn->executeStatement('UPDATE registration_meta SET value = ? WHERE object_id = ? AND key = ?', [json_encode(['situacao' => 'falhou', 'passo' => 'arquivos']), $this->registrationId, FestivityPublication::STATE]);

        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
    }

    function testAManualApprovalOfAReturnedUpdatePublishesItAndClosesTheFields()
    {
        $this->assertSame(200, $this->resendUpdated());
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, FestivityPublication::APPROVED]
        );

        $this->approveWithoutEvaluation();

        $this->assertSame([Event::STATUS_ENABLED, self::UPDATED], [$this->event()->status, $this->event()->name]);
        $this->assertEmpty((array) $this->registration()->editableFields);
    }

    function testTheFichaOffersTheUpdateToTheOwner()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame(ApprovedUpdate::AVAILABLE, $this->noticeFor($owner)['update']['situation'] ?? null);

        $this->open();
        $this->assertSame(ApprovedUpdate::OPEN, $this->noticeFor($owner)['update']['situation'] ?? null);

        $this->resendAs($owner);
        $this->assertSame(ApprovedUpdate::SENT, $this->noticeFor($owner)['update']['situation'] ?? null);
    }

    function testTheFormExitLeadsToMyFestivities()
    {
        $page = stripslashes($this->singlePageFor($this->registration()->owner->user));

        $this->assertStringContainsString('"mdcRegistrationExit":"' . $this->app->createUrl('mdc', 'myFestivities') . '"', $page);
    }

    function testWithNothingReleasedToTheCommitteeThereIsNoUpdate()
    {
        $this->app->conn->executeStatement("UPDATE opportunity SET avaliable_evaluation_fields = '{}' WHERE id = ?", [$this->registration()->opportunity->id]);
        $this->app->em->clear();

        $this->assertNull(ApprovedUpdate::situationOf($this->registration()));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
    }

    function testAFieldWithdrawnFromTheCommitteeDuringTheUpdateIsNotWritten()
    {
        $this->open();
        $id = $this->registration()->opportunity->id;
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->document => 'true', $this->name => 'true']),
            'id' => $id,
        ]);
        $this->app->em->clear();

        $this->patchAs($this->registration()->owner->user, [$this->name => 'Celina Nova', $this->festivityName => self::UPDATED]);

        $this->assertSame(['Celina Nova', self::NAME], [$this->answer($this->name), $this->answer($this->festivityName)]);
    }

    function testTheCorrectionOfAFirstRegistrationIsNotLimitedToTheCommittee()
    {
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, FestivityPublication::APPROVED]);
        $this->app->conn->executeStatement('UPDATE registration SET status = :sent, editable_fields = :fields, editable_until = :until, edit_sent_timestamp = NULL WHERE id = :id', [
            'sent' => Registration::STATUS_SENT,
            'fields' => json_encode([$this->about]),
            'until' => \MDC\Services\Moderation::NO_DEADLINE,
            'id' => $this->registrationId,
        ]);
        $this->app->em->clear();

        $this->assertSame(200, $this->patchAs($this->registration()->owner->user, [$this->about => 'Sobre corrigido']));

        $this->assertSame('Sobre corrigido', $this->answer($this->about));
    }

    function testTheEditScreenOfTheUpdateWarnsThatOnlyTheReleasedFieldsChange()
    {
        $this->open();
        $this->login($this->registration()->owner->user);
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'registrationEdit', [$this->registrationId]), false);

        $body = (string) $this->app->response->getBody();
        $this->assertStringContainsString('mdc-festivity-change--owner', $body);
        $this->assertStringContainsString('campos liberados para a modera', $body);
    }

    function testAFieldWithdrawnFromTheCommitteeShowsBlockedInTheEditScreen()
    {
        $this->open();
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->document => 'true', $this->name => 'true']),
            'id' => $this->registration()->opportunity->id,
        ]);
        $this->app->em->clear();
        $this->login($this->registration()->owner->user);
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'registrationEdit', [$this->registrationId]), false);

        $this->assertEqualsCanonicalizing([$this->document, $this->name], (array) $this->app->view->jsObject['requestedEntity']['editableFields']);
    }

    // Grava a configuração da atualização na fase de moderação dos festejos.
    private function configureUpdate(array $values): void
    {
        $phase = $this->registration()->opportunity->evaluationMethodConfiguration->id;

        foreach ($values as $key => $value) {
            $this->app->conn->executeStatement('DELETE FROM evaluationmethodconfiguration_meta WHERE object_id = ? AND key = ?', [$phase, $key]);

            if ($value !== null) {
                $this->app->conn->insert('evaluationmethodconfiguration_meta', [
                    'id' => $this->app->conn->fetchOne("SELECT nextval('evaluationmethodconfiguration_meta_id_seq')"),
                    'object_id' => $phase,
                    'key' => $key,
                    'value' => $value,
                ]);
            }
        }

        $this->app->em->clear();
    }

    function testTheManagementClosesTheUpdate()
    {
        $this->configureUpdate([ApprovedUpdate::OPEN_KEY => '0']);

        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
        $this->assertSame(['situation' => ApprovedUpdate::CLOSED, 'opensAt' => null, 'closedAt' => null], array_intersect_key($this->noticeFor($this->registration()->owner->user)['update'] ?? [], array_flip(['situation', 'opensAt', 'closedAt'])));
    }

    function testTheUpdateFollowsThePeriodOfTheManagement()
    {
        $owner = $this->registration()->owner->user;

        $this->configureUpdate([ApprovedUpdate::FROM_KEY => '2099-03-01 08:00', ApprovedUpdate::UNTIL_KEY => null]);
        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()), 'Antes do início');
        $this->assertSame('01/03/2099 às 08:00', $this->noticeFor($owner)['update']['opensAt'] ?? null);

        $this->configureUpdate([ApprovedUpdate::FROM_KEY => '2020-01-01 00:00', ApprovedUpdate::UNTIL_KEY => '2021-06-30 18:00']);
        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()), 'Depois do fim');
        $this->assertSame('30/06/2021 às 18:00', $this->noticeFor($owner)['update']['closedAt'] ?? null);

        $this->configureUpdate([ApprovedUpdate::UNTIL_KEY => '2099-12-31 23:59']);
        $this->assertSame(ApprovedUpdate::AVAILABLE, ApprovedUpdate::situationOf($this->registration()), 'Dentro do período');
        $this->open();
    }

    function testAnUpdateAlreadyOpenGoesOnAfterTheClosing()
    {
        $this->open();
        $this->configureUpdate([ApprovedUpdate::OPEN_KEY => '0']);

        $this->assertSame(ApprovedUpdate::OPEN, ApprovedUpdate::situationOf($this->registration()));
        $this->fill($this->festivityName, self::UPDATED);
        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
    }

    function testThePeriodCannotEndBeforeItStarts()
    {
        $phase = $this->registration()->opportunity->evaluationMethodConfiguration;
        $phase->{ApprovedUpdate::FROM_KEY} = '2026-12-10 10:00';
        $phase->{ApprovedUpdate::UNTIL_KEY} = '2026-12-01 10:00';
        $this->assertArrayHasKey(ApprovedUpdate::UNTIL_KEY, $phase->validationErrors);

        $phase->{ApprovedUpdate::UNTIL_KEY} = '2026-12-20 10:00';
        $this->assertArrayNotHasKey(ApprovedUpdate::UNTIL_KEY, $phase->validationErrors);
        $this->assertTrue((bool) $phase->{ApprovedUpdate::OPEN_KEY}, 'Começa liberada');
    }

    function testAnApprovedUpdateRecordsItsDateForTheOwnerAndTheCertificate()
    {
        $owner = $this->registration()->owner->user;
        $this->assertSame([], ApprovedVersion::updatedAtOf([$this->registrationId]), 'Na primeira aprovação, sem data de atualização');
        $this->assertNull($this->noticeFor($owner)['updatedAt'] ?? null);

        $this->assertSame(200, $this->resendUpdated());
        $this->approveAgain();

        $date = date('d/m/Y', strtotime($this->approvedVersion()['evaluatedAt']));
        $this->assertSame([$this->registrationId => $date], ApprovedVersion::updatedAtOf([$this->registrationId]));
        $this->assertSame($date, $this->noticeFor($owner)['updatedAt'] ?? null);

        $relation = (new \MDC\Services\FestivitySeal)->relationOf($this->event());
        $this->assertStringContainsString("Última atualização em {$date}.", $relation->getCertificateText());
    }
}
