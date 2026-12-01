<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Nos festejos, as redes recusam o link de vídeo, publicação, empresa, pin ou link curto, como nas mestras.
 */
class FestivitySocialLinksTest extends TestCase
{
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use UserDirector;

    private const NETWORKS = ['instagram', 'youtube', 'linkedin', 'pinterest', 'tiktok'];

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
                ->createStep('Apresentação e LGPD', 1);

        foreach (self::NETWORKS as $network) {
            $step->createField($network, 'text', title: $network, config: [FestivityPublication::EVENT_KEY => $network]);
        }

        $this->opportunity = $step->done()->save()->refresh()->getInstance();
        $this->useAsProgram($this->opportunity->id);
    }

    /** @return array{0: int, 1: string} o código da resposta e o aviso do campo */
    private function save(int $registration, string $network, string $value): array
    {
        $name = $this->opportunityBuilder->getFieldName($network, $this->opportunity);
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$registration], [$name => $value]), false);

        return [$this->app->response->getStatusCode(), (string) (json_decode((string) $this->app->response->getBody(), true)['data'][$name][0] ?? '')];
    }

    function testRefusesTheLinksThatWouldBreakAndKeepsTheProfiles()
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0]->id;

        [$status, $message] = $this->save($registration, 'youtube', 'https://www.youtube.com/watch?v=abc123');
        $this->assertSame([400, 'Informe só o nome do canal, como @seucanal, e não o link de um vídeo.'], [$status, $message], 'Sem citar a pergunta de vídeo das mestras');

        foreach ([['instagram', 'https://www.instagram.com/p/Cx123/'], ['linkedin', 'https://www.linkedin.com/company/acme'], ['pinterest', 'https://br.pinterest.com/pin/123/'], ['tiktok', 'https://vm.tiktok.com/ZM123/']] as [$network, $value]) {
            $this->assertSame(400, $this->save($registration, $network, $value)[0], $value);
        }

        foreach ([['youtube', '@festejo'], ['instagram', '@festejo'], ['linkedin', 'https://www.linkedin.com/in/festejo/'], ['tiktok', 'https://www.tiktok.com/@festejo']] as [$network, $value]) {
            $this->assertSame(200, $this->save($registration, $network, $value)[0], $value);
        }
    }
}
