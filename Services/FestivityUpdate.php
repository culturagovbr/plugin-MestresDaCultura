<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;

/**
 * A atualização do festejo aprovado e no ar, pelo mesmo caminho da correção: o dono abre os campos, altera e reenvia.
 * O festejo segue no ar com a versão aprovada até o parecer; o "ok" o atualiza, e o "não ok" o tira do ar.
 */
final class FestivityUpdate
{
    const AVAILABLE = 'available';
    const OPEN = 'open';
    const SENT = 'sent';

    /** Se o dono pode abrir, já abriu ou já reenviou a atualização; `null` fora do festejo aprovado e publicado. */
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
            !$registration->editableFields => self::AVAILABLE,
            $registration->editSentTimestamp !== null => self::SENT,
            default => self::OPEN,
        };
    }

    /** Abre todos os campos e anexos do formulário; devolve se abriu agora. */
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

    /** @return list<string> */
    private static function formFields(Registration $registration): array
    {
        $opportunity = $registration->opportunity;
        $fields = array_map(fn ($field) => $field->fieldName, (array) $opportunity->registrationFieldConfigurations);
        $files = array_map(fn ($file) => $file->fileGroupName, (array) $opportunity->registrationFileConfigurations);

        return array_values([...$fields, ...$files]);
    }
}
