<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPlace;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * "Cadastrar festejo" abre a inscrição em rascunho, ou retoma o rascunho vazio; "Editar festejo" leva, pelo número da
 * inscrição, ao formulário, à correção ou à ficha; os pontos que partem do evento chegam à inscrição pelo vínculo.
 */
class FestivityEntryTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
    }

    /** @return array{0: int, 1: string, 2: string} status, Location e corpo */
    private function go(string $controller, string $action, array $args = []): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->GET($controller, $action, $args), false);

        return [$this->app->response->getStatusCode(), $this->app->response->getHeaderLine('Location'), (string) $this->app->response->getBody()];
    }

    /** @return int[] as inscrições de festejo de quem tem a conta */
    private function festivitiesOf(User $user): array
    {
        return array_map('intval', $this->app->conn->fetchFirstColumn(
            'SELECT id FROM registration WHERE opportunity_id = ? AND agent_id = ? ORDER BY id',
            [$this->app->config[FestivityOpportunity::CONFIG_KEY], $user->profile->id]
        ));
    }

    private function urlOf(int $registrationId, string $which): string
    {
        $this->app->em->clear();

        return $this->app->repo('Registration')->find($registrationId)->$which;
    }

    function testTheEntryCreatesADraftAndResumesTheEmptyOne()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);

        [, $location] = $this->go('mdc', 'festivity');
        $first = $this->festivitiesOf($user);
        $this->assertCount(1, $first, 'Cria a inscrição');
        $this->assertSame(Registration::STATUS_DRAFT, (int) $this->app->conn->fetchOne('SELECT status FROM registration WHERE id = ?', [$first[0]]), 'Em rascunho');
        $this->assertSame($this->urlOf($first[0], 'editUrl'), $location, 'E leva ao formulário');

        $this->login($this->app->repo('User')->find($user->id));
        [, $location] = $this->go('mdc', 'festivity');
        $this->assertSame($first, $this->festivitiesOf($user), 'O rascunho vazio é retomado');
        $this->assertSame($this->urlOf($first[0], 'editUrl'), $location);

        $this->registrationId = $first[0];
        $this->fill($this->festivityName, 'Reisado do Cariri');
        $this->login($this->app->repo('User')->find($user->id));
        [, $location] = $this->go('mdc', 'festivity');
        $all = $this->festivitiesOf($user);
        $this->assertCount(2, $all, 'Com o rascunho preenchido, começa outro festejo');
        $this->assertSame($this->urlOf(array_values(array_diff($all, $first))[0], 'editUrl'), $location);
    }

    // Entre dois rascunhos vazios, volta o criado primeiro.
    function testTheOldestEmptyDraftIsResumed()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $this->go('mdc', 'festivity');
        $this->login($this->app->repo('User')->find($user->id));
        $first = $this->festivitiesOf($user)[0];
        $registration = new Registration;
        $registration->opportunity = $this->app->repo('Opportunity')->find($this->app->config[FestivityOpportunity::CONFIG_KEY]);
        $registration->owner = $this->app->repo('Agent')->find($user->profile->id);
        $this->app->disableAccessControl();
        $registration->save(true);
        $this->app->enableAccessControl();
        $second = $registration->id;

        // O id maior fica com o mais antigo.
        [$older, $newer] = $first > $second ? [$first, $second] : [$second, $first];
        $this->app->conn->executeStatement("UPDATE registration SET create_timestamp = now() - interval '2 day' WHERE id = ?", [$older]);
        $this->app->conn->executeStatement("UPDATE registration SET create_timestamp = now() - interval '1 day' WHERE id = ?", [$newer]);

        $this->login($this->app->repo('User')->find($user->id));
        [, $location] = $this->go('mdc', 'festivity');

        $this->assertSame($this->urlOf($older, 'editUrl'), $location);
    }

    // Só o rascunho vazio de festejo da própria pessoa é retomado.
    function testOnlyTheOwnEmptyFestivityDraftIsResumed()
    {
        $user = $this->userDirector->createUser();
        $other = $this->userDirector->createUser();
        $draftOf = function (User $owner, int $opportunity): int {
            $registration = new Registration;
            $registration->opportunity = $this->app->repo('Opportunity')->find($opportunity);
            $registration->owner = $this->app->repo('Agent')->find($owner->profile->id);
            $this->app->disableAccessControl();
            $registration->save(true);
            $this->app->enableAccessControl();

            return $registration->id;
        };
        $festivities = $this->app->config[FestivityOpportunity::CONFIG_KEY];
        $draftOf($other, $festivities);
        $draftOf($user, $this->masters);
        $withFile = $draftOf($user, $festivities);
        $this->app->conn->executeStatement(
            "INSERT INTO file (id, md5, mime_type, name, object_type, object_id, create_timestamp, grp, private) VALUES (nextval('file_id_seq'), 'x', 'application/pdf', 'lei.pdf', ?, ?, now(), 'rfc_1', true)",
            [Registration::class, $withFile]
        );

        $this->login($this->app->repo('User')->find($user->id));
        $this->go('mdc', 'festivity');

        $this->assertCount(2, $this->festivitiesOf($user), 'O rascunho de outra pessoa, o das mestras e o com anexo não são retomados');
        $this->assertCount(1, $this->festivitiesOf($other), 'O de outra pessoa fica como estava');
    }

    function testUnpublishedTheEntryShowsTheFestivityNotice()
    {
        $this->app->conn->executeStatement('UPDATE opportunity SET status = 0 WHERE id = ?', [$this->app->config[FestivityOpportunity::CONFIG_KEY]]);
        $this->app->em->clear();
        $user = $this->userDirector->createUser();
        $this->login($user);

        [$status, , $body] = $this->go('mdc', 'festivity');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('cadastro de festejos no Calendário não está aberto', $body, 'O aviso fala do festejo');
        $this->assertSame([], $this->festivitiesOf($user), 'Nada é criado');
        $this->assertTrue($this->log->hasErrorThatContains('não está publicada'), 'O motivo vai ao log');
    }

    function testAVisitorIsSentToTheLogin()
    {
        $this->logout();
        $this->assertStatus401($this->requestFactory->GET('mdc', 'festivity'), 'Entra e volta');
    }

    // A página da inscrição abre o formulário, a correção ou a ficha conforme a situação.
    function testTheEditLeadsToTheRegistrationOfTheFestivity()
    {
        $owner = $this->registration()->owner->user;
        $this->login($this->app->repo('User')->find($owner->id));
        [, $location] = $this->go('mdc', 'editFestivity', [$this->registrationId]);
        $this->assertSame($this->urlOf($this->registrationId, 'singleUrl'), $location, 'Quem cadastrou vai à inscrição');

        $this->login($this->userDirector->createUser());
        [$status] = $this->go('mdc', 'editFestivity', [$this->registrationId]);
        $this->assertSame(403, $status, 'De outra pessoa, acesso negado');

        $this->login($this->app->repo('User')->find($owner->id));
        $masters = (int) $this->app->conn->fetchOne('SELECT id FROM registration WHERE opportunity_id = ? LIMIT 1', [$this->masters]);
        foreach ([999999999, $masters] as $number) {
            [$status] = $this->go('mdc', 'editFestivity', [$number]);
            $this->assertSame(404, $status, "O número {$number}, que não é de festejo, não é encontrado");
        }
    }

    function testThePointsFromTheEventReachTheRegistration()
    {
        $this->approve();
        $event = $this->event();
        $owner = $this->registration()->owner->user;
        $form = $this->app->createUrl('mdc', 'editFestivity', [$this->registrationId]);

        $this->login($this->app->repo('User')->find($owner->id));
        [, $location] = $this->go('event', 'edit', [$event->id]);
        $this->assertSame($form, $location, 'A edição do core leva à inscrição');

        $profile = fn () => (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->app->repo('Event')->find($event->id));
        $this->assertSame($form, $profile()['editUrl'], 'O botão da página do festejo leva à inscrição');

        $this->login($this->userDirector->createUser());
        $this->assertNull($profile()['editUrl'], 'Só para quem cadastrou');
        [, $location] = $this->go('event', 'edit', [$event->id]);
        $this->assertStringNotContainsString('/editar-festejo/', $location, 'O número da inscrição não sai para outra pessoa');

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        [, $location] = $this->go('event', 'edit', [$event->id]);
        $this->assertStringNotContainsString('/editar-festejo/', $location, 'O saasSuperAdmin fica na edição direta do evento');
    }

    function testMyPlacesLinksTheFestivityToItsRegistration()
    {
        $event = $this->draft();
        $this->complete($event);
        $this->publishThroughApproval($event);
        $registration = (int) $this->app->conn->fetchOne("SELECT value FROM event_meta WHERE object_id = ? AND key = 'mdcFestejoInscricao'", [$event->id]);

        $festivities = array_merge(...array_column(FestivityPlace::ofUser($this->app->repo('User')->find($event->owner->user->id)), 'festivities'));

        $this->assertSame([$registration], array_column($festivities, 'registration'), '"Meus locais" leva à inscrição do festejo');

        // Com o vínculo só do lado do evento, não leva a lugar nenhum.
        $this->app->conn->executeStatement("DELETE FROM registration_meta WHERE object_id = ? AND key = 'mdcFestejoEvento'", [$registration]);
        $festivities = array_merge(...array_column(FestivityPlace::ofUser($this->app->repo('User')->find($event->owner->user->id)), 'festivities'));
        $this->assertSame([null], array_column($festivities, 'registration'));
    }
}
