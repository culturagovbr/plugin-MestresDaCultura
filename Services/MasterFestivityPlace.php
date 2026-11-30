<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\i;

/**
 * O festejo do formulário das mestras pergunta "Onde acontece?" uma vez: no Brasil, estado e cidade pela pergunta de
 * município do core; fora, o país e a cidade em texto. As três perguntas antigas viram essas três e as respostas são
 * convertidas. A cidade da mestra é marcada antes, para não se confundir com a do festejo.
 */
class MasterFestivityPlace
{
    const COUNTRY = 'Onde acontece?';

    const PLACE = 'Estado e cidade';

    const ABROAD = 'Informe o país e a cidade';

    const BRAZIL = 'Brasil';

    const OTHER = 'Outro país';

    private const OLD_COUNTRY = 'Onde acontece? País';

    private const UFS = [
        'Acre' => 'AC', 'Alagoas' => 'AL', 'Amapá' => 'AP', 'Amazonas' => 'AM', 'Bahia' => 'BA', 'Ceará' => 'CE',
        'Distrito Federal' => 'DF', 'Espírito Santo' => 'ES', 'Goiás' => 'GO', 'Maranhão' => 'MA', 'Mato Grosso' => 'MT',
        'Mato Grosso do Sul' => 'MS', 'Minas Gerais' => 'MG', 'Pará' => 'PA', 'Paraíba' => 'PB', 'Paraná' => 'PR',
        'Pernambuco' => 'PE', 'Piauí' => 'PI', 'Rio de Janeiro' => 'RJ', 'Rio Grande do Norte' => 'RN',
        'Rio Grande do Sul' => 'RS', 'Rondônia' => 'RO', 'Roraima' => 'RR', 'Santa Catarina' => 'SC', 'São Paulo' => 'SP',
        'Sergipe' => 'SE', 'Tocantins' => 'TO',
    ];

    /** @return list<string> o que não foi achado como esperado */
    static function apply(Opportunity $opportunity): array
    {
        if (!MasterAddress::markCity($opportunity)) {
            return ['city'];
        }

        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociativeIndexed(
            'SELECT id, field_type, title, config, conditional_field FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $marked = [];

        foreach ($rows as $id => $row) {
            $key = json_decode((string) $row['config'], true)[MasterPortfolio::MARK] ?? null;

            if (is_string($key)) {
                $marked[$key] ??= $id;
            }
        }

        if (isset($marked['festivityCountry'], $marked['festivityPlace'], $marked['festivityAbroad'])) {
            return [];
        }

        $festivity = $marked['festivity'] ?? null;
        $country = $festivity ? (array_keys(array_filter($rows, fn ($row) => $row['field_type'] === 'text'
            && $row['conditional_field'] === "field_{$festivity}" && trim((string) $row['title']) === self::OLD_COUNTRY))[0] ?? null) : null;
        $state = $marked['festivityState'] ?? null;
        $city = $marked['festivityCity'] ?? null;

        if (!$country || !$state || !$city) {
            return array_keys(array_filter(['festivityCountry' => $country, 'festivityPlace' => $state, 'festivityAbroad' => $city], fn ($id) => !$id));
        }

        self::convertAnswers($opportunity, $country, $state, $city);

        $update = fn (int $id, array $values) => $conn->executeStatement(
            'UPDATE registration_field_configuration SET ' . implode(', ', array_map(fn ($column) => "{$column} = :{$column}", array_keys($values))) . ' WHERE id = :id',
            ['id' => $id, ...$values],
            ['required' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'conditional' => \Doctrine\DBAL\ParameterType::BOOLEAN]
        );
        $update($country, [
            'field_type' => 'select', 'title' => i::__(self::COUNTRY), 'description' => '', 'required' => true,
            'field_options' => json_encode([self::BRAZIL, self::OTHER]),
            'config' => json_encode(['viewMode' => 'radio', MasterPortfolio::MARK => 'festivityCountry']),
        ]);
        $update($state, [
            'field_type' => MasterAddress::TYPE, 'title' => i::__(self::PLACE), 'description' => '', 'required' => true,
            'field_options' => '[]', 'conditional' => true, 'conditional_field' => "field_{$country}", 'conditional_value' => self::BRAZIL,
            'config' => json_encode([MasterPortfolio::MARK => 'festivityPlace']),
        ]);
        $update($city, [
            'field_type' => 'text', 'title' => i::__(self::ABROAD), 'description' => '', 'required' => true,
            'conditional' => true, 'conditional_field' => "field_{$country}", 'conditional_value' => self::OTHER,
            'config' => json_encode([MasterPortfolio::MARK => 'festivityAbroad']),
        ]);

        return [];
    }

    // No Brasil, "Cidade, UF" na pergunta de município; fora, "País, cidade" no texto.
    private static function convertAnswers(Opportunity $opportunity, int $country, int $state, int $city): void
    {
        $conn = App::i()->conn;
        $keys = ["field_{$country}", "field_{$state}", "field_{$city}"];
        $rows = $conn->fetchAllAssociative(
            'SELECT m.object_id, m.key, m.value FROM registration_meta m JOIN registration r ON r.id = m.object_id
                WHERE r.opportunity_id = :opportunity AND m.key IN (:keys)',
            ['opportunity' => $opportunity->id, 'keys' => $keys],
            ['keys' => \Doctrine\DBAL\ArrayParameterType::STRING]
        );
        $answers = [];

        foreach ($rows as $row) {
            $answers[$row['object_id']][$row['key']] = trim((string) $row['value']);
        }

        $write = function (int $registration, int $field, ?string $value) use ($conn) {
            $conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration, 'key' => "field_{$field}"]);

            if ($value !== null && $value !== '') {
                $conn->insert('registration_meta', [
                    'id' => $conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                    'object_id' => $registration, 'key' => "field_{$field}", 'value' => $value,
                ]);
            }
        };

        foreach ($answers as $registration => $answer) {
            $countryName = $answer["field_{$country}"] ?? '';
            $cityName = $answer["field_{$city}"] ?? '';

            if ($countryName === '') {
                continue;
            }

            if (mb_strtolower($countryName) === mb_strtolower(self::BRAZIL)) {
                $uf = self::UFS[$answer["field_{$state}"] ?? ''] ?? null;
                $write($registration, $country, self::BRAZIL);
                $write($registration, $state, $uf && $cityName !== '' ? json_encode("{$cityName}, {$uf}") : null);
                $write($registration, $city, null);
            } else {
                $write($registration, $country, self::OTHER);
                $write($registration, $state, null);
                $write($registration, $city, implode(', ', array_filter([$countryName, $cityName])));
            }
        }
    }
}
