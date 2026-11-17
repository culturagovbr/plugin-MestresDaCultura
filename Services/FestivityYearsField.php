<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Campo dos anos em que o festejo recebeu recursos de uma fonte: o texto do evento, em ordem e sem repetição
 * ("2023, 2024"), do ano da primeira realização até o atual.
 */
class FestivityYearsField
{
    const SLUG = 'mdc-festejo-anos';

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Anos com recursos do festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
        ];
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // Os anos separados por vírgula, sem espaços nas pontas, em ordem e sem repetição; sem nada, nulo.
    static function serialize(mixed $value): ?string
    {
        $years = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : self::split($value);
        $years = array_unique(array_filter(array_map('trim', $years), fn ($year) => $year !== ''));
        sort($years, SORT_STRING);

        return $years ? implode(', ', $years) : null;
    }

    // O erro dos anos gravados: quatro dígitos e dentro da faixa; sem erro, null.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        $years = self::split($value);

        if (array_filter($years, fn ($year) => !preg_match('/^\d{4}$/', $year))) {
            return i::__('Marque os anos nos botões do campo.');
        }

        [$from, $to] = self::range($registration);

        foreach ($years as $year) {
            if ((int) $year < $from || (int) $year > $to) {
                return sprintf(i::__('Marque anos entre %d e %d.'), $from, $to);
            }
        }

        return null;
    }

    /** @return array{0: int, 1: int} do ano da primeira realização, quando visível e válido, ou do mínimo, ao atual */
    static function range(Registration $registration): array
    {
        $from = FestivityFields::FIRST_YEAR_MIN;

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if (FestivityPublication::markOf($field) !== FestivityFields::FIRST_YEAR || !$registration->isFieldVisisble($field)) {
                continue;
            }

            $value = $registration->{$field->fieldName};

            if (is_scalar($value) && trim((string) $value) !== '' && !FestivityFields::numberError(FestivityFields::FIRST_YEAR, $value)) {
                $from = (int) $value;
            }
        }

        return [$from, (int) date('Y')];
    }

    // Os anos numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
    }

    // Os anos em texto, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        return htmlspecialchars(self::toCell($value), ENT_QUOTES);
    }

    // Os anos em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    /** @return list<string> os pedaços do texto separados por vírgula */
    private static function split(mixed $value): array
    {
        return is_scalar($value) ? array_map('trim', explode(',', (string) $value)) : [];
    }
}
