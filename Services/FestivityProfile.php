<?php

namespace MDC\Services;

use MapasCulturais\ApiQuery;
use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MDC\Plugin;

/**
 * A página pública do festejo, sobre a página de evento do core: o que o cadastro do programa guarda no festejo, só o
 * que é público. Do contato, o e-mail e o telefone do próprio festejo.
 */
class FestivityProfile
{
    /** O nome completo do agente ficou vazio, e ele é dono de festejo publicado. */
    static function losesResponsibleName(Agent $agent): bool
    {
        if (!$agent->id || trim((string) $agent->getMetadata('nomeCompleto')) !== '') {
            return false;
        }

        $published = App::i()->repo('Event')->findBy(['owner' => $agent, 'status' => Event::STATUS_ENABLED]);

        return (bool) array_filter($published, fn (Event $event) => Plugin::isFestivity($event));
    }

    function __construct(private FestivitySeal $festivitySeal, private ProgramSeal $programSeal)
    {
    }

    function of(Event $event): ?array
    {
        if (!$event->id) {
            return null;
        }

        $definitions = FestivityFields::definitions();
        $relation = $this->festivitySeal->relationOf($event);
        $since = $event->{FestivityFields::FIRST_PUBLISHED};
        $law = $event->{FestivityFields::LAW} === 'Sim';

        return [
            'segment' => (string) $event->{FestivityFields::SEGMENT},
            'typologies' => $this->withOther((array) $event->{FestivityFields::TYPOLOGIES}, $event->{FestivityFields::OTHER_TYPOLOGY}),
            'subtypologies' => $this->subtypologies((array) $event->{FestivityFields::SUBTYPOLOGIES}),
            'size' => $definitions[FestivityFields::SIZE]['options'][$event->{FestivityFields::SIZE}] ?? '',
            'firstYear' => $event->{FestivityFields::FIRST_YEAR},
            'editions' => $event->{FestivityFields::EDITIONS},
            'usualPeriod' => (string) $event->{FestivityFields::USUAL_PERIOD},
            'venue' => (string) $event->{FestivityFields::VENUE},
            'territory' => (string) ($definitions[FestivityFields::TERRITORY]['options'][$event->{FestivityFields::TERRITORY}] ?? $event->{FestivityFields::TERRITORY}),
            'place' => implode(', ', array_filter([$event->{FestivityFields::CITY}, $event->{FestivityFields::UF}])),
            'region' => (string) $event->{FestivityFields::REGION},
            'certificateUrl' => $relation && $event->status === Event::STATUS_ENABLED ? App::i()->createUrl('seal', 'sealRelation', [$relation->id]) : null,
            'inCalendarSince' => $since ? date('d/m/Y', strtotime($since)) : null,
            'masters' => $this->masters($event),
            'economy' => $this->economy((array) $event->{FestivityFields::ECONOMY}),
            'economyOther' => (string) $event->{FestivityFields::OTHER_ECONOMY},
            'accessibility' => $this->withOther((array) $event->{FestivityFields::ACCESSIBILITY}, $event->{FestivityFields::OTHER_ACCESSIBILITY}),
            'shelter' => $this->withOther((array) $event->{FestivityFields::SHELTER}, $event->{FestivityFields::OTHER_SHELTER}),
            'culturePoint' => $event->{FestivityFields::CULTURE_POINT} === 'Sim' ? (string) $event->{FestivityFields::CULTURE_POINT_NAME} : '',
            'producer' => (string) $event->{FestivityFields::PRODUCER},
            'institution' => (string) $event->{FestivityFields::INSTITUTION},
            'institutionIsPoint' => $event->{FestivityFields::INSTITUTION_IS_POINT} === 'Sim',
            'email' => (string) $event->{FestivityFields::PUBLIC_EMAIL},
            'phone' => (string) $event->{FestivityFields::PUBLIC_PHONE},
            'law' => $law,
            'lawUrl' => $law ? $event->getFile(FestivityFields::LAW_FILE)?->url : null,
            'funding' => $this->funding($event),
        ];
    }

