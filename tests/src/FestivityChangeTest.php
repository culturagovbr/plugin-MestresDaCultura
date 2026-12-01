<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityChange;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A alteração do festejo aprovado reconhecida pela versão aprovada guardada: as datas do cadastro, da aprovação e do
 * envio da alteração, e as perguntas e anexos que mudaram.
 */
class FestivityChangeTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    private string $portfolio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');

        $opportunity = $this->registration()->opportunity;
        $attachment = new RegistrationFileConfiguration;
        $attachment->owner = $opportunity;
        $attachment->step = $opportunity->registrationSteps[0];
        $attachment->title = 'Portfólio do festejo';
        $this->app->disableAccessControl();

        try {
            $attachment->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $this->portfolio = $attachment->fileGroupName;
        $this->attach('portfolio.pdf');
        $this->releaseToCommittee($this->festivityName, $this->portfolio);
    }

    // Anexo do portfólio no lugar do que havia; devolve o id.
    private function attach(string $name): int
    {
        $this->app->conn->executeStatement('DELETE FROM file WHERE object_id = :id AND grp = :group', ['id' => $this->registrationId, 'group' => $this->portfolio]);

        return (int) $this->app->conn->fetchOne(
            "INSERT INTO file (id, md5, mime_type, name, object_type, object_id, create_timestamp, grp, private) VALUES (nextval('file_id_seq'), 'x', 'application/pdf', ?, ?, ?, now(), ?, true) RETURNING id",
            [$name, Registration::class, $this->registrationId, $this->portfolio]
        );
    }

    private function openAs(User $user): void
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'openFestivityUpdate', payload: ['id' => $this->registrationId]), false);
        $this->assertSame(200, $this->app->response->getStatusCode());
    }

    // Como a gestão, que vê todos os campos.
    private function change(): ?array
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));

        return FestivityChange::of($this->registration());
    }

    // A alteração da pergunta e do anexo enviada pelo dono.
    private function resendChange(): void
    {
        $this->approve();
        $owner = $this->registration()->owner->user;
        $this->openAs($owner);
        $this->fill($this->festivityName, 'Samba de Roda atualizado');
        $this->attach('portfolio-novo.pdf');
        $this->assertSame(200, $this->resendAs($owner));
    }

    function testTheModeratorSeesOnlyTheFieldsReleasedToTheCommittee()
    {
        $this->resendChange();
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->portfolio => 'true']),
            'id' => $this->registration()->opportunity->id,
        ]);
        $this->app->em->clear();

        $this->login($this->userDirector->createUser());
        $this->assertSame(['Portfólio do festejo'], FestivityChange::of($this->registration())['changed']);
    }

    function testANeverApprovedRegistrationIsNotAChange()
    {
        $this->assertNull($this->change());
        $this->assertSame([$this->registrationId => false], FestivityChange::isChange([$this->registrationId]));
    }

    function testTheChangeShowsTheDatesAndWhatChanged()
    {
        $this->approve();
        $this->assertNull($this->change(), 'Na primeira aprovação, ainda não é alteração');
        $this->assertSame([$this->registrationId => false], FestivityChange::isChange([$this->registrationId]));

        $owner = $this->registration()->owner->user;
        $this->openAs($owner);
        $this->fill($this->festivityName, 'Samba de Roda atualizado');
        $this->attach('portfolio-novo.pdf');
        $this->assertSame(200, $this->resendAs($owner));

        $registration = $this->registration();
        $evaluatedAt = (string) $this->app->conn->fetchOne('SELECT max(sent_timestamp) FROM registration_evaluation WHERE registration_id = ?', [$this->registrationId]);
        $this->assertSame([
            'registeredAt' => $registration->sentTimestamp->format('d/m/Y H:i'),
            'approvedAt' => date('d/m/Y H:i', strtotime($this->approvedVersion()['evaluatedAt'])),
            'sentAt' => $registration->editSentTimestamp->format('d/m/Y H:i'),
            'changed' => ['Nome do festejo', 'Portfólio do festejo'],
        ], $this->change());
        $this->assertNotSame('', $evaluatedAt);
        $this->assertSame([$this->registrationId => true], FestivityChange::isChange([$this->registrationId]));

        $this->approveAgain();
        $this->assertSame([], $this->change()['changed'], 'Alteração aprovada, segue como alteração e igual à versão');
    }

    function testAReturnedChangeIsStillAChange()
    {
        $this->approve();
        $owner = $this->registration()->owner->user;
        $this->openAs($owner);
        $this->fill($this->festivityName, 'Samba de Roda atualizado');
        $this->assertSame(200, $this->resendAs($owner));

        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $this->assertNull($this->change()['sentAt'], 'Devolvida, ainda sem reenvio');
        $this->assertSame(['Nome do festejo'], $this->change()['changed']);

        $this->assertSame(200, $this->resendAs($owner));
        $this->assertNotNull($this->change()['sentAt'], 'Reenviada sem corrigir, com a data do reenvio');
    }

    // A faixa acima da ficha, na página de avaliação.
    private function banner(): string
    {
        ob_start();
        $this->app->applyHookBoundTo($this->app->view, 'template(registration.evaluation.registration-evaluation-view):before', ['entity' => $this->registration()]);

        return (string) ob_get_clean();
    }

    function testTheEvaluationPageShowsTheChangeAboveTheForm()
    {
        $this->assertStringNotContainsString('mdc-festivity-change', $this->banner(), 'Cadastro novo, sem faixa');

        $this->approve();
        $owner = $this->registration()->owner->user;
        $this->openAs($owner);
        $this->fill($this->festivityName, 'Samba de Roda atualizado');
        $this->assertSame(200, $this->resendAs($owner));

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $banner = $this->banner();
        $this->assertStringContainsString('Alteração de cadastro aprovado', $banner);
        $this->assertStringContainsString($this->change()['approvedAt'], $banner);
        $this->assertStringContainsString('Campos alterados: Nome do festejo', $banner);
    }
}
