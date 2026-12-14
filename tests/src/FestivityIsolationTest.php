<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O subsite dos Mestres com as duas oportunidades do programa: a dos festejos abre como a das mestras, cada uma decide
 * as próprias páginas fechadas, e uma terceira oportunidade segue de fora.
 */
class FestivityIsolationTest extends TestCase
{
    use OpportunityBuilder;
    use ProgramOpportunity;
    use ProgramSubsite;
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

    private function createThirdOpportunity(): Opportunity
    {
        $superAdmin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($superAdmin);

        return $this->opportunityBuilder
            ->reset(owner: $superAdmin->profile, owner_entity: $superAdmin->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->getInstance();
    }

    private function registrationOf(User $user, Opportunity $opportunity): Registration
    {
        $this->login($user);

        $registration = new Registration;
        $registration->opportunity = $this->app->repo('Opportunity')->find($opportunity->id);
        $registration->owner = $user->profile;
        $registration->save(true);
        $this->app->conn->executeStatement('UPDATE registration SET status = :sent WHERE id = :id', ['sent' => Registration::STATUS_SENT, 'id' => $registration->id]);

        return $registration;
    }

    private function as(User $user): void
    {
        $this->login($this->app->repo('User')->find($user->id));
    }

    /** @return array{int, string} status e Location */
    private function get(string $controller, string $action, array $args): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->GET($controller, $action, $args), false);

