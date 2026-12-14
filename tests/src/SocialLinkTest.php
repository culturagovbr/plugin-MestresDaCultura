<?php

namespace Tests\MDC;

use MDC\Services\FestivityPublication;
use MDC\Services\SocialLink;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As redes sociais do cadastro viram link na ficha do v1: o endereço do perfil montado como no core, o endereço completo
 * como foi informado.
 */
class SocialLinkTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use UserDirector;

    function testBuildsTheProfileAddressOfEachNetwork()
    {
        $cases = [
            ['instagram', 'mestracompleta', 'https://www.instagram.com/mestracompleta'],
            ['instagram', '@festejo', 'https://www.instagram.com/festejo'],
            ['twitter', 'mestracompleta', 'https://x.com/mestracompleta'],
            ['facebook', 'mestracompleta', 'https://www.facebook.com/mestracompleta'],
            ['facebook', 'facebook.com/festejo', 'https://facebook.com/festejo'],
            ['vimeo', 'mestracompleta', 'https://vimeo.com/mestracompleta'],
            ['youtube', '@mestracompleta', 'https://www.youtube.com/@mestracompleta'],
            ['linkedin', 'mestracompleta', 'https://www.linkedin.com/in/mestracompleta'],
            ['linkedin', 'linkedin.com/in/festejo', 'https://linkedin.com/in/festejo'],
            ['spotify', 'artist:teste123', 'https://open.spotify.com/artist/teste123'],
            ['pinterest', 'mestracompleta', 'https://www.pinterest.com/mestracompleta'],
            ['tiktok', 'mestracompleta', 'https://www.tiktok.com/@mestracompleta'],
            ['tiktok', '@festejo', 'https://www.tiktok.com/@festejo'],
            ['fediverso', 'https://mastodon.social/@mestra', 'https://mastodon.social/@mestra'],
            ['fediverso', '@mestra@mastodon.social', null],
            ['youtube', '', null],
        ];

        foreach ($cases as [$network, $value, $url]) {
            $this->assertSame($url, SocialLink::url($network, $value), "{$network}: {$value}");
        }

        $this->assertSame('<a href="https://www.instagram.com/a&amp;b" target="_blank" rel="noopener noreferrer">a&amp;b</a>', SocialLink::html('instagram', 'a&b'), 'Escapa o que a pessoa digitou');
        $this->assertSame('@mestra@mastodon.social', SocialLink::html('fediverso', '@mestra@mastodon.social'), 'Sem endereço, o texto');
    }

    function testTheCommissionSeesTheNetworksOfTheFestivityAsLinks()
    {
        $this->createFestivityRegistration();
        $instagram = $this->addFestivityField('text', visible: true, config: [FestivityPublication::EVENT_KEY => 'instagram']);
        $other = $this->addFestivityField('text', visible: true, config: [FestivityPublication::EVENT_KEY => 'mdcFestejoPontoNome']);
        $this->fill($instagram, '@festejo');
        $this->fill($other, 'Pontão');

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationevaluationtionformview';
        $this->app->view->controller = $controller;
        $result = $this->registration()->jsonSerialize();

        $this->assertSame('<a href="https://www.instagram.com/festejo" target="_blank" rel="noopener noreferrer">@festejo</a>', $result[$instagram] ?? null);
        $this->assertSame('Pontão', $result[$other] ?? null, 'O que não é rede fica como está');
    }
}
