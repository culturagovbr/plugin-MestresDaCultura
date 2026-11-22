<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivityUpdate;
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
        $this->approve();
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

    function testARefusedUpdateTakesTheFestivityOffTheAirAndGoesBackToTheOwner()
    {
        $this->assertSame(200, $this->resendUpdated());

        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);

        $this->assertSame(Registration::STATUS_SENT, $this->registration()->status);
        $this->assertContains($this->name, (array) $this->registration()->editableFields);
        $this->assertSame([Event::STATUS_DRAFT, self::NAME], [$this->event()->status, $this->event()->name], 'Fora do ar, sem o recusado');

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
        $this->assertEqualsCanonicalizing([$this->document, $this->name, $this->festivityName, $this->about], $fields, 'O formulário todo');
        $this->open();
        $this->assertSame($fields, $this->registration()->editableFields);

        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user), 'Reenviada, espera a comissão');
        $this->assertSame(FestivityUpdate::SENT, FestivityUpdate::situationOf($this->registration()));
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
        $this->assertSame(FestivityUpdate::AVAILABLE, $this->noticeFor($owner)['update']['situation'] ?? null);

        $this->open();
        $this->assertSame(FestivityUpdate::OPEN, $this->noticeFor($owner)['update']['situation'] ?? null);

        $this->resendAs($owner);
        $this->assertSame(FestivityUpdate::SENT, $this->noticeFor($owner)['update']['situation'] ?? null);
    }

    function testTheFormExitLeadsToMyFestivities()
    {
        $page = stripslashes($this->singlePageFor($this->registration()->owner->user));

        $this->assertStringContainsString('"mdcRegistrationExit":"' . $this->app->createUrl('mdc', 'myFestivities') . '"', $page);
    }
}
