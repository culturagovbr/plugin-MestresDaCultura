<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Jobs\RefreshTreeCopies;
use MDC\Jobs\ReleaseStaleDrafts;
use MDC\Plugin;
use MDC\Services\ActingField;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O plugin liga no subsite dos Mestres e na linha de comando; fora, na requisição web, fica só a volta ao subsite.
 */
class OnlyInTheSubsiteTest extends TestCase
{
    use OpportunityBuilder;
    use OutsideTheSubsite;
    use RequestFactory;
    use UserDirector;

    /** Os ganchos do plugin em qualquer lugar: as pastas, o tipo do nó da árvore e a volta ao subsite. */
    private const OFF_HOOKS = 6;

    private function hookCount(): int
    {
        $hooks = (fn () => $this->_hooks)->call($this->app->hooks);

        return array_sum(array_map(fn ($priorities) => array_sum(array_map('count', $priorities)), $hooks));
    }

    /** Tira do registro o controller, os jobs e um tipo de campo do programa, como num boot fora do subsite. */
    private function forgetTheProgramType(): void
    {
        (function () {
            unset($this->_register['registration_fields'][ActingField::SLUG], $this->_register['controllers']['mdc']);
            unset($this->_register['job_types'][ReleaseStaleDrafts::SLUG], $this->_register['job_types'][RefreshTreeCopies::SLUG]);
        })->call($this->app);
    }

    private function offersTheProgramType(): bool
    {
        return isset($this->app->getRegisteredRegistrationFieldTypes()[ActingField::SLUG]);
    }

    /** O plugin como numa requisição web. */
    private function onTheWeb(): Plugin
    {
        return new class extends Plugin {
            protected static function onTheCommandLine(): bool
            {
                return false;
            }
        };
    }

    /** Liga o plugin, como no boot, e devolve quantos ganchos ele acrescentou. */
    private function boot(callable $plugin): int
    {
        $before = $this->hookCount();
        $plugin()->register();

        return $this->hookCount() - $before;
    }

    /** Roda `$run` como numa requisição de outro subsite: o tema e a view do BaseV2. */
    private function onAnotherSite(callable $run): mixed
    {
        $active = $this->app->config['themes.active'];
        $this->app->config['themes.active'] = 'MapasCulturais\Themes\BaseV2';

        try {
            return $this->outsideTheSubsite($run);
        } finally {
            $this->app->config['themes.active'] = $active;
        }
    }

    private function createOpportunity(): Opportunity
    {
        return $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->getInstance();
    }

    function testOnAnotherSiteOnlyTheWayBackIsOn()
    {
        $this->forgetTheProgramType();

        $hooks = $this->onAnotherSite(fn () => $this->boot(fn () => $this->onTheWeb()));

        $this->assertSame(self::OFF_HOOKS, $hooks, 'As pastas do plugin, o tipo do nó da árvore e os quatro ganchos da volta');
        $this->assertFalse($this->offersTheProgramType(), 'Sem os tipos de campo do programa');
        $this->assertArrayNotHasKey('mdc', $this->app->getRegisteredControllers(), 'Sem as rotas do programa');
    }

    function testInTheSubsiteThePluginTurnsOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->boot(fn () => $this->onTheWeb()), 'As regras de tela ficam no tema');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testInTheEmbeddedScreensOfTheSubsiteThePluginStaysOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->outsideTheSubsite(fn () => $this->boot(fn () => $this->onTheWeb())), 'Com a view trocada pela da tela embutida');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testOnTheCommandLineThePluginTurnsOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->onAnotherSite(fn () => $this->boot(fn () => new Plugin())), 'Em qualquer domínio');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testOnAnotherSiteTheNoticeIsCreatedAsInTheCore()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->createOpportunity()->id;
        $this->onAnotherSite(fn () => $this->boot(fn () => $this->onTheWeb()));

        $this->login($this->app->repo('User')->find($manager->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('opportunity', 'index', payload: [
            'objectType' => 'agent',
            'ownerEntity' => $manager->profile->id,
            'name' => 'Edital criado pela rota',
            'type' => 1,
            'terms' => ['area' => ['Artes Visuais']],
        ]), false);

        $this->assertEquals(200, $this->app->response->getStatusCode(), (string) $this->app->response->getBody());
        $this->assertNotEmpty($this->app->repo('Opportunity')->findBy(['name' => 'Edital criado pela rota']));
    }
}