    /**
     * Dados do certificado do festejo no ar e com o selo: nome, ID, local, a emissão do selo e a página dele. Nada do
     * responsável.
     */
    function certificateOf(Event $event): ?array
    {
        $relation = $event->status === Event::STATUS_ENABLED ? $this->festivitySeal->relationOf($event) : null;

        if (!$relation) {
            return null;
        }

        return [
            'variant' => 'festivity',
            'name' => (string) $event->name,
            'networkId' => (string) $event->id,
            'city' => implode(', ', array_filter([$event->{FestivityFields::CITY}, $event->{FestivityFields::UF}])),
            'issuedAt' => $relation->createTimestamp->format('d/m/Y'),
            'profileUrl' => $event->singleUrl,
        ];
    }

    /** @return array<string, list<string>> tipologia => subtipologias, de "Tipologia › Subtipologia" */
    private function subtypologies(array $values): array
    {
        $groups = [];

        foreach ($values as $value) {
            [$typology, $name] = array_pad(explode(' › ', (string) $value, 2), 2, '');

            if ($name !== '') {
                $groups[$typology][] = $name;
            }
        }

        return $groups;
    }

    /** @return list<string> */
    private function withOther(array $items, ?string $other): array
    {
        return array_values(array_filter([...$items, trim((string) $other)]));
    }

    /**
     * As que o realizador marcou e as que escolheram o festejo no cadastro delas (FestivityField), só quem ainda tem
     * o selo do programa.
     *
     * @return list<array{id: int, name: string, city: string, avatar: ?string, url: string}>
     */
    private function masters(Event $event): array
    {
        $ids = $this->programSeal->givenAmong([...FestivityFields::masters($event), ...FestivityField::mastersWhoChose($event, $this->programSeal)]);

        if (!$ids) {
            return [];
        }

        // Busca todas de uma vez, pela API do core.
        $app = App::i();
        $select = implode(',', ['id', 'name', MasterPublicData::KNOWN_AS, MasterPublicData::CITY, 'files.avatar']);
        $found = array_column((new ApiQuery(Agent::class, ['@select' => $select, 'id' => 'IN(' . implode(',', $ids) . ')']))->find(), null, 'id');
        $masters = [];

        foreach ($ids as $id) {
            if (!$agent = $found[$id] ?? null) {
                continue;
            }

            // A miniatura, das transformações da foto.
            $avatar = $agent['files']['avatar'] ?? null;
            $small = is_object($avatar) ? ($avatar->transformations['avatarSmall'] ?? null) : null;

            $masters[] = [
                'id' => $id,
                'name' => (string) (($agent[MasterPublicData::KNOWN_AS] ?? '') ?: $agent['name']),
                'city' => (string) ($agent[MasterPublicData::CITY] ?? ''),
                'avatar' => $small->url ?? null,
                'url' => $app->createUrl('agent', 'single', [$id]),
            ];
        }

        return $masters;
    }

    /** @return list<array{segment: string, items: list<string>}> "Música: DJ" agrupado por segmento */
    private function economy(array $values): array
    {
        $groups = [];

        foreach ($values as $value) {
            [$segment, $occupation] = array_pad(explode(': ', $value, 2), 2, '');
            $groups[$segment][] = $occupation;
        }

        return array_map(fn ($segment) => ['segment' => $segment, 'items' => $groups[$segment]], array_keys($groups));
    }

    /** @return list<array{label: string, years: string}> as fontes com "Sim" */
    private function funding(Event $event): array
    {
        $funding = [];

        foreach (FestivityFields::fundingSources() as $key => $label) {
            if ($event->$key === 'Sim') {
                $funding[] = ['label' => $label, 'years' => (string) $event->{"{$key}Anos"}];
            }
        }

        return $funding;
    }
}
