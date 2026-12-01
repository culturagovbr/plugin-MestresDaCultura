<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;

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

    /**
     * Se o dono pode abrir, já abriu ou já reenviou a atualização; `null` fora do festejo aprovado e publicado ou sem
     * campo liberado para a comissão.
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
            !$registration->editableFields => self::formFields($registration) ? self::AVAILABLE : null,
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
