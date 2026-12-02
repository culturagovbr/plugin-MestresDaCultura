<?php

namespace Tests\MDC;

use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\User;
use MDC\Services\ApprovedUpdate;
use MDC\Services\FixedOpportunity;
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

    private function openAs(User $user): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'openFestivityUpdate', payload: ['id' => $this->registrationId]), false);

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
        $phase = $this->registration()->opportunity->evaluationMethodConfiguration->id;
        $this->app->conn->insert('evaluationmethodconfiguration_meta', [
            'id' => $this->app->conn->fetchOne("SELECT nextval('evaluationmethodconfiguration_meta_id_seq')"),
            'object_id' => $phase,
            'key' => ApprovedUpdate::OPEN_KEY,
            'value' => '0',
        ]);
        $this->app->em->clear();

        $this->assertSame(ApprovedUpdate::CLOSED, ApprovedUpdate::situationOf($this->registration()));
        $this->assertSame(409, $this->openAs($this->registration()->owner->user));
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
}
