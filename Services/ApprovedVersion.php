<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\i;

/**
 * A versão aprovada do cadastro do programa, guardada na inscrição a cada aprovação com parecer novo: as respostas
 * visíveis (menos as que gravam em outra entidade), o anexo de cada grupo, a data do parecer e, quando a aprovação
 * substitui uma versão anterior, a data da atualização.
 */
final class ApprovedVersion
{
    /** A versão dos festejos, que também guarda os campos do evento (ver FestivityPublication). */
    const FESTIVITY = 'mdcFestejoAprovado';

    const MASTER = 'mdcCadastroAprovado';

    /** Os tipos de campo que gravam em outra entidade e ficam fora da versão. */
    const ENTITY_FIELD_TYPES = ['agent-owner-field', 'agent-collective-field', 'space-field'];

    /** @return array<string, array> os metadados privados das versões dos festejos e das mestras */
    static function metadata(): array
    {
        return [
            self::FESTIVITY => ['label' => i::__('Versão aprovada do festejo'), 'type' => 'json', 'private' => true],
            self::MASTER => ['label' => i::__('Versão aprovada do cadastro'), 'type' => 'json', 'private' => true],
        ];
    }

    static function keyOf(Registration $registration): string
    {
        return (new ProgramOpportunities)->isFestivityOpportunity($registration->opportunity) ? self::FESTIVITY : self::MASTER;
    }

    static function read(int $registrationId, string $key): ?array
    {
        $stored = App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = :id AND key = :key',
            ['id' => $registrationId, 'key' => $key]
        );
        $version = $stored === false ? null : json_decode((string) $stored, true);

