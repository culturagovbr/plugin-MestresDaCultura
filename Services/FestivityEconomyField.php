<?php

namespace MDC\Services;

use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * Campo da economia criativa do festejo: atividades de um ou mais segmentos e uma outra atividade, geral.
 * Grava o espelho da árvore da economia (TreeMirror); a outra atividade é o "Outro" sem pai.
 */
class FestivityEconomyField
{
    const SLUG = 'mdc-festejo-economia';

    // As chaves do evento que a economia aprovada preenche.
    const COPIED_EVENT_KEYS = [FestivityFields::ECONOMY, FestivityFields::OTHER_ECONOMY];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Economia criativa do festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [TreeMirror::class, 'unserialize'],
            'validations' => [
                '\MDC\Services\TreeMirror::isValid($value)' => self::invalidMessage(),
            ],
        ];
    }

    static function invalidMessage(): string
    {
        return i::__('A economia criativa tem itens inválidos. Recarregue a página e confira a seleção.');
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

    /**
     * O erro da economia gravada na inscrição; sem erro, null. No rascunho, recusa item desativado ou que mudou de
     * segmento; depois do envio, só o desativado que não estava no espelho gravado.
     */
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        if (!TreeMirror::isValid($value)) {
            return self::invalidMessage();
        }

        if (!self::followsTheRules($value)) {
            return i::__('Marque atividades dentro dos segmentos; a outra atividade é uma só.');
        }

        $removed = self::mirror()->removedSinceStored($registration, $fieldName, $value);
        $moved = $removed ? [] : self::mirror()->movedFromTree($registration, $value);

        return match (true) {
            (bool) $removed => sprintf(i::__('Saíram da lista de economia criativa: %s. Recarregue a página e confira a seleção.'), implode(', ', $removed)),
            (bool) $moved => sprintf(i::__('Mudaram de segmento na lista de economia criativa: %s. Recarregue a página e confira a seleção.'), implode(', ', $moved)),
            default => null,
        };
    }

    /**
     * As chaves do evento pela economia aprovada: "Segmento: Atividade" de cada atividade e a outra atividade.
     * @return array<string, string|string[]> limpas quando não há resposta
     */
    static function eventFields(mixed $value): array
    {
        if (!is_array($value)) {
            return self::clearedEventFields();
        }

        $activities = [];

        foreach (self::groups($value) as $segment) {
            foreach ($segment['activities'] as $name) {
                $activities[] = "{$segment['name']}: {$name}";
            }
        }

        return [FestivityFields::ECONOMY => $activities, FestivityFields::OTHER_ECONOMY => self::other($value)];
    }

    /** @return array<string, string|string[]> as chaves do evento limpas, para o campo escondido */
    static function clearedEventFields(): array
    {
        return [FestivityFields::ECONOMY => [], FestivityFields::OTHER_ECONOMY => ''];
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

    /** @return string[] uma linha por segmento, com as atividades separadas por "; ", e a outra atividade */
    private static function lines(array $value): array
    {
        $lines = [];

        foreach (self::groups($value) as $segment) {
            $lines[] = "{$segment['name']}: " . implode('; ', $segment['activities']);
        }

        $other = self::other($value);

        if ($other !== '') {
            $lines[] = sprintf(i::__('Outra atividade: %s'), $other);
        }

        return $lines;
    }

    /** @return list<array{name: string, activities: string[]}> os segmentos na ordem do espelho, com as atividades */
    private static function groups(array $value): array
    {
        $segments = [];

        foreach ($value['nodes'] ?? [] as $node) {
            if (($node['parent'] ?? null) === null) {
                $segments[$node['id']] = ['name' => (string) $node['name'], 'activities' => []];
            }
        }

        foreach ($value['nodes'] ?? [] as $node) {
            if (isset($segments[$node['parent'] ?? null])) {
                $segments[$node['parent']]['activities'][] = (string) $node['name'];
            }
        }

        return array_values($segments);
    }

    private static function other(array $value): string
    {
        return (string) ($value['others'][0]['text'] ?? '');
    }

    // Segmentos na raiz, cada um com atividade; atividades com pai num segmento; uma outra atividade, geral.
    private static function followsTheRules(array $value): bool
    {
        $segments = array_column(array_filter($value['nodes'], fn ($node) => ($node['parent'] ?? null) === null), 'id');
        $parents = array_column(array_filter($value['nodes'], fn ($node) => ($node['parent'] ?? null) !== null), 'parent');

        if (array_diff($parents, $segments) || array_diff($segments, $parents)) {
            return false;
        }

        $others = $value['others'];

        return count($others) <= 1 && ($others[0]['parent'] ?? null) === null;
    }

    private static function mirror(): TreeMirror
    {
        return new TreeMirror(Node::TREE_FESTIVITY_ECONOMY);
    }
}
