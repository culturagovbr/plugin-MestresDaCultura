<?php

namespace MDC\Repositories;

use MapasCulturais\Entities\Registration;
use MDC\Dtos\CurationNode;
use MDC\Dtos\TreeNode;
use MDC\Entities\Node as NodeEntity;
use MDC\Services\CurationTrees;
use MDC\Services\TreeDuplicates;
use MDC\Services\TreeEquivalence;

class Node extends \MapasCulturais\Repository
{
    /** Chave que agrupa os nós sem pai, já que o índice de um array não pode ser nulo. */
    private const ROOT = 0;

    /**
     * A árvore (a de atuação, sem outra indicada), aninhada, sem os nós removidos.
     *
     * @return TreeNode[]
     */
    function findTree(string $tree = NodeEntity::TREE_ACTING): array
    {
        $nodes = $this->findBy(
            ['status' => NodeEntity::STATUS_ENABLED, 'tree' => $tree],
            ['level' => 'ASC', 'displayOrder' => 'ASC', 'id' => 'ASC']
        );

        return $this->nest($this->groupByParent($nodes), self::ROOT);
    }

    /**
     * A árvore (a de atuação, sem outra indicada) como a curadoria vê: com os desativados e o uso de cada item,
     * sem a lixeira.
     *
     * @return CurationNode[]
     */
    function findCurationTree(string $tree = NodeEntity::TREE_ACTING): array
    {
        $nodes = $this->createQueryBuilder('n')
            ->where('n.status != :trash')->andWhere('n.tree = :tree')
            ->setParameter('trash', NodeEntity::STATUS_TRASH)->setParameter('tree', $tree)
            ->orderBy('n.level', 'ASC')->addOrderBy('n.displayOrder', 'ASC')->addOrderBy('n.id', 'ASC')
            ->getQuery()->getResult();

        $context = ['usage' => $this->countUsage(CurationTrees::of($tree)['field']), 'equivalences' => (new TreeEquivalence())->all()] + (new TreeDuplicates())->forTree($tree);

        return $this->nestForCuration($this->groupByParent($nodes), self::ROOT, $context);
    }

    /**
     * Nomes da raiz até o nó, inclusive. Vazio se o nó não existir.
     *
     * @return string[]
     */
    function findPath(int $id): array
    {
        $path = [];

        for ($node = $this->find($id); $node; $node = $node->parent) {
            array_unshift($path, $node->name);
        }

        return $path;
    }

    /**
     * Caminho de cada item da árvore (fora a lixeira), da raiz até ele, numa consulta só.
     *
     * @return array<int,string> id => "Segmento › Tipologia › ..."
     */
    function findPaths(string $tree = NodeEntity::TREE_ACTING): array
    {
        $rows = $this->_em->getConnection()->fetchAllAssociative('SELECT id, parent_id, name FROM mdc_tree_node WHERE status != ? AND tree = ?', [NodeEntity::STATUS_TRASH, $tree]);
        $nodes = array_column($rows, null, 'id');
        $paths = [];

        foreach ($nodes as $id => $node) {
            $names = [];

            for ($current = $node; $current; $current = $nodes[$current['parent_id']] ?? null) {
                array_unshift($names, $current['name']);
            }

            $paths[(int) $id] = implode(' › ', $names);
        }

        return $paths;
    }

    /**
     * Ids de toda a subárvore, sem o próprio nó. Inclui os removidos: é pergunta estrutural.
     *
     * @return int[]
     */
    function findDescendantIds(int $id): array
    {
        $children_of = $this->groupByParent($this->findAll());

        $descendants = [];
        $pending = $children_of[$id] ?? [];

        while ($pending) {
            $current = array_pop($pending);
            $descendants[] = $current->id;
            $pending = array_merge($pending, $children_of[$current->id] ?? []);
        }

        return $descendants;
    }

