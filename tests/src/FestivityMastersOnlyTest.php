<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\AgentMediaView;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use MDC\Services\MasterProfile;
use MDC\Services\ProgramApproval;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Com a oportunidade dos festejos configurada, o que é das mestras segue só das mestras (uma inscrição por pessoa,
 * entrada do cadastro, perfil público), e as fotos e os vídeos da ficha valem nas duas.
 */
class FestivityMastersOnlyTest extends TestCase
{
    use CapturesLog;
    use GalleryPhotos;
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RequestFactory;
    use UserDirector;

    private Opportunity $masters;

    private Opportunity $festivities;

    protected function setUp(): void
    {
        parent::setUp();
        // O festejo aprovado sem o nome vai ao log.
        $this->captureLog();

        $this->masters = $this->createProgramOpportunity();
        $this->festivities = $this->createFestivityOpportunity();
    }

    // A inscrição pedida pela rota do core, como a pessoa logada.
    private function register(User $user, Opportunity $opportunity): void
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', 'index', [], ['opportunityId' => $opportunity->id, 'ownerId' => $user->profile->id]), false);
    }

    private function registrationsIn(User $user, Opportunity $opportunity): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration WHERE opportunity_id = :opportunity AND agent_id = :agent', ['opportunity' => $opportunity->id, 'agent' => $user->profile->id]);
    }

    function testOneRegistrationPerPersonOnlyInTheMasters()
    {
        $user = $this->userDirector->createUser();

        $this->register($user, $this->masters);
        $this->register($user, $this->festivities);
        $this->register($user, $this->festivities);
        $this->register($user, $this->masters);

        $this->assertSame(1, $this->registrationsIn($user, $this->masters), 'Nas mestras, uma inscrição só');
        $this->assertSame(2, $this->registrationsIn($user, $this->festivities), 'Nos festejos, uma por festejo');
    }

    function testTheProgramEntryCreatesOnlyTheMastersRegistration()
    {
        $user = $this->userDirector->createUser();
        $this->register($user, $this->festivities);

        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'index'), false);

        $this->assertSame(1, $this->registrationsIn($user, $this->masters), 'A entrada cria a inscrição das mestras');
        $this->assertSame(1, $this->registrationsIn($user, $this->festivities), 'E não retoma a do festejo');
        $masters = $this->app->repo('Registration')->findOneBy(['opportunity' => $this->masters->id, 'owner' => $user->profile->id]);
        $this->assertSame($masters->editUrl, $this->app->response->getHeaderLine('Location'));
    }

    function testAnApprovedFestivityDoesNotMakeAPublicMasterProfile()
    {
        $user = $this->userDirector->createUser();
        $this->register($user, $this->festivities);

        $admin = $this->userDirector->createUser('admin');
        $this->login($admin);
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;

        $this->app->conn->executeStatement('UPDATE registration SET status = :approved WHERE opportunity_id = :opportunity', ['approved' => Registration::STATUS_APPROVED, 'opportunity' => $this->festivities->id]);
        $this->app->em->clear();
        (new ProgramApproval)->approve($this->app->repo('Registration')->findOneBy(['opportunity' => $this->festivities->id]));

        $agent = $this->app->repo('Agent')->find($user->profile->id);
        $this->assertFalse((new ProgramSeal)->isGivenTo($agent->id), 'O festejo aprovado não dá o selo de mestra');
        $this->assertNull((new MasterProfile(new FixedOpportunity, new ProgramSeal))->of($agent), 'Nem perfil público de mestra');
    }

    /** @return array{Opportunity, string, string} a oportunidade com os campos de vídeos e de galeria */
    private function opportunityWithMedia(): array
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('videos', 'agent-owner-field', title: 'Vídeos', config: ['entityField' => AgentMediaView::VIDEOS])
                ->createField('galeria', 'agent-owner-field', title: 'Fotos', config: ['entityField' => AgentMediaView::GALLERY])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        return [$opportunity, $this->opportunityBuilder->getFieldName('videos'), $this->opportunityBuilder->getFieldName('galeria')];
    }

    /** @return array<string, mixed> a ficha v1 da inscrição de `$user` na oportunidade, com os valores dados */
    private function v1ReadingOf(User $user, Opportunity $opportunity, array $result): array
    {
        $this->register($user, $opportunity);
        $registration = $this->app->repo('Registration')->findOneBy(['opportunity' => $opportunity->id]);

        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationview';
        $this->app->view->controller = $controller;
        $this->app->applyHookBoundTo($registration, 'entity(Registration).jsonSerialize', [&$result]);

        return $result;
    }

    function testTheFestivityPhotosAndVideosShowOnTheV1Reading()
    {
        [$opportunity, $videos, $gallery] = $this->opportunityWithMedia();
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $opportunity->id;
        $user = $this->userDirector->createUser();
        $mine = $this->galleryPhoto($user->profile);
        $theirs = $this->galleryPhoto($this->userDirector->createUser()->profile);

        $result = $this->v1ReadingOf($user, $opportunity, [
            $videos => [['title' => 'Minha história', 'value' => 'https://www.youtube.com/watch?v=historia']],
            $gallery => [['id' => $mine->id, 'name' => 'minha.jpg'], ['id' => $theirs->id, 'name' => 'alheia.jpg']],
        ]);

        $this->assertIsString($result[$videos], 'Os vídeos do festejo vão montados em HTML');
        $this->assertStringContainsString('Minha história', $result[$videos]);
        $this->assertSame(1, substr_count($result[$gallery], '<img '), 'Na galeria, só a foto de quem se inscreveu');
        $this->assertStringContainsString($mine->url, $result[$gallery]);
    }

    function testTheMediaOfAThirdOpportunityStaysAsTheCoreDelivers()
    {
        [$opportunity, $videos] = $this->opportunityWithMedia();
        $raw = [['title' => 'Minha história', 'value' => 'https://www.youtube.com/watch?v=historia']];

        $result = $this->v1ReadingOf($this->userDirector->createUser(), $opportunity, [$videos => $raw]);

        $this->assertSame($raw, $result[$videos], 'Fora do programa, o valor segue como o core entrega');
    }
}
