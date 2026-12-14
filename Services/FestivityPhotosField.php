<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Definitions\FileGroup;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\RegistrationFile;
use MapasCulturais\i;

/**
 * Campo das fotos do festejo: a galeria da própria inscrição (grupo GROUP), com até MAX fotos. A resposta é o retrato
 * dos ids da galeria, lido da inscrição e nunca do que o navegador manda.
 */
class FestivityPhotosField
{
    const SLUG = 'mdc-festejo-fotos';

    // O grupo de arquivos da inscrição, o mesmo nome que o `entity-gallery` do core usa.
    const GROUP = 'gallery';

    const MAX = 10;

    // As miniaturas que o `entity-gallery` mostra.
    const TRANSFORMATIONS = ['galleryThumb', 'galleryFull'];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Fotos do festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [self::class, 'unserialize'],
        ];
    }

    /** @return FileGroup[] a galeria e as miniaturas, privadas na inscrição */
    static function fileGroups(): array
    {
        $message = i::__('Envie fotos em JPG ou PNG.');
        $groups = [new FileGroup(self::GROUP, ['^image/(jpeg|png)$'], $message, false, self::MAX, true)];

        foreach (self::TRANSFORMATIONS as $transformation) {
            $groups[] = new FileGroup("img:{$transformation}", [], '', false, null, true);
        }

        return $groups;
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // Os ids das fotos da galeria da inscrição, na ordem de envio; sem foto, nulo.
    static function serialize(mixed $value, ?Registration $registration = null): ?string
    {
        $ids = $registration?->id ? self::photoIds($registration->id) : [];

        return $ids ? json_encode($ids) : null;
    }

    /** @return ?list<int> */
    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : null;
    }

    /** @return list<int> os ids das fotos da galeria da inscrição */
    static function photoIds(int $registrationId): array
    {
        return array_map('intval', App::i()->conn->fetchFirstColumn(
            'SELECT id FROM file WHERE object_type = :type AND object_id = :id AND grp = :group AND parent_id IS NULL ORDER BY id',
            ['type' => Registration::class, 'id' => $registrationId, 'group' => self::GROUP]
        ));
    }

    // Grava, em cada campo de fotos da inscrição, o retrato atual da galeria.
    static function refresh(Registration $registration): void
    {
        $conn = App::i()->conn;
        $ids = self::photoIds($registration->id);

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if ($field->fieldType !== self::SLUG) {
                continue;
            }

            $params = ['id' => $registration->id, 'key' => $field->fieldName];

            if (!$ids) {
                $conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', $params);
                continue;
            }

            $conn->executeStatement(
                "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
                 ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
                $params + ['value' => json_encode($ids)]
            );
        }
    }

    // A resposta não tem erro: ela vem da própria galeria.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        return null;
    }

    /**
     * @param list<int> $value
     * @param Registration|object|null $registration a inscrição ou a linha do lote da planilha, com o `id`
     * @return array<int, RegistrationFile> id => foto, na ordem da resposta, só da galeria da inscrição
     */
    static function photos(array $value, mixed $registration): array
    {
        $owner = is_object($registration) ? (int) ($registration->id ?? 0) : 0;
        $ids = $owner ? array_values(array_filter(array_map('intval', $value))) : [];
        $found = $ids ? App::i()->repo('RegistrationFile')->findBy(['id' => $ids, 'group' => self::GROUP, 'owner' => $owner]) : [];
        $byId = array_column(array_map(fn ($file) => [$file->id, $file], $found), 1, 0);

        return array_filter(array_replace(array_fill_keys($ids, null), $byId));
    }

    // As fotos para a planilha e o PDF: "legenda: endereço", separadas por " | ", como a galeria do agente.
    static function toCell(array $value, mixed $registration = null): string
    {
        $photos = self::photos($value, $registration);

        return implode(' | ', array_map(fn ($file) => ($file->description ?: $file->name) . ": {$file->url}", $photos));
    }

    // As miniaturas, para o parecer da comissão.
    static function toHtml(array $value, mixed $registration = null): string
    {
        return AgentMediaView::photosHtml(array_values(self::photos($value, $registration)));
    }

    // As fotos em texto, para o PDF.
    static function unserializeAsText(mixed $value, mixed $registration = null): string
    {
        return self::toCell((array) self::unserialize($value), $registration);
    }
}
