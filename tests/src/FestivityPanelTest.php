<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\PanelSummary;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O painel com as duas oportunidades do programa: um atalho e um bloco de moderação por comissão, um grupo e um resumo
 * de gestão por oportunidade, e a rota da comissão de cada uma.
 */
class FestivityPanelTest extends TestCase
{
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RequestFactory;
    use UserDirector;

    private Opportunity $masters;

    private Opportunity $festivities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->masters = $this->createProgramOpportunity();
        $this->festivities = $this->createFestivityOpportunity();
    }

    private function moderatorOf(Opportunity ...$opportunities): User
    {
        $moderator = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));

        foreach ($opportunities as $opportunity) {
            $this->app->repo('Opportunity')->find($opportunity->id)->evaluationMethodConfiguration
                ->createAgentRelation($this->app->repo('Agent')->find($moderator->profile->id), 'Moderação', true);
        }

        return $moderator;
    }

    private function managerOf(Opportunity $opportunity): User
    {
        $manager = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->repo('Opportunity')->find($opportunity->id)
            ->createAgentRelation($this->app->repo('Agent')->find($manager->profile->id), 'group-admin', true);

        return $manager;
    }

    private function as(User $user): void
    {
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($user->id));
    }

    private function nav(): array
    {
        $nav = [];
        $this->app->applyHook('panel.nav', [&$nav]);

        return $nav;
    }

    /** @return array<string, array{string, array}> os itens de um grupo do menu, pelo rótulo: rota e parâmetros */
    private function itemsOf(array $nav, string $group): array
    {
        return array_column(array_map(fn ($item) => [$item['label'], [$item['route'], $item['params'] ?? []]], $nav[$group]['items'] ?? []), 1, 0);
    }

    /** @return string[] as rotas de todos os itens do menu */
    private function routesOf(array $nav): array
    {
        return array_merge(...array_map(fn ($group) => array_column($group['items'] ?? [], 'route'), array_values($nav)));
    }

    /** @return array{int, string} status e Location */
    private function committee(?int $id): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('panel', 'mdc-committee', $id ? [$id] : []), false);

        return [$this->app->response->getStatusCode(), $this->app->response->getHeaderLine('Location')];
    }

    function testTheModeratorOfBothSeesAShortcutAndABlockForEachCommittee()
    {
        $this->as($this->moderatorOf($this->masters, $this->festivities));
        $nav = $this->nav();

        $this->assertSame(['opportunity/userEvaluations', [$this->masters->id]], $this->itemsOf($nav, 'mdc-mestres')['Moderação de Mestras e Mestres'] ?? null, 'A das mestras, no grupo das mestras');
        $this->assertSame(['opportunity/userEvaluations', [$this->festivities->id]], $this->itemsOf($nav, 'mdc-festejos')['Moderação de Festejos Populares'] ?? null, 'A dos festejos, no grupo dos festejos');

        $blocks = (new PanelSummary())->for($this->app->user)['moderation'];
        $this->assertSame(['Moderação de Mestras e Mestres', 'Moderação de Festejos Populares'], array_column($blocks, 'title'), 'Um bloco por comissão');
    }

    function testWhoIsNotInTheFestivityCommitteeDoesNotSeeItsShortcut()
    {
        $this->as($this->moderatorOf($this->masters));
        $nav = $this->nav();

        $this->assertArrayNotHasKey('Moderação de Festejos Populares', $this->itemsOf($nav, 'mdc-festejos'));
        $this->assertArrayHasKey('Moderação de Mestras e Mestres', $this->itemsOf($nav, 'mdc-mestres'), 'A das mestras segue igual');

        $this->as($this->moderatorOf($this->festivities));
        $nav = $this->nav();
        $this->assertArrayNotHasKey('Moderação de Mestras e Mestres', $this->itemsOf($nav, 'mdc-mestres'), 'Só da dos festejos: sem a moderação das mestras');
        $this->assertArrayHasKey('Moderação de Festejos Populares', $this->itemsOf($nav, 'mdc-festejos'), 'Com a dos festejos no grupo deles');
        $this->assertNotContains('panel/evaluations', $this->routesOf($nav), 'Sem "Minhas avaliações"');
    }

    function testTheSaasSuperAdminKeepsTheCoreModerationMenuAndSeesBothManagements()
    {
        $this->as($this->userDirector->createUser('saasSuperAdmin'));
        $nav = $this->nav();

        $this->assertArrayHasKey('mdc-gestao', $nav);
        $this->assertArrayHasKey('mdc-gestao-festejos', $nav);
        $this->assertArrayNotHasKey('Moderação de Festejos Populares', $this->itemsOf($nav, 'mdc-festejos'));
    }

    function testTheManagerSeesAGroupAndASummaryForEachOpportunity()
    {
        $this->as($this->userDirector->createUser('admin'));
        $nav = $this->nav();

        $this->assertSame('Gestão de Mestras e Mestres', $nav['mdc-gestao']['label'] ?? null);
        $this->assertSame('Gestão de Festejos Populares', $nav['mdc-gestao-festejos']['label'] ?? null);
        $this->assertSame(['panel/mdc-committee', [$this->festivities->id]], $this->itemsOf($nav, 'mdc-gestao-festejos')['Comissão de moderação'] ?? null, 'A comissão dos festejos pelo id dela');

        $management = (new PanelSummary())->for($this->app->user)['management'];
        $this->assertSame(['Gestão de Mestras e Mestres', 'Gestão de Festejos Populares'], array_column($management, 'title'), 'Um resumo por oportunidade');
        $this->assertSame(['Devolvido à Mestra ou ao Mestre', 'Devolvido ao dono'], array_map(fn ($block) => $block['labels']['returned'], $management), 'Com o rótulo da devolução de cada uma');
    }

    function testEachSummaryCountsItsOwnOpportunity()
    {
        $owner = $this->userDirector->createUser();
        $this->login($owner);
        $registration = new Registration;
        $registration->opportunity = $this->app->repo('Opportunity')->find($this->festivities->id);
        $registration->owner = $owner->profile;
        $registration->save(true);
        $this->app->conn->executeStatement('UPDATE registration SET status = :sent WHERE id = :id', ['sent' => Registration::STATUS_SENT, 'id' => $registration->id]);

        $this->as($this->userDirector->createUser('admin'));
        [$masters, $festivities] = (new PanelSummary())->for($this->app->user)['management'];
        $this->assertSame(0, $masters['counts']['waiting'], 'O cadastro de festejo não conta nas mestras');
        $this->assertSame(1, $festivities['counts']['waiting'], 'Conta nos festejos');

        $this->as($this->managerOf($this->masters));
        $this->assertSame(['Gestão de Mestras e Mestres'], array_column((new PanelSummary())->for($this->app->user)['management'], 'title'), 'Quem controla só as mestras tem um resumo só');
    }

    function testTheCommitteeRouteOpensEachOpportunityToWhoControlsIt()
    {
        $this->as($this->userDirector->createUser('admin'));
        [$status, $location] = $this->committee($this->festivities->id);
        $this->assertContains($status, [301, 302, 303, 307]);
        $this->assertSame($this->app->createUrl('opportunity', 'edit', [$this->festivities->id]) . '#config', $location, 'Para a edição dos festejos');

        $this->as($this->managerOf($this->masters));
        [$status] = $this->committee($this->festivities->id);
        $this->assertSame(404, $status, 'Quem controla só as mestras não abre a comissão dos festejos');

        $nav = $this->nav();
        $this->assertArrayHasKey('mdc-gestao', $nav, 'A gestão das mestras segue igual');
        $this->assertArrayNotHasKey('mdc-gestao-festejos', $nav);

        [$status, $location] = $this->committee(null);
        $this->assertContains($status, [301, 302, 303, 307], 'Sem id, a comissão que a pessoa controla');
        $this->assertSame($this->app->createUrl('opportunity', 'edit', [$this->masters->id]) . '#config', $location);
    }

    function testTheCommitteeRouteRefusesAnOpportunityOutsideTheProgram()
    {
        $superAdmin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($superAdmin);
        $other = $this->opportunityBuilder
            ->reset(owner: $superAdmin->profile, owner_entity: $superAdmin->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->getInstance();

        $this->as($this->userDirector->createUser('admin'));
        [$status] = $this->committee($other->id);
        $this->assertSame(404, $status, 'A comissão de fora do programa não abre, mesmo a quem a controla');
    }
}
