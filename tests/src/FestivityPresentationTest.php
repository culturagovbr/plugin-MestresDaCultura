<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As redes sociais do festejo na inscrição, conferidas como o evento as grava e levadas a ele na aprovação.
 */
class FestivityPresentationTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const INVALID_USER = 'O valor deve ser uma URL ou usuário válido.';

    // O campo da rede; com `$hidden`, ele só aparece com uma caixa marcada.
    private function addNetwork(string $network, bool $hidden = false): string
    {
        $condition = $hidden ? [$this->addFestivityField('checkbox', visible: false), '1'] : null;

        return $this->addFestivityField('text', visible: false, condition: $condition, config: [FestivityPublication::EVENT_KEY => $network]);
    }

    /** @return array<string, list<string>> os erros de envio */
    private function errors(): array
    {
        return $this->registration()->getSendValidationErrors();
    }

    function testTheNetworksReachTheEventAsTheEventStoresThem()
    {
        $this->createFestivityRegistration();
        $answers = [
            'instagram' => ['@sambaderoda', 'sambaderoda'],
            'youtube' => ['https://www.youtube.com/sambaderoda', 'sambaderoda'],
            'facebook' => ['facebook.com/sambaderoda/', 'sambaderoda'],
            'twitter' => [' https://x.com/sambaderoda ', 'sambaderoda'],
            'fediverso' => ['https://mastodon.social/@sambaderoda', 'https://mastodon.social/@sambaderoda'],
        ];

        $fields = [];

        foreach ($answers as $network => [$answer]) {
            $fields[] = $field = $this->addNetwork($network);
            $this->fill($field, $answer);
        }

        $this->assertSame([], array_intersect_key($this->errors(), array_flip($fields)), 'Sem esquema, com barra ou espaço, passa');

        $this->approve();

        foreach ($answers as $network => [, $stored]) {
            $this->assertSame($stored, (string) $this->event()->$network, $network);
        }
    }

    function testTheSendRefusesWhatTheEventWouldRefuseOrDrop()
    {
        $this->createFestivityRegistration();
        $instagram = $this->addNetwork('instagram');
        $pinterest = $this->addNetwork('pinterest');
        $spotify = $this->addNetwork('spotify');
        $fediverse = $this->addNetwork('fediverso');

        $this->assertArrayNotHasKey($instagram, $this->errors(), 'Vazio passa');

        $this->fill($instagram, 'samba de roda');
        $this->fill($pinterest, 'https://br.pinterest.com/samba-de-roda');
        $this->fill($spotify, 'https://open.spotify.com/episode/abc');
        $this->fill($fediverse, 'sambaderoda');
        $errors = $this->errors();

        $this->assertSame([self::INVALID_USER], $errors[$instagram] ?? null, 'O usuário com espaço');
        $this->assertSame([self::INVALID_USER], $errors[$pinterest] ?? null, 'O usuário que o evento não aceita');
        $this->assertSame(['O valor deve ser uma URL válida do Spotify ou um identificador válido.'], $errors[$spotify] ?? null);
        $this->assertSame(['A url informada é inválida.'], $errors[$fediverse] ?? null);
    }

    function testAHiddenNetworkDoesNotBlockTheSendNorReachTheEvent()
    {
        $this->createFestivityRegistration();
        $instagram = $this->addNetwork('instagram', hidden: true);
        $this->fill($instagram, 'https://facebook.com/sambaderoda');

        $this->assertArrayNotHasKey($instagram, $this->errors());

        $this->approve();

        $this->assertSame('', (string) $this->event()->instagram);
    }

    function testAnotherTextFieldIsNotCheckedAsANetwork()
    {
        $this->createFestivityRegistration();
        $name = $this->addFestivityField('text', visible: false, config: [FestivityPublication::EVENT_KEY => FestivityFields::CULTURE_POINT_NAME]);
        $this->fill($name, 'Ponto de Cultura https://exemplo.org/ponto');

        $this->assertArrayNotHasKey($name, $this->errors());
    }

    function testEveryNetworkOfTheEventIsATextKeyOfTheList()
    {
        $networks = array_keys(array_filter(
            $this->app->getRegisteredMetadata(Event::class),
            fn ($definition) => $definition->type === 'socialMedia'
        ));

        $this->assertEqualsCanonicalizing($networks, FestivityFields::NETWORKS);

        foreach (FestivityFields::NETWORKS as $network) {
            $this->assertSame(['text'], FestivityPublication::EVENT_KEYS[$network] ?? null, $network);
        }
    }
}
