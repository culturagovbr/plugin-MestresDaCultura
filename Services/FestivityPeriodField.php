<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Campo de quando o festejo costuma acontecer: a periodicidade e os meses que ela pede, guardados juntos na inscrição
 * e levados ao evento em texto ("Semestral, em junho e dezembro").
 */
class FestivityPeriodField
{
    const SLUG = 'mdc-festejo-periodo';

    const COPIED_EVENT_KEYS = [FestivityFields::USUAL_PERIOD];

    // Quantos meses cada periodicidade pede.
    const PERIODICITIES = ['mensal' => 0, 'semestral' => 2, 'anual' => 1];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Quando o festejo costuma acontecer'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [self::class, 'unserialize'],
        ];
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // Guarda a periodicidade e os meses em números, em ordem e sem repetição; sem periodicidade, nulo.
    static function serialize(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $value = json_decode(json_encode($value), true);
        $periodicity = is_array($value) && is_string($value['periodicidade'] ?? null) ? trim($value['periodicidade']) : '';

        if ($periodicity === '') {
            return null;
        }

        $months = array_map(fn ($month) => filter_var($month, FILTER_VALIDATE_INT) ?: 0, (array) ($value['meses'] ?? []));
        $months = array_values(array_unique($months));
        sort($months);

        return json_encode(['periodicidade' => $periodicity, 'meses' => $months]);
    }

    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    // O erro da resposta gravada; sem erro, null.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        return self::messageOf(is_array($value) ? $value : (array) self::unserialize($value));
    }

    // A mensagem da resposta fora da regra: periodicidade da lista e a quantidade de meses que ela pede; certa, null.
    static function messageOf(array $value): ?string
    {
        $periodicity = $value['periodicidade'] ?? null;
        $months = (array) ($value['meses'] ?? []);

        if (!is_string($periodicity) || !isset(self::PERIODICITIES[$periodicity])) {
            return i::__('Escolha se o festejo é mensal, semestral ou anual.');
        }

        if (array_filter($months, fn ($month) => !is_int($month) || $month < 1 || $month > 12)) {
            return i::__('Escolha os meses na lista.');
        }

        return count($months) === self::PERIODICITIES[$periodicity] ? null : self::countMessages()[$periodicity];
    }

    /** @return array<string, string> o texto para o evento; vazio sem resposta válida */
    static function eventFields(mixed $value): array
    {
        return [FestivityFields::USUAL_PERIOD => is_array($value) ? self::toText($value) : ''];
    }

    /** @return array<string, string> a chave do evento limpa, para o campo escondido */
    static function clearedEventFields(): array
    {
        return [FestivityFields::USUAL_PERIOD => ''];
    }

    // A resposta em texto: "Mensal", "Anual, em dezembro", "Semestral, em junho e dezembro".
    static function toText(array $value): string
    {
        if (self::messageOf($value) !== null) {
            return '';
        }

        $periodicity = self::periodicityLabels()[$value['periodicidade']];
        $months = array_map(fn ($month) => self::monthNames()[$month], (array) $value['meses']);

        return $months ? sprintf(i::__('%s, em %s'), $periodicity, implode(i::__(' e '), $months)) : $periodicity;
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return self::toText($value);
    }

    // A resposta em texto, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        return htmlspecialchars(self::toText($value), ENT_QUOTES);
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $decoded = self::unserialize($value);
        $text = $decoded ? self::toText($decoded) : '';

        return $text !== '' ? $text : null;
    }

    /** @return array<string, string> periodicidade => rótulo */
    static function periodicityLabels(): array
    {
        return ['mensal' => i::__('Mensal'), 'semestral' => i::__('Semestral'), 'anual' => i::__('Anual')];
    }

    /** @return array<string, string> periodicidade => mensagem da quantidade de meses errada */
    private static function countMessages(): array
    {
        return [
            'mensal' => i::__('O festejo mensal não tem mês.'),
            'semestral' => i::__('Escolha dois meses diferentes do festejo semestral.'),
            'anual' => i::__('Escolha o mês do festejo anual.'),
        ];
    }

    /** @return array<int, string> número do mês => nome em minúsculas */
    static function monthNames(): array
    {
        return [
            1 => i::__('janeiro'), 2 => i::__('fevereiro'), 3 => i::__('março'), 4 => i::__('abril'),
            5 => i::__('maio'), 6 => i::__('junho'), 7 => i::__('julho'), 8 => i::__('agosto'),
            9 => i::__('setembro'), 10 => i::__('outubro'), 11 => i::__('novembro'), 12 => i::__('dezembro'),
        ];
    }
}
