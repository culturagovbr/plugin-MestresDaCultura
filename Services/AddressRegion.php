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

    // O erro de envio quando a cidade não é da região escolhida; null sem as duas respostas.
    static function errorOf(Registration $registration): ?array
    {
        $region = null;
        $city = MasterAddress::cityFieldOf($registration->opportunity);

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if ((((array) $field->config)[self::MARK] ?? null) === self::REGION) {
                $region = $field;
            }
        }

        if (!$region || !$city || !$registration->isFieldVisisble($region) || !$registration->isFieldVisisble($city)) {
            return null;
        }

        $chosen = (string) $registration->{$region->fieldName};
        $uf = self::ufOf($registration->{$city->fieldName});

        return $chosen !== '' && $uf !== '' && self::of($uf) !== $chosen ? [$region->fieldName, self::mismatch()] : null;
    }

    /** @return array{?int, ?int} o id da pergunta da região e o da cidade da mestra, lidos no banco */
    private static function fieldIds(Opportunity $opportunity): array
    {
        $rows = App::i()->conn->fetchAllAssociative(
            'SELECT id, config FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id',
            ['id' => $opportunity->id]
        );
        $region = null;

        foreach ($rows as $row) {
            $config = json_decode((string) $row['config'], true);

            if (is_array($config) && ($config[self::MARK] ?? null) === self::REGION) {
                $region ??= (int) $row['id'];
            }
        }

        return [$region, MasterAddress::cityIdOf($opportunity)];
    }
}
