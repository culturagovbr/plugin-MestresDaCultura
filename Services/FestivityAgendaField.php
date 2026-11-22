<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\Space;
use MapasCulturais\i;

/**
 * Campo da agenda do festejo: os locais (um local do dono pelo número ou um endereço novo) e os períodos, cada um
 * ligado a um local pela chave. A regra e o texto de cada período seguem a ocorrência do core.
 */
class FestivityAgendaField
{
    const SLUG = 'mdc-festejo-agenda';

    const NEW_PLACE = ['nome', 'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf'];

    const PERIOD = ['inicio', 'fim', 'horaInicio', 'horaFim', 'local'];

    const HOUR = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    // Quantos locais e períodos cabem na agenda, quantos dias dura um período e até quantos anos à frente ele começa.
    const MAX_PLACES = 20;
    const MAX_PERIODS = 60;
    const MAX_DAYS = 366;
    const MAX_YEARS_AHEAD = 10;

    // Limites do ponto no mapa dentro do Brasil.
    const BRAZIL = ['lat' => [-34.0, 5.5], 'lng' => [-74.5, -28.5]];

    private static ?array $statesAndCities = null;

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Agenda do festejo'),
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

    // Locais, um por chave, e períodos aparados; o local do dono leva nome, cidade e UF do banco. Sem período, nulo.
    static function serialize(mixed $value, ?Registration $registration = null): ?string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $value = json_decode(json_encode($value), true);
        $periods = array_values(array_filter(array_map(self::period(...), (array) ($value['periodos'] ?? [])), 'is_array'));

        if (!$periods) {
            return null;
        }

        $places = [];

        foreach ((array) ($value['locais'] ?? []) as $place) {
            if (($place = self::place($place)) && !isset($places[$place['chave']])) {
                $places[$place['chave']] = $place;
            }
        }

        $places = count($places) > self::MAX_PLACES ? array_values($places) : self::mirrored($registration?->owner, array_values($places));

        return json_encode(['locais' => $places, 'periodos' => $periods], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    // O primeiro erro: locais do dono ou endereços válidos, e períodos com datas, horas e local; sem erro, null.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        $value = is_array($value) ? $value : (array) self::unserialize($value);
        $places = array_column((array) ($value['locais'] ?? []), null, 'chave');

        if (count($places) > self::MAX_PLACES || count((array) ($value['periodos'] ?? [])) > self::MAX_PERIODS) {
            return sprintf(i::__('A agenda aceita até %d locais e %d períodos.'), self::MAX_PLACES, self::MAX_PERIODS);
        }

        $approved = array_column($places, 'id') ? self::approvedPlaces($registration, $fieldName) : [];

        foreach ($places as $place) {
            $message = isset($place['id'])
                ? self::existingPlaceError($registration, (int) $place['id'], $approved)
                : self::newPlaceError($place);

            if ($message) {
                return $message;
            }
        }

        foreach ((array) ($value['periodos'] ?? []) as $period) {
            if ($message = self::periodError($period, $places)) {
                return $message;
            }
        }

        return null;
    }

    /** @return array<string, mixed> a regra da ocorrência do core: um dia, ou todos os dias do início ao fim */
    static function rule(array $period): array
    {
        $range = !empty($period['fim']) && $period['fim'] !== $period['inicio'];
        $rule = ['startsOn' => $period['inicio']];

        if ($range) {
            $rule['until'] = $period['fim'];
        }

        $rule['startsAt'] = $period['horaInicio'];

        if (!empty($period['horaFim'])) {
            $rule['duration'] = self::minutes($period['horaInicio'], $period['horaFim']);
        }

        return $rule + ['frequency' => $range ? 'daily' : 'once', 'description' => self::text($period), 'price' => ''];
    }

    // O período em texto, sem repetir mês e ano iguais: "3 a 5 de dezembro de 2026, das 18:00 às 23:00".
    static function text(array $period): string
    {
        $start = new \DateTimeImmutable($period['inicio']);
        $end = !empty($period['fim']) && $period['fim'] !== $period['inicio'] ? new \DateTimeImmutable($period['fim']) : null;
        $first = self::date($start);

        if ($end && $end->format('Y') === $start->format('Y')) {
            $first = $end->format('m') === $start->format('m') ? $start->format('j') : self::date($start, false);
        }

        $days = $end ? sprintf(i::__('%s a %s'), $first, self::date($end)) : $first;
        $hours = empty($period['horaFim'])
            ? sprintf(i::__('a partir das %s'), $period['horaInicio'])
            : sprintf(i::__('das %s às %s'), $period['horaInicio'], $period['horaFim']);

        return "{$days}, {$hours}";
    }

