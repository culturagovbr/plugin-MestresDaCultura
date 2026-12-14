<?php

namespace Tests\MDC;

use MDC\Services\FestivityShowcase;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Os festejos em destaque na home: só os publicados com o selo, os mais recentes primeiro, com o que o cartão mostra.
 */
class FestivityShowcaseTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    function testOnlyThePublishedFestivitiesTheNewestFirst()
    {
        $first = $this->draft();
        $this->complete($first);
        $first = $this->publishThroughApproval($first);
        $second = $this->draft();
        $this->complete($second);
        $second = $this->publishThroughApproval($second);
        $this->draft();
        $this->logout();

        $cards = (new FestivityShowcase)->highlights();

        $this->assertSame([$second->id, $first->id], array_column($cards, 'id'));
        $this->assertSame([$second->name, 'Festas de Santos/Devocional', 'Porte médio', null], [$cards[0]['name'], explode(' · ', $cards[0]['classification'])[0], $cards[0]['details'], $cards[0]['avatar']]);
        $this->assertSame([$second->id], array_column((new FestivityShowcase)->highlights(1), 'id'));
    }

    function testTheHomeBringsTheHighlights()
    {
        $event = $this->draft();
        $this->complete($event);
        $event = $this->publishThroughApproval($event);
        $this->logout();
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('site', 'index'), false);
        $body = (string) $this->app->response->getBody();

        $this->assertStringContainsString('<home-festejos', $body);
        $this->assertStringContainsString(json_encode($event->name), $body);
    }
}
