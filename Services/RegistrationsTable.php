<?php

namespace MDC\Services;

use MapasCulturais\i;

/**
 * Lista de cadastros das oportunidades do programa na gestão: a situação da moderação no lugar do resultado da
 * avaliação, a da publicação do festejo para a gestão, a última atualização e sem as colunas que o programa não usa.
 */
class RegistrationsTable
{
    /** O valor calculado em cada linha da API da lista (ver `label`). */
    const MODERATION = 'mdcModeration';

    /** A situação da publicação do festejo, só para a gestão (ver `publicationLabel`). */
    const PUBLICATION = 'mdcPublication';

    /** O nome e a cidade do festejo, em cada linha (ver `festivityCells`). */
    const FESTIVITY = 'mdcFestivity';
    const CITY = 'mdcFestivityCity';

    /** A data da última atualização aprovada do cadastro. */
    const UPDATED = 'mdcApprovedUpdated';

    /** A situação da alteração do cadastro aprovado: aberta, em análise, aprovada ou reprovada, com a data. */
    const CHANGE = 'mdcApprovedChange';

    /** Colunas à vista no padrão do programa, cada uma depois da outra indicada. */
    const PLACED_AFTER = [self::MODERATION => 'agent', 'updateTimestamp' => 'status'];

    /** Pelo `slug` ou pelo `value` da coluna. */
    const UNUSED = [
        'consolidatedResult',
        'owner?.geoMesorregiao', 'owner?.geoEstado', 'owner?.geoMicrorregiao', 'owner?.geoMunicipio', 'owner?.geoPais',
        'category', 'proponentType', 'range', 'score', 'eligible', 'appliedPointReward', 'appliedForQuota',
        'workplanSnapshot', 'goalStatuses', 'workplanProxy',
        'rcv_pnab_registration', 'rcv_importer_row',
    ];

    static function adjust(array &$headers, string &$select): void
    {
        $headers = array_values(array_filter($headers, fn ($header) => !in_array($header['slug'] ?? null, self::UNUSED, true) && !in_array($header['value'] ?? null, self::UNUSED, true)));

        foreach ($headers as &$header) {
            if (($header['value'] ?? null) === 'updateTimestamp') {
                $header['text'] = i::__('Última atualização');
            }
        }
        unset($header);

        // Põe a coluna da situação depois da do agente.
        $headers = array_values(array_filter($headers, fn ($header) => ($header['slug'] ?? $header['value'] ?? null) !== self::MODERATION));
        $agent = array_search('agent', array_column($headers, 'slug'), true);
        $moderation = ['text' => i::__('Situação da moderação'), 'value' => self::MODERATION, 'slug' => self::MODERATION];
        array_splice($headers, $agent === false ? 0 : $agent + 1, 0, [$moderation]);

        // Pede na consulta o status, os campos reabertos e a última atualização.
        $fields = explode(',', $select);
        $select = implode(',', array_unique([...$fields, 'status', 'editableFields', 'editSentTimestamp', 'updateTimestamp']));
    }

    /**
     * Propriedade só de leitura da inscrição, que leva a situação da moderação da API à tela.
     */
    static function property(): array
    {
        return ['isMetadata' => false, 'isEntityRelation' => false, 'isReadonly' => true, 'label' => i::__('Situação da moderação')];
    }

    /** Propriedade só de leitura da inscrição, que leva a situação da publicação do festejo da API à tela. */
    static function publicationProperty(): array
    {
        return ['isMetadata' => false, 'isEntityRelation' => false, 'isReadonly' => true, 'label' => i::__('Publicação')];
    }

    /**
     * @return array<string, array> as propriedades só de leitura do nome e da cidade do festejo e da última atualização
     * aprovada, que também vai à lista das mestras
     */
    static function festivityProperties(): array
    {
        $property = ['isMetadata' => false, 'isEntityRelation' => false, 'isReadonly' => true];

        return [
            self::FESTIVITY => $property + ['label' => i::__('Festejo')],
            self::CITY => $property + ['label' => i::__('Cidade')],
            self::UPDATED => $property + ['label' => i::__('Última atualização aprovada')],
            self::CHANGE => $property + ['label' => i::__('Alteração')],
        ];
    }

