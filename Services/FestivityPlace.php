<?php

namespace MDC\Services;

use MDC\Plugin;
use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\Space;
use MapasCulturais\i;

/**
 * O local do festejo é um Espaço do core, que cada ocorrência da agenda pede. No subsite dos Mestres, os espaços
 * seguem sem busca, painel nem página própria; quem tem conta grava só o próprio local, pelas rotas do formulário.
 */
class FestivityPlace
{
    // O tipo do local; o padrão é "Outros (informar qual)", dos tipos do SNIIC (plugin SNIICDataStandard).
    const CONFIG_KEY = 'mdc.festivityPlaceType';

    const TYPE = 2040;

    // O "Outros (informar qual)" do SNIIC pede o nome do tipo, neste campo; ele só existe com o SNIIC.
    const OTHER_TYPE_FIELD = 'informarQualOutroTipoDeEspaco';

    // [método, ação] de espaço que ficam abertos. A exclusão é a de "Meus locais", barrada com festejo no local.
    const WRITES = [['POST', 'index'], ['PATCH', 'single'], ['PUT', 'single'], ['DELETE', 'single']];

    /** @var array<int, int> os locais de períodos apagados, para conferir na gravação do festejo que vem em seguida */
    private static array $released = [];

    /** Ligado enquanto syncStatus grava a situação do local. */
    static bool $syncing = false;

    static function type(): int
    {
        return (int) (App::i()->config[self::CONFIG_KEY] ?? self::TYPE);
    }

    // O tipo do espaço e, no tipo "Outros" do SNIIC, o nome dele.
    static function fillType(Space $space): void
    {
        $space->type = self::type();

        if (App::i()->getRegisteredMetadataByMetakey(self::OTHER_TYPE_FIELD, Space::class)) {
            $space->{self::OTHER_TYPE_FIELD} = self::otherTypeName();
        }
    }

    static function otherTypeName(): string
    {
        return i::__('Local de festejo popular');
    }

    static function isWrite(string $method, string $action): bool
    {
        return in_array([strtoupper($method), $action], self::WRITES, true);
    }

    /**
     * O local que o festejo pode usar e que o plugin pode publicar ou despublicar: do subsite dos Mestres e do dono do
     * festejo, conferido pelos ids, mesmo com o controle de acesso desligado.
     */
    static function isOwnPlace(Event $event, Space $space): bool
    {
        return self::isOwnPlaceOf($event->owner, $space);
    }

    // Diz se o local é do subsite dos Mestres e do agente dado.
    static function isOwnPlaceOf(?Agent $owner, Space $space): bool
    {
        return Plugin::isFestivityPlace($space) && $owner !== null && $space->owner?->id === $owner->id;
    }

    /**
     * A UF, a cidade, a região e o resumo da agenda vêm do primeiro período, pela data. Roda antes de salvar o
     * festejo e ao mudar o endereço de um local.
     */
    static function copyFirstPlace(Event $event): void
    {
        if (!$event->id) {
            return;
        }

        $first = App::i()->em->createQuery('SELECT o FROM ' . EventOccurrence::class . ' o WHERE o.event = :event AND o.status > 0 ORDER BY o.startsOn ASC, o.id ASC')
            ->setParameter('event', $event)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        $uf = (string) $first?->space?->En_Estado;
        $values = [
            FestivityFields::UF => $uf,
            FestivityFields::CITY => (string) $first?->space?->En_Municipio,
            FestivityFields::REGION => FestivityFields::region($uf),
            // Para os cartões da busca: o texto do período, ou a data dele.
            FestivityFields::AGENDA_SUMMARY => $first ? ((string) $first->description ?: $first->startsOn?->format('d/m/Y') ?? '') : '',
        ];

        foreach ($values as $key => $value) {
            if ((string) $event->$key !== $value) {
                $event->$key = $value;
            }
        }
    }

    /** @return list<Event> os eventos com algum período no local; com `$status`, só os nessa situação */
    static function eventsAt(int $spaceId, ?int $status = null): array
    {
        // Só os períodos valendo; o pendente não conta.
        $dql = 'SELECT e FROM ' . Event::class . ' e WHERE e.id IN (SELECT IDENTITY(o.event) FROM ' . EventOccurrence::class . ' o WHERE IDENTITY(o.space) = :space AND o.status > 0)';
        $query = App::i()->em->createQuery($dql . ($status === null ? '' : ' AND e.status = :status'))->setParameter('space', $spaceId);

        return $status === null ? $query->getResult() : $query->setParameter('status', $status)->getResult();
    }

    /** O único período valendo de um festejo publicado. */
    static function isLastOfPublished(EventOccurrence $occurrence): bool
    {
        if ((int) $occurrence->event->status !== Event::STATUS_ENABLED || $occurrence->status <= 0) {
            return false;
        }

        return (int) App::i()->conn->fetchOne('SELECT count(*) FROM event_occurrence WHERE event_id = :event AND status > 0', ['event' => $occurrence->event->id]) <= 1;
    }

