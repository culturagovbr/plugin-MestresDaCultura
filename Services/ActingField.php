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
 *
 * A chave `more` guarda o "Não identificado" e os textos abaixo de texto, um por lista: `{at: 'n12', unidentified: true}`,
 * `{at: 'n12.t', text}`. O `at` é a lista: `n<id>` abaixo do item e, a cada `.t`, abaixo do texto daquela lista. O
 * sufixo `.u` (lista abaixo do "Não identificado") só existe em respostas antigas, que seguem lidas.
 */
class ActingField
{
    const SLUG = 'mdc-atuacao';

    const OTHER_MAX_LENGTH = TreeMirror::OTHER_MAX_LENGTH;

    /** Chave que agrupa os itens sem pai. */
    private const ROOT = 0;

    /** Nível da Atividade, o último da árvore. */
    const LAST_LEVEL = 4;

    /** Nível a partir do qual a lista oferece "Não identificado". */
    const UNIDENTIFIED_FROM_LEVEL = 2;

    const MORE_MAX_ENTRIES = 100;

    private const AT_PATTERN = '/^n([1-9][0-9]*)((?:\.[tu])*)$/';

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Árvore de atuação cultural'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [self::class, 'unserialize'],
            // Valida ao salvar; o envio é validado em `Hooks\RegistrationForm::validateOwnFields`.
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

    /** @param string[] $paths */
    static function outdatedMessage(array $paths): string
    {
        return sprintf(i::__('Revise a Atuação: "Não identificado" encerra o caminho, e abaixo de um texto só cabe outro texto: %s'), implode('; ', $paths));
    }

    /** @param string[] $paths */
    static function incompleteMessage(array $paths): string
    {
        return sprintf(i::__('Complete até a Atividade: %s'), implode('; ', $paths));
    }

