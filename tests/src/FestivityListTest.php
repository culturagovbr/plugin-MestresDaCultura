<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityList;
use MDC\Services\FestivityOpportunity;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * "Meus festejos" e o bloco de festejos de "Meus cadastros" listam as inscrições de festejo de quem tem a conta: o nome
 * do festejo como título, a situação, as pendências e o link do festejo publicado.
 */
class FestivityListTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->owner = $this->registration()->owner->user;
    }

    private function listOf(User $user): array
    {
        $this->app->em->clear();

        return FestivityList::of($this->app->repo('User')->find($user->id));
    }

    private function draftOf(User $user, int $opportunity): int
    {
        $registration = new Registration;
        $registration->opportunity = $this->app->repo('Opportunity')->find($opportunity);
        $registration->owner = $this->app->repo('Agent')->find($user->profile->id);
        $this->app->disableAccessControl();
        $registration->save(true);
        $this->app->enableAccessControl();

        return $registration->id;
    }

    function testTheListHasOnlyTheOwnFestivitiesWithTheirSituation()
    {
        $this->draftOf($this->userDirector->createUser(), $this->app->config[FestivityOpportunity::CONFIG_KEY]);
        $this->draftOf($this->owner, $this->masters);

        $list = $this->listOf($this->owner);

        $this->assertSame([$this->registrationId], array_column($list, 'id'), 'Só a inscrição de festejo da própria pessoa');
        $this->assertSame(self::NAME, $list[0]['title'], 'Com o nome do festejo');
        $this->assertSame('Aguardando moderação', $list[0]['situation']);
        $this->assertSame(0, $list[0]['pending']);
        $this->assertNull($list[0]['eventUrl'], 'Sem festejo publicado');
        $this->assertSame($this->app->createUrl('mdc', 'editFestivity', [$this->registrationId]), $list[0]['editUrl']);
        $this->assertFalse($list[0]['draft'], 'Enviada não é rascunho');
        $this->assertEqualsCanonicalizing(['id', 'title', 'situation', 'pending', 'draft', 'eventUrl', 'editUrl', 'updated'], array_keys($list[0]), 'Só o que a lista mostra');
    }

    function testTheListComesInPagesOfTwentyAndMarksTheDraft()
    {
        $opportunity = $this->app->config[FestivityOpportunity::CONFIG_KEY];
        $drafts = array_map(fn () => $this->draftOf($this->owner, $opportunity), range(1, FestivityList::PAGE));
        // O cadastro enviado fica com a data de ontem; os rascunhos, mais novos, vêm primeiro.
        $this->app->conn->executeStatement("UPDATE registration SET update_timestamp = now() - interval '1 day' WHERE id = :id", ['id' => $this->registrationId]);
        $this->app->em->clear();
        $owner = $this->app->repo('User')->find($this->owner->id);

        $first = FestivityList::page($owner);
        $second = FestivityList::page($owner, FestivityList::PAGE);

        $this->assertCount(FestivityList::PAGE, $first['festivities']);
        $this->assertTrue($first['more'], 'Há mais depois da primeira página');
        $this->assertCount(1, $second['festivities']);
        $this->assertFalse($second['more']);
        $this->assertSame([], array_intersect(array_column($first['festivities'], 'id'), array_column($second['festivities'], 'id')), 'Sem repetir');
        $this->assertTrue(in_array($first['festivities'][0]['id'], $drafts, true) && $first['festivities'][0]['draft'], 'O rascunho vem marcado');
    }

    function testEachTabHasItsSituationAndCount()
    {
        $draft = $this->draftOf($this->owner, $this->app->config[FestivityOpportunity::CONFIG_KEY]);
        $this->app->em->clear();
        $owner = $this->app->repo('User')->find($this->owner->id);

        $this->assertSame([$draft], array_column(FestivityList::page($owner, 0, 'draft')['festivities'], 'id'), 'Rascunhos');
        $this->assertSame([$this->registrationId], array_column(FestivityList::page($owner, 0, 'review')['festivities'], 'id'), 'Enviado');
        $this->assertSame([], FestivityList::page($owner, 0, 'approved')['festivities']);
        $this->assertSame(['draft' => 1, 'returned' => 0, 'review' => 1, 'approved' => 0, 'refused' => 0], FestivityList::counts($owner));
    }

    function testTheReturnedFestivityHasItsOwnTabUntilResent()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $this->app->em->clear();
        $owner = $this->app->repo('User')->find($this->owner->id);

        $this->assertSame([$this->registrationId], array_column(FestivityList::page($owner, 0, 'returned')['festivities'], 'id'), 'Devolvido na aba dele');
        $this->assertSame([], FestivityList::page($owner, 0, 'review')['festivities'], 'Fora de Em moderação');
        $this->assertSame(1, FestivityList::counts($owner)['returned']);

        $this->fill($this->document, '123');
        $this->resendAs($this->owner);
        $this->app->em->clear();
        $owner = $this->app->repo('User')->find($this->owner->id);

        $this->assertSame([$this->registrationId], array_column(FestivityList::page($owner, 0, 'review')['festivities'], 'id'), 'Reenviado volta para Em moderação');
        $this->assertSame(0, FestivityList::counts($owner)['returned']);
    }

    function testTheListShowsThePendingFieldsAndThePublishedFestivity()
    {
        $this->moderate([$this->document => 'invalid', $this->name => 'valid']);
        $returned = $this->listOf($this->owner)[0];
        $this->assertSame('Devolvido ao dono', $returned['situation']);
        $this->assertSame(1, $returned['pending'], 'Um campo a corrigir');

        $this->fill($this->document, '123');
        $this->resendAs($this->owner);
        $this->approve();
        $approved = $this->listOf($this->owner)[0];

        $this->assertSame('Aprovado', $approved['situation']);
        $this->assertSame(0, $approved['pending']);
        $this->assertSame($this->event()->singleUrl, $approved['eventUrl'], 'Com o link do festejo publicado');

        $registration = $this->registration();
        $this->app->disableAccessControl();
        $registration->setStatusToSent();
        $this->app->enableAccessControl();
        $this->assertNull($this->listOf($this->owner)[0]['eventUrl'], 'Fora do ar, sem o link');
    }

    function testADraftWithoutTheNameHasAGenericTitle()
    {
        $draft = $this->draftOf($this->owner, $this->app->config[FestivityOpportunity::CONFIG_KEY]);

        $list = array_column($this->listOf($this->owner), null, 'id');

        $this->assertSame('Festejo sem nome', $list[$draft]['title']);
        $this->assertSame('Rascunho', $list[$draft]['situation']);
    }

    function testOtherStatusesKeepASituationAndTheTrashStaysOut()
    {
        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_NOTAPPROVED, $this->registrationId]);
        $this->assertSame('Recusado', $this->listOf($this->owner)[0]['situation'], 'O recusado');
        $this->assertSame([$this->registrationId], array_column(FestivityList::page($this->owner, 0, 'refused')['festivities'], 'id'), 'Na aba dos recusados');
        $this->assertSame([], FestivityList::page($this->owner, 0, 'review')['festivities'], 'E fora da moderação');

        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_WAITLIST, $this->registrationId]);
        $this->assertSame('Suplente', $this->listOf($this->owner)[0]['situation'], 'Fora da moderação, o nome do status');
        $this->assertSame([$this->registrationId], array_column(FestivityList::page($this->owner, 0, 'review')['festivities'], 'id'), 'Na aba Em moderação');

        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_TRASH, $this->registrationId]);
        $this->assertSame([], $this->listOf($this->owner), 'Na lixeira, fora da lista');
    }

    function testAnEventLinkedOnlyOnItsSideHasNoLink()
    {
        $this->approve();
        // O evento passa a apontar para outra inscrição.
        $this->app->conn->executeStatement("UPDATE event_meta SET value = '999999999' WHERE object_id = ? AND key = 'mdcFestejoInscricao'", [$this->event()->id]);

        $this->assertNull($this->listOf($this->owner)[0]['eventUrl']);
    }

    function testMyFestivitiesOpensAtItsOwnAddressAndMyRegistrationsUsesTheSameList()
    {
        $this->assertStringEndsWith('/meus-festejos/', $this->app->createUrl('mdc', 'myFestivities'));

        $this->login($this->app->repo('User')->find($this->owner->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'myFestivities'), false);
        $this->assertSame(200, $this->app->response->getStatusCode());
        $this->assertStringContainsString('<mdc-my-festivities', (string) $this->app->response->getBody());
        $config = $this->app->view->jsObject['config']['mdcMyFestivities'];
        $this->assertSame($this->listOf($this->owner), $config['tabs']['review']['festivities'] ?? null, 'O enviado na aba Em moderação');
        $this->assertSame(['draft' => 0, 'returned' => 0, 'review' => 1, 'approved' => 0, 'refused' => 0], $config['counts']);

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'myFestivitiesPage', [], ['tab' => 'review']), false);
        $this->assertSame(1, count(json_decode((string) $this->app->response->getBody(), true)['festivities'] ?? []), 'A página seguinte segue a aba');
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'myFestivitiesPage', [], ['tab' => 'outra']), false);
        $this->assertSame(400, $this->app->response->getStatusCode(), 'Aba desconhecida é recusada');

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('panel', 'index'), false);
        $this->assertSame($this->listOf($this->owner), $this->app->view->jsObject['config']['panelMeusCadastros']['festivities'] ?? null, '"Meus cadastros" usa a mesma lista');

        $this->logout();
        $this->assertStatus401($this->requestFactory->GET('mdc', 'myFestivities'), 'O visitante é mandado entrar');
    }
}
