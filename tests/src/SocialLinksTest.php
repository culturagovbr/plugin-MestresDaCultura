<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * No programa, as redes do perfil recusam o link que viraria link quebrado, e cada pergunta explica o que informar.
 */
class SocialLinksTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use RunsDbUpdate;
    use UserDirector;

    private const NETWORKS = ['instagram', 'twitter', 'facebook', 'vimeo', 'youtube', 'linkedin', 'spotify', 'pinterest', 'tiktok', 'fediverso'];

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $step = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Portfólio', 1);

        foreach (self::NETWORKS as $network) {
            $step->createField($network, 'agent-owner-field', title: $network, config: ['entityField' => $network]);
        }

        $this->opportunity = $step->done()->save()->refresh()->getInstance();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->opportunity->id;
    }

    private function id(string $network): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($network, $this->opportunity), 6);
    }

    /** @return array{0: int, 1: string} o código da resposta e o corpo */
    private function save(int $registration, string $network, string $value): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$registration], ["field_{$this->id($network)}" => $value]), false);

        return [$this->app->response->getStatusCode(), (string) $this->app->response->getBody()];
    }

    function testRefusesTheLinksThatWouldBreakAndKeepsTheProfiles()
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0]->id;

        $refused = [
            ['youtube', 'https://www.youtube.com/watch?v=abc123', 'Informe só o nome do canal'],
            ['youtube', 'https://youtu.be/abc123', 'Informe só o nome do canal'],
            ['youtube', 'youtube.com/shorts/abc123', 'Informe só o nome do canal'],
            ['instagram', 'https://www.instagram.com/p/Cx123/', 'link de uma publicação'],
            ['linkedin', 'https://www.linkedin.com/company/acme', 'perfil pessoal'],
            ['pinterest', 'https://br.pinterest.com/pin/123/', 'link de um pin'],
            ['tiktok', 'https://vm.tiktok.com/ZM123/', 'link curto'],
        ];

        foreach ($refused as [$network, $value, $message]) {
            [$status, $body] = $this->save($registration, $network, $value);
            $this->assertSame(400, $status, $value);
            $this->assertStringContainsString($message, json_decode($body, true)['data']["field_{$this->id($network)}"][0] ?? '', $value);
        }

        $accepted = [
            ['youtube', '@zedocacuria'], ['youtube', 'https://www.youtube.com/@zedocacuria'], ['youtube', 'https://www.youtube.com/channel/UC123'],
            ['instagram', '@zedocacuria'], ['linkedin', 'https://www.linkedin.com/in/zedocacuria/'], ['pinterest', 'zedocacuria'],
            ['tiktok', 'https://www.tiktok.com/@zedocacuria'],
        ];

        foreach ($accepted as [$network, $value]) {
            $this->assertSame(200, $this->save($registration, $network, $value)[0], $value);
        }
    }

    function testEachNetworkExplainsWhatToInform()
    {
        $set = fn (string $network, string $text) => $this->app->conn->executeStatement('UPDATE registration_field_configuration SET description = :text WHERE id = :id', ['text' => $text, 'id' => $this->id($network)]);
        $set('instagram', 'Redes sociais: preencha só as que você usa, com o endereço ou o nome de usuário.');
        $set('vimeo', 'Nota própria');

        $this->assertSame([], $this->runUpdate('mdc: explica o que informar em cada rede social do portfólio', $this->opportunity));

        $descriptions = $this->app->conn->fetchAllKeyValue('SELECT id, description FROM registration_field_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]);
        $this->assertSame('Redes sociais: preencha só as que você usa, com o endereço ou o nome de usuário. No Instagram, informe só o nome do perfil, como @seuperfil.', $descriptions[$this->id('instagram')]);
        $this->assertSame('Informe só o nome do canal, como @seucanal.', $descriptions[$this->id('youtube')]);
        $this->assertSame('Nota própria', $descriptions[$this->id('vimeo')], 'Nota escrita de outro jeito fica como está');
        $this->assertCount(10, array_filter($descriptions), 'Todas as redes ficam com nota');
    }
}
