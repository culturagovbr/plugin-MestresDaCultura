<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * Campo da classificação do festejo: segmento, até duas tipologias e, abaixo de cada uma, as subtipologias ou o texto.
 * Grava o espelho da árvore (TreeMirror) e o `more`, como na Atuação: `{at: 'n<segmento>.t', text}`, a subtipologia
 * escrita abaixo da tipologia escrita. O "Não identificado" (`{at: 'n<id>', unidentified: true}`, abaixo do segmento ou
 * da tipologia) só existe em respostas antigas, que seguem lidas.
 */
class FestivityClassificationField
{
    const SLUG = 'mdc-festejo-classificacao';

    const MAX_TYPOLOGIES = 2;

    /** Nível da Subtipologia, o último da árvore. */
    const LAST_LEVEL = 3;

    private const AT_PATTERN = '/^n([1-9][0-9]*)(\.t)?$/';

    // As chaves do evento que a classificação aprovada preenche.
    const COPIED_EVENT_KEYS = [FestivityFields::SEGMENT, FestivityFields::TYPOLOGIES, FestivityFields::OTHER_TYPOLOGY, FestivityFields::NODES, FestivityFields::SUBTYPOLOGIES];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Classificação do festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [TreeMirror::class, 'unserialize'],
            'validations' => [
                '\MDC\Services\FestivityClassificationField::isValid($value)' => self::invalidMessage(),
            ],
        ];
    }

    static function invalidMessage(): string
    {
        return i::__('A classificação tem itens inválidos. Recarregue a página e confira a seleção.');
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // O espelho da árvore e, quando houver, o `more` com os "Não identificado".
    static function serialize(mixed $value, mixed $owner = null, ?MetadataDefinition $definition = null): ?string
    {
        $stored = self::mirror()->serialize($value, $owner, $definition);
        $more = self::normalizeMore($value);

        if ($stored === null || !$more) {
            return $stored;
        }

        return json_encode([...json_decode($stored, true), 'more' => $more], JSON_UNESCAPED_UNICODE);
    }

    /**
     * A estrutura do espelho, com no máximo três níveis e um texto por tipologia; o "Não identificado" sozinho na lista
     * do segmento ou de uma tipologia marcada; o texto abaixo da tipologia escrita.
     */
    static function isValid(mixed $value): bool
    {
        if (!TreeMirror::isValid($value)) {
            return false;
        }

        $levels = self::levelsOf($value);

        if (max([0, ...$levels]) > self::LAST_LEVEL) {
            return false;
        }

        $texts = [];

        foreach ($value['others'] as $other) {
            $parent = $other['parent'] ?? null;

            if ($parent !== null && $levels[$parent] === 2) {
                if (isset($texts[$parent])) {
                    return false;
                }

                $texts[$parent] = true;
            } elseif ($parent !== null && $levels[$parent] !== 1) {
                return false;
            }
        }

        $more = $value['more'] ?? [];

        if (!is_array($more) || !array_is_list($more)) {
            return false;
        }

        $children = array_count_values(array_filter(array_map(fn ($node) => $node['parent'] ?? null, $value['nodes'])));
        $texts_in = array_count_values(array_filter(array_map(fn ($other) => $other['parent'] ?? null, $value['others'])));
        $seen = [];

        foreach ($more as $entry) {
            $at = is_array($entry) ? ($entry['at'] ?? null) : null;

            if (!is_string($at) || isset($seen[$at]) || !preg_match(self::AT_PATTERN, $at, $match)) {
                return false;
            }

            $id = (int) $match[1];
            $unidentified = ($entry['unidentified'] ?? null) === true && !array_key_exists('text', $entry);
            $text = $entry['text'] ?? null;
            $has_text = is_string($text) && $text !== '' && mb_strlen($text) <= TreeMirror::OTHER_MAX_LENGTH && !array_key_exists('unidentified', $entry);
            $level = $levels[$id] ?? null;

            // Sem sufixo: "Não identificado" sozinho na lista do segmento ou da tipologia; `.t`: texto abaixo da
            // tipologia escrita.
            $fits = isset($match[2])
                ? $has_text && $level === 1 && isset($texts_in[$id])
                : $unidentified && in_array($level, [1, 2], true) && !isset($children[$id]) && !isset($texts_in[$id]);

            if (!$fits) {
                return false;
            }

            $seen[$at] = true;
        }

        return true;
    }

    /**
     * O erro da classificação gravada na inscrição; sem erro, null. Fora da gravação, no campo em preenchimento, recusa
     * o "Não identificado"; no rascunho, item desativado ou que mudou de segmento; depois do envio, só o desativado que não
     * estava no espelho gravado.
     */
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        if (!self::isValid($value)) {
            return self::invalidMessage();
        }

        $filling = !TreeMirror::isSaving() && TreeMirror::isBeingFilled($registration, $fieldName);

        if ($filling && self::hasUnidentified($value)) {
            return i::__('Revise a classificação: "Não identificado" saiu da lista; marque uma opção ou "Outro (informar)".');
        }

        if (!self::followsTheRules($value)) {
            return sprintf(i::__('Escolha um segmento e de 1 a %d tipologias dele; "Outro" conta como uma.'), self::MAX_TYPOLOGIES);
        }

        $removed = self::mirror()->removedSinceStored($registration, $fieldName, $value);
        $moved = $removed ? [] : self::mirror()->movedFromTree($registration, $value);

        $missing = $removed || $moved || TreeMirror::isSaving() ? [] : self::missingSubtypologies($value);

        return match (true) {
            (bool) $removed => sprintf(i::__('Saíram da lista de classificação: %s. Recarregue a página e confira a seleção.'), implode(', ', $removed)),
            (bool) $moved => sprintf(i::__('Mudaram de segmento na lista de classificação: %s. Recarregue a página e confira a seleção.'), implode(', ', $moved)),
            (bool) $missing => sprintf(i::__('Escolha a subtipologia de: %s. Se não estiver na lista, marque "Outro (informar)".'), implode(', ', $missing)),
            default => null,
        };
    }

    /**
     * As chaves do evento pela classificação aprovada: o segmento, as tipologias, a outra tipologia e as subtipologias.
     * @return array<string, string|string[]> vazio quando não há resposta
     */
    static function eventFields(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        [$segment, $typologies, $other] = self::parts($value);

        return [
            FestivityFields::SEGMENT => $segment,
            FestivityFields::TYPOLOGIES => $typologies,
            FestivityFields::OTHER_TYPOLOGY => $other,
            FestivityFields::NODES => self::nodesOf($value),
            FestivityFields::SUBTYPOLOGIES => array_map(
                fn ($entry) => $entry['typology'] . ' › ' . $entry['name'],
                array_values(array_filter(self::below($value), fn ($entry) => $entry['kind'] !== 'unidentified'))
            ),
        ];
    }

    /** @return array<string, string|string[]> as chaves do evento limpas, para o campo escondido */
    static function clearedEventFields(): array
    {
        return [FestivityFields::SEGMENT => '', FestivityFields::TYPOLOGIES => [], FestivityFields::OTHER_TYPOLOGY => '', FestivityFields::NODES => '', FestivityFields::SUBTYPOLOGIES => []];
    }

    // A resposta em linhas, com o separador dado.
    static function toText(array $value, string $separator = "\n"): string
    {
        return implode($separator, self::lines($value));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return self::toText($value, ' | ');
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $mirror = TreeMirror::unserialize($value);

        return $mirror ? self::toText($mirror) : null;
    }

    // A resposta em lista, montada só com o espelho, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        $items = array_map(fn ($line) => '<li>' . htmlspecialchars($line, ENT_QUOTES) . '</li>', self::lines($value));

        return $items ? '<ul class="mdc-festivity-tree-view">' . implode('', $items) . '</ul>' : '';
    }

    /** @return string[] o segmento, as tipologias, a outra tipologia e as subtipologias, uma por linha, só as preenchidas */
    private static function lines(array $value): array
    {
        [$segment, $typologies, $other, $subtypologies] = self::parts($value);
        $unidentified = self::unidentifiedTypology($value);

        if ($segment === '' && !$typologies && $other === '' && !$unidentified) {
            return [];
        }

        $lines = [sprintf(i::__('Segmento: %s'), $segment)];

        if ($typologies || $unidentified) {
            $lines[] = sprintf(i::__('Tipologias: %s'), implode(', ', $unidentified ? [i::__('Não identificado')] : $typologies));
        }

        if ($other !== '') {
            $lines[] = sprintf(i::__('Outra tipologia: %s'), $other);
        }

        if ($subtypologies) {
            $lines[] = sprintf(i::__('Subtipologias: %s'), implode(', ', $subtypologies));
        }

        return $lines;
    }

    // Um segmento na raiz, as tipologias e a outra tipologia abaixo dele, e de uma a duas ao todo; as subtipologias
    // ficam abaixo das tipologias e não contam.
    private static function followsTheRules(array $value): bool
    {
        $levels = self::levelsOf($value);
        $roots = array_keys($levels, 1, true);

        if (count($roots) !== 1) {
            return false;
        }

        $segment = $roots[0];
        $others = array_filter($value['others'], fn ($other) => ($other['parent'] ?? null) === $segment);

        foreach ($value['others'] as $other) {
            if (($other['parent'] ?? null) === null) {
                return false;
            }
        }

        $typologies = count(array_keys($levels, 2, true)) + count($others) + (self::unidentifiedTypology($value) ? 1 : 0);

        return $typologies >= 1 && $typologies <= self::MAX_TYPOLOGIES && count($others) <= 1;
    }

    /** @return string[] as tipologias marcadas com subtipologia ativa na árvore que ficaram sem resposta abaixo */
    private static function missingSubtypologies(array $value): array
    {
        $levels = self::levelsOf($value);
        $answered = array_fill_keys(array_merge(
            array_column(array_filter($value['nodes'], fn ($node) => $levels[$node['id']] === self::LAST_LEVEL), 'parent'),
            array_column($value['others'], 'parent'),
            array_map(fn ($entry) => self::typologyOf($entry, $levels), $value['more'] ?? []),
        ), true);
        $open = array_values(array_filter($value['nodes'], fn ($node) => $levels[$node['id']] === 2 && !isset($answered[$node['id']])));

        if (!$open) {
            return [];
        }

        $withChildren = App::i()->conn->fetchFirstColumn(
            'SELECT DISTINCT parent_id FROM mdc_tree_node WHERE tree = :tree AND status = :enabled AND parent_id IN (:ids)',
            ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION, 'enabled' => Node::STATUS_ENABLED, 'ids' => array_column($open, 'id')],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return array_values(array_map(
            fn ($node) => (string) $node['name'],
            array_filter($open, fn ($node) => in_array($node['id'], array_map('intval', $withChildren), true))
        ));
    }

    /**
     * @return array{0: string, 1: string[], 2: string, 3: string[]} segmento, tipologias, outra tipologia e as
     *     subtipologias como "Tipologia › Subtipologia", como gravados
     */
    private static function parts(array $value, bool $with_below = true): array
    {
        $levels = self::levelsOf($value);
        $segment = '';
        $typologies = [];
        $other = '';

        foreach ($value['nodes'] ?? [] as $node) {
            match ($levels[$node['id']] ?? null) {
                1 => $segment = (string) $node['name'],
                2 => $typologies[] = (string) $node['name'],
                default => null,
            };
        }

        foreach ($value['others'] ?? [] as $text) {
            if (($levels[$text['parent'] ?? 0] ?? null) === 1) {
                $other = (string) $text['text'];
            }
        }

        $labels = ['node' => '%s', 'text' => i::__('Outra: %s'), 'unidentified' => '%s'];
        $subtypologies = $with_below ? array_map(fn ($entry) => $entry['typology'] . ' › ' . sprintf($labels[$entry['kind']], $entry['name']), self::below($value)) : [];

        return [$segment, $typologies, $other, $subtypologies];
    }

    /**
     * O que está abaixo de cada tipologia, na ordem das tipologias: subtipologia, texto ou "Não identificado".
     * @return list<array{typology: string, name: string, kind: string}>
     */
    private static function below(array $value): array
    {
        $levels = self::levelsOf($value);
        $below = [];

        foreach ($value['nodes'] ?? [] as $node) {
            if (($levels[$node['id']] ?? null) === self::LAST_LEVEL) {
                $below[$node['parent']][] = ['name' => (string) $node['name'], 'kind' => 'node'];
            }
        }

        foreach ($value['others'] ?? [] as $text) {
            if (($levels[$text['parent'] ?? 0] ?? null) === 2) {
                $below[$text['parent']][] = ['name' => (string) $text['text'], 'kind' => 'text'];
            }
        }

        foreach ($value['more'] ?? [] as $entry) {
            if (($typology = self::typologyOf($entry, $levels)) !== null) {
                $below[$typology][] = ['name' => i::__('Não identificado'), 'kind' => 'unidentified'];
            }
        }

        $entries = [];

        foreach ($value['nodes'] ?? [] as $node) {
            foreach ($below[$node['id']] ?? [] as $entry) {
                $entries[] = ['typology' => (string) $node['name']] + $entry;
            }
        }

        [, , $other] = self::parts($value, false);

        foreach ($value['more'] ?? [] as $entry) {
            if ($other !== '' && is_string($entry['text'] ?? null) && str_ends_with((string) ($entry['at'] ?? ''), '.t')) {
                $entries[] = ['typology' => $other, 'name' => $entry['text'], 'kind' => 'text'];
            }
        }

        return $entries;
    }

    /**
     * A subtipologia escrita abaixo da tipologia escrita, com o segmento e a tipologia acima dela, para a fila.
     * @return array{node: int, path: string[], text: string}[]
     */
    static function nestedTexts(array $value): array
    {
        $texts = [];

        foreach ($value['more'] ?? [] as $entry) {
            if (!is_array($entry) || !is_string($entry['text'] ?? null) || !preg_match(self::AT_PATTERN, (string) ($entry['at'] ?? ''), $match) || !isset($match[2])) {
                continue;
            }

            $segment = (int) $match[1];
            $written = array_values(array_filter($value['others'] ?? [], fn ($other) => ($other['parent'] ?? null) === $segment));
            $texts[] = ['node' => $segment, 'path' => [sprintf(i::__('Outro: %s'), $written[0]['text'] ?? '')], 'text' => $entry['text']];
        }

        return $texts;
    }

    // "Não identificado" em alguma lista, da resposta antiga.
    private static function hasUnidentified(array $value): bool
    {
        return in_array(true, array_column(array_filter($value['more'] ?? [], 'is_array'), 'unidentified'), true);
    }

    // "Não identificado" na lista das tipologias.
    private static function unidentifiedTypology(array $value): bool
    {
        $levels = self::levelsOf($value);

        foreach ($value['more'] ?? [] as $entry) {
            $at = is_array($entry) && ($entry['unidentified'] ?? null) === true ? ($entry['at'] ?? null) : null;

            if (is_string($at) && preg_match(self::AT_PATTERN, $at, $match) && !isset($match[2]) && ($levels[(int) $match[1]] ?? null) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, int> id => nível de cada item marcado, contando a raiz como 1 */
    private static function levelsOf(array $value): array
    {
        $parent_of = array_column($value['nodes'] ?? [], 'parent', 'id');
        $levels = [];

        foreach (array_keys($parent_of) as $id) {
            $level = 1;

            for ($at = $parent_of[$id]; $at !== null && $level <= self::LAST_LEVEL; $at = $parent_of[$at] ?? null) {
                $level++;
            }

            $levels[$id] = $level;
        }

        return $levels;
    }

    // O id da tipologia do "Não identificado" abaixo dela; fora disso, null.
    private static function typologyOf(mixed $entry, array $levels): ?int
    {
        $at = is_array($entry) && ($entry['unidentified'] ?? null) === true && !array_key_exists('text', $entry) ? ($entry['at'] ?? null) : null;

        if (!is_string($at) || !preg_match(self::AT_PATTERN, $at, $match) || isset($match[2])) {
            return null;
        }

        return ($levels[(int) $match[1]] ?? null) === 2 ? (int) $match[1] : null;
    }

    /** @return array{at: string, unidentified?: true, text?: string}[] o `more` enviado, com o texto aparado */
    private static function normalizeMore(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $more = json_decode(json_encode($value), true)['more'] ?? [];
        $normalized = [];

        foreach (is_array($more) ? $more : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['at'] ?? null)) {
                continue;
            }

            if (!empty($entry['unidentified'])) {
                $normalized[] = ['at' => $entry['at'], 'unidentified' => true];
            } elseif (is_string($entry['text'] ?? null) && trim($entry['text']) !== '') {
                $normalized[] = ['at' => $entry['at'], 'text' => trim($entry['text'])];
            }
        }

        return $normalized;
    }

    // Os itens marcados, como "|1|4|".
    private static function nodesOf(array $value): string
    {
        $ids = array_filter(array_map('intval', array_column((array) ($value['nodes'] ?? []), 'id')));

        return $ids ? '|' . implode('|', $ids) . '|' : '';
    }

    private static function mirror(): TreeMirror
    {
        return new TreeMirror(Node::TREE_FESTIVITY_CLASSIFICATION);
    }
}
