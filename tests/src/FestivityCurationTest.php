<?php

namespace Tests\MDC;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityFields;
use MDC\Services\TreeDuplicates;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A curadoria das árvores do festejo (classificação e economia criativa) pelas mesmas rotas e ações da de atuação.
 */
class FestivityCurationTest extends TestCase
{
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use UserDirector;

    /** @return array{0: int, 1: mixed} status e corpo (JSON decodificado) */
    private function call(ServerRequestInterface $request): array
    {
        $this->app->reset();
        $this->app->run($request, false);
        $body = (string) $this->app->response->getBody();

        return [$this->app->response->getStatusCode(), json_decode($body, true) ?? $body];
    }

    private function get(string $action, array $query = []): array
    {
        return $this->call($this->requestFactory->GET('mdc', $action, query_params: $query, ajax: true));
    }

    private function post(string $action, array $payload = []): array
    {
        return $this->call($this->requestFactory->POST('mdc', $action, payload: $payload));
    }

    private function asCurator(): void
    {
        $this->login($this->userDirector->createUser('admin'));
    }

    private function nodeOf(string $tree, string $name): Node
    {
        return $this->app->repo(Node::class)->findOneBy(['tree' => $tree, 'name' => $name]);
    }

    /** @return array<string,mixed>|null o item da árvore da curadoria pelo id, onde estiver */
    private function curationNode(array $tree, int $id): ?array
    {
        foreach ($tree as $node) {
            if ($node['id'] === $id) {
                return $node;
            }

            if ($found = $this->curationNode($node['children'], $id)) {
                return $found;
            }
        }

        return null;
    }

    function testTheCuratorChangesTheClassificationTreeThroughTheRoutes()
    {
        $this->asCurator();
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $carnaval = $this->nodeOf($tree, 'Carnaval');

        [$status, $created] = $this->post('curationAdd', ['parent' => $segment->id, 'name' => 'Festa de Reis']);
        $this->assertSame(200, $status);
        [$status, $root] = $this->post('curationAdd', ['tree' => $tree, 'name' => 'Cortejos']);
        $this->assertSame(200, $status);
        $this->assertSame($tree, $this->app->repo(Node::class)->find($root['id'])->tree, 'O segmento novo fica na árvore pedida');

        $this->assertSame([200, true], $this->post('curationRename', ['id' => $carnaval->id, 'name' => 'Carnaval de rua']));
        $this->assertSame([200, true], $this->post('curationReorder', ['id' => $created['id'], 'offset' => -1]));
        $this->assertSame([200, true], $this->post('curationMove', ['id' => $created['id'], 'parent' => $root['id']]));
        $this->assertSame([200, true], $this->post('curationDisable', ['id' => $created['id']]));
        $this->assertSame([200, true], $this->post('curationEnable', ['id' => $created['id']]));

        [$status, $read] = $this->get('curationTree', ['tree' => $tree]);
        $this->assertSame(200, $status);
        $this->assertSame(['Festa de Reis'], array_column($this->curationNode($read, $root['id'])['children'], 'name'), 'Movida para o segmento novo');
        $this->assertNotContains('Áreas Técnicas', array_column($read, 'name'), 'Só a árvore pedida');
        $this->assertContains('Carnaval de rua', array_column(FestivityFields::classification(), 'tipologias', 'segmento')['Celebrações e Rituais'], 'O nome novo chega ao formulário');

        [$status, $history] = $this->get('curationHistory', ['id' => $created['id']]);
        $this->assertSame(200, $status);
        $this->assertContains('moveu de "Celebrações e Rituais" para "Cortejos"', array_merge(...array_column($history, 'changes')));
    }

