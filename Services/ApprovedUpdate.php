<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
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

    /** A marca da alteração na inscrição: a situação, as datas e, na reprovada, os motivos. */
    const MARK = 'mdcAlteracao';
    const MARK_OPEN = 'aberta';
    const MARK_SENT = 'enviada';
    const MARK_APPROVED = 'aprovada';
    const MARK_REFUSED = 'reprovada';
    const MARK_DISCARDED = 'descartada';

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

        if ($registration->editableFields) {
            return match (true) {
                !self::inProgress($registration) => null,
                $registration->editSentTimestamp !== null => self::SENT,
                default => self::OPEN,
            };
        }

        return match (true) {
            !ApprovedVersion::approved($registration), !self::formFields($registration) => null,
            default => self::window($registration)['open'] ? self::AVAILABLE : self::CLOSED,
        };
    }

    /** Em alteração: aberta ou enviada pela marca. */
    static function inProgress(Registration $registration): bool
    {
        return $registration->id && in_array(self::markOf($registration->id)['situacao'] ?? null, [self::MARK_OPEN, self::MARK_SENT], true);
    }

    static function markOf(int $registrationId): ?array
    {
        return self::marksOf([$registrationId])[$registrationId] ?? null;
    }

    /**
     * @param int[] $registrationIds
     * @return array<int, array> inscrição => marca; sem marca, fora
     */
    static function marksOf(array $registrationIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $registrationIds))));
        $rows = $ids ? App::i()->conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :key AND object_id IN (:ids)',
            ['key' => self::MARK, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        ) : [];

        return array_filter(array_map(fn ($value) => json_decode((string) $value, true), $rows), 'is_array');
    }

    /** Grava a situação da marca com a data de agora; `$restart` troca a marca inteira. */
    static function mark(Registration $registration, string $situation, array $more = [], bool $restart = false): void
    {
        $at = ['aberta' => 'abertaEm', 'enviada' => 'enviadaEm'][$situation] ?? 'concluidaEm';
        $value = json_encode(['situacao' => $situation, $at => date(DATE_ATOM)] + $more, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $merge = $restart ? 'EXCLUDED.value' : '(registration_meta.value::jsonb || EXCLUDED.value::jsonb)::text';

        App::i()->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = {$merge}",
            ['id' => $registration->id, 'key' => self::MARK, 'value' => $value]
        );
    }

    /** @return array<string, array> o metadado privado da marca */
    static function registrationMetadata(): array
    {
        return [self::MARK => ['label' => i::__('Alteração do cadastro aprovado'), 'type' => 'json', 'private' => true]];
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

        $conn = App::i()->conn;
        $opened = $conn->transactional(function () use ($conn, $registration) {
            $opened = $conn->executeStatement(
                "UPDATE registration SET editable_fields = :fields, editable_until = :until, edit_sent_timestamp = NULL
                 WHERE id = :id AND status = :approved AND COALESCE(editable_fields::text, '[]') IN ('[]', '{}', 'null', '\"\"')",
                [
                    'fields' => json_encode(self::formFields($registration)),
                    'until' => Moderation::NO_DEADLINE,
                    'id' => $registration->id,
                    'approved' => Registration::STATUS_APPROVED,
                ]
            );

            if ($opened === 1) {
                $previous = self::markOf($registration->id);
                $refused = ($previous['situacao'] ?? null) === self::MARK_REFUSED
                    ? ['tentativaAnterior' => array_intersect_key($previous, array_flip(['concluidaEm', 'motivos']))]
                    : [];
                self::mark($registration, self::MARK_OPEN, $refused, restart: true);
                ApprovedUpdateCopy::keep($registration);
            }

            return $opened;
        });
        App::i()->em->refresh($registration);
        $registration->clearPermissionCache();
        self::forget($registration->id);

        return $opened === 1;
    }

    /** O dono descarta a alteração aberta, antes de enviar: o cadastro volta como foi aprovado; devolve se descartou. */
    static function discard(Registration $registration): bool
    {
        if (self::situationOf($registration) !== self::OPEN) {
            return false;
        }

        $app = App::i();
        $app->disableAccessControl();

        try {
            if (!ApprovedUpdateCopy::restore($registration)) {
                return false;
            }

            self::mark($registration, self::MARK_DISCARDED);
            Moderation::record($registration, Moderation::STEP_UPDATE_DISCARDED);
        } finally {
            $app->enableAccessControl();
        }

        return true;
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
            self::OPEN_KEY => ['label' => i::__('Atualização do cadastro liberada'), 'type' => 'boolean', 'default' => true],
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
    static function formFields(Registration $registration): array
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
