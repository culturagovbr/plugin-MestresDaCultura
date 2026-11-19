<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Services\FestivityPublication;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * "Publicar de novo": a gestão refaz a publicação do festejo que falhou, pela versão aprovada; já publicada, nada
 * refaz; sem publicação, recusa.
 */
class FestivityRepublishTest extends TestCase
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
                throw new \RuntimeException('falha simulada');
            }
        });

        try {
            $step();
        } finally {
            $armed = false;
        }
    }

    /** @return array{0: int, 1: mixed} status e corpo */
    private function call(ServerRequestInterface $request): array
    {
        $this->app->reset();
        $this->app->run($request, false);
        $body = (string) $this->app->response->getBody();

        return [$this->app->response->getStatusCode(), json_decode($body, true) ?? $body];
    }

    private function republish(?int $id = null): array
    {
        return $this->call($this->requestFactory->POST('mdc', 'republish', payload: ['id' => $id ?? $this->registrationId]));
    }

    private function noticesOf(int $userId): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM notification WHERE user_id = ?', [$userId]);
    }

    function testTheManagementRedoesAFailedPublication()
    {
        $owner = $this->registration()->owner->user->id;
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());
        $before = $this->noticesOf($owner);
        $this->login($this->userDirector->createUser('admin'));

        [$status, $body] = $this->republish();

        $this->assertSame(200, $status);
        $this->assertSame(['situacao' => 'publicada', 'texto' => 'Publicada'], $body, 'Só a situação e o texto');
        $this->assertSame($before + 1, $this->noticesOf($owner), 'O aviso que faltava sai');
    }

    function testAPublishedFestivityIsNotRedone()
    {
        $this->approve();
        $this->login($this->userDirector->createUser('admin'));
        $writes = 0;
        $this->app->hook('entity(Event).save:before', function () use (&$writes) {
            $writes++;
        });

        [$status, $body] = $this->republish();

        $this->assertSame([200, 'publicada', 0], [$status, $body['situacao'] ?? null, $writes]);
    }

    function testWithoutAPublicationTheRequestIsRefused()
    {
        $this->login($this->userDirector->createUser('admin'));

        $this->assertSame(409, $this->republish()[0], 'Sem situação');
        $this->assertSame(404, $this->republish(999999)[0], 'Inscrição que não existe');
    }

    function testOnlyTheManagementRepublishes()
    {
        $this->failingOn('entity(Event).save:before', fn () => $this->approve());

        $this->login($this->registration()->owner->user);
        $this->assertSame(403, $this->republish()[0], 'A dona não publica');

        $this->logout();
        $this->assertSame(401, $this->republish()[0], 'O visitante não publica');
        $this->assertSame('falhou', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null, 'Nada mudou');
    }

    function testARedoneExitAnswersOffTheAir()
    {
        $this->approve();
        $registration = $this->registration();
        $this->app->disableAccessControl();
        $this->failingOn('entity(Event).save:before', fn () => $registration->setStatusToDraft());
        $this->app->enableAccessControl();
        $this->assertSame('saida', FestivityPublication::stateOf($this->registrationId)['passo'] ?? null);
        $this->login($this->userDirector->createUser('admin'));

        [$status, $body] = $this->republish();

        $this->assertSame([200, ['situacao' => 'fora', 'texto' => 'Fora do ar']], [$status, $body]);
        $this->assertSame(Event::STATUS_DRAFT, $this->event()?->status);
    }

    /** @return ?array a situação que a ficha passa ao bloco da publicação; sem o bloco, null */
    private function publicationBlockFor(\MapasCulturais\Entities\User $user, ?string &$page = null): ?array
    {
        $page = $this->singlePageFor($user);

        if (!preg_match('/<mdc-festivity-publication [^>]*:publication="([^"]*)"/', $page, $match)) {
            return null;
        }

        return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
    }

    function testTheFichaShowsThePublicationOnlyToTheManagement()
    {
        $this->failingOn('entity(Event).save:before', fn () => $this->approve());

        $block = $this->publicationBlockFor($this->userDirector->createUser('admin'), $page);
        $this->assertSame(['situacao' => 'falhou', 'texto' => FestivityPublication::stepText('evento'), 'id' => $this->registrationId], $block);
        $this->assertStringNotContainsString('<mdc-moderation-notice', $page, 'A gestão que não é dona não recebe o aviso da dona');

        $this->assertNull($this->publicationBlockFor($this->registration()->owner->user), 'A dona não vê');
    }

    function testAnOwnerWhoIsAlsoTheManagementGetsOneAlertSlot()
    {
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());
        $owner = $this->registration()->owner->user;
        $this->app->disableAccessControl();
        $owner->addRole('admin');
        $this->app->enableAccessControl();

        $this->assertNotNull($this->publicationBlockFor($owner, $page));
        $this->assertSame(1, substr_count($page, '#tabs-alert'), 'Um só espaço de aviso');
        $this->assertStringContainsString('<mdc-moderation-notice', $page, 'Com o aviso da dona');
    }

    function testTheRegistrationIsReloadedBeforeRedoing()
    {
        $this->failingOn('entity(Event).save:before', fn () => $this->approve());
        $this->approveWithoutEvaluation();
        $this->app->conn->executeStatement(
            'UPDATE registration_meta SET value = ? WHERE object_id = ? AND key = ?',
            [json_encode(['situacao' => 'falhou', 'passo' => 'arquivos', 'avisado' => true, 'gestao' => true]), $this->registrationId, FestivityPublication::STATE]
        );
        $registration = $this->registration();
        $this->app->conn->executeStatement('UPDATE registration SET status = 0 WHERE id = ?', [$this->registrationId]);

        (new FestivityPublication)->republish($registration);

        $this->assertSame(Event::STATUS_DRAFT, $this->event()?->status, 'Reprovada no meio do caminho, não volta ao ar');
    }
}