        return is_array($version) ? $version : null;
    }

    // A versão da inscrição, lida uma vez por requisição; `read` vai sempre ao banco.
    static function approved(Registration $registration): ?array
    {
        if (!$registration->id) {
            return null;
        }

        $cache = App::i()->rcache;
        $key = self::cacheKey($registration->id);

        if (!$cache->contains($key)) {
            $cache->save($key, self::read($registration->id, self::keyOf($registration)));
        }

        return $cache->fetch($key);
    }

    // Tira da requisição a versão lida da inscrição.
    static function forget(int $registrationId): void
    {
        App::i()->rcache->delete(self::cacheKey($registrationId));
    }

    private static function cacheKey(int $registrationId): string
    {
        return "mdc.approvedVersion:{$registrationId}";
    }

    /**
     * A resposta que o público vê: a da versão aprovada, quando ela guarda o campo; senão, a resposta ao vivo.
     */
    static function answer(Registration $registration, string $fieldName): mixed
    {
        $answers = self::approved($registration)['answers'] ?? [];

        return array_key_exists($fieldName, $answers) ? $answers[$fieldName] : $registration->{$fieldName};
    }

    // A resposta do campo na versão aprovada; sem versão, null.
    static function approvedAnswer(Registration $registration, string $fieldName): mixed
    {
        return self::approved($registration)['answers'][$fieldName] ?? null;
    }

    // Aprovado ou, devolvido para correção de uma atualização, ainda no ar com a versão aprovada.
    static function isPublic(Registration $registration): bool
    {
        return $registration->status === Registration::STATUS_APPROVED
            || ($registration->status === Registration::STATUS_SENT && $registration->id && self::read($registration->id, self::keyOf($registration)) !== null);
    }

    /** Condição SQL do mesmo critério, sobre a inscrição `r`; pede os parâmetros :approved, :sent e :version. */
    const PUBLIC_SQL = "(r.status = :approved OR (r.status = :sent AND EXISTS (SELECT 1 FROM registration_meta pv WHERE pv.object_id = r.id AND pv.key = :version)))";

    // Outro cadastro do mesmo dono na mesma oportunidade, no ar, lido no banco.
    static function anotherIsPublic(Registration $registration): bool
    {
        return (bool) App::i()->conn->fetchOne(
            'SELECT 1 FROM registration r WHERE r.opportunity_id = :opportunity AND r.agent_id = :agent AND r.id <> :id AND ' . self::PUBLIC_SQL,
            [
                'opportunity' => $registration->opportunity->id,
                'agent' => $registration->owner->id,
                'id' => (int) $registration->id,
                'approved' => Registration::STATUS_APPROVED,
                'sent' => Registration::STATUS_SENT,
                'version' => self::keyOf($registration),
            ]
        );
    }

    static function store(int $registrationId, string $key, array $version): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $registrationId, 'key' => $key, 'value' => json_encode($version, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
        );
        self::forget($registrationId);
    }

    // O envio mais recente de parecer da inscrição.
    static function evaluatedAt(int $registrationId): ?string
    {
        $sent = App::i()->conn->fetchOne(
            'SELECT max(sent_timestamp) FROM registration_evaluation WHERE registration_id = :id AND status = :sent',
            ['id' => $registrationId, 'sent' => RegistrationEvaluation::STATUS_SENT]
        );

        return $sent ?: null;
    }

    // Sem versão guardada, ou com parecer mais novo que ela.
    static function isNew(?array $version, ?string $evaluatedAt): bool
    {
        return $version === null || ($evaluatedAt !== null && $evaluatedAt > (string) ($version['evaluatedAt'] ?? ''));
    }

    /** @return array{answers: array<string, mixed>, files: array<string, array{id: int, name: string}>} */
    static function answersAndFiles(Registration $registration): array
    {
        $opportunity = $registration->opportunity;
        $answers = [];
        $files = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            if ($registration->isFieldVisisble($field) && !in_array($field->fieldType, self::ENTITY_FIELD_TYPES, true)) {
                $answers[$field->fieldName] = $registration->{$field->fieldName};
            }
        }

        $stored = $registration->files;

        foreach ($opportunity->registrationFileConfigurations as $configuration) {
            $file = $stored[$configuration->fileGroupName] ?? null;

            if ($file && $registration->isFieldVisisble($configuration)) {
                $files[$configuration->fileGroupName] = ['id' => $file->id, 'name' => $file->name];
            }
        }

        return ['answers' => $answers, 'files' => $files];
    }

    // A data da atualização: a do parecer novo quando ele substitui uma versão; senão, nenhuma.
    static function updatedAt(?array $previous, ?string $evaluatedAt): ?string
    {
        return $previous ? $evaluatedAt : null;
    }

    // Grava a versão das mestras quando o parecer é novo e fecha os campos reabertos.
    static function writeMaster(Registration $registration): void
    {
        $previous = self::read($registration->id, self::MASTER);
        $evaluatedAt = self::evaluatedAt($registration->id);

        if (!self::isNew($previous, $evaluatedAt)) {
            return;
        }

        self::store($registration->id, self::MASTER, ['evaluatedAt' => $evaluatedAt] + self::answersAndFiles($registration) + ['updatedAt' => self::updatedAt($previous, $evaluatedAt)]);
        self::closeEditing($registration);
    }

    // Fecha os campos reabertos para o dono, no banco e na inscrição carregada.
    static function closeEditing(Registration $registration): void
    {
        if (!$registration->editableFields) {
            return;
        }

        $registration->editableFields = [];
        App::i()->conn->executeStatement('UPDATE registration SET editable_fields = :none, editable_until = :now WHERE id = :id', ['none' => '[]', 'now' => date('Y-m-d H:i:s'), 'id' => $registration->id]);
        $registration->clearPermissionCache();
    }

    /**
     * @param int[] $ids
     * @return array<int, string> inscrição => data (d/m/Y) da última atualização aprovada; sem atualização, fora
     */
    static function updatedAtOf(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        $rows = $ids ? App::i()->conn->fetchAllKeyValue(
            "SELECT object_id, value::jsonb ->> 'updatedAt' FROM registration_meta WHERE key IN (:keys) AND object_id IN (:ids)",
            ['keys' => [self::FESTIVITY, self::MASTER], 'ids' => $ids],
            ['keys' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::INTEGER]
        ) : [];

        return array_map(fn ($date) => date('d/m/Y', strtotime($date)), array_filter($rows));
    }
}
