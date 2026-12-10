<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MDC\Plugin;
use MDC\Services\MasterPublicData;
use MDC\Services\ProgramSeal;
use MestresDaCultura\Hooks\Masters;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\UserDirector;

/**
 * Fora do subsite dos Mestres, o plugin não mexe no core: cada caso confere que o gancho age com o tema dos Mestres e
 * não age fora dele.
 */
class OutsideTheSubsiteTest extends TestCase
{
    use OutsideTheSubsite;
    use UserDirector;

    /** O gancho termina a requisição (redireciona ou dá 404)? */
    private function stops(callable $apply): bool
    {
        // Cria a resposta em que o redirecionamento escreve.
        $this->app->response = new \Laminas\Diactoros\Response();

        try {
            $apply();
        } catch (\MapasCulturais\Exceptions\Halt | \MapasCulturais\Exceptions\NotFound) {
            return true;
        }

        return false;
    }

    function testTheEventSearchIsNotRedirected()
    {
        $apply = fn () => $this->stops(fn () => $this->app->applyHookBoundTo($this->app->controller('search'), 'GET(search.events):before'));

        $this->assertTrue($apply(), 'No subsite dos Mestres, a busca de eventos leva aos festejos');
        $this->assertFalse($this->outsideTheSubsite($apply), 'Fora dele, segue a do core');
    }

    function testAppsAreNotClosed()
    {
        $apply = fn () => $this->stops(fn () => $this->app->applyHookBoundTo($this->app->controller('app'), 'ALL(app.index):before'));

        $this->assertTrue($apply(), 'No subsite dos Mestres, os apps ficam fechados');
        $this->assertFalse($this->outsideTheSubsite($apply), 'Fora dele, abertos');
    }

    function testDisabledEntitiesOpenAsInTheCore()
    {
        $routes = [
            ['space', 'single', 'ALL(space.single):before'],
            ['project', 'single', 'ALL(project.single):before'],
            ['search', 'spaces', 'GET(search.spaces):before'],
            ['search', 'projects', 'GET(search.projects):before'],
            ['agent', 'single', 'GET(agent.single):before'],
        ];

        foreach ($routes as [$id, $action, $hook]) {
            $controller = $this->app->controller($id);
            $controller->action = $action;
            $apply = fn () => $this->stops(fn () => $this->app->applyHookBoundTo($controller, $hook));

            $this->assertTrue($apply(), "No subsite dos Mestres, {$hook} fica fechado");
            $this->assertFalse($this->outsideTheSubsite($apply), "Fora dele, {$hook} segue o core");
        }
    }

    function testTheProfileKeepsTheCoreCommunities()
    {
        $definition = $this->app->getRegisteredMetadataByMetakey('comunidadesTradicional', Agent::class);
        $original = $definition->options;
        $core = array_diff_key($original, array_flip(Plugin::TRADITIONAL_COMMUNITIES));

        try {
            $definition->options = $core;
            $this->outsideTheSubsite(fn () => Masters::addTheProgramCommunities());
            $this->assertSame($core, $definition->options, 'Fora do subsite dos Mestres, a lista é a do core');

            Masters::addTheProgramCommunities();
            $this->assertEmpty(array_diff(Plugin::TRADITIONAL_COMMUNITIES, array_keys($definition->options)), 'No subsite, com as do programa');
        } finally {
            $definition->options = $original;
        }
    }

    function testTheMasterPageTitleIsTheCoreOne()
    {
        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;

        $master = $this->userDirector->createUser()->profile;
        $this->app->disableAccessControl();
        $master->createSealRelation($seal, true, true);
        $this->app->enableAccessControl();
        $master->{MasterPublicData::KNOWN_AS} = 'Mestra Maria';

        $title = function () use ($master) {
            $title = 'Agente - Mapa';
            $this->app->view->controller = (object) ['requestedEntity' => $master];
            $this->app->applyHookBoundTo($this->app->view, 'view.title(agent.single)', [&$title]);

            return $title;
        };

        $this->assertStringContainsString('Mestra Maria', $title(), 'No subsite dos Mestres, o título leva o nome artístico');
        $this->assertSame('Agente - Mapa', $this->outsideTheSubsite($title), 'Fora dele, o título é o do core');
    }

    function testTheEventStatusIsEditedAsInTheCore()
    {
        $apply = function () {
            $data = ['status' => Event::STATUS_ENABLED, 'name' => 'Evento'];
            $this->app->applyHookBoundTo($this->app->controller('event'), 'PATCH(event.single):data', ['data' => &$data]);

            return $data;
        };

        $this->assertArrayNotHasKey('status', $apply(), 'No subsite dos Mestres, publicar é pela rota própria');
        $this->assertArrayHasKey('status', $this->outsideTheSubsite($apply), 'Fora dele, o PATCH do core muda a situação');
    }
}
