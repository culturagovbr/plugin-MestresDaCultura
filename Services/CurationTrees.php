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
     * @return array<string, array<string, mixed>> árvore => title, subtitle, name, root, question, example, other,
     *     levels, field, file, queue e, nas árvores dos festejos, `children` (a chave dos filhos no arquivo)
     */
    static function all(): array
    {
        return [
            Node::TREE_ACTING => [
                'title' => i::__('Curadoria da Árvore de Atuação'),
                'subtitle' => i::__('Segmento › Tipologia › Subtipologia › Atividade: a lista que aparece na pergunta "Atuação Cultural" do cadastro.'),
                'name' => i::__('Árvore de Atuação'),
                'root' => i::__('Atuação Cultural'),
                'question' => i::__('Atuação Cultural'),
                'example' => i::__('coco, rabeca, benzedeira'),
                'other' => i::__('Não encontrou sua atuação na lista?'),
                'levels' => [i::__('Segmento'), i::__('Tipologia'), i::__('Subtipologia'), i::__('Atividade')],
                'field' => ActingField::SLUG,
                'file' => 'atuacao.json',
                'queue' => true,
            ],
            Node::TREE_FESTIVITY_CLASSIFICATION => [
                'title' => i::__('Curadoria da Classificação do Festejo'),
                'subtitle' => i::__('Segmento › Tipologia › Subtipologia: a lista que aparece na pergunta "Classificação do festejo" do cadastro do festejo.'),
                'name' => i::__('Árvore da Classificação do Festejo'),
                'root' => i::__('Classificação do festejo'),
                'question' => i::__('Classificação do festejo'),
                'example' => i::__('carnaval, congada, folia de reis'),
                'other' => i::__('Outra tipologia'),
                'levels' => [i::__('Segmento'), i::__('Tipologia'), i::__('Subtipologia')],
                'field' => FestivityClassificationField::SLUG,
                'file' => 'festejos-classificacao.json',
                'children' => 'tipologias',
                'queue' => true,
            ],
            Node::TREE_FESTIVITY_ECONOMY => [
                'title' => i::__('Curadoria da Economia Criativa do Festejo'),
                'subtitle' => i::__('Segmento › Atividade: a lista que aparece na pergunta das atividades da economia da cultura do cadastro do festejo.'),
                'name' => i::__('Árvore da Economia Criativa do Festejo'),
                'root' => i::__('Economia criativa do festejo'),
                'question' => i::__('Quais atividades da economia da cultura, criativa e solidária são envolvidas para a realização do festejo?'),
                'example' => i::__('iluminador, costureira, cozinheira'),
                'other' => i::__('Não encontrou a atividade na lista?'),
                'levels' => [i::__('Segmento'), i::__('Atividade')],
                'field' => FestivityEconomyField::SLUG,
                'file' => 'festejos-economia.json',
                'children' => 'ocupacoes',
                'queue' => true,
            ],
        ];
    }

    /** @return array<string, mixed> a definição da árvore */
    static function of(string $tree): array
    {
        return self::all()[$tree] ?? throw new \InvalidArgumentException("Árvore desconhecida: {$tree}");
    }

    // A árvore pedida, da lista; fora dela, a de atuação.
    static function requested(mixed $tree): string
    {
        return is_string($tree) && isset(self::all()[$tree]) ? $tree : Node::TREE_ACTING;
    }

    /** @return array<string, mixed> o que a tela da curadoria usa da árvore */
    static function forPage(string $tree): array
    {
        $definition = self::of($tree);

        return ['key' => $tree] + array_intersect_key($definition, array_flip(['name', 'root', 'question', 'example', 'other', 'levels', 'file', 'queue']));
    }

    static function maxLevel(string $tree): int
    {
        return count(self::of($tree)['levels']);
    }
}
