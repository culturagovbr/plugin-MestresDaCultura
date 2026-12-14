<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;

/**
 * Campo de uma lista fixa do festejo, em grupos, com um "Outro": `{"items": [nomes], "other": texto}`.
 * Cada lista define as constantes SLUG e COPIED_EVENT_KEYS, os grupos e os textos.
 */
abstract class FestivityChoiceListField
{
    const OTHER_MAX_LENGTH = 255;

    /** @return list<array{label: string, items: list<string>}> os grupos da lista, na ordem do arquivo */
    abstract static function groups(): array;

    abstract static function name(): string;

    abstract static function invalidMessage(): string;

    abstract protected static function otherLabel(): string;

    static function definition(): array
    {
        return [
            'slug' => static::SLUG,
            'name' => static::name(),
            'viewTemplate' => 'registration-field-types/' . static::SLUG,
            'configTemplate' => 'registration-field-types/' . static::SLUG . '-config',
            'serialize' => [static::class, 'serialize'],
            'unserialize' => [static::class, 'unserialize'],
            'validations' => [
                '\\' . static::class . '::isValid($value)' => static::invalidMessage(),
            ],
        ];
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, static::SLUG);
    }

    // Guarda os itens na ordem da lista e o "Outro" sem espaços nas pontas; sem nada, nulo.
    static function serialize(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $value = json_decode(json_encode($value), true);

        if (!is_array($value)) {
            return null;
        }

        $chosen = array_filter((array) ($value['items'] ?? []), 'is_string');
        $known = static::items();
        $items = [...array_values(array_intersect($known, $chosen)), ...array_values(array_diff($chosen, $known))];
        $other = is_string($value['other'] ?? null) ? trim($value['other']) : '';

        return $items || $other !== '' ? json_encode(['items' => array_values(array_unique($items)), 'other' => $other], JSON_UNESCAPED_UNICODE) : null;
    }

    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    // Itens só da lista e o "Outro" dentro do limite.
    static function isValid(mixed $value): bool
    {
        $items = $value['items'] ?? null;
        $other = $value['other'] ?? null;

        return is_array($items) && is_string($other) && mb_strlen($other) <= self::OTHER_MAX_LENGTH
            && !array_diff($items, static::items());
    }

    // O erro da resposta gravada; sem erro, null.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        return static::isValid($value) ? null : static::invalidMessage();
    }

    /** @return array<string, string|string[]> a lista e o "Outro" para o evento; limpas quando não há resposta */
    static function eventFields(mixed $value): array
    {
        if (!is_array($value)) {
            return static::clearedEventFields();
        }

        [$list, $other] = static::COPIED_EVENT_KEYS;

        return [$list => array_values((array) ($value['items'] ?? [])), $other => (string) ($value['other'] ?? '')];
    }

    /** @return array<string, string|string[]> as chaves do evento limpas, para o campo escondido */
    static function clearedEventFields(): array
    {
        [$list, $other] = static::COPIED_EVENT_KEYS;

        return [$list => [], $other => ''];
    }

    // A resposta em linhas, com o separador dado.
    static function toText(array $value, string $separator = "\n"): string
    {
        return implode($separator, self::lines($value));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return static::toText($value, ' | ');
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $decoded = static::unserialize($value);

        return $decoded ? static::toText($decoded) : null;
    }

    // A resposta em lista, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        $items = array_map(fn ($line) => '<li>' . htmlspecialchars($line, ENT_QUOTES) . '</li>', self::lines($value));

        return $items ? '<ul class="mdc-festivity-tree-view">' . implode('', $items) . '</ul>' : '';
    }

    /** @return list<string> os nomes de todos os itens da lista */
    static function items(): array
    {
        return array_merge(...array_column(static::groups(), 'items'));
    }

    /** @return list<string> uma linha por grupo com itens marcados ("Grupo: a; b") e o "Outro" */
    private static function lines(array $value): array
    {
        $chosen = (array) ($value['items'] ?? []);
        $lines = [];

        foreach (static::groups() as $group) {
            $items = array_values(array_intersect($group['items'], $chosen));

            if ($items) {
                $lines[] = ($group['label'] === '' ? '' : "{$group['label']}: ") . implode('; ', $items);
            }
        }

        $other = (string) ($value['other'] ?? '');

        if ($other !== '') {
            $lines[] = sprintf(static::otherLabel(), $other);
        }

        return $lines;
    }
}
