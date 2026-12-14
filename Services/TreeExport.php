<?php

namespace MDC\Services;

use MapasCulturais\App;
use MDC\Dtos\TreeNode;
use MDC\Entities\Node;

/**
 * A árvore ativa, sem os desativados, no formato do arquivo da carga dela em data/ (CurationTrees).
 */
class TreeExport
{
    static function json(string $tree = Node::TREE_ACTING): string
    {
        $nodes = App::i()->repo(Node::class)->findTree($tree);
        $festivity = isset(CurationTrees::of($tree)['children']);
        $json = json_encode($festivity ? self::festivity($tree, $nodes) : self::entries($nodes), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // O arquivo da atuação usa 2 espaços por nível, o do festejo 1; o json_encode, 4.
        $spaces = $festivity ? 1 : 2;

        $json = preg_replace_callback('/^ +/m', fn ($indent) => str_repeat(' ', strlen($indent[0]) / 4 * $spaces), $json);

        // O arquivo da atuação termina com quebra de linha; o do festejo, não.
        return $festivity ? $json : $json . "\n";
    }

    /**
     * @param TreeNode[] $nodes
     * @return array{fonte: string, itens: list<array<string, mixed>>} a fonte do arquivo e os segmentos com os filhos
     */
    private static function festivity(string $tree, array $nodes): array
    {
        $file = dirname(__DIR__) . '/data/' . CurationTrees::of($tree)['file'];
        $source = is_file($file) ? (string) (json_decode((string) file_get_contents($file), true)['fonte'] ?? '') : '';
        $children = CurationTrees::of($tree)['children'];

        return [
            'fonte' => $source,
            'itens' => array_map(fn (TreeNode $node) => self::segment($node, $children), $nodes),
        ];
    }

    /** @return array<string, mixed> o segmento com os filhos e, quando há, as subtipologias de cada filho */
    private static function segment(TreeNode $node, string $children): array
    {
        $segment = ['segmento' => $node->name, $children => array_map(fn (TreeNode $child) => $child->name, $node->children)];
        $below = [];

        foreach ($node->children as $child) {
            if ($child->children) {
                $below[$child->name] = array_map(fn (TreeNode $grandchild) => $grandchild->name, $child->children);
            }
        }

        return $below ? $segment + ['subtipologias' => $below] : $segment;
    }

    /**
     * @param TreeNode[] $nodes
     * @return array<array{name: string, children?: array}>
     */
    private static function entries(array $nodes): array
    {
        return array_map(
            fn (TreeNode $node) => $node->children ? ['name' => $node->name, 'children' => self::entries($node->children)] : ['name' => $node->name],
            $nodes
        );
    }
}
