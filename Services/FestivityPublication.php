<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\i;

/**
 * O evento do festejo segue a inscrição: aprovada, publicado do mesmo dono no subsite do programa, escrito da versão
 * aprovada guardada na inscrição; fora de aprovada, em rascunho; excluída, na lixeira. Os dois apontam um para o outro.
 */
class FestivityPublication
{
    // Na configuração do campo da inscrição, a chave do evento que ele preenche.
    const EVENT_KEY = 'mdcEventKey';

    // As chaves do evento que um campo pode preencher.
    const EVENT_KEYS = ['name', 'longDescription'];

    // O tamanho da coluna do nome do evento.
    const NAME_LIMIT = 255;

    const APPROVED = 'mdcFestejoAprovado';
    const EVENT = 'mdcFestejoEvento';
    const REGISTRATION = 'mdcFestejoInscricao';

    /** @return array<string, array> os metadados privados da inscrição */
    static function registrationMetadata(): array
    {
        return [
            self::APPROVED => ['label' => i::__('Versão aprovada do festejo'), 'type' => 'json', 'private' => true],
            self::EVENT => ['label' => i::__('Evento do festejo'), 'type' => 'integer', 'private' => true],
        ];
    }

    /** @return array<string, array> o metadado privado do evento */
    static function eventMetadata(): array
    {
        return [self::REGISTRATION => ['label' => i::__('Inscrição do festejo'), 'type' => 'integer', 'private' => true]];
    }

    // O evento foi montado pela aprovação de uma inscrição que aponta de volta para ele.
    static function isLinked(Event $event): bool
    {
        if (!$event->id) {
            return false;
        }

        $conn = App::i()->conn;
        $registration = (string) $conn->fetchOne('SELECT value FROM event_meta WHERE object_id = :id AND key = :key', ['id' => $event->id, 'key' => self::REGISTRATION]);

        return ctype_digit($registration) && (bool) $conn->fetchOne(
            'SELECT 1 FROM registration_meta WHERE object_id = :registration AND key = :key AND value = :event',
            ['registration' => (int) $registration, 'key' => self::EVENT, 'event' => (string) $event->id]
        );
    }

    /**
     * As inscrições dos eventos, pelo vínculo dos dois lados.
     *
     * @param int[] $eventIds
     * @return array<int, int> evento => inscrição
     */
    static function registrationsOf(array $eventIds): array
    {
        if (!$eventIds) {
            return [];
        }

        $rows = App::i()->conn->fetchAllKeyValue(
            'SELECT e.object_id, r.object_id FROM event_meta e
               JOIN registration_meta r ON r.object_id::text = e.value AND r.key = :event AND r.value = e.object_id::text
             WHERE e.key = :registration AND e.object_id IN (:ids)',
            ['event' => self::EVENT, 'registration' => self::REGISTRATION, 'ids' => array_map('intval', $eventIds)],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );

        return array_map('intval', $rows);
    }

    static function registrationOf(Event $event): ?int
    {
        return $event->id ? self::registrationsOf([$event->id])[$event->id] ?? null : null;
    }

    // O evento ligado a uma inscrição que está aprovada.
    static function isApproved(Event $event): bool
    {
        return self::isLinked($event) && (int) App::i()->conn->fetchOne(
            'SELECT r.status FROM registration r JOIN event_meta m ON m.value = r.id::text WHERE m.object_id = :id AND m.key = :key',
            ['id' => $event->id, 'key' => self::REGISTRATION]
        ) === Registration::STATUS_APPROVED;
    }

    /**
     * O festejo só passa a publicado ligado à inscrição aprovada, por qualquer caminho e mesmo com o controle de acesso
     * desligado: sem ela, fica na situação gravada.
     */
    static function keepOffTheAirWithoutRegistration(Event $event): void
    {
        if ((int) $event->status !== Event::STATUS_ENABLED || self::isApproved($event)) {
            return;
        }

        $stored = $event->id ? (int) App::i()->conn->fetchOne('SELECT status FROM event WHERE id = :id', ['id' => $event->id]) : Event::STATUS_DRAFT;

        if ($stored !== Event::STATUS_ENABLED) {
            $event->status = $stored;
        }
    }

    /**
     * Põe o evento na situação da inscrição: aprovada, publicado (e fecha os campos reabertos); fora de aprovada, em
     * rascunho; com `$removing`, na lixeira. Erro vai ao log, e a mudança da inscrição segue.
     */
    function sync(Registration $registration, bool $removing = false): void
    {
        $app = App::i();
        $id = $registration->id;
        $lock = "hashtext('mdc.festivityPublication'), :id";
        $app->conn->executeQuery("SELECT pg_advisory_lock({$lock})", ['id' => $id]);
        $app->disableAccessControl();

        try {
            if ($removing) {
                $this->attempt(fn () => $this->trash($registration), 'o festejo da inscrição %d não foi para a lixeira', $id);
            } elseif ($registration->status === Registration::STATUS_APPROVED) {
                $this->attempt(fn () => $this->write($registration), 'o festejo da inscrição %d não foi publicado', $id);
                $this->attempt(fn () => $this->closeEditing($registration), 'os campos reabertos da inscrição %d não foram fechados', $id);
            } else {
                $this->attempt(fn () => $this->unpublish($registration), 'o festejo da inscrição %d não saiu do ar', $id);
            }
        } finally {
            $app->enableAccessControl();
            $this->attempt(fn () => $app->conn->executeQuery("SELECT pg_advisory_unlock({$lock})", ['id' => $id]), 'a trava da inscrição %d fica até o fim da conexão', $id);
        }
    }

