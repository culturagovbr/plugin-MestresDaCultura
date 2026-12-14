<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// As telas do evento no festejo: a situação não muda pela edição e as telas do core levam à inscrição.
class FestivityEventScreensTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    /** @return array{0: int, 1: mixed, 2: string} status, corpo (JSON decodificado) e Location */
    private function call(ServerRequestInterface $request): array
    {
        $this->app->reset();
        $this->app->run($request, false);
        $body = (string) $this->app->response->getBody();

        return [$this->app->response->getStatusCode(), json_decode($body, true) ?? $body, $this->app->response->getHeaderLine('Location')];
    }

    function testTheStatusDoesNotChangeThroughTheEdit()
    {
        $event = $this->draft();
        $this->complete($event);
        $event = $this->publishThroughApproval($event);
        $this->asSystem(fn () => $event->unpublish(true));
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $status = fn (): int => (int) $this->app->conn->fetchOne('SELECT status FROM event WHERE id = ?', [$event->id]);

        $this->call($this->requestFactory->PATCH_entity($event, ['status' => Event::STATUS_ENABLED, 'name' => 'Samba de Roda']));
        $this->assertSame(Event::STATUS_DRAFT, $status(), 'PATCH não publica');
        $this->assertSame('Samba de Roda', $this->app->conn->fetchOne('SELECT name FROM event WHERE id = ?', [$event->id]), 'O resto da edição segue');

        [$code] = $this->call($this->requestFactory->PATCH_entity($event, ['status' => Event::STATUS_ENABLED, 'name' => 'Samba de Roda no PUT'])->withMethod('PUT'));
        $this->assertSame(200, $code, 'O PUT grava');
        $this->assertSame(Event::STATUS_DRAFT, $status(), 'Nem PUT publica');

        [$code] = $this->call($this->requestFactory->POST('event', 'single', [$event->id], ['status' => Event::STATUS_ENABLED, 'name' => 'Samba de Roda no POST']));
        $this->assertSame(200, $code, 'O POST na entidade grava');
        $this->assertSame(Event::STATUS_DRAFT, $status(), 'Nem POST na entidade publica');

        $this->call($this->requestFactory->PATCH_entity($event, ['Status' => Event::STATUS_ENABLED]));
        $this->assertSame(Event::STATUS_DRAFT, $status(), 'Nem com a chave em outra caixa');
    }

    function testTheCoreEventScreensLeadToTheRegistration()
    {
        $event = $this->draft();

        [, , $location] = $this->call($this->requestFactory->GET('event', 'create'));
        $this->assertSame($this->app->createUrl('mdc', 'festivity'), $location, 'O "Criar evento" do core');

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        [, , $location] = $this->call($this->requestFactory->GET('event', 'edit', [$event->id]));
        $this->assertSame('', $location, 'O festejo sem inscrição fica na edição do core');
    }
}
