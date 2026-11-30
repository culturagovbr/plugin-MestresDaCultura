<?php

namespace Tests\MDC;

use MapasCulturais\i;
use MDC\Services\PageTitles;
use MDC\Services\ProgramBreadcrumb;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As telas da inscrição de festejo dizem "festejo": o vocabulário, a frase do envio, a trilha, o título da aba e a
 * trilha da moderação; o cartão da home avisa que o festejo passa pela moderação.
 */
class FestivityVocabularyTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    private mixed $translations = null;

    protected function setUp(): void
    {
        global $i18n;

        parent::setUp();
        $this->translations = isset($i18n['default']) ? clone $i18n['default'] : null;
        $this->createFestivityRegistration();
    }

    // Devolve as traduções guardadas no início do teste.
    protected function tearDown(): void
    {
        global $i18n;
        $i18n['default'] = $this->translations;

        parent::tearDown();
    }

    function testTheFestivityRegistrationSpeaksOfFestejo()
    {
        $body = $this->singlePageFor($this->registration()->owner->user);

        $this->assertSame('Quer enviar o cadastro do festejo?', i::__('Quer enviar sua inscrição?'));
        $this->assertSame('Ao enviar, o festejo segue para a moderação do Calendário de Festejos Populares.', i::__('Ao enviar sua inscrição você já estará participando da oportunidade.'), 'A frase do envio');
        $this->assertSame('Ficha do festejo', i::__('Ficha de inscrição'));
        $this->assertStringContainsString('{"label":"Meus festejos"', $body, 'A trilha passa por "Meus festejos"');
        $this->assertStringContainsString(json_encode(['label' => self::NAME]), $body, 'E termina no nome do festejo');
        $this->assertMatchesRegularExpression('/<title>\\s*Ficha do festejo/', $body, 'Com o título da aba do festejo');
    }

    // Quem não cadastrou o festejo vê a trilha comum do cadastro.
    function testOnlyWhoRegisteredTheFestivityGoesThroughMyFestivities()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');

        $this->assertStringNotContainsString('{"label":"Meus festejos"', $this->singlePageFor($manager));
    }

    // Na cópia da fase final, o nome vem da inscrição do cadastro.
    function testTheFinalPhaseCopyKeepsTheFestivityName()
    {
        $this->approve();
        $this->runJobs();
        $copy = (int) $this->app->conn->fetchOne('SELECT id FROM registration WHERE number = (SELECT number FROM registration WHERE id = ?) AND id <> ?', [$this->registrationId, $this->registrationId]);

        $this->assertSame(self::NAME, \MDC\Services\FestivityList::titleOf($this->app->repo('Registration')->find($copy)));
    }

    function testEachFestivityScreenHasItsOwnTabTitle()
    {
        $this->logout();
        $site = $this->app->siteName;

        $this->assertSame("Ficha do festejo - {$site}", PageTitles::of('registration', 'view', festivity: true));
        $this->assertSame("Formulário de cadastro - {$site}", PageTitles::of('registration', 'edit', festivity: true));
        $this->assertSame("Moderação do festejo - {$site}", PageTitles::of('registration', 'evaluation', festivity: true));
        $this->assertSame("Ficha do cadastro - {$site}", PageTitles::of('registration', 'view'), 'O cadastro das mestras segue igual');
    }

    function testTheModerationPathOfTheFestivitySaysFestejos()
    {
        $labels = array_column(ProgramBreadcrumb::evaluation([], festivity: true), 'label');
        $this->assertContains('Moderação de Festejos Populares', $labels);

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $this->app->view->breadcrumb = [];
        $committee = $this->app->repo('Opportunity')->find($this->app->config[\MDC\Services\FestivityOpportunity::CONFIG_KEY])->evaluationMethodConfiguration;
        $this->app->view->addOpportunityBreadcramb('Lista de avaliações', $committee);

        $this->assertContains('Moderação de Festejos Populares', array_column($this->app->view->breadcrumb, 'label'), 'Na lista da comissão dos festejos');
    }

    function testTheHomeCardSaysTheFestivityGoesThroughModeration()
    {
        $this->logout();
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('site', 'index'), false);

        $this->assertStringContainsString('O cadastro passa pela modera', (string) $this->app->response->getBody());
    }

    // O PDF da ficha também diz "festejo".
    function testTheSheetInPdfSpeaksOfFestejo()
    {
        $this->login($this->app->repo('User')->find($this->registration()->owner->user->id));
        $this->app->request = new \MapasCulturais\Request(new \Laminas\Diactoros\ServerRequest(method: 'GET', uri: '/'), 'registration', 'exportPDF', ['id' => $this->registrationId]);
        $controller = $this->app->controller('registration');
        $controller->setRequestData(['id' => $this->registrationId]);
        $controller->action = 'exportPDF';

        $this->app->applyHookBoundTo($controller, 'GET(registration.exportPDF):before');

        $this->assertSame('Ficha do festejo', i::__('Ficha de inscrição'));
        $this->assertSame('Nº do festejo', i::__('Nº de inscrição'));
    }
}