    /** @return list<string> cada período com o local: "3 a 5 de dezembro de 2026, das 18:00 às 23:00 — Praça (BA)" */
    static function lines(array $value): array
    {
        $places = array_column((array) ($value['locais'] ?? []), null, 'chave');

        return array_map(function (array $period) use ($places) {
            $place = $places[$period['local'] ?? ''] ?? [];
            $region = implode('/', array_filter([$place['cidade'] ?? null, $place['uf'] ?? null]));
            $where = match (true) {
                !isset($place['nome']) => i::__('local removido'),
                $region === '' => $place['nome'],
                default => "{$place['nome']} ({$region})",
            };

            return self::text($period) . ' — ' . $where;
        }, array_values(array_filter((array) ($value['periodos'] ?? []), fn ($period) => !self::periodError($period, $places))));
    }

    // A cidade e a UF do primeiro período pela data: "Cachoeira/BA".
    static function cityOf(array $value): string
    {
        $periods = (array) ($value['periodos'] ?? []);
        usort($periods, fn ($a, $b) => ($a['inicio'] ?? '') <=> ($b['inicio'] ?? ''));
        $place = array_column((array) ($value['locais'] ?? []), null, 'chave')[$periods[0]['local'] ?? ''] ?? [];

        return implode('/', array_filter([$place['cidade'] ?? null, $place['uf'] ?? null]));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return implode(' | ', self::lines($value));
    }

