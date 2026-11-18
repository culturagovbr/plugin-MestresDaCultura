<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\i;

/**
 * Os anexos da inscrição de festejo que vão ao evento na aprovação. Só vai o anexo marcado na oportunidade, e só para
 * um grupo do evento da lista fechada.
 */
final class FestivityFiles
{
    // Na oportunidade, os anexos marcados: grupo do anexo (`rfc_N`) => grupo do evento.
    const MARK = 'mdcEventFiles';

    // Os grupos do evento que recebem anexo da inscrição, com o nome base do arquivo copiado.
    const GROUPS = [FestivityFields::LAW_FILE => 'lei-do-festejo'];

    /** @return array<string, array> o metadado privado da oportunidade */
    static function opportunityMetadata(): array
    {
        return [self::MARK => ['label' => i::__('Anexos que vão ao evento do festejo'), 'type' => 'json', 'private' => true]];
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
     * @return array<string, string> a marca sem os anexos de fora da oportunidade e os grupos de fora da lista
     */
    static function valid(Opportunity $opportunity, array $mark): array
    {
        $attachments = array_map(fn ($file) => $file->fileGroupName, $opportunity->registrationFileConfigurations);

        return array_filter(
            $mark,
            fn ($group, $attachment) => in_array($attachment, $attachments, true) && is_string($group) && isset(self::GROUPS[$group]),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
