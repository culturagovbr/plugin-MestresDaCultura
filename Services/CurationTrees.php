<?php

namespace MDC\Services;

use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * As árvores da curadoria e o que muda de uma para outra: textos, níveis, o campo que conta o uso, o arquivo da carga
 * e se a árvore tem a fila do "Não encontrou?".
 */
final class CurationTrees
{
    /**
     * @return array<string, array<string, mixed>> árvore => title, subtitle, root, levels, field, file, queue e, nas
     *     árvores de segmento e filhos, `children` (a chave dos filhos no arquivo)
     */
    static function all(): array
    {
        return [
            Node::TREE_ACTING => [
                'title' => i::__('Curadoria da Árvore de Atuação'),
                'subtitle' => i::__('Segmento › Tipologia › Subtipologia › Atividade: a lista que aparece na pergunta "Atuação Cultural" do cadastro.'),
                'root' => i::__('Atuação Cultural'),
                'levels' => [i::__('Segmento'), i::__('Tipologia'), i::__('Subtipologia'), i::__('Atividade')],
                'field' => ActingField::SLUG,
                'file' => 'atuacao.json',
                'queue' => true,
            ],
            Node::TREE_FESTIVITY_CLASSIFICATION => [
                'title' => i::__('Curadoria da Classificação do Festejo'),
                'subtitle' => i::__('Segmento › Tipologia: a lista que aparece na pergunta "Classificação do festejo" do cadastro do festejo.'),
                'root' => i::__('Classificação do festejo'),
                'levels' => [i::__('Segmento'), i::__('Tipologia')],
                'field' => FestivityClassificationField::SLUG,
                'file' => 'festejos-classificacao.json',
                'children' => 'tipologias',
                'queue' => false,
            ],
            Node::TREE_FESTIVITY_ECONOMY => [
                'title' => i::__('Curadoria da Economia Criativa do Festejo'),
                'subtitle' => i::__('Segmento › Atividade: a lista que aparece na pergunta das atividades da economia da cultura do cadastro do festejo.'),
                'root' => i::__('Economia criativa do festejo'),
                'levels' => [i::__('Segmento'), i::__('Atividade')],
                'field' => FestivityEconomyField::SLUG,
                'file' => 'festejos-economia.json',
                'children' => 'ocupacoes',
                'queue' => false,
            ],
        ];
    }

    /** @return array<string, mixed> a definição da árvore */
    static function of(string $tree): array
    {
        return self::all()[$tree] ?? throw new \InvalidArgumentException("Árvore desconhecida: {$tree}");
    }

    static function maxLevel(string $tree): int
    {
        return count(self::of($tree)['levels']);
    }
}
