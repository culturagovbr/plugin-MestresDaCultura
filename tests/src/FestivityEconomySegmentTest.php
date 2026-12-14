<?php

namespace Tests\MDC;

use MDC\Entities\Node;
use MDC\Services\FestivityFields;
use Tests\Abstract\TestCase;

/**
 * A árvore da economia criativa do festejo, já carregada, ganha o segmento Culturas Tradicionais e Populares e as
 * atividades dele, na ordem alfabética dos segmentos.
 */
class FestivityEconomySegmentTest extends TestCase
{
    private const UPDATE = 'mdc: acrescenta o segmento Culturas Tradicionais e Populares à economia do festejo';

    private const SEGMENT = 'Culturas Tradicionais e Populares';

    // Como no deploy, sem o controle de acesso.
    private function runTheUpdate(): void
    {
        $updates = include dirname((new \ReflectionClass(Node::class))->getFileName(), 2) . '/db-updates.php';
        $this->app->disableAccessControl();

        try {
            $updates[self::UPDATE]();
        } finally {
            $this->app->enableAccessControl();
        }

        $this->app->em->clear();
    }

    private function removeTheSegment(): void
    {
        $id = $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND parent_id IS NULL AND name = ?', [Node::TREE_FESTIVITY_ECONOMY, self::SEGMENT]);

        if ($id) {
            $this->app->conn->executeStatement('DELETE FROM mdc_tree_node WHERE parent_id = ?', [$id]);
            $this->app->conn->executeStatement('DELETE FROM mdc_tree_node WHERE id = ?', [$id]);
        }
    }

    private function nodes(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM mdc_tree_node WHERE tree = ?', [Node::TREE_FESTIVITY_ECONOMY]);
    }

    function testTheLoadedTreeGetsTheSegmentAfterTheFoodOneOnce()
    {
        $this->removeTheSegment();

        $this->runTheUpdate();

        $segments = array_column(FestivityFields::economy(), 'segmento');
        $this->assertSame(self::SEGMENT, $segments[array_search('Cultura Alimentar / Gastronomia', $segments) + 1]);
        $this->assertSame([
            'Mestras e Mestres',
            'Grupos de Danças Populares',
            'Grupos de Folguedos Populares',
            'Trios de Forró',
            'Fanfarras Populares',
            'Grupos de Músicas Populares',
            'Grupos das Culturas dos Povos e Comunidades Tradicionais',
        ], array_column(FestivityFields::economy(), 'ocupacoes', 'segmento')[self::SEGMENT]);

        $path = dirname((new \ReflectionClass(FestivityFields::class))->getFileName(), 2) . '/data/festejos-economia.json';
        $this->assertSame(json_decode(file_get_contents($path), true)['itens'], FestivityFields::economy(), 'A árvore fica igual ao arquivo da carga');

        $count = $this->nodes();
        $this->runTheUpdate();
        $this->assertSame($count, $this->nodes(), 'Rodar de novo não repete');
    }

    function testAnEmptyTreeStaysEmpty()
    {
        $this->app->conn->executeStatement('DELETE FROM mdc_tree_node WHERE tree = ?', [Node::TREE_FESTIVITY_ECONOMY]);

        $this->runTheUpdate();

        $this->assertSame(0, $this->nodes());
    }
}
