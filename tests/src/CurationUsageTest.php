<?php

namespace Tests\MDC;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Services\ActingField;
use MDC\Services\OtherQueue;
use MDC\Services\TreeCuration;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O que a curadoria lê das respostas de cadastro: quantos marcaram cada item e a fila "Não encontrou?".
 * Dois cadastros, um enviado e um rascunho; o envio é só o status, sem o fluxo de envio.
 */
class CurationUsageTest extends TestCase
{
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use UserDirector;

    /** @var Node[] */
    private array $tree;

    /** @var Registration[] */
    private array $registrations;

    protected function setUp(): void
    {
        parent::setUp();

        // O super administrador do SaaS cria a oportunidade e faz a curadoria.
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->em->getConnection()->executeStatement('DELETE FROM mdc_tree_node');

        $curation = new TreeCuration();
        $saberes = $curation->add(null, 'Saberes e Ofícios');
        $artesanato = $curation->add($saberes, 'Artesanato');
        $this->tree = [$saberes, $artesanato, $curation->add($artesanato, 'Couro'), $curation->add($artesanato, 'Barro')];

        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('atuacao', ActingField::SLUG, title: 'Atuação Cultural')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->registrations = $this->registrationDirector->createDraftRegistrations($opportunity, 2);
    }

    private function answer(Registration $registration, array $nodes, array $others, array $more = []): void
    {
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('atuacao') => ['nodes' => $nodes, 'others' => $others] + ($more ? ['more' => $more] : [])]);
        $registration->save(true);
    }

    private function answerBoth(): void
    {
        [$saberes, $artesanato, $couro] = $this->tree;

        $this->answer($this->registrations[0], [$saberes->id, $artesanato->id, $couro->id], [['parent' => $artesanato->id, 'text' => 'Couro de bode']]);
        $this->answer($this->registrations[1], [$saberes->id, $artesanato->id], [['parent' => $artesanato->id, 'text' => ' couro  de  Bode'], ['parent' => null, 'text' => 'Benzedura']]);
        $this->app->em->getConnection()->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $this->registrations[0]->id]);
    }

    private function call(ServerRequestInterface $request): array
    {
        $this->app->reset();
        $this->app->run($request, false);

        return [$this->app->response->getStatusCode(), json_decode((string) $this->app->response->getBody(), true)];
    }

    function testCountsSentAndDraftRegistrationsForEachItemAndItsParents()
    {
        $this->answerBoth();

        [$status, $tree] = $this->call($this->requestFactory->GET('mdc', 'curationTree', ajax: true));
        $artesanato = $tree[0]['children'][0];
        $usage = fn (array $node) => [$node['name'], $node['sent'], $node['drafts']];

        $this->assertSame(200, $status);
        $this->assertSame(['Saberes e Ofícios', 1, 1], $usage($tree[0]), 'O pai conta junto, porque o espelho o guarda');
        $this->assertSame(['Artesanato', 1, 1], $usage($artesanato));
        $this->assertSame([['Couro', 1, 0], ['Barro', 0, 0]], array_map($usage, $artesanato['children']));
    }

    function testGroupsTheOthersWrittenAndRecordsTheDecisionThroughTheRoute()
    {
        $this->answerBoth();
        [, $artesanato, $couro] = $this->tree;

        $entries = array_column(array_map(fn ($entry) => (array) $entry, (new OtherQueue())->page(OtherQueue::PENDING)['entries']), null, 'key');

        $this->assertSame([$artesanato->id, 'Couro de bode', 1, 1, null], [$entries['couro de bode']['parent'], $entries['couro de bode']['text'], $entries['couro de bode']['sent'], $entries['couro de bode']['drafts'], $entries['couro de bode']['decision']], 'O mesmo texto, escrito de jeitos diferentes, é um grupo só');
        $this->assertSame([null, 0, 1], [$entries['benzedura']['parent'], $entries['benzedura']['sent'], $entries['benzedura']['drafts']]);
        $this->assertSame('couro de bode', array_key_first($entries), 'Os mais citados primeiro');

        $associate = fn () => $this->call($this->requestFactory->POST('mdc', 'curationOtherAssociate', payload: ['parent' => $artesanato->id, 'key' => 'couro de bode', 'node' => $couro->id]));

        $this->assertSame([200, true], $associate());
        $this->assertSame([400, ['error' => true, 'data' => 'Esse texto já foi tratado.']], $associate(), 'Cada texto recebe uma decisão só');

        $page = fn (array $query) => $this->call($this->requestFactory->GET('mdc', 'curationOthers', query_params: $query, ajax: true)) + [2 => json_decode($this->app->response->getHeaderLine('API-Metadata'), true)];

        [$status, $pending, $metadata] = $page(['status' => 'pending', '@limit' => 1]);
        $this->assertSame(200, $status);
        $this->assertSame(['benzedura'], array_column($pending, 'key'), 'Decidido sai dos pendentes');
        $this->assertSame(['count' => 1, 'page' => 1, 'limit' => 1, 'numPages' => 1, 'pending' => 1, 'decided' => 1], ['count' => $metadata['count'], 'page' => $metadata['page'], 'limit' => $metadata['limit'], 'numPages' => $metadata['numPages']] + $metadata['totals'], 'Os números vão no cabeçalho, como na API do core');

        [, $decided, $metadata] = $page(['status' => 'decided', '@keyword' => 'couro', 'decision' => 'associated']);
        $this->assertSame([['associated', $couro->id]], array_map(fn ($entry) => [$entry['decision']['type'], $entry['decision']['node']], $decided));
        $this->assertSame(['created' => 0, 'associated' => 1, 'archived' => 0], $metadata['counts']);
    }

    function testTheTextsWrittenBelowAnotherTextComeInTheirOwnRouteOutOfTheHeader()
    {
        [$saberes] = $this->tree;
        $this->answer($this->registrations[0], [$saberes->id], [['parent' => $saberes->id, 'text' => 'Renda']], [['at' => "n{$saberes->id}.t", 'text' => 'Bilro']]);

        $this->call($this->requestFactory->GET('mdc', 'curationOthers', query_params: ['status' => 'pending'], ajax: true));
        $this->assertArrayNotHasKey('waiting', json_decode($this->app->response->getHeaderLine('API-Metadata'), true), 'O cabeçalho só leva os números');

        [$status, $waiting] = $this->call($this->requestFactory->GET('mdc', 'curationOthersWaiting', ajax: true));
        $this->assertSame(200, $status);
        $this->assertSame([['Bilro', 0, 1]], array_map(fn ($group) => [$group['text'], $group['sent'], $group['drafts']], $waiting));
    }
}
