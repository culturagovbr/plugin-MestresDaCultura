<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventFile;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;
use MapasCulturais\Utils;

/**
 * Os anexos da inscrição de festejo que vão ao evento na aprovação. Só vai o anexo marcado na oportunidade, e só para
 * um grupo do evento da lista fechada.
 */
final class FestivityFiles
{
    // Na oportunidade, os anexos marcados: grupo do anexo (`rfc_N`) => grupo do evento.
    const MARK = 'mdcEventFiles';

    // O grupo da foto do evento.
    const PHOTO_GROUP = 'avatar';

    // Os grupos do evento que recebem anexo da inscrição, com o nome base do arquivo copiado.
    const GROUPS = [
        FestivityFields::LAW_FILE => 'lei-do-festejo',
        self::PHOTO_GROUP => 'foto-do-festejo',
        'downloads' => 'portfolio-do-festejo',
    ];

    // Quantos anexos vão a um grupo do evento que não é único.
    const MAX_PER_GROUP = 3;

    // O nome base das fotos do festejo copiadas para a galeria do evento, seguido do id da foto.
    const PHOTOS_BASE = 'galeria-do-festejo';

    // O maior lado da imagem regravada, em pixels.
    const PHOTO_MAX_SIZE = 2000;

    // O maior lado e a maior área, em pixels, da imagem que é lida para regravar.
    const PHOTO_READ_MAX_SIDE = 12000;
    const PHOTO_READ_MAX_AREA = 50_000_000;

    // No evento, a origem de cada cópia: id do arquivo do evento => {rfc: anexo, file: id do arquivo, group: grupo}.
    const COPIES = 'mdcFestejoArquivos';

    // A extensão do arquivo copiado, pelo tipo.
    const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** @return array<string, array> o metadado privado da oportunidade */
    static function opportunityMetadata(): array
    {
        return [self::MARK => ['label' => i::__('Anexos que vão ao evento do festejo'), 'type' => 'json', 'private' => true]];
    }

    /** @return array<string, array> o metadado privado do evento */
    static function eventMetadata(): array
    {
        return [self::COPIES => ['label' => i::__('Origem dos arquivos do festejo'), 'type' => 'json', 'private' => true]];
    }

