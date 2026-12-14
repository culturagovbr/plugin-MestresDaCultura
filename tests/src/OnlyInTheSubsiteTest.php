<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Subsite;
use MDC\Jobs\RefreshTreeCopies;
use MDC\Jobs\ReleaseStaleDrafts;
use MDC\Entities\Node;
use MDC\Plugin;
use MDC\Services\ActingField;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O plugin liga no subsite dos Mestres, no job dele e nos db-updates; fora, fica só a volta ao subsite.
 */
class OnlyInTheSubsiteTest extends TestCase
{
    use CapturesLog;
    use CreatesSubsites;
    use OpportunityBuilder;
    use OutsideTheSubsite;
    use RequestFactory;
    use RunsDbUpdate;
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

    /** O plugin como no processo dos db-updates. */
    private function inTheDbUpdates(): Plugin
    {
        return new class extends Plugin {
            protected static function inTheDbUpdates(): bool
            {
                return true;
            }
        };
    }

    /** Os subsites dos jobs do programa agendados. */
    private function jobSubsites(string $slug): array
    {
        return array_map('intval', $this->app->conn->fetchFirstColumn('SELECT subsite_id FROM job WHERE name = ?', [$slug]));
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

    /** Roda `$run` como o cron roda o job de um subsite: o tema do site principal e o subsite do job. */
    private function inTheJobOf(int $subsiteId, callable $run): mixed
    {
        $set = fn (?Subsite $subsite) => (fn () => $this->subsite = $subsite)->call($this->app);
        $before = (fn () => $this->subsite)->call($this->app);
        $set($this->app->em->getReference(Subsite::class, $subsiteId));

        try {
            return $this->onAnotherSite($run);
        } finally {
            $set($before);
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

    // Também na linha de comando: o job de outro subsite sobe com o tema dele.
    function testOnAnotherSiteOnlyTheWayBackIsOn()
    {
        $this->forgetTheProgramType();

        $hooks = $this->onAnotherSite(fn () => $this->boot(fn () => new Plugin()));

        $this->assertSame(self::OFF_HOOKS, $hooks, 'As pastas do plugin, o tipo do nó da árvore e os quatro ganchos da volta');
        $this->assertFalse($this->offersTheProgramType(), 'Sem os tipos de campo do programa');
        $this->assertArrayNotHasKey('mdc', $this->app->getRegisteredControllers(), 'Sem as rotas do programa');
    }

    function testInTheSubsiteThePluginTurnsOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->boot(fn () => new Plugin()), 'As regras de tela ficam no tema');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testInTheEmbeddedScreensOfTheSubsiteThePluginStaysOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->outsideTheSubsite(fn () => $this->boot(fn () => new Plugin())), 'Com a view trocada pela da tela embutida');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testInTheDbUpdatesOnlyTheRegistrationTurnsOn()
    {
        $this->forgetTheProgramType();

        $this->assertSame(self::OFF_HOOKS, $this->onAnotherSite(fn () => $this->boot(fn () => $this->inTheDbUpdates())), 'Sem os ganchos do tema');
        $this->assertTrue($this->offersTheProgramType());
    }

    function testAMastersJobRegistersTheProgramOnce()
    {
        $this->forgetTheProgramType();
        $masters = $this->createSubsite('MestresDaCultura');

        $this->inTheJobOf($masters, function () {
            $this->app->applyHookBoundTo($this->app, 'app.executeJob:before');
            $this->app->applyHookBoundTo($this->app, 'app.executeJob:before');
        });

        $this->assertTrue($this->offersTheProgramType());
        $this->assertNotNull($this->app->getRegisteredJobType(ReleaseStaleDrafts::SLUG), 'Com o tipo do job registrado');
    }

    function testAnotherSubsiteJobLeavesTheProgramOff()
    {
        $this->forgetTheProgramType();
        $other = $this->createSubsite('Pnab');

        $this->inTheJobOf($other, fn () => $this->app->applyHookBoundTo($this->app, 'app.executeJob:before'));

        $this->assertFalse($this->offersTheProgramType());
        $this->assertNull($this->app->getRegisteredJobType(ReleaseStaleDrafts::SLUG));
    }

    function testTheBridgeOnlyServesTheEmbeddedScreenOfTheSubsite()
    {
        $this->assertFalse(Plugin::needsTheBridge(), 'Na tela dos Mestres, o tema liga');
        $this->assertTrue($this->outsideTheSubsite(fn () => Plugin::needsTheBridge()), 'Na tela embutida do subsite');
        $this->assertFalse($this->onAnotherSite(fn () => Plugin::needsTheBridge()), 'Fora do subsite, nem na linha de comando');
    }

    function testTheProgramJobsAreScheduledInTheMastersSubsite()
    {
        $this->createSubsite('Pnab');
        $masters = $this->createSubsite('MestresDaCultura');

        $this->assertTrue(ReleaseStaleDrafts::schedule());
        $this->assertTrue(RefreshTreeCopies::queueAll());

        $this->assertSame([$masters], $this->jobSubsites(ReleaseStaleDrafts::SLUG));
        $this->assertSame(array_fill(0, count(Node::TREES), $masters), $this->jobSubsites(RefreshTreeCopies::SLUG));
    }

    function testTheUpdateMovesTheProgramJobsToTheMastersSubsite()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $other = $this->createSubsite('Pnab');
        $this->createSubsite('MestresDaCultura');
        $this->app->conn->insert('job', ['id' => 'preso', 'name' => ReleaseStaleDrafts::SLUG, 'iterations' => 1, 'iterations_count' => 0, 'interval_string' => '', 'create_timestamp' => date('Y-m-d H:i:s'), 'next_execution_timestamp' => date('Y-m-d H:i:s'), 'metadata' => '{}', 'status' => 1, 'subsite_id' => $other]);
        $this->app->conn->insert('job', ['id' => 'pendente', 'name' => RefreshTreeCopies::SLUG, 'iterations' => 1, 'iterations_count' => 0, 'interval_string' => '', 'create_timestamp' => date('Y-m-d H:i:s'), 'next_execution_timestamp' => date('Y-m-d H:i:s'), 'metadata' => '{}', 'status' => 0, 'subsite_id' => $other]);
        $masters = Plugin::subsite()->id;

        $this->runUpdate('mdc: leva os jobs do programa para o subsite dos Mestres', $this->createOpportunity());

        $this->assertSame([$masters], $this->jobSubsites(ReleaseStaleDrafts::SLUG), 'A devolução presa é agendada de novo nos Mestres');
        $this->assertSame(0, (int) $this->app->conn->fetchOne('SELECT status FROM job WHERE name = ?', [ReleaseStaleDrafts::SLUG]));
        $this->assertSame([$masters], $this->jobSubsites(RefreshTreeCopies::SLUG), 'O recálculo pendente muda de subsite');
    }

    function testAnInactiveMastersSubsiteIsNotUsed()
    {
        $inactive = $this->createSubsite('MestresDaCultura');
        $this->app->conn->update('subsite', ['status' => 0], ['id' => $inactive]);

        $this->assertNull(Plugin::subsite());
    }

    function testWithoutTheMastersSubsiteTheProgramJobsWait()
    {
        $this->createSubsite('Pnab');

        $this->assertFalse(ReleaseStaleDrafts::schedule());
        $this->assertFalse(RefreshTreeCopies::queueAll());
        $this->assertSame([], $this->jobSubsites(ReleaseStaleDrafts::SLUG));
        $this->assertSame([], $this->jobSubsites(RefreshTreeCopies::SLUG));
    }

    function testOnAnotherSiteTheNoticeIsCreatedAsInTheCore()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->createOpportunity()->id;
        $this->onAnotherSite(fn () => $this->boot(fn () => new Plugin()));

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
