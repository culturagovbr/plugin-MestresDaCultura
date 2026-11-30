<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;

/**
 * As perguntas dos marcadores sociais do formulário das mestras, obrigatórias. Cada uma é achada pelo campo do agente
 * que grava ou, nas de sim ou não, pelo campo do agente que depende dela.
 */
class SocialMarkers
{
    // Os campos do agente gravados pela própria pergunta.
    private const OWN = ['genero', 'orientacaoSexual', 'raca'];

    // Os campos do agente que dependem da pergunta de sim ou não.
    private const DEPENDENT = ['pessoaDeficiente', 'comunidadesTradicional'];

    /** @return list<string> os campos do agente cuja pergunta não foi achada */
    static function requireAll(Opportunity $opportunity): array
    {
        $rows = App::i()->conn->fetchAllAssociative(
            'SELECT id, field_type, config, conditional, conditional_field FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $byEntityField = [];

        foreach ($rows as $row) {
            $config = json_decode((string) $row['config'], true);

            if ($row['field_type'] === 'agent-owner-field' && is_array($config) && isset($config['entityField'])) {
                $byEntityField[$config['entityField']] ??= $row;
            }
        }

        $ids = [];
        $missing = [];

        foreach (self::OWN as $key) {
            isset($byEntityField[$key]) ? $ids[] = (int) $byEntityField[$key]['id'] : $missing[] = $key;
        }

        foreach (self::DEPENDENT as $key) {
            $parent = $byEntityField[$key]['conditional_field'] ?? '';

            if (!($byEntityField[$key]['conditional'] ?? false) || !preg_match('/^field_(\d+)$/', (string) $parent, $match)) {
                $missing[] = $key;
                continue;
            }

            $ids[] = (int) $match[1];
        }

        if ($ids) {
            App::i()->conn->executeStatement(
                'UPDATE registration_field_configuration SET required = TRUE WHERE opportunity_id = :opportunity AND id IN (:ids) AND required = FALSE',
                ['opportunity' => $opportunity->id, 'ids' => $ids],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );
        }

        return $missing;
    }
}
