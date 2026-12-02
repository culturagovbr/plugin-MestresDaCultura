<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;

/**
 * A cidade onde a mestra vive no formulário das mestras: a pergunta de município marcada `mdcAddress: city`. Sem a
 * marca, vale a única pergunta de município do formulário. É dela que saem a cidade e a UF do perfil, da vitrine, da
 * busca, do portfólio e a conferência da região.
 */
class MasterAddress
{
    const CITY = 'city';

    const TYPE = 'municipio';

    // A pergunta da cidade da mestra, entre as do formulário.
    static function cityFieldOf(Opportunity $opportunity): ?RegistrationFieldConfiguration
    {
        $fields = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $fields[$field->id] = [$field->fieldType, (array) $field->config, $field];
        }

        $id = self::choose($fields);

        return $id ? $fields[$id][2] : null;
    }

    // O id da pergunta da cidade da mestra, lido no banco.
    static function cityIdOf(Opportunity $opportunity): ?int
    {
        $fields = [];
        $rows = App::i()->conn->fetchAllAssociative(
            'SELECT id, field_type, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id',
            ['id' => $opportunity->id]
        );

        foreach ($rows as $row) {
            $config = json_decode((string) $row['config'], true);
            $fields[(int) $row['id']] = [$row['field_type'], is_array($config) ? $config : []];
        }

        return self::choose($fields);
    }

    // A pergunta é a cidade da mestra, pelo que está gravado.
    static function isCity(RegistrationFieldConfiguration $field): bool
    {
        return $field->id && self::cityIdOf($field->owner) === $field->id;
    }

    // A cidade aprovada da mestra no cadastro, gravada como "Olinda, PE".
    static function cityOf(Registration $registration): string
    {
        $field = self::cityFieldOf($registration->opportunity);
        $value = $field ? ApprovedVersion::answer($registration, $field->fieldName) : null;

        return is_string($value) ? $value : '';
    }

    /**
     * Marca a pergunta de município como a cidade da mestra, quando é a única e ainda não há marca.
     *
     * @return ?int o id da pergunta marcada; null sem uma pergunta única
     */
    static function markCity(Opportunity $opportunity): ?int
    {
        $id = self::cityIdOf($opportunity);
        $conn = App::i()->conn;

        if (!$id) {
            return null;
        }

        $config = json_decode((string) $conn->fetchOne('SELECT config FROM registration_field_configuration WHERE id = :id', ['id' => $id]), true);
        $config = is_array($config) ? $config : [];

        if (($config[AddressRegion::MARK] ?? null) !== self::CITY) {
            $conn->executeStatement(
                'UPDATE registration_field_configuration SET config = :config WHERE id = :id',
                ['id' => $id, 'config' => json_encode([...$config, AddressRegion::MARK => self::CITY])]
            );
        }

        return $id;
    }

    /** @param array<int, array{0: string, 1: array}> $fields id => [tipo, configuração] */
    private static function choose(array $fields): ?int
    {
        foreach ($fields as $id => [$type, $config]) {
            if ($type === self::TYPE && ($config[AddressRegion::MARK] ?? null) === self::CITY) {
                return $id;
            }
        }

        $cities = array_keys(array_filter($fields, fn ($field) => $field[0] === self::TYPE));

        return count($cities) === 1 ? $cities[0] : null;
    }
}
