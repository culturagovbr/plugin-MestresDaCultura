<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * A região de quem vive no Brasil, antes de "Estado e cidade" no formulário das mestras. A pergunta é achada pela marca
 * na configuração; a região sai da UF da cidade.
 */
class AddressRegion
{
    const MARK = 'mdcAddress';

    const REGION = 'region';

    // As regiões e as UFs de cada uma, na ordem do IBGE.
    const STATES = [
        'Norte' => ['AC', 'AM', 'AP', 'PA', 'RO', 'RR', 'TO'],
        'Nordeste' => ['AL', 'BA', 'CE', 'MA', 'PB', 'PE', 'PI', 'RN', 'SE'],
        'Centro-Oeste' => ['DF', 'GO', 'MS', 'MT'],
        'Sudeste' => ['ES', 'MG', 'RJ', 'SP'],
        'Sul' => ['PR', 'RS', 'SC'],
    ];

    const REGIONS = ['Norte', 'Nordeste', 'Centro-Oeste', 'Sudeste', 'Sul'];

    // A região da UF; vazio para UF desconhecida.
    static function of(string $uf): string
    {
        foreach (self::STATES as $region => $ufs) {
            if (in_array(strtoupper(trim($uf)), $ufs, true)) {
                return $region;
            }
        }

        return '';
    }

    // A UF de uma cidade gravada como "Crato, CE".
    static function ufOf(?string $city): string
    {
        $parts = explode(',', (string) $city);

        return count($parts) > 1 ? strtoupper(trim(end($parts))) : '';
    }

    static function mismatch(): string
    {
        return i::__('A cidade escolhida não fica na região informada.');
    }

    /**
     * Cria a pergunta da região no lugar da de município, que desce uma posição com o que vem depois na etapa.
     *
     * @return ?int o id da pergunta; null sem a de município
     */
    static function create(Opportunity $opportunity): ?int
    {
        $conn = App::i()->conn;
        [$region, $city] = self::fieldIds($opportunity);

        if ($region || !$city) {
            return $region;
        }

        $row = $conn->fetchAssociative('SELECT step_id, display_order FROM registration_field_configuration WHERE id = :id', ['id' => $city]);
        $where = 'opportunity_id = :opportunity AND step_id = :step AND display_order >= :order';
        $params = ['opportunity' => $opportunity->id, 'step' => $row['step_id'], 'order' => $row['display_order']];
        $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
        $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE {$where}", $params);

        $id = (int) $conn->fetchOne("SELECT nextval('registration_field_configuration_id_seq')");
        $conn->executeStatement(
            "INSERT INTO registration_field_configuration
                (id, opportunity_id, title, description, categories, required, field_type, field_options, max_size, display_order,
                 config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id)
             SELECT :id, opportunity_id, :title, '', categories, TRUE, 'select', :options, max_size, :order,
                 :config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id
             FROM registration_field_configuration WHERE id = :city",
            [
                'id' => $id,
                'city' => $city,
                'title' => i::__('Região'),
                'options' => json_encode(self::REGIONS),
                'order' => $row['display_order'],
                'config' => json_encode([self::MARK => self::REGION]),
            ]
        );

        return $id;
    }

    /**
     * Grava a região dos cadastros que têm cidade e ainda não têm região.
     *
     * @return int quantos cadastros ganharam a região
     */
    static function fill(Opportunity $opportunity): int
    {
        $conn = App::i()->conn;
        [$region, $city] = self::fieldIds($opportunity);

        if (!$region || !$city) {
            return 0;
        }

        $rows = $conn->fetchAllKeyValue(
            'SELECT r.id, m.value FROM registration r
                JOIN registration_meta m ON m.object_id = r.id AND m.key = :city
                WHERE r.opportunity_id = :opportunity
                AND NOT EXISTS (SELECT 1 FROM registration_meta x WHERE x.object_id = r.id AND x.key = :region)',
            ['opportunity' => $opportunity->id, 'city' => "field_{$city}", 'region' => "field_{$region}"]
        );
        $filled = 0;

        foreach ($rows as $registration => $value) {
            $decoded = json_decode((string) $value, true);
            $name = self::of(self::ufOf(is_string($decoded) ? $decoded : (string) $value));

            if ($name === '') {
                continue;
            }

            $conn->insert('registration_meta', [
                'id' => $conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                'object_id' => $registration,
                'key' => "field_{$region}",
                'value' => $name,
            ]);
            $filled++;
        }

        return $filled;
    }

    // O erro de envio quando a cidade não é da região escolhida; null sem as duas respostas.
    static function errorOf(Registration $registration): ?array
    {
        $region = $city = null;

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if ((((array) $field->config)[self::MARK] ?? null) === self::REGION) {
                $region = $field;
            } elseif ($field->fieldType === ProgramFields::CITY_TYPE) {
                $city = $field;
            }
        }

        if (!$region || !$city || !$registration->isFieldVisisble($region) || !$registration->isFieldVisisble($city)) {
            return null;
        }

        $chosen = (string) $registration->{$region->fieldName};
        $uf = self::ufOf($registration->{$city->fieldName});

        return $chosen !== '' && $uf !== '' && self::of($uf) !== $chosen ? [$region->fieldName, self::mismatch()] : null;
    }

    /** @return array{?int, ?int} o id da pergunta da região e o da de município, lidos no banco */
    private static function fieldIds(Opportunity $opportunity): array
    {
        $rows = App::i()->conn->fetchAllAssociative(
            'SELECT id, field_type, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id',
            ['id' => $opportunity->id]
        );
        $region = $city = null;

        foreach ($rows as $row) {
            $config = json_decode((string) $row['config'], true);

            if (is_array($config) && ($config[self::MARK] ?? null) === self::REGION) {
                $region ??= (int) $row['id'];
            } elseif ($row['field_type'] === ProgramFields::CITY_TYPE) {
                $city ??= (int) $row['id'];
            }
        }

        return [$region, $city];
    }
}