    // A resposta em texto, um período por linha, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        return implode('<br>', array_map(fn ($line) => htmlspecialchars($line, ENT_QUOTES), self::lines($value)));
    }

    // A resposta em texto, um período por linha, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $lines = self::lines((array) self::unserialize($value));

        return $lines ? implode("\n", $lines) : null;
    }

    private static function period(mixed $period): ?array
    {
        if (!is_array($period)) {
            return null;
        }

        $period = array_map(fn ($key) => self::text255($period[$key] ?? null), array_combine(self::PERIOD, self::PERIOD));

        return $period['inicio'] === null ? null : $period;
    }

    private static function place(mixed $place): ?array
    {
        $key = is_array($place) ? self::text255($place['chave'] ?? null) : null;

        if ($key === null) {
            return null;
        }

        $id = filter_var($place['id'] ?? null, FILTER_VALIDATE_INT);

        if ($id !== false && $id > 0) {
            return ['chave' => $key, 'id' => $id];
        }

        $new = ['chave' => $key] + array_map(fn ($field) => self::text255($place[$field] ?? null), array_combine(self::NEW_PLACE, self::NEW_PLACE));
        $new['cep'] = $new['cep'] === null ? null : preg_replace('/\D/', '', $new['cep']);
        $point = array_map(fn ($axis) => is_numeric($place[$axis] ?? null) ? (float) $place[$axis] : null, ['lat' => 'lat', 'lng' => 'lng']);

        return $new + (count(array_filter($point, fn ($number) => $number !== null && is_finite($number))) === 2 ? $point : ['lat' => null, 'lng' => null]);
    }

    /** @return list<array> os locais; o do dono leva nome, cidade e UF do banco, o alheio só chave e número */
    private static function mirrored(?Agent $owner, array $places): array
    {
        return array_map(function (array $place) use ($owner) {
            if (!isset($place['id'])) {
                return $place;
            }

            $space = App::i()->repo('Space')->find((int) $place['id']);
            $place = ['chave' => $place['chave'], 'id' => (int) $place['id']];

            if (!$space || $space->status < Space::STATUS_DRAFT || !FestivityPlace::isOwnPlaceOf($owner, $space)) {
                return $place;
            }

            return $place + array_filter(['nome' => $space->name, 'cidade' => $space->En_Municipio, 'uf' => $space->En_Estado]);
        }, $places);
    }

    private static function existingPlaceError(Registration $registration, int $id, array $approved): ?string
    {
        $space = App::i()->repo('Space')->find($id);
        $listed = $space && ($space->status === Space::STATUS_ENABLED || ($space->status >= Space::STATUS_DRAFT && in_array($id, $approved, true)));

        if (!$listed || !FestivityPlace::isOwnPlaceOf($registration->owner, $space)) {
            return i::__('Escolha um dos seus locais da lista.');
        }

        return trim((string) $space->En_Estado) === '' || trim((string) $space->En_Municipio) === ''
            ? i::__('O local escolhido não tem UF e cidade: escolha outro ou cadastre um local novo.')
            : null;
    }

    private static function newPlaceError(array $place): ?string
    {
        $states = self::statesAndCities();
        $uf = $place['uf'] ?? null;
        $cep = preg_replace('/\D/', '', (string) ($place['cep'] ?? ''));

        return match (true) {
            trim((string) ($place['nome'] ?? '')) === '' => i::__('Informe o nome do local novo.'),
            !isset($states[$uf]) => i::__('Escolha a UF do local novo.'),
            !in_array($place['cidade'] ?? null, $states[$uf]['cities'] ?? [], true) => i::__('Escolha a cidade do local novo na lista da UF.'),
            $cep !== '' && strlen($cep) !== 8 => i::__('Informe o CEP com 8 números.'),
            !self::inBrazil($place) => i::__('O ponto no mapa do local novo está fora do Brasil.'),
            default => null,
        };
    }

    private static function periodError(mixed $period, array $places): ?string
    {
        $period = is_array($period) ? $period : [];
        $start = self::day($period['inicio'] ?? null);
        $end = empty($period['fim']) ? $start : self::day($period['fim']);
        $startsAt = (string) ($period['horaInicio'] ?? '');
        $endsAt = $period['horaFim'] ?? null;

        return match (true) {
            !$start || !$end => i::__('Informe datas válidas no período.'),
            $end < $start => i::__('O fim do período vem antes do início.'),
            $start->diff($end)->days > self::MAX_DAYS || (int) $start->format('Y') > (int) date('Y') + self::MAX_YEARS_AHEAD => i::__('Informe um período de até um ano, nos próximos dez anos.'),
            !preg_match(self::HOUR, $startsAt) || ($endsAt !== null && !preg_match(self::HOUR, (string) $endsAt)) => i::__('Informe horas válidas no período.'),
            $endsAt === $startsAt => i::__('O término é igual ao início: informe outra hora ou deixe o término em branco.'),
            !isset($places[$period['local'] ?? '']) => i::__('Escolha o local de cada período.'),
            default => null,
        };
    }

    /** @return list<int> os locais existentes da agenda na versão aprovada da inscrição */
    private static function approvedPlaces(Registration $registration, string $fieldName): array
    {
        $answer = FestivityPublication::approvedAnswer($registration, $fieldName);
        $answer = is_array($answer) ? $answer : (array) self::unserialize($answer);

        return array_values(array_filter(array_map('intval', array_column((array) ($answer['locais'] ?? []), 'id'))));
    }

    /** @return array<string, array{label: string, cities: list<string>}> as UFs e cidades da lista do core */
    private static function statesAndCities(): array
    {
        if (self::$statesAndCities === null) {
            $app = App::i();
            $data = [];
            include $app->view->resolveFilename('states-and-cities', $app->config['statesAndCities.file']);
            self::$statesAndCities = $data;
        }

        return self::$statesAndCities;
    }

    private static function inBrazil(array $place): bool
    {
        if (($place['lat'] ?? null) === null && ($place['lng'] ?? null) === null) {
            return true;
        }

        foreach (self::BRAZIL as $axis => [$min, $max]) {
            if (!is_numeric($place[$axis] ?? null) || $place[$axis] < $min || $place[$axis] > $max) {
                return false;
            }
        }

        return true;
    }

    private static function day(mixed $value): ?\DateTimeImmutable
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    // Minutos do início ao término; término menor que o início passa da meia-noite.
    private static function minutes(string $startsAt, string $endsAt): int
    {
        [$startHour, $startMinute] = array_map('intval', explode(':', $startsAt));
        [$endHour, $endMinute] = array_map('intval', explode(':', $endsAt));
        $minutes = ($endHour * 60 + $endMinute) - ($startHour * 60 + $startMinute);

        return $minutes > 0 ? $minutes : $minutes + 24 * 60;
    }

    private static function date(\DateTimeInterface $date, bool $withYear = true): string
    {
        $text = sprintf(i::__('%s de %s'), $date->format('j'), FestivityPeriodField::monthNames()[(int) $date->format('n')]);

        return $withYear ? sprintf(i::__('%s de %s'), $text, $date->format('Y')) : $text;
    }

    private static function text255(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : mb_substr($text, 0, 255);
    }
}