    function testTheClassificationHasThreeLevelsAndTheEconomyTwo()
    {
        $this->asCurator();
        $carnival = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $economy = $this->nodeOf(Node::TREE_FESTIVITY_ECONOMY, 'Áreas Técnicas');

        [$status, $created] = $this->post('curationAdd', ['parent' => $carnival->id, 'name' => 'Frevo']);
        $this->assertSame(200, $status, 'A subtipologia entra abaixo da tipologia');
        $this->assertSame([400, ['error' => true, 'data' => 'Subtipologia é o último nível da árvore: não há itens abaixo dela.']], $this->post('curationAdd', ['parent' => $created['id'], 'name' => 'Passo']));

        [$status, $message] = $this->post('curationMove', ['id' => $economy->id, 'parent' => $this->nodeOf(Node::TREE_FESTIVITY_ECONOMY, 'Artesanato')->id]);
        $this->assertSame([400, ['error' => true, 'data' => 'O ramo não cabe nesse lugar: a árvore tem no máximo 2 níveis.']], [$status, $message]);
    }

    function testATypologyMovesUnderAnotherAndATypologyWithChildrenDoesNot()
    {
        $this->asCurator();
        $carnival = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $moved = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas do Ciclo Junino');

        $this->assertSame(200, $this->post('curationMove', ['id' => $moved->id, 'parent' => $carnival->id])[0], 'A tipologia vira subtipologia');
        $this->assertSame(3, $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas do Ciclo Junino')->level);
        $typologies = array_column(FestivityFields::classification(), 'tipologias', 'segmento')['Celebrações e Rituais'];
        $this->assertNotContains('Festas do Ciclo Junino', $typologies, 'A subtipologia não entra na lista das tipologias');

        [$status, $message] = $this->post('curationMove', ['id' => $carnival->id, 'parent' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas do Ciclo Natalino')->id]);
        $this->assertSame([400, ['error' => true, 'data' => 'O ramo não cabe nesse lugar: a árvore tem no máximo 3 níveis.']], [$status, $message]);
    }

    function testTheTreeComesFromTheClosedListAndAnItemStaysInItsTree()
    {
        $this->asCurator();

        $this->assertSame(404, $this->get('curationTree', ['tree' => 'outra'])[0]);
        $this->assertSame(404, $this->post('curationAdd', ['tree' => 'outra', 'name' => 'X'])[0]);

        [$status, $message] = $this->post('curationAdd', ['tree' => Node::TREE_ACTING, 'parent' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais')->id, 'name' => 'X']);
        $this->assertSame([400, ['error' => true, 'data' => '"Celebrações e Rituais" é de outra árvore.']], [$status, $message]);

        [$status] = $this->post('curationMove', ['id' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval')->id, 'parent' => $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->id]);
        $this->assertSame(400, $status, 'Não muda de árvore');

        [$status, $message] = $this->post('curationEquivalence', ['id' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval')->id, 'to' => $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->id]);
        $this->assertSame([400, ['error' => true, 'data' => '"Celebrações e Rituais" é de outra árvore.']], [$status, $message]);
    }

    function testOnlyCuratorsReachTheFestivityTrees()
    {
        $this->assertNotSame(200, $this->get('curationTree', ['tree' => Node::TREE_FESTIVITY_ECONOMY])[0], 'Visitante');

        $this->login($this->userDirector->createUser());
        $carnaval = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');

        $this->assertSame(403, $this->get('curationTree', ['tree' => Node::TREE_FESTIVITY_ECONOMY])[0]);
        $this->assertSame(403, $this->post('curationRename', ['id' => $carnaval->id, 'name' => 'Carnavais'])[0]);
        $this->assertSame('Carnaval', $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval')->name);
    }

    function testTheUsageIsCountedByTheFieldOfTheTree()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $carnaval = $this->nodeOf($tree, 'Carnaval');
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$sent, $draft] = $this->registrationDirector->createDraftRegistrations($opportunity, 2);

        foreach ([$sent, $draft] as $registration) {
            $registration->opportunity->registerRegistrationMetadata();
            $registration->registerFieldsMetadata();
            App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('classificacao') => ['nodes' => [$segment->id, $carnaval->id], 'others' => []]]);
            $registration->save(true);
        }
        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $sent->id]);

        [, $read] = $this->get('curationTree', ['tree' => $tree]);
        $this->assertSame([1, 1], [$this->curationNode($read, $carnaval->id)['sent'], $this->curationNode($read, $carnaval->id)['drafts']]);

        [, $acting] = $this->get('curationTree');
        $this->assertSame([0, 0], [$this->curationNode($acting, $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->id)['sent'], $this->curationNode($acting, $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->id)['drafts']], 'O segmento de mesmo nome na atuação não conta o festejo');
    }

    function testDuplicatesAndLegitimateRepetitionsStayInTheirTree()
    {
        $this->asCurator();
        $tree = Node::TREE_FESTIVITY_ECONOMY;
        [, $created] = $this->post('curationAdd', ['parent' => $this->nodeOf($tree, 'Artesanato')->id, 'name' => 'Cenotécnico']);

        $duplicates = (new TreeDuplicates)->forTree($tree)['duplicates'];
        $this->assertArrayHasKey($created['id'], $duplicates, 'Cenotécnico também está em Áreas Técnicas');

        $this->assertSame([200, true], $this->post('curationLegitimate', ['id' => $created['id']]));
        $this->assertArrayNotHasKey($created['id'], (new TreeDuplicates)->forTree($tree)['duplicates']);
        $this->assertNotContains('cenotecnico', (new TreeDuplicates)->legitimateKeys(), 'A marca não vale na atuação');
    }

    function testExportsEachTreeAsItsLoadFile()
    {
        $this->asCurator();
        $data = dirname((new \ReflectionClass(Node::class))->getFileName(), 2) . '/data/';

        foreach ([Node::TREE_FESTIVITY_CLASSIFICATION => 'festejos-classificacao.json', Node::TREE_FESTIVITY_ECONOMY => 'festejos-economia.json'] as $tree => $file) {
            $this->get('curationExport', ['tree' => $tree]);

            $this->assertSame(200, $this->app->response->getStatusCode());
            $this->assertSame("attachment; filename=\"{$file}\"", $this->app->response->getHeaderLine('Content-Disposition'));
            $this->assertSame(file_get_contents($data . $file), (string) $this->app->response->getBody(), "{$file} igual ao da carga");
        }

        $this->post('curationDisable', ['id' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval')->id]);
        [, $exported] = $this->get('curationExport', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION]);
        $this->assertNotContains('Carnaval', $exported['itens'][0]['tipologias'], 'Só os ativos');
        $this->assertArrayNotHasKey('subtipologias', $exported['itens'][0], 'Sem subtipologia, sem a chave');

        $junino = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas do Ciclo Junino');
        $this->post('curationAdd', ['parent' => $junino->id, 'name' => 'Quadrilha']);
        [, $exported] = $this->get('curationExport', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION]);
        $this->assertSame(['Festas do Ciclo Junino' => ['Quadrilha']], $exported['itens'][0]['subtipologias'], 'A subtipologia sai abaixo da tipologia');
        $this->assertContains('Festas do Ciclo Junino', $exported['itens'][0]['tipologias']);
        $this->assertNotContains('Quadrilha', $exported['itens'][0]['tipologias']);
    }

    function testTheQueueAndTheMarksStayInTheirTree()
    {
        $this->asCurator();
        $typology = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');

        [$status] = $this->post('curationOtherAssociate', ['key' => 'x', 'node' => $typology->id]);
        $this->assertSame(400, $status, 'A fila da atuação não associa item do festejo');

        $this->app->conn->executeStatement("INSERT INTO mdc_tree_legit_repeat (tree, name_key) VALUES (?, 'carnaval'), (?, 'carnaval')", [Node::TREE_ACTING, Node::TREE_FESTIVITY_CLASSIFICATION]);
        [, $created] = $this->post('curationAdd', ['parent' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais')->id, 'name' => 'Carnavais']);
        $this->post('curationAdd', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION, 'name' => 'Cortejos']);
        $this->assertSame([200, true], $this->post('curationLegitimateUndo', ['id' => $typology->id]));
        $this->assertContains('carnaval', (new TreeDuplicates)->legitimateKeys(), 'Desfazer no festejo não mexe na atuação');

        $this->assertSame([200, true], $this->post('curationEquivalence', ['id' => $created['id'], 'to' => $typology->id]), 'Equivalência na mesma árvore');

        [, $root] = $this->post('curationAdd', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION, 'name' => 'Desfiles']);
        $this->post('curationMove', ['id' => $created['id'], 'parent' => $root['id']]);
        $this->post('curationMove', ['id' => $created['id'], 'parent' => null]);
        [, $history] = $this->get('curationHistory', ['id' => $created['id']]);
        $this->assertContains('moveu de "Desfiles" para "Classificação do festejo (segmento)"', array_merge(...array_column($history, 'changes')), 'A raiz da árvore do item');
    }

    function testTheOtherTypologyOfTheFestivityEntersItsQueue()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $carnaval = $this->nodeOf($tree, 'Carnaval');
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$registration] = $this->registrationDirector->createDraftRegistrations($opportunity, 1);
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('classificacao') => ['nodes' => [$segment->id, $carnaval->id], 'others' => [['parent' => $segment->id, 'text' => 'Cavalhada']]]]);
        $registration->save(true);

        [$status, $queue] = $this->get('curationOthers', ['tree' => $tree]);
        $this->assertSame(200, $status);
        $this->assertSame(['Cavalhada'], array_column($queue, 'text'), 'Na fila da classificação');
        $this->assertNotContains('Cavalhada', array_column($this->get('curationOthers')[1], 'text'), 'Não na da atuação');

        [$status, $created] = $this->post('curationOtherCreate', ['tree' => $tree, 'parent' => $segment->id, 'key' => 'Cavalhada', 'name' => 'Cavalhada', 'place' => $segment->id]);
        $this->assertSame(200, $status);
        $this->assertSame($tree, $this->app->repo(Node::class)->find($created['id'])->tree, 'O item novo entra na árvore do festejo');
        $this->assertSame([], $this->get('curationOthers', ['tree' => $tree])[1], 'Tratado, sai dos pendentes');
        $this->assertContains('Cavalhada', array_column(FestivityFields::classification(), 'tipologias', 'segmento')['Celebrações e Rituais'], 'Vale no formulário');
    }

