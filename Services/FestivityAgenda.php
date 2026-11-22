<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\Space;
use MapasCulturais\i;

/**
 * A agenda da versão aprovada no evento do festejo: os locais novos viram espaços do dono e cada período vira uma
 * ocorrência.
 */
final class FestivityAgenda
{
    // No evento, os locais criados pela agenda: marca do endereço => id do espaço.
    const PLACES = 'mdcFestejoLocais';

    // O que identifica um período: o local e estas chaves da regra.
    const PERIOD_KEYS = ['startsOn', 'until', 'startsAt', 'duration', 'frequency'];

    /** @return array<string, array> o metadado privado do evento */
    static function eventMetadata(): array
    {
        return [self::PLACES => ['label' => i::__('Locais criados pela agenda do festejo'), 'type' => 'json', 'private' => true]];
    }

    /**
     * Deixa os períodos do evento iguais aos da resposta: mantém os iguais, cria os que faltam e apaga os que saíram.
     * Sem agenda na versão, nada muda.
     *
     * @param array<string, mixed> $answers as respostas da versão aprovada
     */
    function publish(Registration $registration, Event $event, array $answers): void
    {
        $agenda = $this->agendaOf($registration, $answers);

        if (!$agenda) {
            return;
        }

        $spaces = $this->spaces($registration, $event, $agenda);
        $current = $this->currentPeriods($event);

        foreach ($agenda['periodos'] as $period) {
            $space = $spaces[$period['local'] ?? ''] ?? throw new \RuntimeException('um período da agenda está sem local');
            $rule = FestivityAgendaField::rule($period);
            $key = self::periodKey($space->id, $rule);

            if (!empty($current[$key])) {
                array_pop($current[$key]);
                continue;
            }

            $occurrence = new EventOccurrence;
            $occurrence->event = $event;
            $occurrence->space = $space;
            $occurrence->rule = $rule;
            $occurrence->description = $rule['description'];
            $occurrence->save(true);
        }

        foreach (array_merge(...array_values($current)) as $id) {
            App::i()->repo('EventOccurrence')->find($id)?->delete(true);
        }
    }

    /** @return ?array{locais: list<array>, periodos: list<array>} a resposta da agenda, com período */
    private function agendaOf(Registration $registration, array $answers): ?array
    {
        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            $agenda = $field->fieldType === FestivityAgendaField::SLUG ? ($answers[$field->fieldName] ?? null) : null;

            if (!empty($agenda['periodos'])) {
                return $agenda;
            }
        }

        return null;
    }

    /** @return array<string, Space> o espaço de cada local usado por um período, pela chave */
    private function spaces(Registration $registration, Event $event, array $agenda): array
    {
        $used = array_column($agenda['periodos'], 'local');
        $created = $this->createdPlaces($event);
        $spaces = [];

        foreach ($agenda['locais'] as $place) {
            if (!in_array($place['chave'], $used, true)) {
                continue;
            }

            if (isset($place['id'])) {
                $spaces[$place['chave']] = $this->usable($event, (int) $place['id'])
                    ?? throw new \RuntimeException(sprintf('o local %d não existe mais ou não é do dono do festejo', $place['id']));
                continue;
            }

            $address = self::addressKey($place);
            $space = isset($created[$address]) ? $this->usable($event, $created[$address]) : null;

            if (!$space) {
                $space = $this->createSpace($registration, $event, $place);
                $created[$address] = $space->id;
                $this->storeCreated($event, $created);
            }

            $spaces[$place['chave']] = $space;
        }

        return $spaces;
    }

    // O espaço fora da lixeira, do subsite dos Mestres e do dono do festejo.
    private function usable(Event $event, int $id): ?Space
    {
        $space = App::i()->repo('Space')->find($id);

        return $space && $space->status >= Space::STATUS_DRAFT && FestivityPlace::isOwnPlace($event, $space) ? $space : null;
    }

    // O local nasce em rascunho; a gravação do festejo publicado o põe no ar.
    private function createSpace(Registration $registration, Event $event, array $place): Space
    {
        $space = new Space;
        $space->owner = $event->owner;
        $space->name = $place['nome'];
        $space->status = Space::STATUS_DRAFT;
        FestivityPlace::fillType($space);
        $space->En_CEP = self::cep($place);
        $space->En_Nome_Logradouro = (string) $place['logradouro'];
        $space->En_Num = (string) $place['numero'];
        $space->En_Complemento = (string) $place['complemento'];
        $space->En_Bairro = (string) $place['bairro'];
        $space->En_Municipio = $place['cidade'];
        $space->En_Estado = $place['uf'];
        $space->endereco = self::address($place);

        if (isset($place['lat'], $place['lng'])) {
            $space->location = ['longitude' => $place['lng'], 'latitude' => $place['lat']];
        }

        $space->save(true);
        $space->setSubsite($registration->opportunity->subsite);
        $space->save(true);

        return $space;
    }

    // O endereço em uma linha, no formato do core.
    private static function address(array $place): string
    {
        $street = implode(', ', array_filter([$place['logradouro'], $place['numero'], $place['complemento']]));
        $cep = self::cep($place);

        return implode(' - ', array_filter([$street, $place['bairro'], "{$place['cidade']}/{$place['uf']}", $cep ? "CEP: {$cep}" : null]));
    }

    private static function cep(array $place): string
    {
        return preg_replace('/^(\d{5})(\d{3})$/', '$1-$2', (string) $place['cep']);
    }

    private static function addressKey(array $place): string
    {
        $fields = array_map(fn ($field) => $place[$field] ?? null, [...FestivityAgendaField::NEW_PLACE, 'lat', 'lng']);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, list<int>> os ids das ocorrências valendo no evento, pelo local e pela regra */
    private function currentPeriods(Event $event): array
    {
        $periods = [];

        foreach (App::i()->conn->fetchAllAssociative('SELECT id, space_id, rule FROM event_occurrence WHERE event_id = :id AND status > 0 ORDER BY id DESC', ['id' => $event->id]) as $row) {
            $periods[self::periodKey((int) $row['space_id'], (array) json_decode((string) $row['rule'], true))][] = (int) $row['id'];
        }

        return $periods;
    }

    private static function periodKey(int $space, array $rule): string
    {
        return $space . '|' . implode('|', array_map(fn ($key) => (string) (($rule[$key] ?? null) ?: ''), self::PERIOD_KEYS));
    }

    /** @return array<string, int> */
    private function createdPlaces(Event $event): array
    {
        return array_map('intval', (array) json_decode((string) App::i()->conn->fetchOne(
            'SELECT value FROM event_meta WHERE object_id = :id AND key = :key',
            ['id' => $event->id, 'key' => self::PLACES]
        ), true));
    }

    /** @param array<string, int> $created */
    private function storeCreated(Event $event, array $created): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO event_meta (id, object_id, key, value) VALUES (nextval('event_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $event->id, 'key' => self::PLACES, 'value' => json_encode((object) $created)]
        );
    }
}
