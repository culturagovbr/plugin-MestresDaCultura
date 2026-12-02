<?php

namespace Tests\MDC;

use MDC\Entities\Node;
use MDC\Services\PageTitles;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A página da curadoria das árvores: a árvore pedida em `tree`, com a definição dela entregue à tela e no título.
 */
class CurationPageTest extends TestCase
{
    use RequestFactory;
    use UserDirector;

    /** @return array{int, ?array} o status e a definição da árvore entregue à tela */
    private function open(array $query = []): array
    {
        $this->app->view->jsObject['config']['mdcCurationTree'] = null;
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('panel', 'mdc-tree-curation', query_params: $query), false);

        return [$this->app->response->getStatusCode(), $this->app->view->jsObject['config']['mdcCurationTree'] ?? null];
    }

    function testEachTreeOpensWithItsDefinition()
    {
        $this->login($this->userDirector->createUser('admin'));

        foreach ([
            Node::TREE_ACTING => [['Segmento', 'Tipologia', 'Subtipologia', 'Atividade'], 'Atuação Cultural', 'atuacao.json', true],
            Node::TREE_FESTIVITY_CLASSIFICATION => [['Segmento', 'Tipologia', 'Subtipologia'], 'Classificação do festejo', 'festejos-classificacao.json', true],
            Node::TREE_FESTIVITY_ECONOMY => [['Segmento', 'Atividade'], 'Economia criativa do festejo', 'festejos-economia.json', true],
        ] as $tree => [$levels, $root, $file, $queue]) {
            [$status, $definition] = $this->open(['tree' => $tree]);

            $this->assertSame(200, $status, $tree);
            $this->assertSame([$tree, $levels, $root, $file, $queue], [$definition['key'] ?? null, $definition['levels'] ?? null, $definition['root'] ?? null, $definition['file'] ?? null, $definition['queue'] ?? null], $tree);
        }
    }

    function testTheSelectorLinksOpenTheTreeAndMarkTheCurrentOne()
    {
        $this->login($this->userDirector->createUser('admin'));
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('panel', 'mdc-tree-curation', ['tree' => Node::TREE_FESTIVITY_ECONOMY]), false);
        $html = (string) $this->app->response->getBody();

        $this->assertSame(Node::TREE_FESTIVITY_ECONOMY, $this->app->view->jsObject['config']['mdcCurationTree']['key'] ?? null, 'Pelo endereço dos links');
        $this->assertStringContainsString('Curadoria da Economia Criativa do Festejo</h1>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertMatchesRegularExpression('#tree:festejos-economia/" aria-current="page">Economia criativa do festejo</a>#', $html, 'Só a árvore aberta');
    }

    function testAnUnknownTreeOpensTheActingTree()
    {
        $this->login($this->userDirector->createUser('admin'));

        $this->assertSame(Node::TREE_ACTING, $this->open()[1]['key'] ?? null, 'Sem árvore');
        $this->assertSame(Node::TREE_ACTING, $this->open(['tree' => 'outra'])[1]['key'] ?? null, 'Fora da lista');
        $this->assertSame(Node::TREE_ACTING, $this->open(['tree' => ['x']])[1]['key'] ?? null, 'Em lista');
    }

    function testOnlyCuratorsOpenThePage()
    {
        $this->login($this->userDirector->createUser());

        $this->assertSame(403, $this->open(['tree' => Node::TREE_FESTIVITY_ECONOMY])[0]);
    }

    function testThePageTitleIsTheTitleOfTheTree()
    {
        $this->assertStringStartsWith('Curadoria da Classificação do Festejo - ', PageTitles::of('panel', 'mdc-tree-curation', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION], false));
        $this->assertStringStartsWith('Curadoria da Árvore de Atuação - ', PageTitles::of('panel', 'mdc-tree-curation', ['tree' => 'outra'], false), 'Fora da lista, a atuação');
    }
}