    // Roda `$step`; o erro vai ao log com a mensagem e o id da inscrição.
    private function attempt(callable $step, string $message, int $id): void
    {
        try {
            $step();
        } catch (\Throwable $error) {
            App::i()->log->error(sprintf("MDC: {$message}: %s", $id, $error->getMessage()));
        }
    }

    private function write(Registration $registration): void
    {
        $stored = $this->stored($registration->id);
        $previous = $stored['version'];
        $evaluatedAt = $this->evaluatedAt($registration->id);
        $isNew = $previous === null || ($evaluatedAt !== null && $evaluatedAt > (string) ($previous['evaluatedAt'] ?? ''));
        $event = $stored['event'] ? $this->linkedEvent($stored['event'], $registration) : null;

        if (!$isNew && $event?->status === Event::STATUS_ENABLED) {
            return;
        }

        $version = $isNew ? ['evaluatedAt' => $evaluatedAt, 'fields' => $this->approvedFields($registration)] : $previous;
        $fields = array_intersect_key((array) ($version['fields'] ?? []), array_flip(self::EVENT_KEYS));
        $name = (string) ($fields['name'] ?? '');

        if ($name === '' || mb_strlen($name) > self::NAME_LIMIT) {
            App::i()->log->error(sprintf('MDC: o festejo da inscrição %d não foi publicado: o nome está vazio ou passa de %d caracteres.', $registration->id, self::NAME_LIMIT));

            return;
        }

        $event ??= $this->createEvent($registration, $name);
        $this->writeEvent($event, $fields);

        if ($isNew) {
            $this->storeMeta($registration->id, self::APPROVED, json_encode($version, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }

    private function unpublish(Registration $registration): void
    {
        $event = $this->linkedEventOf($registration);

        if ($event?->status === Event::STATUS_ENABLED) {
            $event->status = Event::STATUS_DRAFT;
            $event->save(true);
        }
    }

    // O evento vai para a lixeira sem o selo.
    private function trash(Registration $registration): void
    {
        $event = $this->linkedEventOf($registration);

        if ($event) {
            (new FestivitySeal)->remove($event);
            $event->delete(true);
        }
    }

    private function linkedEventOf(Registration $registration): ?Event
    {
        $id = $this->stored($registration->id)['event'];

        return $id ? $this->linkedEvent($id, $registration) : null;
    }

    /** @return array{event: ?int, version: ?array} o vínculo e a versão gravados, lidos do banco */
    private function stored(int $registrationId): array
    {
        $rows = App::i()->conn->fetchAllKeyValue(
            'SELECT key, value FROM registration_meta WHERE object_id = :id AND key IN (:event, :approved)',
            ['id' => $registrationId, 'event' => self::EVENT, 'approved' => self::APPROVED]
        );

        return [
            'event' => (int) ($rows[self::EVENT] ?? 0) ?: null,
            'version' => isset($rows[self::APPROVED]) ? json_decode($rows[self::APPROVED], true) : null,
        ];
    }

    // O evento do dono da inscrição, fora da lixeira, que aponta de volta para ela.
    private function linkedEvent(int $eventId, Registration $registration): ?Event
    {
        $linked = App::i()->conn->fetchOne(
            'SELECT 1 FROM event e JOIN event_meta m ON m.object_id = e.id AND m.key = :key AND m.value = :registration
             WHERE e.id = :event AND e.agent_id = :owner AND e.status >= :draft',
            ['key' => self::REGISTRATION, 'registration' => (string) $registration->id, 'event' => $eventId, 'owner' => $registration->owner->id, 'draft' => Event::STATUS_DRAFT]
        );

        return $linked ? App::i()->repo('Event')->find($eventId) : null;
    }

    // O envio mais recente de parecer da inscrição.
    private function evaluatedAt(int $registrationId): ?string
    {
        $sent = App::i()->conn->fetchOne(
            'SELECT max(sent_timestamp) FROM registration_evaluation WHERE registration_id = :id AND status = :sent',
            ['id' => $registrationId, 'sent' => RegistrationEvaluation::STATUS_SENT]
        );

        return $sent ?: null;
    }

    /** @return array<string, string> chave do evento => valor do campo marcado com ela */
    private function approvedFields(Registration $registration): array
    {
        $fields = [];

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            $key = ((array) $field->config)[self::EVENT_KEY] ?? null;

            if (in_array($key, self::EVENT_KEYS, true)) {
                $fields[$key] = trim((string) $registration->{$field->fieldName});
            }
        }

        return $fields;
    }

    // Insere o rascunho, fixa o subsite do programa e grava o vínculo dos dois lados.
    private function createEvent(Registration $registration, string $name): Event
    {
        $event = new Event;
        $event->owner = $registration->owner;
        $event->name = $name;
        $event->status = Event::STATUS_DRAFT;
        $event->save(true);

        $event->setSubsite($registration->opportunity->subsite);
        $event->{self::REGISTRATION} = $registration->id;
        $event->save(true);

        $this->storeMeta($registration->id, self::EVENT, (string) $event->id);

        return $event;
    }

    /** @param array<string, string> $fields */
    private function writeEvent(Event $event, array $fields): void
    {
        foreach ($fields as $key => $value) {
            $event->$key = $value;
        }

        $event->status = Event::STATUS_ENABLED;
        $event->save(true);
    }

    private function storeMeta(int $registrationId, string $key, string $value): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $registrationId, 'key' => $key, 'value' => $value]
        );
    }

    // Fecha os campos reabertos para o dono, no banco e na inscrição carregada.
    private function closeEditing(Registration $registration): void
    {
        if ($registration->editableFields) {
            $registration->editableFields = [];
            App::i()->conn->executeStatement('UPDATE registration SET editable_fields = :none WHERE id = :id', ['none' => '[]', 'id' => $registration->id]);
        }
    }
}
