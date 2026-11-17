<?php

namespace MDC\Services;

use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * Campo da pergunta "Atuação Cultural": grava o espelho (TreeMirror) da árvore de atuação; `parent: null` em `others`
 * é o "Outro" geral.
 */
class ActingField
{
    const SLUG = 'mdc-atuacao';

    const OTHER_MAX_LENGTH = TreeMirror::OTHER_MAX_LENGTH;

    /** Chave que agrupa os itens sem pai. */
    private const ROOT = 0;

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Árvore de atuação cultural'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [self::class, 'unserialize'],
            // Valida ao salvar; o envio é validado em `Hooks\RegistrationForm::validateTreeFields`.
            'validations' => [
                '\MDC\Services\ActingField::isValid($value)' => self::invalidMessage(),
            ],
        ];
    }

    static function invalidMessage(): string
    {
        return i::__('A seleção de atuação tem itens inválidos. Recarregue a página e confira a seleção.');
    }

    static function staleMessage(array $removed): string
    {
        return sprintf(i::__('Saíram da lista de atuação: %s. Recarregue a página e confira a seleção antes de enviar.'), implode(', ', $removed));
    }

    // O erro da Atuação gravada na inscrição; no rascunho, também o item que saiu da árvore.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        if (!self::isValid($value)) {
            return self::invalidMessage();
        }

        $removed = $registration->status === Registration::STATUS_DRAFT ? self::removedFromTree($value) : [];

        return $removed ? self::staleMessage($removed) : null;
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    static function serialize(mixed $value, mixed $owner = null, ?MetadataDefinition $definition = null): ?string
    {
        return self::mirror()->serialize($value, $owner, $definition);
    }

    static function unserialize(mixed $value): ?array
    {
        return TreeMirror::unserialize($value);
    }

    /** @return string[] o que, no espelho, já não está na árvore atual, como foi gravado */
    static function removedFromTree(array $value): array
    {
        return self::mirror()->removedFromTree($value);
    }

    /**
     * A resposta em cartões, um por segmento, com a árvore escolhida dentro, montada só com o espelho
     * gravado, para as telas de leitura. Cada "Outro" fica no fim da lista onde foi escrito; o geral,
     * depois dos cartões. O visual está em `assets-src/sass/4-components/_c-mdc-acting-view.scss`.
     */
    static function toHtml(array $value): string
    {
        $children_of = self::groupByParent($value);
        $html = '';

        foreach ($children_of[self::ROOT]['nodes'] ?? [] as $segment) {
            $html .= '<div class="mdc-acting-view__segment">'
                . '<div class="mdc-acting-view__title">' . self::escape($segment['name']) . '</div>'
                . self::htmlList($children_of, $segment['id'], 'mdc-acting-view__tree')
                . '</div>';
        }

        foreach ($children_of[self::ROOT]['others'] ?? [] as $text) {
            $html .= '<p class="mdc-acting-view__other">' . self::escape(sprintf(i::__('Outro (geral): %s'), $text)) . '</p>';
        }

        return $html === '' ? '' : "<div class=\"mdc-acting-view\">{$html}</div>";
    }

    /**
     * A resposta em texto, um caminho por linha ("Saberes e Ofícios › Artesanato › Couro › Bruacas"),
     * para o PDF da ficha. Cada "Outro" sai no caminho onde foi escrito; o geral, por último.
     */
    static function toText(array $value, string $separator = "\n"): string
    {
        return implode($separator, self::textPaths(self::groupByParent($value), self::ROOT, []));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return self::toText($value, ' | ');
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $snapshot = self::unserialize($value);

        return $snapshot ? self::toText($snapshot) : null;
    }

    // Confere só a estrutura do espelho.
    static function isValid(mixed $value): bool
    {
        return TreeMirror::isValid($value);
    }

    /** @return array<int,array{nodes?: array, others?: string[]}> itens e textos de "Outro", por id do pai */
    private static function groupByParent(array $value): array
    {
        $ids = array_column($value['nodes'] ?? [], 'id');
        $children_of = [];

        // Item com pai fora do espelho vai para a raiz.
        foreach ($value['nodes'] ?? [] as $node) {
            $parent = in_array($node['parent'], $ids, true) ? $node['parent'] : self::ROOT;
            $children_of[$parent]['nodes'][] = $node;
        }

        foreach ($value['others'] ?? [] as $other) {
            $parent = in_array($other['parent'], $ids, true) ? $other['parent'] : self::ROOT;
            $children_of[$parent]['others'][] = $other['text'];
        }

        return $children_of;
    }

    // Um caminho por linha, até o último item escolhido de cada ramo; os "Outro" fecham o caminho onde estão.
    private static function textPaths(array $children_of, int $parent, array $path): array
    {
        $lines = [];

        foreach ($children_of[$parent]['nodes'] ?? [] as $node) {
            $node_path = [...$path, $node['name']];
            $below = self::textPaths($children_of, $node['id'], $node_path);

            array_push($lines, ...($below ?: [implode(' › ', $node_path)]));
        }

        foreach ($children_of[$parent]['others'] ?? [] as $text) {
            $label = $parent === self::ROOT ? sprintf(i::__('Outro (geral): %s'), $text) : sprintf(i::__('Outro: %s'), $text);
            $lines[] = implode(' › ', [...$path, $label]);
        }

        return $lines;
    }

    private static function htmlList(array $children_of, int $parent, string $class = ''): string
    {
        $items = '';

        foreach ($children_of[$parent]['nodes'] ?? [] as $node) {
            $items .= '<li>' . self::escape($node['name']) . self::htmlList($children_of, $node['id']) . '</li>';
        }

        foreach ($children_of[$parent]['others'] ?? [] as $text) {
            $items .= '<li class="mdc-acting-view__other">' . self::escape(sprintf(i::__('Outro: %s'), $text)) . '</li>';
        }

        if ($items === '') {
            return '';
        }

        return $class ? "<ul class=\"{$class}\">{$items}</ul>" : "<ul>{$items}</ul>";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    private static function mirror(): TreeMirror
    {
        return new TreeMirror(Node::TREE_ACTING);
    }
}
