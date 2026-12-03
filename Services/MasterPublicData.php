<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;
use MDC\Entities\Node;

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

    // Mestras por lote no recálculo da atuação.
    const REFRESH_CHUNK = 100;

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
            $acting = self::actingCopy(MasterProfile::actingOf($registration), ...$app->repo(Node::class)->findCurrent(Node::TREE_ACTING));
            $city = MasterAddress::cityOf($registration);

            $agent->{self::KNOWN_AS} = MasterProfile::knownAsOf($registration);
            $agent->{self::CITY} = $city;
            $uf = AddressRegion::ufOf($city);
            $agent->{self::UF} = $uf;
            $agent->{self::REGION} = AddressRegion::of($uf);
            $agent->{self::ACTIVITIES} = $acting['activities'];
            $agent->{self::ACTING} = $acting['ids'];
            $agent->save(true);
        } finally {
            $app->enableAccessControl();
        }
    }

    /**
     * Recalcula, pela árvore atual, a atuação copiada no agente das mestras no ar da oportunidade (aprovadas e as com a
     * atualização devolvida, que seguem com a versão aprovada); grava só a que mudou e devolve quantas.
     * Com `$nodes`, só as que marcaram algum desses itens. Em lotes de REFRESH_CHUNK, uma transação por lote.
     */
    function refreshActing(Opportunity $opportunity, ?array $nodes = null): int
    {
        $app = App::i();
        $sql = 'SELECT r.id FROM registration r WHERE r.opportunity_id = :opportunity AND ' . ApprovedVersion::PUBLIC_SQL;
        $params = [
            'opportunity' => $opportunity->id,
            'approved' => Registration::STATUS_APPROVED,
            'sent' => Registration::STATUS_SENT,
            'version' => ApprovedVersion::MASTER,
        ];

        if ($nodes !== null) {
            $nodes = array_unique(array_map('intval', $nodes));

            if (!$nodes) {
                return 0;
            }

            // O item aparece como `"id":N` no espelho da resposta e na versão aprovada.
            $sql .= ' AND EXISTS (SELECT 1 FROM registration_meta m WHERE m.object_id = r.id AND m.value ~ :items)';
            $params['items'] = '"id":(' . implode('|', $nodes) . ')[,}]';
        }

        $ids = array_map('intval', $app->conn->fetchFirstColumn($sql . ' ORDER BY r.id', $params));
        [$tree, $equivalent] = $app->repo(Node::class)->findCurrent(Node::TREE_ACTING);
        $opportunity->registerRegistrationMetadata();
        $changed = 0;

        $app->disableAccessControl();

        try {
            foreach (array_chunk($ids, self::REFRESH_CHUNK) as $index => $chunk) {
                if ($index > 0) {
                    $app->em->clear();
                }

                $app->conn->beginTransaction();

                try {
                    foreach ($chunk as $id) {
                        $changed += (int) $this->refreshActingOf($app->repo('Registration')->find($id), $tree, $equivalent);
                    }

                    $app->conn->commit();
                } catch (\Throwable $e) {
                    $app->conn->rollBack();

                    throw $e;
                }
            }
        } finally {
            $app->enableAccessControl();
        }

        return $changed;
    }

    /** Grava no agente a atuação recalculada, se mudou. */
    private function refreshActingOf(Registration $registration, array $tree, array $equivalent): bool
    {
        $acting = self::actingCopy(MasterProfile::actingOf($registration), $tree, $equivalent);
        $agent = $registration->owner;

        if ((string) $agent->{self::ACTIVITIES} === $acting['activities'] && (string) $agent->{self::ACTING} === $acting['ids']) {
            return false;
        }

        $agent->{self::ACTIVITIES} = $acting['activities'];
        $agent->{self::ACTING} = $acting['ids'];
        $agent->save(true);

        return true;
    }

    /**
     * A atuação aprovada lida na árvore atual (TreeMirror::onCurrentTree). Atividades: as folhas, com o nome atual (o
     * item juntado vira o que ficou; o que saiu sem par fica com o nome aprovado). Itens do filtro: os ativos, com os
     * pais atuais e sem o pai antigo de quem mudou de lugar, como "|1|4|5|".
     *
     * @param array<int, array{parent: ?int, name: string, enabled: bool}> $tree
     * @param array<int, int> $equivalent item => item que ficou
     * @return array{activities: string, ids: string}
     */
    static function actingCopy(?array $acting, array $tree, array $equivalent): array
    {
        $nodes = TreeMirror::onCurrentTree($acting, $tree, $equivalent)['nodes'] ?? [];
        $parents = array_flip(array_filter(array_column($nodes, 'parent'), fn ($parent) => $parent !== null));
        $activities = [];
        $ids = [];

        foreach ($nodes as $node) {
            if ($tree[$node['id']]['enabled'] ?? false) {
                $ids[] = $node['id'];
            }

            if (!isset($parents[$node['id']])) {
                $activities[] = $node['name'];
            }
        }

        return [
            'activities' => implode(', ', array_values(array_unique($activities))),
            'ids' => $ids ? '|' . implode('|', $ids) . '|' : '',
        ];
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