    /** Guarda o local do período apagado para a próxima gravação do festejo. */
    static function release(EventOccurrence $occurrence): void
    {
        if ($occurrence->status > 0 && ($id = $occurrence->space?->id)) {
            self::$released[$id] = $id;
        }
    }

    static function forgetReleased(): void
    {
        self::$released = [];
    }

    /**
     * Antes de o festejo ser apagado de vez (destroy): os locais dele ficam como se ele já não existisse.
     */
    static function syncWithout(Event $event): void
    {
        self::syncSpaces($event, self::spacesOf($event), $event->id);
    }

    /**
     * O local segue o festejo: publicado se algum festejo publicado tem período nele, em rascunho se não. Na lixeira
     * ou arquivado, fica como está.
     */
    static function syncStatus(Event $event): void
    {
        $ids = array_unique(array_merge(self::spacesOf($event), array_values(self::$released)));
        self::$released = [];
        self::syncSpaces($event, $ids);
    }

    /** @return list<int> os locais com período valendo no festejo; o pendente não conta */
    private static function spacesOf(Event $event): array
    {
        $ids = App::i()->em->createQuery('SELECT DISTINCT IDENTITY(o.space) AS id FROM ' . EventOccurrence::class . ' o WHERE o.event = :event AND o.status > 0')
            ->setParameter('event', $event)
            ->getScalarResult();

        return array_map('intval', array_column($ids, 'id'));
    }

    /**
     * Só o local do festejo (isOwnPlace), e ele segue só os festejos publicados que têm período nele.
     *
     * @param list<int> $ids
     */
    private static function syncSpaces(Event $festivity, array $ids, ?int $without = null): void
    {
        $app = App::i();

        foreach ($ids as $id) {
            $space = $app->repo('Space')->find($id);

            if (!$space || $space->status < Space::STATUS_DRAFT || !self::isOwnPlace($festivity, $space)) {
                continue;
            }

            $published = array_filter(self::eventsAt($id, Event::STATUS_ENABLED), fn (Event $event) => $event->id !== $without && Plugin::isFestivity($event));
            $status = $published ? Space::STATUS_ENABLED : Space::STATUS_DRAFT;

            if ($space->status !== $status) {
                $app->disableAccessControl();
                self::$syncing = true;

                try {
                    $space->setStatus($status);
                    $space->save(true);
                } finally {
                    self::$syncing = false;
                    $app->enableAccessControl();
                }
            }
        }
    }

    /**
     * "Meus locais" (Controller::GET_places): os locais de quem tem a conta no subsite atual, fora da lixeira, com o
     * endereço e os festejos fora da lixeira que têm período em cada um (os que impedem a exclusão).
     *
     * @return list<array{id: int, name: string, status: int, address: string, city: string, uf: string, cep: string, festivities: list<array{id: int, name: string, status: int}>}>
     */
    static function ofUser(\MapasCulturais\Entities\User $user): array
    {
        $app = App::i();
        $subsite = $app->getCurrentSubsiteId();
        $spaces = $app->em->createQuery('SELECT s FROM ' . Space::class . ' s JOIN s.owner a WHERE a.user = :user AND s.status >= :draft AND s._subsiteId ' . ($subsite ? '= :subsite' : 'IS NULL') . ' ORDER BY s.name ASC')
            ->setParameters(['user' => $user, 'draft' => Space::STATUS_DRAFT] + ($subsite ? ['subsite' => $subsite] : []))
            ->getResult();

        $festivities = [];
        if ($spaces) {
            $rows = $app->em->createQuery('SELECT DISTINCT IDENTITY(o.space) AS space, e.id, e.name, e.status FROM ' . EventOccurrence::class . ' o JOIN o.event e WHERE o.space IN (:spaces) AND o.status > 0 AND e.status >= 0 ORDER BY e.name ASC')
                ->setParameter('spaces', $spaces)
                ->getArrayResult();

            $registrations = FestivityPublication::registrationsOf(array_column($rows, 'id'));

            foreach ($rows as $row) {
                $festivities[(int) $row['space']][] = ['id' => (int) $row['id'], 'name' => $row['name'], 'status' => (int) $row['status'], 'registration' => $registrations[(int) $row['id']] ?? null];
            }
        }

        return array_map(fn (Space $space) => [
            'id' => $space->id,
            'name' => (string) $space->name,
            'status' => $space->status,
            'address' => implode(', ', array_filter([(string) $space->En_Nome_Logradouro, (string) $space->En_Num, (string) $space->En_Bairro])),
            'city' => (string) $space->En_Municipio,
            'uf' => (string) $space->En_Estado,
            'cep' => (string) $space->En_CEP,
            'festivities' => $festivities[$space->id] ?? [],
        ], $spaces);
    }
}

