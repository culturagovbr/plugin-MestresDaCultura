<?php

namespace Tests\MDC;

use Tests\Abstract\TestCase;

// A troca da árvore de atuação v1 pela v2 (db-update).
class TreeSwapV1ToV2Test extends TestCase
{
    use CapturesLog;

    private const UPDATE = 'mdc: troca a árvore de atuação v1 pela v2';

    private function pluginFile(string $name): string
    {
        return dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . "/{$name}";
    }

    private function plan(): array
    {
        return json_decode(file_get_contents($this->pluginFile('data/atuacao-v1-para-v2.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function swap(): mixed
    {
        $updates = include $this->pluginFile('db-updates.php');

        return $updates[self::UPDATE]();
    }

    // Põe no banco a árvore v1, como estava antes da troca; devolve caminho => id.
    private function loadV1(): array
    {
        $conn = $this->app->em->getConnection();
        $conn->executeStatement("DELETE FROM mdc_tree_node WHERE tree = 'atuacao'");
        $ids = [];
        $order = [];

        foreach ($this->plan()['antes'] as $path) {
            $parent = count($path) > 1 ? implode(' › ', array_slice($path, 0, -1)) : '';
            $ids[implode(' › ', $path)] = (int) $conn->fetchOne(
                "INSERT INTO mdc_tree_node (parent_id, name, level, display_order, status, tree) VALUES (?, ?, ?, ?, 1, 'atuacao') RETURNING id",
                [$parent === '' ? null : $ids[$parent], end($path), count($path), $order[$parent] = ($order[$parent] ?? 0) + 1]
            );
        }

        return $ids;
    }

    private function addUnder(int $parent, string $name): int
    {
        return (int) $this->app->em->getConnection()->fetchOne(
            "INSERT INTO mdc_tree_node (parent_id, name, level, display_order, status, tree) SELECT id, ?, level + 1, 99, 1, 'atuacao' FROM mdc_tree_node WHERE id = ? RETURNING id",
            [$name, $parent]
        );
    }

    /** @return array<string, int> caminho => id dos ativos */
    private function activePaths(): array
    {
        $rows = $this->app->em->getConnection()->fetchAllAssociative(
            "WITH RECURSIVE t AS (
                SELECT id, name::text AS path FROM mdc_tree_node WHERE parent_id IS NULL AND tree = 'atuacao' AND status > 0
                UNION ALL
                SELECT c.id, t.path || ' › ' || c.name FROM mdc_tree_node c JOIN t ON c.parent_id = t.id WHERE c.status > 0
             )
             SELECT path, id FROM t"
        );

        return array_map('intval', array_column($rows, 'id', 'path'));
    }

    private function newPaths(): array
    {
        return array_map(fn ($item) => implode(' › ', $item['para']), $this->plan()['itens']);
    }

    private function nodeRow(int $id): array
    {
        return $this->app->em->getConnection()->fetchAssociative('SELECT status, level, name FROM mdc_tree_node WHERE id = ?', [$id]);
    }

    private function backupExists(): bool
    {
        return (bool) $this->app->em->getConnection()->fetchOne("SELECT to_regclass('mdc_tree_node_v1') IS NOT NULL");
    }

    function testDoesNothingOverTheNewTree()
    {
        $before = $this->activePaths();

        $this->assertNull($this->swap());
        $this->assertSame($before, $this->activePaths());
        $this->assertFalse($this->backupExists());
        $this->assertCount(776, $before);
    }

    function testSwapsTheV1TreeKeepingTheIdsOfWhatStays()
    {
        $v1 = $this->loadV1();
        $curated = $this->addUnder($v1['Saberes e Ofícios › Artesanato'], 'Item da curadoria');
        $belowGone = $this->addUnder($v1['Celebrações e Rituais › Kizumba'], 'Abaixo da Kizumba');

        $this->assertNull($this->swap());
        $after = $this->activePaths();

        $expected = [...$this->newPaths(), 'Saberes e Ofícios › Artesanato › Item da curadoria'];
        sort($expected);
        $paths = array_keys($after);
        sort($paths);
        $this->assertSame($expected, $paths, 'A árvore nova inteira, mais o item da curadoria');

        $this->assertSame($v1['Celebrações e Rituais › Folia de Reis'], $after['Celebrações e Rituais › Folia e Festa de Reis'], 'Renomeado no lugar');
        $this->assertSame($v1['Saberes e Ofícios › Artífice › Enxaimel'], $after['Saberes e Ofícios › Carpintarias › Enxaimel'], 'Movido');
        $this->assertSame($v1['Saberes e Ofícios › Artífice'], $after['Saberes e Ofícios › Carpintarias › Enxaimel › Artífice'], 'Trocou de lugar com o filho');
        $this->assertSame(4, (int) $this->nodeRow($v1['Saberes e Ofícios › Artífice'])['level']);
        $this->assertSame($v1['Expressões e Manifestações › Congada / Congado / Congo'], $after['Celebrações e Rituais › Reinado ou Congado'], 'Mudou de segmento');
        $this->assertSame($v1['Saberes e Ofícios › Artesanato'], $after['Saberes e Ofícios › Artesanato'], 'Mantido');

        $this->assertSame(-9, (int) $this->nodeRow($v1['Celebrações e Rituais › Kizumba'])['status'], 'Sem par, desativado');
        $this->assertSame(-9, (int) $this->nodeRow($belowGone)['status'], 'Da curadoria abaixo de um que saiu, sai junto');
        $this->assertSame($curated, $after['Saberes e Ofícios › Artesanato › Item da curadoria']);

        $caxambu = $v1['Expressões e Manifestações › Caxambu'];
        $this->assertSame(-9, (int) $this->nodeRow($caxambu)['status']);
        $this->assertSame(
            $v1['Expressões e Manifestações › Jongo'],
            (int) $this->app->em->getConnection()->fetchOne('SELECT equivalent_to FROM mdc_tree_equivalence WHERE node_id = ?', [$caxambu]),
            'Juntado ao Jongo e Caxambu, que é o Jongo renomeado'
        );

        $this->assertTrue($this->backupExists());
        $this->assertSame(358, (int) $this->app->em->getConnection()->fetchOne('SELECT COUNT(*) FROM mdc_tree_node_v1'));
        $this->assertSame(0, (int) $this->app->em->getConnection()->fetchOne('SELECT COUNT(*) FROM mdc_tree_equivalence_v1'));
        $this->assertSame(0, (int) $this->app->em->getConnection()->fetchOne("SELECT COUNT(*) FROM mdc_tree_node WHERE tree = 'atuacao' AND status > 0 AND name LIKE '\_\_troca\_%'"));

        $this->assertNull($this->swap(), 'Rodar de novo não faz nada');
        $this->assertSame($after, $this->activePaths());
    }

    function testStopsWithoutChangesOnAnUnexpectedTree()
    {
        $v1 = $this->loadV1();
        $this->app->em->getConnection()->update('mdc_tree_node', ['name' => 'Kizumba renomeada'], ['id' => $v1['Celebrações e Rituais › Kizumba']]);
        $before = $this->activePaths();

        $log = $this->captureLog();

        $this->assertFalse($this->swap());
        $this->assertTrue($log->hasErrorThatContains('parada, sem mudanças: 1 caminhos da v1 não estão ativos, por exemplo "Celebrações e Rituais › Kizumba"'));
        $this->assertSame($before, $this->activePaths());
        $this->assertFalse($this->backupExists());
    }
}