    // O erro da Atuação: estrutura, item que saiu da árvore (no rascunho) e, fora da gravação, o que fica abaixo de
    // "Não identificado" ou de texto (no campo em preenchimento) e o caminho que não chega à Atividade.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        if (!self::isValid($value)) {
            return self::invalidMessage();
        }

        $removed = $registration->status === Registration::STATUS_DRAFT ? self::removedFromTree($value) : [];

        if ($removed) {
            return self::staleMessage($removed);
        }

        if (TreeMirror::isSaving()) {
            return null;
        }

        $outdated = self::isBeingFilled($registration, $fieldName) ? self::outdatedPaths($value) : [];

        if ($outdated) {
            return self::outdatedMessage($outdated);
        }

        $incomplete = self::incompletePaths($value);

        return $incomplete ? self::incompleteMessage($incomplete) : null;
    }

    // O campo em preenchimento: no rascunho ou reaberto na correção e na atualização.
    private static function isBeingFilled(Registration $registration, string $fieldName): bool
    {
        return $registration->status === Registration::STATUS_DRAFT || in_array($fieldName, ApprovedUpdate::writable($registration), true);
    }

    /**
     * Caminhos que só a regra antiga aceitava: algo abaixo de "Não identificado" ou "Não identificado" abaixo de texto.
     * @return string[]
     */
    static function outdatedPaths(array $value): array
    {
        $more = self::moreOf($value);
        $others = self::firstOthers($value);
        $names = array_column($value['nodes'] ?? [], 'name', 'id');
        $parent_of = array_column($value['nodes'] ?? [], 'parent', 'id');
        $paths = [];

        foreach ($more as $at => $entry) {
            if (!preg_match(self::AT_PATTERN, $at, $match)) {
                continue;
            }

            $marks = array_values(array_filter(explode('.', $match[2])));

            if (!in_array('u', $marks, true) && !(isset($entry['unidentified']) && in_array('t', $marks, true))) {
                continue;
            }

            $chain = [];

            for ($id = (int) $match[1]; $id !== null && isset($names[$id]) && count($chain) <= self::LAST_LEVEL; $id = $parent_of[$id] ?? null) {
                array_unshift($chain, (string) $names[$id]);
            }

            $paths[] = implode(' › ', [...$chain, ...self::marksPath((int) $match[1], $marks, $others, $more), self::moreLabel($entry)]);
        }

        return $paths;
    }

    /**
     * Caminhos que param num item da lista antes da Atividade; texto e "Não identificado" encerram o caminho, e o
     * "Outro" geral não conta.
     * @return string[]
     */
    static function incompletePaths(array $value): array
    {
        $children_of = self::groupByParent($value);
        $more = self::moreOf($value);

        return self::shortPaths($children_of, $more, self::ROOT, [], 1);
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // O espelho da árvore e, quando houver, o `more` com o texto aparado.
    static function serialize(mixed $value, mixed $owner = null, ?MetadataDefinition $definition = null): ?string
    {
        $stored = self::mirror()->serialize($value, $owner, $definition);
        $more = self::normalizeMore($value);

        if ($stored === null || !$more) {
            return $stored;
        }

        return json_encode([...json_decode($stored, true), 'more' => $more], JSON_UNESCAPED_UNICODE);
    }

    static function unserialize(mixed $value): ?array
    {
        return TreeMirror::unserialize($value);
    }

    /** @return string[] o que, no espelho, já não está na árvore atual, como foi gravado, com os textos do `more` */
    static function removedFromTree(array $value): array
    {
        $mirror = self::mirror();
        $removed = $mirror->removedFromTree($value);

        if (!$removed) {
            return [];
        }

        $parent_of = array_column($value['nodes'] ?? [], 'parent', 'id');
        $gone = [];

        foreach ($value['more'] ?? [] as $entry) {
            if (!isset($entry['text'])) {
                continue;
            }

            $id = (int) substr(strtok($entry['at'], '.'), 1);
            $gone[$id] ??= (bool) $mirror->removedFromTree(['nodes' => self::chain($value['nodes'] ?? [], $parent_of, $id), 'others' => []]);

            if ($gone[$id]) {
                $removed[] = sprintf(i::__('Outro: %s'), $entry['text']);
            }
        }

        return $removed;
    }

    /**
     * A resposta em cartões, um por segmento, com a árvore escolhida dentro, montada só com o espelho
     * gravado, para as telas de leitura. Cada "Outro" fica no fim da lista onde foi escrito; o geral,
     * depois dos cartões. O visual está em `assets-src/sass/4-components/_c-mdc-acting-view.scss`.
     */
    static function toHtml(array $value): string
    {
        $children_of = self::groupByParent($value);
        $more = self::moreOf($value);
        $html = '';

        foreach ($children_of[self::ROOT]['nodes'] ?? [] as $segment) {
            $html .= '<div class="mdc-acting-view__segment">'
                . '<div class="mdc-acting-view__title">' . self::escape($segment['name']) . '</div>'
                . self::htmlList($children_of, $more, $segment['id'], 'mdc-acting-view__tree')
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
        return implode($separator, self::textPaths(self::groupByParent($value), self::moreOf($value), self::ROOT, []));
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

    /**
     * Os textos do `more`, com o item de onde a lista parte e os rótulos entre ele e o texto.
     * @return array{node: int, path: string[], text: string}[]
     */
    static function nestedTexts(array $value): array
    {
        $more = self::moreOf($value);
        $others = self::firstOthers($value);
        $texts = [];

        foreach ($more as $at => $entry) {
            if (!isset($entry['text']) || !preg_match(self::AT_PATTERN, $at, $match)) {
                continue;
            }

            $marks = array_values(array_filter(explode('.', $match[2])));
            $texts[] = ['node' => (int) $match[1], 'path' => self::marksPath((int) $match[1], $marks, $others, $more), 'text' => $entry['text']];
        }

        return $texts;
    }

    /** @return array<int, string> o primeiro texto de "Outro" de cada item */
    private static function firstOthers(array $value): array
    {
        $others = [];

        foreach ($value['others'] ?? [] as $other) {
            $others[$other['parent'] ?? 0] ??= $other['text'];
        }

        return $others;
    }

    /**
     * Os rótulos entre o item e a lista: um por marca (`t` texto, `u` "Não identificado").
     * @param string[] $marks
     * @return string[]
     */
    private static function marksPath(int $id, array $marks, array $others, array $more): array
    {
        $path = [];
        $list = 'n' . $id;

        foreach ($marks as $mark) {
            $above = $list === 'n' . $id && $mark === 't' ? ['text' => $others[$id] ?? ''] : ($more[$list] ?? []);
            $path[] = $mark === 'u' ? i::__('Não identificado') : sprintf(i::__('Outro: %s'), $above['text'] ?? '');
            $list .= '.' . $mark;
        }

        return $path;
    }

    // Confere a estrutura do espelho e do `more`.
    static function isValid(mixed $value): bool
    {
        return TreeMirror::isValid($value) && self::isValidMore($value);
    }

    /**
     * O `more` tem pai marcado, uma entrada por lista, até a Atividade, e o "Não identificado" sozinho na sua lista,
     * a partir da Subtipologia.
     */
    private static function isValidMore(array $value): bool
    {
        $more = $value['more'] ?? [];

        if (!is_array($more) || !array_is_list($more) || count($more) > self::MORE_MAX_ENTRIES) {
            return false;
        }

        $parent_of = [];
        $nodes_in = [];
        $texts_in = [];

        foreach ($value['nodes'] as $node) {
            $parent_of[$node['id']] = $node['parent'] ?? null;

            if ($parent_of[$node['id']] !== null) {
                $nodes_in[$parent_of[$node['id']]] = true;
            }
        }

        foreach ($value['others'] as $other) {
            $parent = $other['parent'] ?? null;

            if ($parent !== null) {
                $texts_in[$parent] = true;

                if (self::depth($parent_of, $parent) >= self::LAST_LEVEL) {
                    return false;
                }
            }
        }

        $by_at = [];

        foreach ($more as $entry) {
            $at = is_array($entry) ? ($entry['at'] ?? null) : null;

            if (!is_string($at) || isset($by_at[$at]) || !preg_match(self::AT_PATTERN, $at, $match)) {
                return false;
            }

            $unidentified = ($entry['unidentified'] ?? null) === true && !array_key_exists('text', $entry);
            $text = $entry['text'] ?? null;
            $has_text = is_string($text) && $text !== '' && mb_strlen($text) <= self::OTHER_MAX_LENGTH && !array_key_exists('unidentified', $entry);

            if ($unidentified === $has_text) {
                return false;
            }

            $id = (int) $match[1];

            if (!array_key_exists($id, $parent_of)) {
                return false;
            }

            $level = self::depth($parent_of, $id) + strlen($match[2]) / 2 + 1;

            if ($level > self::LAST_LEVEL || ($unidentified && $level < self::UNIDENTIFIED_FROM_LEVEL)) {
                return false;
            }

            if ($match[2] === '' && (!$unidentified || isset($nodes_in[$id]) || isset($texts_in[$id]))) {
                return false;
            }

            $by_at[$at] = $unidentified ? 'u' : 't';
        }

        foreach ($by_at as $at => $kind) {
            $parent = substr($at, 0, -2);
            $mark = substr($at, -1);

            if (!str_contains($at, '.')) {
                continue;
            }

            $holds = str_contains($parent, '.') ? ($by_at[$parent] ?? null) === $mark
                : ($mark === 't' ? isset($texts_in[(int) substr($parent, 1)]) : ($by_at[$parent] ?? null) === 'u');

            if (!$holds) {
                return false;
            }
        }

        return true;
    }

    // Nível do item no espelho, a partir do segmento (1).
    private static function depth(array $parent_of, int $id): int
    {
        $level = 1;

        while (($id = $parent_of[$id] ?? null) !== null && $level <= self::LAST_LEVEL) {
            $level++;
        }

        return $level;
    }

    /** @return array o item e seus ancestrais, do espelho */
    private static function chain(array $nodes, array $parent_of, int $id): array
    {
        $ids = [];

        for ($current = $id; $current !== null && !in_array($current, $ids, true); $current = $parent_of[$current] ?? null) {
            $ids[] = $current;
        }

        return array_values(array_filter($nodes, fn ($node) => in_array($node['id'], $ids, true)));
    }

    /** @return array{at: string, text?: string, unidentified?: true}[] o `more` enviado, com o texto aparado */
    private static function normalizeMore(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $more = json_decode(json_encode($value), true)['more'] ?? [];
        $normalized = [];

        foreach (is_array($more) ? $more : [] as $entry) {
            $at = is_array($entry) ? ($entry['at'] ?? null) : null;

            if (!is_string($at)) {
                continue;
            }

            if (!empty($entry['unidentified'])) {
                $normalized[] = ['at' => $at, 'unidentified' => true];
            } elseif (is_string($entry['text'] ?? null) && trim($entry['text']) !== '') {
                $normalized[] = ['at' => $at, 'text' => trim($entry['text'])];
            }
        }

        return $normalized;
    }

    /** @return array<string, array> o `more` gravado, por lista */
    private static function moreOf(array $value): array
    {
        return array_column(is_array($value['more'] ?? null) ? $value['more'] : [], null, 'at');
    }

    private static function moreLabel(array $entry): string
    {
        return isset($entry['text']) ? sprintf(i::__('Outro: %s'), $entry['text']) : i::__('Não identificado');
    }

    // A lista abaixo da entrada do `more`.
    private static function belowMore(string $at, array $entry): string
    {
        return $at . (isset($entry['text']) ? '.t' : '.u');
    }

    /** @return string[] caminhos do `more` a partir da lista `$at` */
    private static function morePaths(array $more, string $at, array $path): array
    {
        if (!isset($more[$at])) {
            return [];
        }

        $entry_path = [...$path, self::moreLabel($more[$at])];

        return self::morePaths($more, self::belowMore($at, $more[$at]), $entry_path) ?: [implode(' › ', $entry_path)];
    }

    /** @return string[] caminhos que param num item antes da Atividade, a partir da lista do item `$parent` no nível `$level` */
    private static function shortPaths(array $children_of, array $more, int $parent, array $path, int $level): array
    {
        $short = [];

        foreach ($children_of[$parent]['nodes'] ?? [] as $node) {
            $node_path = [...$path, $node['name']];
            $below = self::shortPaths($children_of, $more, $node['id'], $node_path, $level + 1);
            $leaf = !isset($children_of[$node['id']]) && !isset($more["n{$node['id']}"]);

            array_push($short, ...($leaf && $level < self::LAST_LEVEL ? [implode(' › ', $node_path)] : $below));
        }

        return $short;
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
    private static function textPaths(array $children_of, array $more, int $parent, array $path): array
    {
        $lines = [];

        foreach ($children_of[$parent]['nodes'] ?? [] as $node) {
            $node_path = [...$path, $node['name']];
            $below = self::textPaths($children_of, $more, $node['id'], $node_path);

            array_push($lines, ...($below ?: [implode(' › ', $node_path)]));
        }

        foreach ($children_of[$parent]['others'] ?? [] as $index => $text) {
            $label = $parent === self::ROOT ? sprintf(i::__('Outro (geral): %s'), $text) : sprintf(i::__('Outro: %s'), $text);
            $below = $parent !== self::ROOT && $index === 0 ? self::morePaths($more, "n{$parent}.t", [...$path, $label]) : [];

            array_push($lines, ...($below ?: [implode(' › ', [...$path, $label])]));
        }

        return [...$lines, ...self::morePaths($more, "n{$parent}", $path)];
    }

    private static function htmlList(array $children_of, array $more, int $parent, string $class = ''): string
    {
        $items = '';

        foreach ($children_of[$parent]['nodes'] ?? [] as $node) {
            $items .= '<li>' . self::escape($node['name']) . self::htmlList($children_of, $more, $node['id']) . '</li>';
        }

        foreach ($children_of[$parent]['others'] ?? [] as $index => $text) {
            $below = $index === 0 ? self::moreHtml($more, "n{$parent}.t") : '';
            $items .= '<li class="mdc-acting-view__other">' . self::escape(sprintf(i::__('Outro: %s'), $text))
                . ($below === '' ? '' : "<ul>{$below}</ul>") . '</li>';
        }

        $items .= self::moreHtml($more, "n{$parent}");

        if ($items === '') {
            return '';
        }

        return $class ? "<ul class=\"{$class}\">{$items}</ul>" : "<ul>{$items}</ul>";
    }

    // O item do `more` na lista `$at`, com a lista de baixo dentro.
    private static function moreHtml(array $more, string $at): string
    {
        if (!isset($more[$at])) {
            return '';
        }

        $below = self::moreHtml($more, self::belowMore($at, $more[$at]));

        return '<li class="mdc-acting-view__other">' . self::escape(self::moreLabel($more[$at]))
            . ($below === '' ? '' : "<ul>{$below}</ul>") . '</li>';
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