        return [$this->app->response->getStatusCode(), $this->app->response->getHeaderLine('Location')];
    }

    /** @return array<string, mixed> o resultado da API, com o status em `status` */
    private function api(string $path, array $query): array
    {
        $this->app->reset();
        $this->app->run(new ServerRequest(method: 'GET', uri: $path, queryParams: $query), false);

        return ['status' => $this->app->response->getStatusCode(), 'body' => json_decode((string) $this->app->response->getBody(), true)];
    }

    /** @return int[] as inscrições que a API de inscrições devolve a quem está logado */
    private function visibleRegistrations(): array
    {
        return array_column($this->api('/api/registration/find', ['@select' => 'id'])['body'] ?: [], 'id');
    }

    /** @return array<string, mixed> as páginas fechadas que a tela entrega a quem está logado */
    private function closedPagesOn(string $controller, string $action, array $args = []): array
    {
        $this->get($controller, $action, $args);

        return $this->app->view->jsObject['config']['mdcClosedPages'] ?? [];
    }

    function testTheManagerOpensTheFestivityRegistrations()
    {
        $this->as($this->userDirector->createUser('admin'));

        [$status] = $this->get('opportunity', 'registrations', [$this->festivities->id]);
        $this->assertSame(200, $status, 'O gestor abre as inscrições dos festejos');
    }

    function testTheCommitteeOpensTheFestivityEvaluations()
    {
        $moderator = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->repo('Opportunity')->find($this->festivities->id)->evaluationMethodConfiguration
            ->createAgentRelation($this->app->repo('Agent')->find($moderator->profile->id), 'Moderação', true);

        $this->as($moderator);
        [$status] = $this->get('opportunity', 'userEvaluations', [$this->festivities->id]);
        $this->assertSame(200, $status, 'A comissão abre as avaliações dos festejos');
    }

    function testTheRegistrationApiBringsBothOpportunitiesToWhoMaySeeThem()
    {
        $third = $this->createThirdOpportunity();
        $festivityOwner = $this->userDirector->createUser();
        $masterOwner = $this->userDirector->createUser();
        $festivity = $this->registrationOf($festivityOwner, $this->festivities);
        $master = $this->registrationOf($masterOwner, $this->masters);
        $foreign = $this->registrationOf($this->userDirector->createUser(), $third);

        $this->as($this->userDirector->createUser('admin'));
        $managed = $this->visibleRegistrations();
        $this->assertContains($festivity->id, $managed, 'A gestão vê a inscrição de festejo');
        $this->assertContains($master->id, $managed, 'E a de mestra');
        $this->assertNotContains($foreign->id, $managed, 'E nenhuma de uma terceira oportunidade');

        $this->as($festivityOwner);
        $this->assertSame([$festivity->id], $this->visibleRegistrations(), 'O dono vê só a dele');

        $this->as($this->userDirector->createUser());
        $this->assertSame([], $this->visibleRegistrations(), 'Quem não é dono, comissão nem gestão não vê nenhuma');
    }

    function testAnApiActionOfAThirdOpportunityReturnsNothing()
    {
        $third = $this->createThirdOpportunity();
        $this->as($this->userDirector->createUser('admin'));

        $this->assertSame(404, $this->api('/api/opportunity/findRegistrations', ['@opportunity' => $third->id])['status'], 'A terceira oportunidade não devolve dados');
        $this->assertSame(200, $this->api('/api/opportunity/findRegistrations', ['@opportunity' => $this->festivities->id])['status'], 'A dos festejos responde');
        $this->assertSame(200, $this->api('/api/opportunity/findRegistrations', ['@opportunity' => $this->masters->id])['status'], 'A das mestras responde');
    }

    function testOutsideTheSubsiteTheFestivityLeavesTheSearchAndGoesToTheSubsite()
    {
        $subsite = $this->createProgramSubsite($this->masters->owner->id);
        $this->putInSubsite('opportunity', $this->masters->id, $subsite);
        $this->putInSubsite('opportunity', $this->festivities->id, $subsite);
        $third = $this->createThirdOpportunity();
        $this->as($this->userDirector->createUser());

        $this->app->reset();
        $this->app->run(new ServerRequest(
            method: 'GET',
            uri: '/api/opportunity/find',
            queryParams: ['@select' => 'id'],
            headers: ['X-Requested-With' => 'XMLHttpRequest', 'Referer' => $this->app->createUrl('search', 'opportunities')],
        ), false);
        $found = array_column(json_decode((string) $this->app->response->getBody(), true) ?: [], 'id');

        $this->assertNotContains($this->festivities->id, $found, 'A busca de fora não traz os festejos');
        $this->assertNotContains($this->masters->id, $found, 'Nem as mestras');
        $this->assertContains($third->id, $found);

        [$status, $location] = $this->get('opportunity', 'single', [$this->festivities->id]);
        $this->assertContains($status, [301, 302, 303, 307], 'A página dos festejos aberta fora redireciona');
        $this->assertStringStartsWith($this->app->repo('Subsite')->find($subsite)->getSubsiteUrl(), $location, 'Para o subsite dos Mestres');
    }

    function testEachOpportunityDecidesItsOwnClosedPagesAndPanelRedirect()
    {
        $manager = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->repo('Opportunity')->find($this->festivities->id)
            ->createAgentRelation($this->app->repo('Agent')->find($manager->profile->id), 'group-admin', true);

        $this->as($manager);
        $closed = $this->closedPagesOn('opportunity', 'single', [$this->festivities->id]);
        $this->assertSame(200, $this->app->response->getStatusCode(), 'Quem controla os festejos vê a página deles');
        $this->assertNotContains('opportunity', $closed['types'] ?? [], 'Controla uma: as oportunidades não fecham todas');
        $this->assertContains($this->masters->id, $closed['opportunities'] ?? [], 'A das mestras fica sem link');
        $this->assertNotContains($this->festivities->id, $closed['opportunities'] ?? [], 'A dos festejos fica com link');

        [$status, $location] = $this->get('opportunity', 'single', [$this->masters->id]);
        $this->assertSame(302, $status, 'Da página das mestras, que não controla, vai para o painel');
        $this->assertSame($this->app->createUrl('panel', 'index'), $location);

        $mastersManager = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->repo('Opportunity')->find($this->masters->id)
            ->createAgentRelation($this->app->repo('Agent')->find($mastersManager->profile->id), 'group-admin', true);

        $this->as($mastersManager);
        [$status, $location] = $this->get('opportunity', 'single', [$this->festivities->id]);
        $this->assertSame(302, $status, 'Quem controla só as mestras vai da página dos festejos para o painel');
        $this->assertSame($this->app->createUrl('panel', 'index'), $location);
        $closed = $this->closedPagesOn('panel', 'index');
        $this->assertContains($this->festivities->id, $closed['opportunities'] ?? [], 'E os festejos ficam sem link');
        $this->assertContains($this->festivities->lastPhase->id, $closed['opportunities'] ?? [], 'Com as fases');
        $this->assertNotContains($this->masters->id, $closed['opportunities'] ?? []);

        $this->as($this->userDirector->createUser());
        $this->assertContains('opportunity', $this->closedPagesOn('panel', 'index')['types'] ?? [], 'Quem não controla nenhuma tem as oportunidades fechadas');
    }

    function testWhoControlsBothHasNoOpportunityClosed()
    {
        $this->as($this->userDirector->createUser('admin'));
        $closed = $this->closedPagesOn('panel', 'index');

        $this->assertNotContains('opportunity', $closed['types'] ?? []);
        $this->assertSame([], $closed['opportunities'] ?? null);
    }

    function testTheApiActionsRefuseAThirdOpportunityHiddenInTheParameters()
    {
        $third = $this->createThirdOpportunity();
        $this->as($this->userDirector->createUser('admin'));

        $this->assertSame(404, $this->api('/api/opportunity/phase', ['@opportunity' => ['id' => $third->id]])['status'], 'Em lista');
        $this->assertSame(404, $this->api('/api/opportunity/phase', ['@opportunity' => "{$third->id}x"])['status'], 'Fora do formato');
        $this->assertSame(404, $this->api('/api/opportunity/recalculateEligible', ['@opportunity' => $this->festivities->id, 'id' => $third->id])['status'], 'Com id diferente');
        $this->assertSame(404, $this->api('/api/opportunity/recalculateEligible', ['id' => "{$third->id}x"])['status'], 'Com id fora do formato');
        $this->assertSame(200, $this->api('/api/opportunity/phase', ['@opportunity' => $this->festivities->id])['status'], 'A dos festejos responde');
    }

    function testTheSaasSuperAdminApiStaysInTheSubsite()
    {
        $third = $this->createThirdOpportunity();
        $this->putInSubsite('opportunity', $third->id, $this->createProgramSubsite($third->owner->id));
        $this->as($this->userDirector->createUser('saasSuperAdmin'));

        $this->assertSame(404, $this->api('/api/opportunity/phase', ['@opportunity' => $third->id])['status'], 'A de outro subsite não responde');
        $this->assertSame(200, $this->api('/api/opportunity/phase', ['@opportunity' => $this->festivities->id])['status']);
    }

    function testAPhasePageOfTheFestivitiesOpens()
    {
        $this->as($this->userDirector->createUser('admin'));
        [$status] = $this->get('opportunity', 'single', [$this->festivities->lastPhase->id]);

        $this->assertContains($status, [200, 302], 'A fase dos festejos abre');
    }

    function testReopeningEvaluationsOfAThirdOpportunityIsRefused()
    {
        $third = $this->createModeratedOpportunity();
        $admin = $this->userDirector->createUser('admin');
        $this->as($admin);

        $this->app->reset();
        $this->app->run($this->requestFactory->POST('opportunity', 'reopenEvaluations', [], ['opportunityId' => $third->id, 'uid' => $admin->id]), false);

        $this->assertSame(404, $this->app->response->getStatusCode(), 'A oportunidade no corpo do pedido também é conferida');
    }
}
