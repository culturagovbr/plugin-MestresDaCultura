<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\App;
use MapasCulturais\i;

/**
 * Painel no subsite dos Mestres: atalhos da gestão e da moderação no menu, blocos de cada papel, a mestra levada
 * ao painel, o destino do cadastro esquecido depois do login e só as telas do programa abertas para quem não é admin.
 */
final class PanelMenu
{
    /**
     * Telas do painel que abrem para quem não é admin, com todo item do menu da mestra; as que não abrem para ninguém
     * ficam em Plugin::UNUSED_PANEL_SCREENS.
     */
    const OPEN_SCREENS = [
        'index', 'my-account', 'deleteaccount', 'terms', 'requireauth', 'registrations', 'evaluations',
        'mdc-tree-curation', 'mdc-committee',
    ];

    static function register(Plugin $plugin): void
    {
        self::addManagementShortcuts($plugin);
        self::addModerationShortcuts($plugin);
        self::closeOtherPanelScreens($plugin);
        self::showRoleBlocksInThePanel($plugin);
        self::sendTheMasterToThePanel($plugin);
        self::forgetTheProgramDestinationAfterLogin($plugin);
    }

    // Apaga da sessão o destino do cadastro dos Mestres (com ou sem a ação index) quando o login o lê.
    private static function forgetTheProgramDestinationAfterLogin(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('auth.redirectUrl', function () use ($app) {
            $key = 'mapasculturais.auth.redirect_path';
            $route = fn ($url): string => implode('/', array_filter(explode('/', (string) parse_url((string) $url, PHP_URL_PATH))));
            $program = $route($app->createUrl('mdc', 'index'));

            if (isset($_SESSION[$key]) && in_array($route($_SESSION[$key]), [$program, "{$program}/index"], true)) {
                unset($_SESSION[$key]);
            }
        });
    }

    // Quem controla uma oportunidade do programa ganha no menu do painel um grupo de atalhos dela: cadastros,
    // avaliações e comissão.
    private static function addManagementShortcuts(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('panel.nav', function (&$nav) use ($program) {
            if (!Plugin::isTheme()) {
                return;
            }

            $groups = [];

            foreach ($program->controlled() as $candidate) {
                $titles = Services\PanelSummary::titles($candidate);
                $groups[$titles['managementGroup']] = ['label' => $titles['management'], 'column' => 'left', 'items' => Services\PanelSummary::shortcuts($candidate->get())];
            }

            if (!$groups) {
                return;
            }

            // Depois dos festejos, o último grupo do programa no menu do tema.
            $position = array_search('mdc-festejos', array_keys($nav), true);
            $nav = $position === false ? $groups + $nav : array_slice($nav, 0, $position + 1, true) + $groups + $nav;
        }, 1001);

        // O atalho da comissão leva à aba de fases da edição da oportunidade pedida; sem id, a primeira que a pessoa
        // controla.
        $app->hook('GET(panel.mdc-committee)', function () use ($app, $program) {
            /** @var \MapasCulturais\Controllers\Panel $this */
            $this->requireAuthentication();

            $requested = (int) ($this->data['id'] ?? 0);
            $controlled = array_map(fn ($candidate) => $candidate->get(), $program->controlled());
            $opportunity = $requested
                ? (current(array_filter($controlled, fn ($opportunity) => $opportunity->id === $requested)) ?: null)
                : ($controlled[0] ?? null);

            if (!Plugin::isTheme() || !$opportunity) {
                $app->pass();
            }

            $app->redirect($app->createUrl('opportunity', 'edit', [$opportunity->id]) . '#config');
        });
    }

    // No subsite dos Mestres, "Minhas avaliações" leva à moderação das mestras quem é moderador dela e some para os
    // demais; a moderação dos festejos fica no grupo dos festejos; o saasSuperAdmin mantém o menu do core.
    private static function addModerationShortcuts(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('panel.nav', function (&$nav) use ($app, $program) {
            if (!Plugin::isTheme() || $app->user->is('saasSuperAdmin')) {
                return;
            }

            // O atalho de cada comissão, pelo grupo do tema em que entra.
            $shortcuts = [];

            foreach ($program->configured() as $candidate) {
                if ($phase = $candidate->moderatedBy($app->user)) {
                    $titles = Services\PanelSummary::titles($candidate);
                    $shortcuts[$titles['moderationGroup']] = ['route' => 'opportunity/userEvaluations', 'params' => [$phase->id], 'icon' => 'opportunity', 'label' => $titles['moderation']];
                }
            }

            // O das mestras no lugar de "Minhas avaliações", que sai para os demais.
            $masters = $shortcuts['mdc-mestres'] ?? null;
            unset($shortcuts['mdc-mestres']);

            foreach ($nav as &$group) {
                if (isset($group['items'])) {
                    $items = array_map(fn ($item) => ($item['route'] ?? '') === 'panel/evaluations' ? $masters : $item, $group['items']);
                    $group['items'] = array_values(array_filter($items));
                }
            }
            unset($group);

            // O dos festejos no grupo deles; sem o grupo, ele é criado.
            foreach ($shortcuts as $key => $shortcut) {
                $nav[$key] ??= ['label' => i::__('Festejos Populares'), 'column' => 'left', 'items' => []];
                $nav[$key]['items'][] = $shortcut;
            }
        }, 1001);
    }

    // No subsite, quem não é admin só abre as telas do programa; as não usadas, e o controlador `app`, não abrem para
    // ninguém.
    private static function closeOtherPanelScreens(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('GET(panel.<<*>>):before', function () use ($app) {
            $action = strtolower($this->action);

            if (Plugin::isTheme() && in_array($action, Plugin::UNUSED_PANEL_SCREENS, true)) {
                $app->pass();
            }

            if (Plugin::appliesToCurrentUser() && !in_array($action, self::OPEN_SCREENS, true)) {
                $app->pass();
            }

            // A tela de eventos fica só com o saasSuperAdmin.
            if (Plugin::isTheme() && $action === 'events' && !$app->user->is('saasSuperAdmin')) {
                $app->pass();
            }
        });

        $app->hook('ALL(app.<<*>>):before', function () use ($app) {
            if (Plugin::isTheme()) {
                $app->pass();
            }
        });
    }

    // Blocos de cada papel no painel, antes de "Meus cadastros" (Services\PanelSummary).
    private static function showRoleBlocksInThePanel(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('template(panel.index.mdc-role-blocks):before', function () use ($app, $plugin) {
            $summary = (new Services\PanelSummary($plugin->programOpportunities()))->for($app->user);

            if (!$summary['moderation'] && !$summary['management']) {
                return;
            }

            $this->import('mdc-panel-summary');
            $json = htmlspecialchars(json_encode($summary), ENT_QUOTES);

            echo "<mdc-panel-summary :summary=\"{$json}\"></mdc-panel-summary>";
        });
    }

    // Quem não controla a oportunidade do programa pedida vai da página dela para o painel; quem a controla vê a
    // página.
    private static function sendTheMasterToThePanel(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('GET(opportunity.single):before', function () use ($app, $program) {
            $opportunity = $this->requestedEntity;

            // Aberta em outro subsite, quem leva ao subsite dos Mestres é SubsiteIsolation::keepTheProgramOnItsSite.
            if (Plugin::isTheme() && $program->matches($opportunity)
                && Services\SubsiteRedirect::isCurrent($opportunity->subsite) && !$opportunity->canUser('@control')) {
                $app->redirect($app->createUrl('panel', 'index'));
            }
        });
    }
}
