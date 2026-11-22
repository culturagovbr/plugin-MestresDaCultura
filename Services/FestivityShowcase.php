<?php

namespace MDC\Services;

use MapasCulturais\ApiQuery;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\i;

/**
 * Festejos em destaque na home: os publicados com o selo, os mais recentes primeiro, no formato do mdc-festivity-card.
 */
class FestivityShowcase
{
    // Quantos festejos a home mostra.
    const HIGHLIGHTS = 3;

    function __construct(private readonly FestivitySeal $seal = new FestivitySeal)
    {
    }

    /** @return list<array<string, mixed>> id, name, url, avatar, agenda, classification e details de cada festejo */
    function highlights(int $limit = self::HIGHLIGHTS): array
    {
        $app = App::i();
        $seal = $this->seal->configuredId();
        $ids = $seal ? array_map('intval', $app->conn->fetchFirstColumn(
            'SELECT e.id FROM event e JOIN seal_relation r ON r.object_id = e.id AND r.object_type = :type AND r.seal_id = :seal
              WHERE e.status = :enabled AND e.subsite_id IS NOT DISTINCT FROM CAST(:subsite AS integer)
              ORDER BY r.create_timestamp DESC, e.id DESC LIMIT :limit',
            ['type' => Event::class, 'seal' => $seal, 'enabled' => Event::STATUS_ENABLED, 'subsite' => (new FixedOpportunity)->subsiteId(), 'limit' => $limit]
        )) : [];

        if (!$ids) {
            return [];
        }

        $keys = [FestivityFields::TYPOLOGIES, FestivityFields::SEGMENT, FestivityFields::CITY, FestivityFields::UF, FestivityFields::SIZE, FestivityFields::FIRST_YEAR, FestivityFields::AGENDA_SUMMARY];
        $found = array_column((new ApiQuery(Event::class, ['@select' => implode(',', ['id', 'name', 'files.avatar', ...$keys]), 'id' => 'IN(' . implode(',', $ids) . ')']))->find(), null, 'id');

        return array_values(array_map(self::card(...), array_filter(array_map(fn ($id) => $found[$id] ?? null, $ids))));
    }

    private static function card(array $event): array
    {
        $typology = ((array) ($event[FestivityFields::TYPOLOGIES] ?? []))[0] ?? $event[FestivityFields::SEGMENT] ?? '';
        $place = implode(', ', array_filter([$event[FestivityFields::CITY] ?? null, $event[FestivityFields::UF] ?? null]));
        $size = $event[FestivityFields::SIZE] ?? '';
        $year = $event[FestivityFields::FIRST_YEAR] ?? '';
        $avatar = $event['files']['avatar'] ?? null;

        return [
            'id' => (int) $event['id'],
            'name' => (string) $event['name'],
            'url' => App::i()->createUrl('event', 'single', [$event['id']]),
            'avatar' => is_object($avatar) ? ($avatar->transformations['avatarBig']->url ?? $avatar->url) : null,
            // Só a data do primeiro período.
            'agenda' => explode(', ', (string) ($event[FestivityFields::AGENDA_SUMMARY] ?? ''))[0],
            'classification' => implode(' · ', array_filter([$typology, $place])),
            'details' => implode(' · ', array_filter([
                $size ? sprintf(i::__('Porte %s'), mb_strtolower((string) $size)) : '',
                $year ? sprintf(i::__('desde %s'), $year) : '',
            ])),
        ];
    }
}
