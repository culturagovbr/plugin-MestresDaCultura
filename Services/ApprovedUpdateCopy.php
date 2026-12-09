<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFile;
use MapasCulturais\i;

/**
 * A guarda do cadastro aprovado ao abrir a alteração: as respostas como estão no banco e os anexos e fotos originais,
 * num grupo guardado com o mesmo id; a pessoa edita cópias idênticas e privadas nos grupos de sempre.
 */
final class ApprovedUpdateCopy
{
    const META = 'mdcAlteracaoCopia';

    /** O prefixo do grupo guardado de cada anexo ou da galeria. */
    const KEPT = 'mdc-guardado:';

    /** @return array<string, array> o metadado privado da guarda */
    static function registrationMetadata(): array
    {
        return [self::META => ['label' => i::__('Cadastro aprovado guardado na alteração'), 'type' => 'json', 'private' => true]];
    }

    static function keptGroup(string $group): string
    {
        return self::KEPT . $group;
    }

    static function isKept(?string $group): bool
    {
        return str_starts_with((string) $group, self::KEPT);
    }

    /** Guarda as respostas e os arquivos aprovados e deixa cópias de trabalho; chamada dentro da transação da abertura. */
    static function keep(Registration $registration): void
    {
        $conn = App::i()->conn;
        $answers = self::answers($registration);
        $groups = self::groups($registration);
        $originals = $groups ? $conn->fetchAllAssociative(
            'SELECT id, grp FROM file WHERE object_type = :type AND object_id = :id AND grp IN (:groups) AND parent_id IS NULL ORDER BY id',
            ['type' => Registration::class, 'id' => $registration->id, 'groups' => $groups],
            ['groups' => ArrayParameterType::STRING]
        ) : [];

        $files = [];

        foreach ($originals as $original) {
            $files[$original['grp']][] = (int) $original['id'];
        }

        $conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $registration->id, 'key' => self::META, 'value' => json_encode(['respostas' => $answers, 'arquivos' => $files], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
        );

        $created = [];
        $app = App::i();
        $app->disableAccessControl();

        try {
            foreach ($originals as $original) {
                $conn->executeStatement('UPDATE file SET grp = :kept WHERE id = :id', ['kept' => self::keptGroup($original['grp']), 'id' => $original['id']]);
            }

            foreach ($originals as $original) {
                $created[] = self::workingCopy($registration, (int) $original['id'], $original['grp']);
            }
        } catch (\Throwable $error) {
            foreach ($created as $path) {
                is_file($path) && unlink($path);
            }

            throw $error;
        } finally {
            $app->enableAccessControl();
        }
    }

    /** @return array<string, ?string> campo => valor gravado; null quando a resposta não existia */
    private static function answers(Registration $registration): array
    {
        $names = [];

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if (!in_array($field->fieldType, ApprovedVersion::ENTITY_FIELD_TYPES, true)) {
                $names[] = $field->fieldName;
            }
        }

        $stored = $names ? App::i()->conn->fetchAllKeyValue(
            'SELECT key, value FROM registration_meta WHERE object_id = :id AND key IN (:keys)',
            ['id' => $registration->id, 'keys' => $names],
            ['keys' => ArrayParameterType::STRING]
        ) : [];

        return array_combine($names, array_map(fn ($name) => $stored[$name] ?? null, $names)) ?: [];
    }

    /** @return list<string> os grupos dos anexos do formulário e a galeria de fotos */
    private static function groups(Registration $registration): array
    {
        $groups = array_map(fn ($file) => $file->fileGroupName, (array) $registration->opportunity->registrationFileConfigurations);

        return array_values(array_unique([...$groups, FestivityPhotosField::GROUP]));
    }

    // Cria no grupo de sempre a cópia privada e idêntica do original guardado; devolve o caminho no disco.
    private static function workingCopy(Registration $registration, int $sourceId, string $group): string
    {
        $original = App::i()->repo('RegistrationFile')->find($sourceId) ?? throw new \RuntimeException(sprintf('o arquivo %d não existe', $sourceId));
        App::i()->em->refresh($original);
        $temporary = tempnam(sys_get_temp_dir(), 'mdc-alteracao-');

        try {
            if ($temporary === false || !is_file($original->path) || !copy($original->path, $temporary)) {
                throw new \RuntimeException(sprintf('o arquivo %d não foi copiado', $sourceId));
            }

            $copy = new RegistrationFile(['name' => $original->name, 'type' => $original->mimeType, 'tmp_name' => $temporary, 'error' => UPLOAD_ERR_OK, 'size' => filesize($temporary)]);
            $copy->owner = $registration;
            $copy->group = $group;
            $copy->description = $original->description;
            $copy->private = true;
            $copy->save(true);

            return $copy->path;
        } finally {
            if ($temporary !== false && file_exists($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * @param int[] $ids
     * @return array<int, string> arquivo => md5
     */
    static function md5Of(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));

        return $ids ? App::i()->conn->fetchAllKeyValue('SELECT id, md5 FROM file WHERE id IN (:ids)', ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]) : [];
    }
}
