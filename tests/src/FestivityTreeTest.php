<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Entities\Node;
use MDC\Exceptions\CurationRefused;
use MDC\Services\ActingField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use MDC\Services\TreeCuration;
use MDC\Services\TreeDuplicates;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Segmentos e tipologias do festejo e segmentos e atividades da economia criativa ficam em árvores próprias na tabela
 * da árvore de atuação: as listas do festejo saem delas, e a atuação não as vê.
 */
class FestivityTreeTest extends TestCase
{
    use BuildsFestivities;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private function seed(string $name): array
    {
        $path = dirname((new \ReflectionClass(FestivityFields::class))->getFileName(), 2) . "/data/{$name}.json";

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['itens'];
    }

    private function nodeOf(string $tree, string $name): Node
    {
        $this->app->em->clear();

        return $this->app->repo(Node::class)->findOneBy(['tree' => $tree, 'name' => $name]);
    }

    private function disable(string $tree, string $name): void
    {
        $this->app->conn->executeStatement('UPDATE mdc_tree_node SET status = ? WHERE tree = ? AND name = ?', [Node::STATUS_DISABLED, $tree, $name]);
    }

    function testTheFestivityListsComeFromTheirTreesTextByText()
    {
        $this->assertSame($this->seed('festejos-classificacao'), FestivityFields::classification(), 'Segmentos e tipologias');
        $this->assertSame($this->seed('festejos-economia'), FestivityFields::economy(), 'Segmentos e atividades da economia criativa');

        $trees = $this->app->conn->fetchAllKeyValue('SELECT tree, count(*) FROM mdc_tree_node WHERE tree <> ? GROUP BY tree', [Node::TREE_ACTING]);
        $this->assertEqualsCanonicalizing([Node::TREE_FESTIVITY_CLASSIFICATION, Node::TREE_FESTIVITY_ECONOMY], array_keys($trees), 'Nas duas árvores dos festejos');
        $carnaval = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $this->assertSame([2, 'Celebrações e Rituais'], [$carnaval->level, $carnaval->parent->name], 'Tipologia abaixo do segmento');
        $this->assertSame(2, (int) $this->app->conn->fetchOne("SELECT count(*) FROM mdc_tree_node WHERE parent_id IS NULL AND name = 'Celebrações e Rituais'"), 'O mesmo segmento na atuação e no festejo');

        $count = (int) $this->app->conn->fetchOne('SELECT count(*) FROM mdc_tree_node');
        $updates = include dirname((new \ReflectionClass(Node::class))->getFileName(), 2) . '/db-updates.php';
        $updates['mdc: carrega as árvores dos festejos']();
        $this->assertSame($count, (int) $this->app->conn->fetchOne('SELECT count(*) FROM mdc_tree_node'), 'A carga não repete');
    }

    // Árvore vazia é lista vazia.
    function testAnEmptyFestivityTreeIsAnEmptyList()
    {
        $this->app->conn->executeStatement('DELETE FROM mdc_tree_node WHERE tree = ?', [Node::TREE_FESTIVITY_ECONOMY]);

        $this->assertSame([], FestivityFields::economy());
        $this->assertNotEmpty(FestivityFields::classification());
    }

