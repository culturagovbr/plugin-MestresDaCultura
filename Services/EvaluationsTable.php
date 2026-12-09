<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\i;

/**
 * Lista de avaliações do programa, do gestor e do moderador: os textos da moderação, sem as colunas que o programa não
 * usa, com a data de envio de cada parecer, se o cadastro é novo ou alteração de um aprovado e a situação dele.
 */
class EvaluationsTable
{
    /** O valor calculado em cada avaliação da API da lista (ver `format`). */
    const SENT = 'sentTimestampString';

    const SLUG = 'evaluationSentTimestamp';

    /** O tipo do cadastro em cada inscrição da API da lista (ver `markChanges`). */
    const CHANGE = 'mdcChangeString';

    /** A situação do cadastro na moderação, em cada inscrição da API da lista (ver `markSituations`). */
    const SITUATION = 'mdcSituationString';

    /** Os identificadores da tabela nas telas de todas as avaliações e das avaliações de um avaliador. */
    const TABLES = ['allEvaluationsTable', 'userEvaluationsTable'];

    /** Pelo `slug` ou pelo `value` da coluna: as da lista de cadastros e o coletivo do Cultura Viva. */
    const UNUSED = [...RegistrationsTable::UNUSED, 'coletivo'];

    /** Os textos da moderação, pelo `slug` da coluna do core. */
    const TEXTS = [
        'committeeSequentialNumber' => 'Nº moderador',
        'valuerUserId' => 'ID usuário do moderador',
        'valuerAgentId' => 'ID agente do moderador',
        'evaluator' => 'Moderador',
    ];

    /**
     * `$own`: a lista do próprio moderador, sem as colunas sobre ele; senão, a do gestor, com todas as avaliações.
     */
    static function adjust(array &$headers, bool $own, bool $festivity = false): void
    {
        $unused = $own ? [...self::UNUSED, ...array_keys(self::TEXTS)] : self::UNUSED;
        $headers = array_values(array_filter($headers, fn ($header) => !in_array($header['slug'] ?? null, $unused, true) && !in_array($header['value'] ?? null, $unused, true)));
        // Na lista do próprio moderador, o número também leva o vocabulário da moderação.
        $texts = [...self::TEXTS, 'result' => $own ? 'Resultado da sua moderação' : 'Resultado da moderação'] + ($own ? ['number' => $festivity ? 'Número do festejo' : 'Número do cadastro'] : []);

        foreach ($headers as &$header) {
            if (isset($texts[$header['slug'] ?? ''])) {
                $header['text'] = i::__($texts[$header['slug']]);
            }
        }
        unset($header);

        self::addColumn($headers);

    }

    // Logo depois do resultado do avaliador; no fim, se a coluna não vier.
    static function addColumn(array &$headers): void
    {
        $result = array_search('result', array_column($headers, 'slug'), true);
        $column = ['text' => i::__('Data de envio'), 'value' => 'evaluation?.' . self::SENT, 'slug' => self::SLUG];
        array_splice($headers, $result === false ? count($headers) : $result + 1, 0, [$column]);
    }

    static function format(array &$evaluations): void
    {
        foreach ($evaluations as &$evaluation) {
            if (is_array($evaluation) && array_key_exists('sentTimestamp', $evaluation)) {
                $evaluation[self::SENT] = $evaluation['sentTimestamp']?->format('d/m/Y H:i') ?? '';
            }
        }
        unset($evaluation);
    }

    /** Propriedade só de leitura da inscrição, que leva o tipo do cadastro da API à lista. */
    static function changeProperty(): array
    {
        return ['isMetadata' => false, 'isEntityRelation' => false, 'isReadonly' => true, 'label' => i::__('Tipo')];
    }

    /** Propriedade só de leitura da inscrição, que leva a situação do cadastro da API à lista. */
    static function situationProperty(): array
    {
        return ['isMetadata' => false, 'isEntityRelation' => false, 'isReadonly' => true, 'label' => i::__('Situação do cadastro')];
    }

    // Cada inscrição da lista diz a situação do cadastro na moderação, lida no banco.
    static function markSituations(array &$registrations, bool $festivity): void
    {
        $ids = array_values(array_filter(array_map(fn ($row) => is_array($row) ? (int) ($row['id'] ?? 0) : 0, $registrations)));

        if (!$ids) {
            return;
        }

        $states = App::i()->conn->fetchAllAssociativeIndexed(
            'SELECT id, status, editable_fields, edit_sent_timestamp FROM registration WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );

        $marks = ApprovedUpdate::marksOf($ids);

        foreach ($registrations as &$registration) {
            $id = is_array($registration) ? (int) ($registration['id'] ?? 0) : 0;
            $state = $states[$id] ?? null;

            if ($state) {
                $fields = json_decode((string) $state['editable_fields'], true);
                $registration[self::SITUATION] = RegistrationsTable::label(['status' => $state['status'], 'editableFields' => $fields, 'editSentTimestamp' => $state['edit_sent_timestamp']], $festivity, $marks[$id] ?? null);
            }
        }
        unset($registration);
    }

    // Cada inscrição da lista diz se é cadastro novo ou alteração de um aprovado (ApprovedChange).
    static function markChanges(array &$registrations): void
    {
        $changes = ApprovedChange::isChange(array_map(fn ($row) => is_array($row) ? (int) ($row['id'] ?? 0) : 0, $registrations));

        foreach ($registrations as &$registration) {
            if (is_array($registration) && isset($registration['id'])) {
                $registration[self::CHANGE] = ($changes[(int) $registration['id']] ?? false) ? i::__('Alteração de cadastro') : i::__('Cadastro novo');
            }
        }
        unset($registration);
    }
}