    /**
     * Põe no evento publicado os anexos marcados e as fotos da versão aprovada: mantém a cópia da mesma origem, troca
     * a de origem nova, tira a do anexo sem arquivo e a da foto que saiu, e deixa as cópias públicas. Sem a lista de
     * fotos, as cópias das fotos ficam como estão; cópia que não é de anexo nem de foto fica sempre.
     *
     * @param array<string, array{id: int, name: string}> $files os anexos da versão, por grupo do anexo
     * @param ?list<array{id: int, name: string}> $photos as fotos da versão
     */
    function publish(Registration $registration, Event $event, array $files, ?array $photos = null): void
    {
        $marked = self::marked($registration->opportunity);
        $copies = $this->copiesOf($event);
        $unmarked = array_filter($copies, fn ($copy) => str_starts_with($copy['rfc'], 'rfc_') && !isset($marked[$copy['rfc']]));
        $this->remove($event, array_keys($unmarked));
        $copies = array_diff_key($copies, $unmarked);
        $this->setPrivacy($event, array_keys($copies), private: false);

        $failure = null;

        foreach ($marked as $attachment => $group) {
            $source = (int) ($files[$attachment]['id'] ?? 0);
            $current = array_filter($copies, fn ($copy) => $copy['rfc'] === $attachment);
            $same = array_values(array_map(fn ($copy) => [$copy['file'], $copy['group'] ?? null], $current)) === [[$source, $group]];

            if (!$current && !$source || $source && $same) {
                continue;
            }

            try {
                // A cópia da mesma origem fica; a nova tem a origem gravada logo depois de criada.
                $keep = $source ? array_key_first(array_filter($current, fn ($copy) => $copy['file'] === $source && ($copy['group'] ?? null) === $group)) : null;

                if ($source && $keep === null) {
                    $keep = $this->copyFrom($registration, $event, $attachment, $group, $this->nameOf($marked, $attachment), $source)->id;
                    $copies[$keep] = ['rfc' => $attachment, 'file' => $source, 'group' => $group];
                    $this->store($event, $copies);
                }

                $stale = array_diff_key($current, $keep === null ? [] : [$keep => true]);
                $this->remove($event, array_keys($stale));
                $copies = array_diff_key($copies, $stale);

                if (self::isUnique($group)) {
                    $this->clearGroup($event, $group, except: $keep);
                }
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }

        if ($photos !== null) {
            $failure ??= $this->publishPhotos($registration, $event, $photos, $copies);
        }

        $this->store($event, $copies);

        try {
            $this->setPrivacy($event, array_keys($copies), private: false);
        } catch (\Throwable $error) {
            $failure ??= $error;
        }

        if ($failure) {
            throw $failure;
        }
    }

    /**
     * Uma cópia por foto, na galeria do evento: tira a da foto que saiu e copia a que falta; devolve o primeiro erro.
     *
     * @param list<array{id: int}> $photos
     * @param array<int, array{rfc: string, file: int, group?: string}> $copies as cópias do evento, atualizadas aqui
     */
    private function publishPhotos(Registration $registration, Event $event, array $photos, array &$copies): ?\Throwable
    {
        $group = FestivityPhotosField::GROUP;
        $sources = array_map(fn ($photo) => (int) ($photo['id'] ?? 0), $photos);
        $current = array_filter($copies, fn ($copy) => $copy['rfc'] === $group);
        $stale = array_filter($current, fn ($copy) => !in_array($copy['file'], $sources, true));
        $failure = null;

        try {
            $this->remove($event, array_keys($stale));
            $copies = array_diff_key($copies, $stale);
        } catch (\Throwable $error) {
            $failure = $error;
        }

        $copied = array_column(array_diff_key($current, $stale), 'file');

        foreach ($sources as $source) {
            if (!$source || in_array($source, $copied, true)) {
                continue;
            }

            try {
                $copy = $this->copyFrom($registration, $event, $group, $group, self::PHOTOS_BASE . "-{$source}", $source);
                $copies[$copy->id] = ['rfc' => $group, 'file' => $source, 'group' => $group];
                $this->store($event, $copies);
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }

        return $failure;
    }

    // As cópias do evento fora do ar ficam privadas.
    function hide(Event $event): void
    {
        $this->setPrivacy($event, array_keys($this->copiesOf($event)), private: true);
    }

    /** @return array<int, array{rfc: string, file: int, group?: string}> a origem das cópias que existem no evento */
    private function copiesOf(Event $event): array
    {
        $conn = App::i()->conn;
        $stored = (array) json_decode((string) $conn->fetchOne(
            'SELECT value FROM event_meta WHERE object_id = :id AND key = :key',
            ['id' => $event->id, 'key' => self::COPIES]
        ), true);
        $existing = array_map('intval', $conn->fetchFirstColumn(
            'SELECT id FROM file WHERE object_type = :type AND object_id = :id',
            ['type' => Event::class, 'id' => $event->id]
        ));

        return array_intersect_key($stored, array_flip($existing));
    }

    // Copia o arquivo do anexo da inscrição para o grupo do evento, por um temporário, com o nome dado e o título do
    // anexo (na foto, a legenda dela); a imagem é regravada.
    private function copyFrom(Registration $registration, Event $event, string $attachment, string $group, string $base, int $source): EventFile
    {
        $original = App::i()->repo('RegistrationFile')->find($source);

        if ($original?->owner?->id !== $registration->id || !in_array($original->group, [$attachment, ApprovedUpdateCopy::keptGroup($attachment)], true)) {
            throw new \RuntimeException(sprintf('o arquivo %d não é do anexo %s da inscrição', $source, $attachment));
        }

        $temporary = tempnam(sys_get_temp_dir(), 'mdc-festejo-');

        try {
            if ($temporary === false || !is_file($original->path) || !copy($original->path, $temporary)) {
                throw new \RuntimeException(sprintf('o arquivo %d não foi lido', $source));
            }

            $type = Utils::getMimeType($temporary);
            $extension = self::EXTENSIONS[$type] ?? throw new \RuntimeException(sprintf('o arquivo %d tem tipo recusado: %s', $source, $type));

            if (str_starts_with($type, 'image/')) {
                $this->rewritePhoto($temporary, $extension);
            }

            $name = "{$base}.{$extension}";
            $file = new EventFile(['name' => $name, 'type' => $type, 'tmp_name' => $temporary, 'error' => UPLOAD_ERR_OK, 'size' => filesize($temporary)]);

            if (App::i()->getRegisteredFileGroup('event', $group)?->getError($file) !== '') {
                throw new \RuntimeException(sprintf('o arquivo %d tem tipo recusado no grupo %s: %s', $source, $group, $type));
            }

            $file->owner = $event;
            $file->group = $group;
            $file->description = $attachment === FestivityPhotosField::GROUP ? (string) $original->description : $this->titleOf($registration, $attachment);
            $file->save(true);

            return $file;
        } finally {
            if ($temporary !== false && file_exists($temporary)) {
                unlink($temporary);
            }
        }
    }

    // Regrava a imagem de pé, em sRGB com o perfil de cor, sem os metadados da câmera e com o maior lado no limite; a
    // leitura usa o decodificador do tipo conferido e recusa imagem grande demais.
    private function rewritePhoto(string $path, string $format): void
    {
        $image = new \Imagick;

        try {
            $image->pingImage("{$format}:{$path}");
            [$width, $height] = [$image->getImageWidth(), $image->getImageHeight()];

            if (max($width, $height) > self::PHOTO_READ_MAX_SIDE || $width * $height > self::PHOTO_READ_MAX_AREA) {
                throw new \RuntimeException(sprintf('a imagem tem %dx%d pixels', $width, $height));
            }

            $image->clear();
            $image->readImage("{$format}:{$path}");
            $image->setFirstIterator();
            $icc = $image->getImageProfiles('icc', true)['icc'] ?? null;

            if ($image->getImageColorspace() === \Imagick::COLORSPACE_CMYK) {
                $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
                $icc = null;
            }

            $image->autoOrient();
            $image->stripImage();

            if ($icc) {
                $image->profileImage('icc', $icc);
            }

            if (max($image->getImageWidth(), $image->getImageHeight()) > self::PHOTO_MAX_SIZE) {
                $image->thumbnailImage(self::PHOTO_MAX_SIZE, self::PHOTO_MAX_SIZE, true);
            }

            $image->writeImage("{$format}:{$path}");
        } finally {
            $image->clear();
        }
    }

    // O nome base da cópia: o do grupo e, no grupo que não é único, a posição do anexo na marca; o número só nomeia.
    private function nameOf(array $marked, string $attachment): string
    {
        $group = $marked[$attachment];

        if (self::isUnique($group)) {
            return self::GROUPS[$group];
        }

        $position = array_search($attachment, array_keys(array_filter($marked, fn ($to) => $to === $group)), true);

        return self::GROUPS[$group] . '-' . ($position + 1);
    }

    // O título do anexo da oportunidade.
    private function titleOf(Registration $registration, string $attachment): string
    {
        foreach ($registration->opportunity->registrationFileConfigurations as $configuration) {
            if ($configuration->fileGroupName === $attachment) {
                return (string) $configuration->title;
            }
        }

        return '';
    }

    // O grupo do evento guarda um arquivo só.
    private static function isUnique(string $group): bool
    {
        return (bool) App::i()->getRegisteredFileGroup('event', $group)?->unique;
    }

    // Apaga os arquivos do grupo no evento, menos o dado.
    private function clearGroup(Event $event, string $group, ?int $except = null): void
    {
        foreach (App::i()->repo('EventFile')->findBy(['owner' => $event, 'group' => $group]) as $file) {
            if ($file->id !== $except) {
                $file->delete(true);
            }
        }
    }

    /** @param int[] $ids */
    private function remove(Event $event, array $ids): void
    {
        foreach ($ids ? App::i()->repo('EventFile')->findBy(['owner' => $event, 'id' => $ids]) : [] as $file) {
            $file->delete(true);
        }
    }

    /** @param array<int, array{rfc: string, file: int, group?: string}> $copies */
    private function store(Event $event, array $copies): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO event_meta (id, object_id, key, value) VALUES (nextval('event_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $event->id, 'key' => self::COPIES, 'value' => json_encode((object) $copies)]
        );
    }

    /** @param int[] $ids */
    private function setPrivacy(Event $event, array $ids, bool $private): void
    {
        if (!$ids) {
            return;
        }

        foreach (App::i()->repo('EventFile')->findBy(['owner' => $event, 'id' => $ids]) as $file) {
            $private ? $file->makePrivate() : $file->makePublic();
        }
    }

    /** @return array<string, string> a marca gravada na oportunidade, já conferida */
    static function marked(Opportunity $opportunity): array
    {
        $stored = App::i()->conn->fetchOne(
            'SELECT value FROM opportunity_meta WHERE object_id = :id AND key = :key',
            ['id' => $opportunity->id, 'key' => self::MARK]
        );

        return self::valid($opportunity, (array) json_decode((string) $stored, true));
    }

    /**
     * @param array<mixed, mixed> $mark
     * @return array<string, string> a marca só com anexos da oportunidade e grupos da lista, no limite de cada grupo
     */
    static function valid(Opportunity $opportunity, array $mark): array
    {
        $attachments = array_map(fn ($file) => $file->fileGroupName, $opportunity->registrationFileConfigurations);

        $valid = array_filter(
            $mark,
            fn ($group, $attachment) => in_array($attachment, $attachments, true) && is_string($group) && isset(self::GROUPS[$group]),
            ARRAY_FILTER_USE_BOTH
        );
        $count = [];

        return array_filter($valid, function ($group) use (&$count) {
            $count[$group] = ($count[$group] ?? 0) + 1;

            return $count[$group] <= (self::isUnique($group) ? 1 : self::MAX_PER_GROUP);
        });
    }
}
