<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityOpportunity;
use MDC\Services\MasterPublicData;
use MDC\Services\Moderation;
use MDC\Services\ProgramMails;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A moderação campo a campo na oportunidade dos festejos: devolução, reenvio conferido no servidor, aviso na ficha,
 * caminho de navegação, aprovação sem efeito de mestra e cópia para a fase final; uma terceira oportunidade segue só
 * com o core.
 */
class FestivityModerationTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();

        $this->createProgramOpportunity();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->createModeratedRegistration()->id;
    }

    private function noticesOf(User $user): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = :user', ['user' => $user->id]);
    }

    private function festivityMails(string $masters): array
    {
        return $this->jobs(SendMailNotification::SLUG, '%' . ProgramMails::FESTIVITY_TEMPLATES[$masters] . '%');
    }

    function testANotOkSendsTheFestivityBackWithItsDependents()
    {
        // O nome passa a depender do documento.
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET conditional = true, conditional_field = :parent, conditional_value = :value WHERE id = :id', [
            'parent' => $this->document,
            'value' => 'sim',
            'id' => (int) substr($this->name, strlen('field_')),
        ]);

        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();

        $this->assertSame(Registration::STATUS_SENT, $registration->status, 'Pendente, e não inválida');
        $this->assertEqualsCanonicalizing([$this->document, $this->name], (array) $registration->editableFields, 'Reabrem o recusado e o que depende dele');
        $this->assertTrue(Moderation::isPending($registration));
        $this->assertCount(1, $this->festivityMails(Moderation::MAIL_RETURNED), 'O e-mail de pendência do festejo');
        $this->assertSame(1, $this->noticesOf($registration->owner->user), 'E o aviso no sino do dono');
    }

    function testTheResendSendsTheEvaluationBackAndWarnsTheValuer()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $this->fill($this->document, '123');

        $this->assertSame(200, $this->resendAs($this->registration()->owner->user));
        $this->assertSame(RegistrationEvaluation::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM registration_evaluation WHERE id = ?', [$this->evaluationId]), 'O parecer volta à moderadora');
        $this->assertSame(1, $this->noticesOf($this->moderator), 'Quem avaliou é avisado');
        $this->assertCount(1, $this->festivityMails(Moderation::MAIL_CORRECTION_RECEIVED), 'O dono recebe a confirmação');
    }

    function testAResendWithAnInvalidReopenedFieldIsRefused()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);

        $this->assertSame(400, $this->resendAs($this->registration()->owner->user));
        $this->assertArrayHasKey($this->document, json_decode((string) $this->app->response->getBody(), true)['data'] ?? []);
        $this->assertNull($this->registration()->editSentTimestamp, 'A correção não foi enviada');
    }

    // Uma seção antes do documento e do nome, que passam a ficar nela.
    private function sectionBeforeTheFields(): void
    {
        $conn = $this->app->conn;
        $document = (int) substr($this->document, strlen('field_'));
        $conn->executeStatement('UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE id IN (?, ?)', [$document, (int) substr($this->name, strlen('field_'))]);
        $conn->executeStatement(
            "INSERT INTO registration_field_configuration (id, opportunity_id, step_id, title, description, categories, required, field_type, field_options, display_order, config)
             SELECT nextval('registration_field_configuration_id_seq'), opportunity_id, step_id, 'Reconhecimento e parcerias', '', categories, false, 'section', '[]', 0, '{}'
             FROM registration_field_configuration WHERE id = ?",
            [$document]
        );
    }

    function testEachApprovedSectionAppearsOnceInTheNotice()
    {
        $this->sectionBeforeTheFields();
        $this->moderate([$this->name => 'valid', $this->document => 'valid']);
        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $this->registrationId]);
        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->document]), $this->registrationId]);

        $notice = $this->noticeFor($this->registration()->owner->user);

        $this->assertSame([['Reconhecimento e parcerias', 'valid']], array_map(fn ($field) => [$field['section'], $field['result']], $notice['fields'] ?? []));
    }

    function testASectionWithARefusalAppearsOnlyByTheRefusedField()
    {
        $this->sectionBeforeTheFields();
        $this->moderate([$this->name => 'valid', $this->document => 'invalid']);

        $notice = $this->noticeFor($this->registration()->owner->user);

        $this->assertSame([[$this->document, 'Reconhecimento e parcerias', 'invalid']], array_map(fn ($field) => [$field['name'], $field['section'], $field['result']], $notice['fields'] ?? []));
    }

    function testTheOwnerSeesTheFestivityNoticeWhilePendingAndUnderReview()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $owner = $this->registration()->owner->user;

        $notice = $this->noticeFor($owner);
        $this->assertSame('pending', $notice['status'] ?? null);
        $this->assertTrue($notice['festivity'] ?? null, 'Com o texto do festejo');

        $this->fill($this->document, '123');
        $this->resendAs($owner);

        $notice = $this->noticeFor($owner);
        $this->assertSame('review', $notice['status'] ?? null);
        $this->assertTrue($notice['festivity'] ?? null);
    }

    // O festejo aprovado fica sem aviso: o selo de mestra do dono não aparece na ficha do festejo.
    function testAnApprovedFestivityDoesNotShowTheMastersApproval()
    {
        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
        (new ProgramSeal)->apply($this->registration());

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);

        $body = $this->singlePageFor($this->registration()->owner->user);
        $this->assertSame(200, $this->app->response->getStatusCode());
        $this->assertFalse(str_contains($body, '<mdc-moderation-notice'), 'Sem o aviso de aprovação das mestras');
    }

    function testTheFestivityNoticeTextsHaveNoMastersText()
    {
        $component = dirname((new \ReflectionClass(Moderation::class))->getFileName(), 2) . '/components/mdc-moderation-notice';
        $texts = require "{$component}/texts.php";
        $template = file_get_contents("{$component}/template.php");

        // As chaves do aviso, lidas do template; a carteirinha e o portfólio são só das mestras.
        preg_match_all("/say\\('([^']+)'\\)/", $template, $said);
        preg_match_all("/say\\(moderation\\.onTheAir \\? '([^']+)' : '([^']+)'\\)/", $template, $onTheAir);
        $keys = array_diff(
            array_unique([...$said[1], ...$onTheAir[1], ...$onTheAir[2], 'atualização available', 'atualização open', 'atualização sent', 'atualização closed']),
            ['carteirinha nota', 'gerar carteirinha', 'portfólio nota', 'gerar portfólio']
        );
        $this->assertContains('aprovado texto', $keys);

        // A chave que o festejo recebe, para o dono e para a gestão, na ordem do componente.
        foreach ([false, true] as $manager) {
            foreach ($keys as $key) {
                $chain = $manager ? ["gestão festejo {$key}", "festejo {$key}", "gestão {$key}", $key] : ["festejo {$key}", $key];
                $chosen = current(array_filter($chain, fn ($name) => isset($texts[$name])));
                $this->assertNotFalse($chosen, $key);
                $this->assertDoesNotMatchRegularExpression('/mestr|Rede|perfil/iu', $texts[$chosen], $chosen);
            }
        }
    }

    function testTheFestivityPathGoesThroughThePanel()
    {
        $body = $this->singlePageFor($this->registration()->owner->user);

        $this->assertTrue(str_contains($body, '{"label":"Meus festejos"'), 'A ficha do festejo passa por "Meus festejos"');
    }

    function testAThirdOpportunityKeepsTheCoreModeration()
    {
        // A dos festejos passa a ser outra: a deste cadastro fica fora do programa.
        $this->createFestivityOpportunity();

        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $registration = $this->registration();

        $this->assertSame(Registration::STATUS_INVALID, $registration->status, 'O core aplica o "não ok"');
        $this->assertEmpty((array) $registration->editableFields, 'Nada reabre');
        $this->assertSame([], $this->jobs(SendMailNotification::SLUG, '%_pendente%'), 'Sem e-mail de pendência do programa');

        $this->singlePageFor($registration->owner->user);
        $this->assertSame(404, $this->app->response->getStatusCode(), 'A ficha dela não abre no subsite');
    }

    // A dona com o selo de mestra e a UF publicada.
    private function makeTheOwnerAnApprovedMaster(): void
    {
        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
        (new ProgramSeal)->apply($this->registration());
        $this->withoutAccessControl(function (Registration $registration) {
            $registration->owner->{MasterPublicData::UF} = 'BA';
            $registration->owner->save(true);
        });
    }

    private function assertTheOwnerIsStillAnApprovedMaster(int $ownerId, string $when): void
    {
        $this->app->em->clear();
        $owner = $this->app->repo('Agent')->find($ownerId);
        $this->assertNotNull((new ProgramSeal)->relationOfAgent($owner), "{$when}: o selo de mestra fica");
        $this->assertSame('BA', $owner->{MasterPublicData::UF}, "{$when}: os dados de mestra ficam");
    }

    private function withoutAccessControl(callable $change): void
    {
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $change($registration);
        } finally {
            $this->app->enableAccessControl();
        }
    }

    function testTheFestivityApprovalLeavesTheMastersSealAndDataAlone()
    {
        $this->makeTheOwnerAnApprovedMaster();
        $ownerId = $this->registration()->owner->id;

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $this->assertTheOwnerIsStillAnApprovedMaster($ownerId, 'Aprovado o festejo');
        $this->assertSame([], $this->jobs(SendMailNotification::SLUG, '%' . Moderation::MAIL_APPROVED . '%'), 'Sem e-mail de aprovação de mestra');

        $this->withoutAccessControl(fn (Registration $registration) => $registration->setStatusToNotApproved());
        $this->assertTheOwnerIsStillAnApprovedMaster($ownerId, 'Festejo tirado de aprovado');

        $this->withoutAccessControl(fn (Registration $registration) => $registration->setStatusToApproved());
        $this->withoutAccessControl(fn (Registration $registration) => $registration->delete(true));
        $this->assertTheOwnerIsStillAnApprovedMaster($ownerId, 'Festejo aprovado excluído');
    }

    function testTheFestivityApprovalReachesTheFinalPhase()
    {
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->runJobs();
        $registration = $this->registration();

        $copies = (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration WHERE number = :number AND opportunity_id = :last', ['number' => $registration->number, 'last' => $registration->opportunity->lastPhase->id]);
        $this->assertSame(1, $copies, 'A inscrição chega à fase final');
    }

    function testTheFestivitySyncRunsWithoutAccessControl()
    {
        $job = new \stdClass;
        $job->opportunity = $this->app->repo('Opportunity')->find($this->app->config[FestivityOpportunity::CONFIG_KEY]);

        $this->app->applyHookBoundTo($job, 'job(' . \OpportunityPhases\Jobs\SyncPhaseRegistrations::SLUG . ').execute:before');
        $this->assertFalse($this->app->isAccessControlEnabled(), 'Nos festejos, a cópia roda sem o controle de acesso');

        $this->app->applyHookBoundTo($this->app, 'app.executeJob:after');
        $this->assertTrue($this->app->isAccessControlEnabled());
    }
}
