<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * Dados públicos do programa no agente da mestra aprovada (nome artístico, UF, região, cidade e atuação), para o perfil e a
 * busca. Vêm do cadastro: entram na aprovação e saem, com o selo, quando ele deixa de estar aprovado.
 */
class MasterPublicData
{
    const KNOWN_AS = 'mdcNomeArtistico';

    const UF = 'mdcUf';

    const REGION = 'mdcRegiao';

    const CITY = 'mdcCidade';

    // As atividades, como no cabeçalho do perfil ("Bilros, Coco").
    const ACTIVITIES = 'mdcAtividades';

    // Os itens da árvore marcados, como "|1|4|5|": o filtro da busca procura "|4|".
    const ACTING = 'mdcAtuacao';

    /** @return array<string, array> a definição de cada metadado, públicos */
    static function metadata(): array
    {
        return [
            self::KNOWN_AS => ['label' => i::__('Nome artístico na Rede'), 'type' => 'string'],
            self::UF => ['label' => i::__('UF na Rede'), 'type' => 'string'],
            self::REGION => ['label' => i::__('Região na Rede'), 'type' => 'string'],
            self::CITY => ['label' => i::__('Cidade na Rede'), 'type' => 'string'],
            self::ACTIVITIES => ['label' => i::__('Atividades na Rede'), 'type' => 'string'],
            self::ACTING => ['label' => i::__('Itens da atuação na Rede'), 'type' => 'string'],
        ];
    }

    function publish(Registration $registration): void
    {
        $app = App::i();
        $agent = $registration->owner;

        $app->disableAccessControl();

        try {
            $registration->opportunity->registerRegistrationMetadata();
            $acting = MasterProfile::actingOf($registration);
            $city = MasterProfile::cityOf($registration);
            $ids = array_column($acting['nodes'] ?? [], 'id');

            $agent->{self::KNOWN_AS} = MasterProfile::knownAsOf($registration);
            $agent->{self::CITY} = $city;
            $uf = preg_match('/,\s*([A-Z]{2})\s*$/', $city, $match) ? $match[1] : '';
            $agent->{self::UF} = $uf;
            $agent->{self::REGION} = AddressRegion::of($uf);
            $agent->{self::ACTIVITIES} = implode(', ', MasterProfile::activities($acting ?? []));
            $agent->{self::ACTING} = $ids ? '|' . implode('|', $ids) . '|' : '';
            $agent->save(true);
        } finally {
            $app->enableAccessControl();
        }
    }

    /**
     * Grava a região dos agentes que têm a UF publicada e ainda não têm região.
     *
     * @return int quantos agentes ganharam a região
     */
    static function fillRegions(): int
    {
        $conn = App::i()->conn;
        $rows = $conn->fetchAllKeyValue(
            'SELECT m.object_id, m.value FROM agent_meta m
                WHERE m.key = :uf AND m.value <> \'\'
                AND NOT EXISTS (SELECT 1 FROM agent_meta x WHERE x.object_id = m.object_id AND x.key = :region AND x.value <> \'\')',
            ['uf' => self::UF, 'region' => self::REGION]
        );
        $filled = 0;

        foreach ($rows as $agent => $uf) {
            if (($region = AddressRegion::of((string) $uf)) === '') {
                continue;
            }

            $conn->executeStatement('DELETE FROM agent_meta WHERE object_id = :id AND key = :key', ['id' => $agent, 'key' => self::REGION]);
            $conn->insert('agent_meta', [
                'id' => $conn->fetchOne("SELECT nextval('agent_meta_id_seq')"),
                'object_id' => $agent,
                'key' => self::REGION,
                'value' => $region,
            ]);
            $filled++;
        }

        return $filled;
    }

    // Apaga os dados públicos do agente; sem dado publicado, não grava.
    function clear(Agent $agent): void
    {
        if (!array_filter(array_map(fn ($key) => $agent->$key, array_keys(self::metadata())))) {
            return;
        }

        $app = App::i();
        $app->disableAccessControl();

        try {
            foreach (array_keys(self::metadata()) as $key) {
                $agent->$key = '';
            }
            $agent->save(true);
        } finally {
            $app->enableAccessControl();
        }
    }
}
