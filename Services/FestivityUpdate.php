<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * A atualização do festejo aprovado e no ar, pelo mesmo caminho da correção: o dono abre os campos liberados para a
 * comissão, altera e reenvia. O festejo segue no ar com a versão aprovada até o parecer; o "ok" o atualiza, e o
 * "não ok" o tira do ar.
 */
final class FestivityUpdate
{
    const AVAILABLE = 'available';
    const OPEN = 'open';
    const SENT = 'sent';
    const CLOSED = 'closed';

    /** A configuração da gestão, na fase de moderação dos festejos: se está liberada e, opcional, o período. */
    const OPEN_KEY = 'mdcUpdateOpen';
    const FROM_KEY = 'mdcUpdateFrom';
    const UNTIL_KEY = 'mdcUpdateUntil';

    /**
     * Se o dono pode abrir, já abriu ou já reenviou a atualização, ou se a gestão a fechou; `null` fora do festejo
     * aprovado e publicado ou sem campo liberado para a comissão.
     */
    static function situationOf(Registration $registration): ?string
    {
        if (
            $registration->status !== Registration::STATUS_APPROVED
            || !((new ProgramOpportunities)->registrationPhaseOf($registration->opportunity) instanceof FestivityOpportunity)
            || (FestivityPublication::stateOf($registration->id)['situacao'] ?? null) !== 'publicada'
            || !FestivityPublication::publishedEventOf($registration)
        ) {
            return null;
        }

        return match (true) {
            !$registration->editableFields && !self::formFields($registration) => null,
            !$registration->editableFields => self::window($registration)['open'] ? self::AVAILABLE : self::CLOSED,
            $registration->editSentTimestamp !== null => self::SENT,
            default => self::OPEN,
        };
    }

    /** Abre os campos e anexos liberados para a comissão; devolve se abriu agora. */
    static function open(Registration $registration): bool
    {
        if (self::situationOf($registration) !== self::AVAILABLE) {
            return false;
        }

        $opened = App::i()->conn->executeStatement(
            "UPDATE registration SET editable_fields = :fields, editable_until = :until, edit_sent_timestamp = NULL
             WHERE id = :id AND status = :approved AND COALESCE(editable_fields::text, '[]') IN ('[]', '{}', 'null', '\"\"')",
            [
                'fields' => json_encode(self::formFields($registration)),
                'until' => Moderation::NO_DEADLINE,
                'id' => $registration->id,
                'approved' => Registration::STATUS_APPROVED,
            ]
        );
        App::i()->em->refresh($registration);
        $registration->clearPermissionCache();

        return $opened === 1;
    }

    static function editUrl(Registration $registration): string
    {
        return App::i()->createUrl('registration', 'registrationEdit', [$registration->id]);
    }

    /**
     * Os campos que o dono grava: os reabertos; no festejo já aprovado (atualização e a correção dela), só os que
     * seguem liberados para a comissão.
     *
     * @return list<string>
     */
    static function writable(Registration $registration): array
    {
        $fields = array_values((array) $registration->editableFields);

        if (!$fields || !$registration->id || !self::wasApproved($registration)) {
            return $fields;
        }

        return array_values(array_intersect($fields, self::released($registration)));
    }

    /** @return array<string, array> os metadados da fase de moderação com a configuração da gestão */
    static function metadata(): array
    {
        return [
            self::OPEN_KEY => ['label' => i::__('Atualização do festejo aprovado liberada'), 'type' => 'boolean', 'default' => true],
            self::FROM_KEY => ['label' => i::__('Início da atualização'), 'type' => 'datetime'],
            self::UNTIL_KEY => ['label' => i::__('Fim da atualização'), 'type' => 'datetime'],
        ];
    }

    /** @return array<string, list<string>> o erro do fim antes do início, pela chave do fim */
    static function periodErrors(?string $from, ?string $until): array
    {
        $start = $from ? strtotime($from) : false;
        $end = $until ? strtotime($until) : false;

        return $start && $end && $end < $start ? [self::UNTIL_KEY => [i::__('O fim da atualização não pode vir antes do início.')]] : [];
    }

    /**
     * A janela da gestão para abrir a atualização: liberada (padrão) e dentro do período, quando há.
     *
     * @return array{open: bool, opensAt: ?string, closedAt: ?string} as datas só quando fecham a janela
     */
    static function window(Registration $registration): array
    {
        $phase = $registration->opportunity->evaluationMethodConfiguration;
        $meta = $phase?->id ? App::i()->conn->fetchAllKeyValue(
            'SELECT key, value FROM evaluationmethodconfiguration_meta WHERE object_id = :id AND key IN (:keys)',
            ['id' => $phase->id, 'keys' => [self::OPEN_KEY, self::FROM_KEY, self::UNTIL_KEY]],
            ['keys' => \Doctrine\DBAL\ArrayParameterType::STRING]
        ) : [];
        $switch = filter_var($meta[self::OPEN_KEY] ?? true, FILTER_VALIDATE_BOOLEAN);
        $from = ($meta[self::FROM_KEY] ?? '') !== '' ? strtotime($meta[self::FROM_KEY]) : false;
        $until = ($meta[self::UNTIL_KEY] ?? '') !== '' ? strtotime($meta[self::UNTIL_KEY]) : false;
        $now = time();
        $format = fn (int $time) => date('d/m/Y', $time) . ' às ' . date('H:i', $time);

        return [
            'open' => $switch && (!$from || $now >= $from) && (!$until || $now <= $until),
            'opensAt' => $switch && $from && $now < $from ? $format($from) : null,
            'closedAt' => $switch && $until && $now > $until ? $format($until) : null,
        ];
    }

    /** @return list<string> os campos e anexos do formulário liberados para a comissão */
    private static function formFields(Registration $registration): array
    {
        $opportunity = $registration->opportunity;
        $fields = array_map(fn ($field) => $field->fieldName, (array) $opportunity->registrationFieldConfigurations);
        $files = array_map(fn ($file) => $file->fileGroupName, (array) $opportunity->registrationFileConfigurations);

        return array_values(array_intersect([...$fields, ...$files], self::released($registration)));
    }

    /** @return list<string> os campos e anexos que a comissão vê, pela configuração da oportunidade */
    private static function released(Registration $registration): array
    {
        $configuration = (array) $registration->opportunity->avaliableEvaluationFields;

        return array_keys(array_filter($configuration, fn ($value) => $value === true || $value === 'true'));
    }

    private static function wasApproved(Registration $registration): bool
    {
        return (bool) App::i()->conn->fetchOne(
            'SELECT 1 FROM registration_meta WHERE object_id = :id AND key = :key',
            ['id' => $registration->id, 'key' => FestivityPublication::APPROVED]
        );
    }
}