    function testTheOtherSubtypologyEntersTheQueueUnderItsTypologyAndBecomesASubtypology()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $carnaval = $this->nodeOf($tree, 'Carnaval');
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$registration] = $this->registrationDirector->createDraftRegistrations($opportunity, 1);
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('classificacao') => ['nodes' => [$segment->id, $carnaval->id], 'others' => [['parent' => $carnaval->id, 'text' => 'Bloco de rua']]]]);
        $registration->save(true);

        [$status, $queue] = $this->get('curationOthers', ['tree' => $tree]);
        $this->assertSame(200, $status);
        $this->assertSame([['Bloco de rua', $carnaval->id]], array_map(fn ($entry) => [$entry['text'], $entry['parent']], $queue), 'Na fila, escrita abaixo da tipologia');

        [$status, $created] = $this->post('curationOtherCreate', ['tree' => $tree, 'parent' => $carnaval->id, 'key' => 'Bloco de rua', 'name' => 'Bloco de rua', 'place' => $carnaval->id]);
        $this->assertSame(200, $status, 'Criada no lugar onde foi escrita');
        $node = $this->nodeOf($tree, 'Bloco de rua');
        $this->assertSame([3, 'Carnaval'], [$node->level, $node->parent->name], 'Uma subtipologia');
        $this->assertNotContains('Bloco de rua', array_column(FestivityFields::classification(), 'tipologias', 'segmento')['Celebrações e Rituais'], 'Não vira tipologia');
        $this->assertSame([], $this->get('curationOthers', ['tree' => $tree])[1], 'Tratado, sai dos pendentes');
    }

    function testTheSubtypologyWrittenBelowAWrittenTypologyWaitsInTheQueue()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$registration] = $this->registrationDirector->createDraftRegistrations($opportunity, 1);
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('classificacao') => [
            'nodes' => [$segment->id],
            'others' => [['parent' => $segment->id, 'text' => 'Festa do Divino']],
            'more' => [['at' => "n{$segment->id}.t", 'text' => 'Folia']],
        ]]);
        $registration->save(true);

        [$status, $waiting] = $this->get('curationOthersWaiting', ['tree' => $tree]);

        $this->assertSame(200, $status);
        $this->assertSame([['node' => $segment->id, 'path' => 'Outro: Festa do Divino', 'text' => 'Folia', 'sent' => 0, 'drafts' => 1]], $waiting);
        $this->assertSame(['Festa do Divino'], array_column($this->get('curationOthers', ['tree' => $tree])[1], 'text'), 'A tipologia escrita segue na fila');
    }

    function testTheGeneralOtherOfTheEconomyDoesNotMixWithTheActingOne()
    {
        $this->asCurator();
        $this->app->conn->executeStatement("INSERT INTO mdc_tree_other_review (tree, parent_id, text_key, decision) VALUES ('atuacao', NULL, 'benzedura', 'archived')");

        [$status] = $this->post('curationOtherArchive', ['tree' => Node::TREE_FESTIVITY_ECONOMY, 'key' => 'Benzedura', 'note' => 'fora do escopo']);
        $this->assertSame(200, $status, 'A decisão da atuação não vale na economia');
        $this->assertSame(['atuacao', 'festejos-economia'], $this->app->conn->fetchFirstColumn("SELECT tree FROM mdc_tree_other_review WHERE text_key = 'benzedura' ORDER BY tree"));

        [$status, $message] = $this->post('curationOtherAssociate', ['tree' => Node::TREE_FESTIVITY_ECONOMY, 'key' => 'Luthier', 'node' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval')->id]);
        $this->assertSame([400, ['error' => true, 'data' => '"Carnaval" é de outra árvore.']], [$status, $message]);
        $this->assertSame(404, $this->get('curationOthers', ['tree' => 'outra'])[0]);
    }

    function testTheOtherActivityOfTheEconomyEntersItsQueueAsGeneral()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $tree = Node::TREE_FESTIVITY_ECONOMY;
        $segment = $this->nodeOf($tree, 'Áreas Técnicas');
        $activity = $this->nodeOf($tree, 'Cenotécnico');
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('economia', FestivityEconomyField::SLUG, title: 'Economia criativa')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$registration] = $this->registrationDirector->createDraftRegistrations($opportunity, 1);
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($registration, [$this->opportunityBuilder->getFieldName('economia') => ['nodes' => [$segment->id, $activity->id], 'others' => [['parent' => null, 'text' => 'Luthier']]]]);
        $registration->save(true);

        [, $queue] = $this->get('curationOthers', ['tree' => $tree]);
        $this->assertSame([['Luthier', null, 0, 1]], array_map(fn ($entry) => [$entry['text'], $entry['parent'], $entry['sent'], $entry['drafts']], $queue));

        [$status, $message] = $this->post('curationOtherCreate', ['tree' => $tree, 'key' => 'Luthier', 'name' => 'Luthier', 'place' => $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->id]);
        $this->assertSame([400, ['error' => true, 'data' => '"Celebrações e Rituais" é de outra árvore.']], [$status, $message], 'Lugar de outra árvore');

        [$status] = $this->post('curationOtherCreate', ['tree' => $tree, 'key' => 'Luthier', 'name' => 'Luthier', 'place' => $segment->id]);
        $this->assertSame(200, $status);
        $this->assertContains('Luthier', array_column(FestivityFields::economy(), 'ocupacoes', 'segmento')['Áreas Técnicas'], 'Vale no formulário');
    }
}