    // A curadoria da atuação, na raiz e pela rota, fica na árvore dela.
    function testTheActingCurationStaysInItsTree()
    {
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $curation = new TreeCuration;
        $celebrations = $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais');
        $curation->disable($celebrations);
        $curation->enable($this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais'));
        $this->assertSame(Node::STATUS_ENABLED, $this->nodeOf(Node::TREE_ACTING, 'Celebrações e Rituais')->status, 'Reativa sem esbarrar no segmento do festejo');

        $technical = $curation->add(null, 'Áreas Técnicas');
        $this->assertSame([Node::TREE_ACTING, count($this->app->repo(Node::class)->findTree())], [$technical->tree, $technical->displayOrder], 'Na raiz da atuação, no fim dela');

        $this->app->reset();
        $this->app->run($this->requestFactory->POST('mdc', 'curationOtherCreate', payload: ['key' => 'x', 'name' => 'Cortejo', 'place' => $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais')->id]), false);
        $this->assertSame(400, $this->app->response->getStatusCode(), 'A fila do "Não encontrou?" da atuação recusa item do festejo');
    }

    function testTheActingTreeDoesNotSeeTheFestivityTrees()
    {
        $roots = array_map(fn ($node) => $node->name, $this->app->repo(Node::class)->findTree());
        $acting = json_decode(file_get_contents(dirname((new \ReflectionClass(Node::class))->getFileName(), 2) . '/data/atuacao.json'), true);
        $this->assertSame(array_column($acting, 'name'), $roots, 'Só os segmentos da atuação');
        $this->assertNotContains('Áreas Técnicas', array_column($this->app->repo(Node::class)->findCurationTree(), 'name'), 'Nem na curadoria');

        $carnaval = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $this->assertSame(['Carnaval'], ActingField::removedFromTree(['nodes' => [['id' => $carnaval->id, 'parent' => null, 'name' => 'Carnaval']]]), 'O campo Atuação não aceita item do festejo');

        $festivityIds = $this->app->conn->fetchFirstColumn('SELECT id FROM mdc_tree_node WHERE tree <> ?', [Node::TREE_ACTING]);
        $duplicates = (new TreeDuplicates)->forTree();
        $this->assertEmpty(array_intersect(array_map('intval', $festivityIds), [...array_keys($duplicates['duplicates']), ...$duplicates['legitimate']]), 'Nem as duplicatas da atuação');
    }

    function testANewItemFollowsItsParentAndDoesNotChangeTree()
    {
        $segment = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais');
        $item = new Node;
        $item->parent = $segment;
        $item->name = 'Festa de Reis';
        $this->asSystem(fn () => $item->save(true));
        $this->assertSame(Node::TREE_FESTIVITY_CLASSIFICATION, $this->app->conn->fetchOne('SELECT tree FROM mdc_tree_node WHERE id = ?', [$item->id]), 'O item novo fica na árvore do pai');

        $carnaval = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $carnaval->parent = $this->app->repo(Node::class)->findOneBy(['tree' => Node::TREE_ACTING, 'level' => 1]);
        $this->expectException(CurationRefused::class);
        $this->asSystem(fn () => $carnaval->save(true));
    }

    // Desativado, o item sai da escolha e continua nas opções e na validação do festejo que já o tem.
    function testADisabledItemLeavesTheChoiceAndStaysLegible()
    {
        $this->disable(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas de Santos/Devocional');
        $this->disable(Node::TREE_FESTIVITY_ECONOMY, 'Iluminador');

        $choice = array_column(FestivityFields::classification(), 'tipologias', 'segmento')['Celebrações e Rituais'];
        $this->assertNotContains('Festas de Santos/Devocional', $choice, 'Fora da escolha');
        $this->assertNotContains('Iluminador', array_column(FestivityFields::economy(), 'ocupacoes', 'segmento')['Áreas Técnicas'], 'Nem a atividade');
        $this->assertNotContains('Festas de Santos/Devocional', array_merge(...array_column($this->festivitiesSearchConfig()['classification'], 'tipologias')), 'Fora dos filtros da busca');

        $definitions = FestivityFields::definitions();
        $this->assertArrayHasKey('Festas de Santos/Devocional', $definitions[FestivityFields::TYPOLOGIES]['options'], 'Nas opções do festejo');
        $this->assertArrayHasKey('Áreas Técnicas: Iluminador', $definitions[FestivityFields::ECONOMY]['options'], 'Nem a atividade');
    }

    function testARenamedItemReachesTheOptionsAndTheTrashedOneLeaves()
    {
        $this->app->conn->executeStatement('UPDATE mdc_tree_node SET name = ? WHERE tree = ? AND name = ?', ['Carnaval de Rua', Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval']);
        $this->app->conn->executeStatement('UPDATE mdc_tree_node SET status = ? WHERE tree = ? AND name = ?', [Node::STATUS_TRASH, Node::TREE_FESTIVITY_CLASSIFICATION, 'Congadas']);

        $options = FestivityFields::definitions()[FestivityFields::TYPOLOGIES]['options'];

        $this->assertArrayHasKey('Carnaval de Rua', $options);
        $this->assertArrayNotHasKey('Carnaval', $options);
        $this->assertArrayNotHasKey('Congadas', $options, 'A lixeira sai de tudo');
    }

    // O festejo aprovado com tipologia desativada volta ao ar e mantém a tipologia.
    function testAnApprovedFestivityWithADisabledItemIsRepublished()
    {
        $event = $this->draft();
        $this->complete($event);
        $this->publishThroughApproval($event);
        $this->disable(Node::TREE_FESTIVITY_CLASSIFICATION, 'Festas de Santos/Devocional');
        $this->assertNotNull(FestivityPublication::registrationOf($event), 'Publicado pela inscrição');
        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_DRAFT, $event->id]);

        $this->publishThroughApproval($this->app->repo('Event')->find($event->id));
        $this->app->em->clear();
        $event = $this->app->repo('Event')->find($event->id);

        $this->assertSame(Event::STATUS_ENABLED, $event->status, 'De volta ao ar');
        $this->assertSame(['Festas de Santos/Devocional'], (array) $event->{FestivityFields::TYPOLOGIES});
    }

    // A tipologia gravada que vira subtipologia mantém o festejo aprovado no ar, com a tipologia gravada.
    function testAnApprovedFestivityWhoseTypologyBecameASubtypologyIsRepublished()
    {
        $event = $this->draft();
        $this->complete($event);
        $this->publishThroughApproval($event);
        $typology = ((array) $event->{FestivityFields::TYPOLOGIES})[0];
        $parent = $this->nodeOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval');
        $this->app->conn->executeStatement('UPDATE mdc_tree_node SET parent_id = ?, level = 3 WHERE tree = ? AND name = ?', [$parent->id, Node::TREE_FESTIVITY_CLASSIFICATION, $typology]);
        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_DRAFT, $event->id]);

        $this->publishThroughApproval($this->app->repo('Event')->find($event->id));
        $this->app->em->clear();
        $event = $this->app->repo('Event')->find($event->id);

        $this->assertSame(Event::STATUS_ENABLED, $event->status, 'De volta ao ar');
        $this->assertSame([$typology], (array) $event->{FestivityFields::TYPOLOGIES});
        $this->assertArrayNotHasKey(FestivityFields::TYPOLOGIES, $event->validationErrors);
    }

    // Renomeada a tipologia gravada, o festejo segue válido; a tipologia nova que não é do segmento continua recusada.
    function testARenamedTypologyKeepsTheApprovedFestivityValid()
    {
        $event = $this->draft();
        $this->complete($event);
        $this->publishThroughApproval($event);
        $typology = (array) $event->{FestivityFields::TYPOLOGIES};
        $this->app->conn->executeStatement('UPDATE mdc_tree_node SET name = ? WHERE tree = ? AND name = ?', ['Festas de Santos e Devoções', Node::TREE_FESTIVITY_CLASSIFICATION, $typology[0]]);
        $this->app->em->clear();
        $event = $this->app->repo('Event')->find($event->id);

        $this->assertArrayNotHasKey(FestivityFields::TYPOLOGIES, $event->validationErrors, 'A gravação do evento não recusa a tipologia renomeada');
    }

    /** @return array<string, mixed> a configuração da busca pública de festejos */
    private function festivitiesSearchConfig(): array
    {
        $this->app->view->jsObject['config']['mdcFestivities'] = null;
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'festivities'), false);

        return $this->app->view->jsObject['config']['mdcFestivities'] ?? [];
    }
}