    // Põe as colunas do festejo antes da do agente.
    static function addFestivity(array &$headers): void
    {
        $headers = array_values(array_filter($headers, fn ($header) => !in_array($header['slug'] ?? $header['value'] ?? null, [self::FESTIVITY, self::CITY, self::UPDATED, self::CHANGE], true)));
        $agent = array_search('agent', array_column($headers, 'slug'), true);
        $columns = array_map(fn ($slug, $property) => ['text' => $property['label'], 'value' => $slug, 'slug' => $slug], array_keys(self::festivityProperties()), self::festivityProperties());
        array_splice($headers, $agent === false ? 0 : $agent, 0, $columns);

        foreach ($headers as &$header) {
            if (($header['value'] ?? null) === 'number') {
                $header['text'] = i::__('Número do festejo');
            }
        }
        unset($header);
    }

    /**
     * @param array{name?: string, city?: string} $festivity
     * @return array<string, string> o nome e a cidade, escapados
     */
    static function festivityCells(array $festivity): array
    {
        return array_map(fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES), [
            self::FESTIVITY => $festivity['name'] ?? '',
            self::CITY => $festivity['city'] ?? '',
        ]);
    }

    // Põe as colunas da última atualização aprovada e da alteração no fim; a tela as leva para depois da última
    // atualização.
    static function addUpdated(array &$headers): void
    {
        $headers = array_values(array_filter($headers, fn ($header) => !in_array($header['slug'] ?? $header['value'] ?? null, [self::UPDATED, self::CHANGE], true)));

        foreach ([self::UPDATED, self::CHANGE] as $slug) {
            $headers[] = ['text' => self::festivityProperties()[$slug]['label'], 'value' => $slug, 'slug' => $slug];
        }
    }

    // Põe a coluna da publicação depois da situação da moderação.
    static function addPublication(array &$headers): void
    {
        $headers = array_values(array_filter($headers, fn ($header) => ($header['slug'] ?? $header['value'] ?? null) !== self::PUBLICATION));
        $moderation = array_search(self::MODERATION, array_column($headers, 'slug'), true);
        $publication = ['text' => i::__('Publicação'), 'value' => self::PUBLICATION, 'slug' => self::PUBLICATION];
        array_splice($headers, $moderation === false ? count($headers) : $moderation + 1, 0, [$publication]);
    }

    /**
     * @param ?array{situacao?: string, passo?: string} $state
     * @return string o texto da publicação, escapado; vazio sem situação
     */
    static function publicationLabel(?array $state): string
    {
        $label = match ($state['situacao'] ?? null) {
            'publicada' => i::__('Publicada'),
            'falhou' => sprintf(i::__('Falhou: %s'), FestivityPublication::stepText((string) ($state['passo'] ?? ''))),
            default => '',
        };

        return htmlspecialchars($label, ENT_QUOTES);
    }

    /** O nome da situação de uma linha da API da lista, com o rótulo da oportunidade e a alteração em andamento. */
    static function label(array $row, bool $festivity = false): string
    {
        $situation = Moderation::situation((int) ($row['status'] ?? -1), $row['editableFields'] ?? null, $row['editSentTimestamp'] ?? null);

        return $situation ? Moderation::situationLabels($festivity)[$situation] : '';
    }

    /**
     * A situação da alteração pela marca: em andamento, aberta ou em análise pelos campos da inscrição; concluída, com a
     * data. Sem marca, vazia.
     */
    static function changeLabel(?array $mark, array $row): string
    {
        $date = fn (string $key) => isset($mark[$key]) ? date('d/m/Y', strtotime($mark[$key])) : '';

        return match ($mark['situacao'] ?? null) {
            ApprovedUpdate::MARK_OPEN, ApprovedUpdate::MARK_SENT => !($row['editableFields'] ?? null)
                ? ''
                : (($row['editSentTimestamp'] ?? null) ? i::__('Em análise') : i::__('Aberta')),
            ApprovedUpdate::MARK_APPROVED => sprintf(i::__('Aprovada em %s'), $date('concluidaEm')),
            ApprovedUpdate::MARK_REFUSED => sprintf(i::__('Reprovada em %s'), $date('concluidaEm')),
            ApprovedUpdate::MARK_DISCARDED => sprintf(i::__('Descartada em %s'), $date('concluidaEm')),
            default => '',
        };
    }
}
