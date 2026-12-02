<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * A atualização do cadastro aprovado do programa (festejo no ar ou mestra na Rede), pelo mesmo caminho da correção:
 * o dono abre as respostas liberadas para a comissão, sem os campos do perfil, altera e reenvia. O público segue a
 * versão aprovada até o parecer.
 */
final class ApprovedUpdate
{
    const AVAILABLE = 'available';
    const OPEN = 'open';
    const SENT = 'sent';
    const CLOSED = 'closed';

    /** A configuração da gestão, na fase de moderação do programa: se está liberada e, opcional, o período. */
    const OPEN_KEY = 'mdcUpdateOpen';
    const FROM_KEY = 'mdcUpdateFrom';
    const UNTIL_KEY = 'mdcUpdateUntil';

    private const ON_THE_AIR_CACHE = 'mdc.approvedUpdate.onTheAir:';

    /**
     * Se o dono pode abrir, já abriu ou já reenviou a atualização, ou se a gestão a fechou; `null` fora do cadastro
     * aprovado e no ar, sem versão aprovada guardada ou sem campo liberado para a comissão.
     */
    static function situationOf(Registration $registration): ?string
    {
        if ($registration->status !== Registration::STATUS_APPROVED || !self::isOnTheAir($registration)) {
            return null;
        }

        return match (true) {
            !$registration->editableFields && !ApprovedVersion::approved($registration) => null,
            !$registration->editableFields && !self::formFields($registration) => null,
            !$registration->editableFields => self::window($registration)['open'] ? self::AVAILABLE : self::CLOSED,
            $registration->editSentTimestamp !== null => self::SENT,
            default => self::OPEN,
        };
    }

    // No ar, lido uma vez por requisição: o festejo publicado no Calendário; a mestra com o selo da Rede.
    private static function isOnTheAir(Registration $registration): bool
    {
        $cache = App::i()->rcache;
        $key = self::ON_THE_AIR_CACHE . $registration->id;

        if (!$cache->contains($key)) {
            $cache->save($key, self::readOnTheAir($registration));
        }

        return $cache->fetch($key);
    }

    private static function readOnTheAir(Registration $registration): bool
    {
        $program = (new ProgramOpportunities)->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            return (FestivityPublication::stateOf($registration->id)['situacao'] ?? null) === 'publicada'
                && (bool) FestivityPublication::publishedEventOf($registration);
        }

        return $program && (new ProgramSeal)->relationOf($registration) !== null;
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
        self::forget($registration->id);

        return $opened === 1;
    }

    static function editUrl(Registration $registration): string
    {
        return App::i()->createUrl('registration', 'registrationEdit', [$registration->id]);
    }

    /**
     * Os campos que o dono grava: os reabertos; no cadastro já aprovado (atualização e a correção dela), só os que
     * seguem liberados para a comissão, sem os campos do perfil.
     *
     * @return list<string>
     */
    static function writable(Registration $registration): array
    {
        $fields = array_values((array) $registration->editableFields);

        if (!$fields || !$registration->id || !self::wasApproved($registration)) {
            return $fields;
        }

        $profile = array_keys(array_filter(self::fieldTypes($registration), fn ($type) => in_array($type, ApprovedVersion::ENTITY_FIELD_TYPES, true)));

        return array_values(array_diff(array_intersect($fields, self::released($registration)), $profile));
    }

    /** @return array<string, array> os metadados da fase de moderação com a configuração da gestão */
    static function metadata(): array
    {
        return [
            self::OPEN_KEY => ['label' => i::__('Atualização do cadastro aprovado liberada'), 'type' => 'boolean', 'default' => true],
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
        $switch = (bool) ($phase?->{self::OPEN_KEY} ?? true);
        $from = (string) $phase?->{self::FROM_KEY};
        $until = (string) $phase?->{self::UNTIL_KEY};
        $from = $from !== '' ? strtotime($from) : false;
        $until = $until !== '' ? strtotime($until) : false;
        $now = time();
        $format = fn (int $time) => sprintf(i::__('%s às %s'), date('d/m/Y', $time), date('H:i', $time));

        return [
            'open' => $switch && (!$from || $now >= $from) && (!$until || $now <= $until),
            'opensAt' => $switch && $from && $now < $from ? $format($from) : null,
            'closedAt' => $switch && $until && $now > $until ? $format($until) : null,
        ];
    }

    /** @return list<string> os campos e anexos do formulário liberados para a comissão, sem os campos do perfil */
    private static function formFields(Registration $registration): array
    {
        $fields = array_keys(array_filter(self::fieldTypes($registration), fn ($type) => !in_array($type, ApprovedVersion::ENTITY_FIELD_TYPES, true)));
        $files = array_map(fn ($file) => $file->fileGroupName, (array) $registration->opportunity->registrationFileConfigurations);

        return array_values(array_intersect([...$fields, ...$files], self::released($registration)));
    }

    /** @return list<string> os campos e anexos que a comissão vê, pela configuração da oportunidade */
    private static function released(Registration $registration): array
    {
        $configuration = (array) $registration->opportunity->avaliableEvaluationFields;

        return array_keys(array_filter($configuration, fn ($value) => $value === true || $value === 'true'));
    }

    /** @return array<string, string> o tipo de cada campo do formulário, pelo nome do campo */
    private static function fieldTypes(Registration $registration): array
    {
        $fields = (array) $registration->opportunity->registrationFieldConfigurations;

        return array_combine(array_map(fn ($field) => $field->fieldName, $fields), array_map(fn ($field) => $field->fieldType, $fields));
    }

    private static function wasApproved(Registration $registration): bool
    {
        return ApprovedVersion::approved($registration) !== null;
    }

    // Tira da requisição o que foi lido da inscrição: a versão aprovada e se está no ar.
    static function forget(int $registrationId): void
    {
        ApprovedVersion::forget($registrationId);
        App::i()->rcache->delete(self::ON_THE_AIR_CACHE . $registrationId);
    }
}
