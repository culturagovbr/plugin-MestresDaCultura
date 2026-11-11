<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A rota de status em lote do core recusa as inscrições das oportunidades do programa; o PATCH de status de uma
 * inscrição segue pelo tratamento comum da aprovação.
 */
class ProgramBatchStatusTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use OutsideTheSubsite;
    use ProgramOpportunity;
    use RequestFactory;
    use UserDirector;

    private Opportunity $masters;

    private Opportunity $festivities;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // O festejo aprovado sem o nome vai ao log.
        $this->captureLog();

        $this->masters = $this->createProgramOpportunity();
        $this->festivities = $this->createFestivityOpportunity();
        $this->admin = $this->userDirector->createUser('admin');
        $this->login($this->admin);
        $seal = (new SealBuilder)->reset($this->admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
    }

    private function sentRegistrationIn(Opportunity $opportunity): Registration
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $registration = new Registration;
        $registration->opportunity = $this->app->repo('Opportunity')->find($opportunity->id);
        $registration->owner = $user->profile;
        $registration->save(true);
        $this->app->conn->executeStatement('UPDATE registration SET status = :sent WHERE id = :id', ['sent' => Registration::STATUS_SENT, 'id' => $registration->id]);

        return $registration;
    }

    private function statusOf(Registration $registration): int
    {
        return (int) $this->app->conn->fetchOne('SELECT status FROM registration WHERE id = ?', [$registration->id]);
    }

    // Com o id de uma inscrição no endereço, o pedido chega à ação do core; as que mudam vão em `evaluations`.
    private function batchApprove(Registration ...$registrations): int
    {
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($this->admin->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', 'setMultipleStatus', [$registrations[0]->id], [
            'evaluations' => array_map(fn ($registration) => ['reg_id' => (string) $registration->id, 'result' => (string) Registration::STATUS_APPROVED], $registrations),
        ]), false);

        return $this->app->response->getStatusCode();
    }

    private function patchStatus(Registration $registration, int $status): void
    {
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($this->admin->id));
        $this->app->reset();
        $uri = parse_url($this->app->createUrl('registration', 'single', [$registration->id]), PHP_URL_PATH);
        $this->app->run(new ServerRequest(method: 'PATCH', uri: $uri, headers: ['X-Requested-With' => 'XMLHttpRequest'], parsedBody: ['status' => $status]), false);
    }

    function testTheBatchRouteRefusesTheProgramRegistrations()
    {
        foreach (['das mestras' => $this->masters, 'dos festejos' => $this->festivities] as $which => $opportunity) {
            $registration = $this->sentRegistrationIn($opportunity);

            $this->assertSame(403, $this->batchApprove($registration), "A inscrição {$which} é recusada");
            $this->assertSame(Registration::STATUS_SENT, $this->statusOf($registration), 'E o status não muda');
        }
    }

    function testTheBatchRouteIsRefusedAlsoOutsideTheSubsite()
    {
        $registration = $this->sentRegistrationIn($this->festivities);

        $this->assertSame(403, $this->outsideTheSubsite(fn () => $this->batchApprove($registration)), 'Fora do subsite, também é recusada');
        $this->assertSame(Registration::STATUS_SENT, $this->statusOf($registration), 'E o status não muda');
    }

    function testAMixedBatchIsRefusedWhole()
    {
        $foreign = $this->sentRegistrationIn($this->createModeratedOpportunity());
        $festivity = $this->sentRegistrationIn($this->festivities);

        $this->assertSame(403, $this->batchApprove($foreign, $festivity));
        $this->assertSame(Registration::STATUS_SENT, $this->statusOf($foreign), 'A de fora do programa também não muda');
        $this->assertSame(Registration::STATUS_SENT, $this->statusOf($festivity));
    }

    function testAPhaseRegistrationOfTheProgramIsRefused()
    {
        $phase = $this->sentRegistrationIn($this->app->repo('Opportunity')->find($this->festivities->id)->lastPhase);

        $this->assertSame(403, $this->batchApprove($phase), 'A inscrição de uma fase dos festejos é recusada');
        $this->assertSame(Registration::STATUS_SENT, $this->statusOf($phase));
    }

    function testTheBatchRouteFollowsTheCoreElsewhere()
    {
        $third = $this->createModeratedOpportunity();
        $registration = $this->sentRegistrationIn($third);

        $this->assertSame(200, $this->batchApprove($registration));
        $this->assertSame(Registration::STATUS_APPROVED, $this->statusOf($registration), 'Fora do programa, o core aplica');
    }

    function testThePatchOfTheStatusGoesThroughTheApproval()
    {
        $master = $this->sentRegistrationIn($this->masters);
        $festivity = $this->sentRegistrationIn($this->festivities);

        $this->patchStatus($master, Registration::STATUS_APPROVED);
        $this->patchStatus($festivity, Registration::STATUS_APPROVED);

        $this->assertSame(Registration::STATUS_APPROVED, $this->statusOf($master));
        $this->assertTrue((new ProgramSeal)->isGivenTo($master->owner->id), 'A mestra aprovada pelo PATCH ganha o selo');
        $this->assertSame(Registration::STATUS_APPROVED, $this->statusOf($festivity));
        $this->assertFalse((new ProgramSeal)->isGivenTo($festivity->owner->id), 'O festejo aprovado pelo PATCH não ganha o selo de mestra');
    }
}