    /**
     * @param NodeEntity[] $nodes
     * @return array<int,NodeEntity[]>
     */
    private function groupByParent(array $nodes): array
    {
        $children_of = [];

        foreach ($nodes as $node) {
            $children_of[$node->parent ? $node->parent->id : self::ROOT][] = $node;
        }

        return $children_of;
    }

    /**
     * Cadastros que marcaram cada item, pelo espelho gravado nas respostas do campo da árvore, sem os da lixeira.
     *
     * @return array<int,array{sent: int, drafts: int}>
     */
    private function countUsage(string $fieldType): array
    {
        $rows = $this->_em->getConnection()->fetchAllAssociative(
            "SELECT (node->>'id')::int AS id,
                    COUNT(DISTINCT r.id) FILTER (WHERE r.status > :draft) AS sent,
                    COUNT(DISTINCT r.id) FILTER (WHERE r.status = :draft) AS drafts
               FROM registration_meta m
               JOIN registration r ON r.id = m.object_id
               JOIN registration_field_configuration f ON m.key = 'field_' || f.id AND f.field_type = :type
              CROSS JOIN LATERAL jsonb_array_elements(m.value::jsonb -> 'nodes') AS node
              WHERE m.value LIKE '{%'
              GROUP BY 1",
            ['draft' => Registration::STATUS_DRAFT, 'type' => $fieldType]
        );

        $usage = [];

        foreach ($rows as $row) {
            $usage[(int) $row['id']] = ['sent' => (int) $row['sent'], 'drafts' => (int) $row['drafts']];
        }

        return $usage;
    }

    /**
     * @param array<int,NodeEntity[]> $children_of
     * @param array{usage: array<int,array{sent: int, drafts: int}>, equivalences: array<int,int>, duplicates: array<int,int[]>, legitimate: int[]} $context
     * @return CurationNode[]
     */
    private function nestForCuration(array $children_of, int $parent_id, array $context): array
    {
        $branch = [];

        foreach ($children_of[$parent_id] ?? [] as $node) {
            $branch[] = new CurationNode(
                $node->id,
                $node->name,
                $node->status === NodeEntity::STATUS_ENABLED,
                $context['usage'][$node->id]['sent'] ?? 0,
                $context['usage'][$node->id]['drafts'] ?? 0,
                $context['equivalences'][$node->id] ?? null,
                $context['duplicates'][$node->id] ?? [],
                in_array($node->id, $context['legitimate'], true),
                $this->nestForCuration($children_of, $node->id, $context),
            );
        }

        return $branch;
    }

    /**
     * @param array<int,NodeEntity[]> $children_of
     * @return TreeNode[]
     */
    private function nest(array $children_of, int $parent_id): array
    {
        $branch = [];

        foreach ($children_of[$parent_id] ?? [] as $node) {
            $branch[] = new TreeNode($node->id, $node->name, $this->nest($children_of, $node->id));
        }

        return $branch;
    }

    /**
     * A árvore como está, para ler respostas gravadas: cada item com pai, nome e se está ativo, e as equivalências.
     * @return array{0: array<int, array{parent: ?int, name: string, enabled: bool}>, 1: array<int, int>}
     */
    function findCurrent(string $tree): array
    {
        $conn = $this->_em->getConnection();
        $nodes = [];

        foreach ($conn->fetchAllAssociative('SELECT id, parent_id, name, status FROM mdc_tree_node WHERE tree = :tree', ['tree' => $tree]) as $row) {
            $nodes[(int) $row['id']] = [
                'parent' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
                'name' => (string) $row['name'],
                'enabled' => (int) $row['status'] === NodeEntity::STATUS_ENABLED,
            ];
        }

        $equivalent = array_map('intval', $conn->fetchAllKeyValue(
            'SELECT e.node_id, e.equivalent_to FROM mdc_tree_equivalence e JOIN mdc_tree_node n ON n.id = e.node_id WHERE n.tree = :tree',
            ['tree' => $tree]
        ));

        return [$nodes, $equivalent];
    }
}
