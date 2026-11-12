<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;
use MapasCulturais\UserInterface;

/**
 * As inscrições de festejo de quem tem a conta, para "Meus festejos" e "Meus cadastros": o nome do festejo, a situação
 * na moderação, os campos a corrigir e os links do festejo publicado e da inscrição.
 */
class FestivityList
{
    /** @return list<array<string, mixed>> id, title, situation, pending, eventUrl, editUrl e updated de cada festejo */
    static function of(UserInterface $user): array
    {
        $festivities = new FestivityOpportunity;
        $opportunity = $festivities->isConfigured() ? $festivities->get() : null;

        if (!$opportunity || $user->is('guest')) {
            return [];
        }

        $app = App::i();
        $rows = $app->conn->fetchAllAssociative(
            'SELECT r.id, r.status, r.editable_fields, r.edit_sent_timestamp, COALESCE(r.update_timestamp, r.create_timestamp) AS updated
             FROM registration r JOIN agent a ON a.id = r.agent_id
             WHERE r.opportunity_id = :opportunity AND a.user_id = :user AND r.status >= 0
             ORDER BY updated DESC, r.id DESC',
            ['opportunity' => $opportunity->id, 'user' => $user->id]
        );
        $ids = array_map('intval', array_column($rows, 'id'));
        $names = self::names($opportunity, $ids);
        $events = self::publishedEvents($ids);
        $labels = Moderation::situationLabels(true);

        return array_map(function (array $row) use ($app, $names, $events, $labels) {
            $id = (int) $row['id'];
            $reopened = (array) json_decode((string) $row['editable_fields'], true);
            $situation = Moderation::situation((int) $row['status'], $reopened, $row['edit_sent_timestamp']);

            return [
                'id' => $id,
                'title' => ($names[$id] ?? '') !== '' ? $names[$id] : i::__('Festejo sem nome'),
                'situation' => $labels[$situation] ?? (string) Registration::getStatusNameById((int) $row['status']),
                'pending' => $situation === 'returned' ? count($reopened) : 0,
                'eventUrl' => isset($events[$id]) ? $app->createUrl('event', 'single', [$events[$id]]) : null,
                'editUrl' => $app->createUrl('mdc', 'editFestivity', [$id]),
                'updated' => $row['updated'],
            ];
        }, $rows);
    }

    /**
     * @param int[] $ids
     * @return array<int, string> inscrição => nome do festejo
     */
    private static function names(Opportunity $opportunity, array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $field = null;

        foreach ($opportunity->registrationFieldConfigurations as $candidate) {
            if ((((array) $candidate->config)[FestivityPublication::EVENT_KEY] ?? null) === 'name') {
                $field = $candidate->fieldName;
            }
        }

        if (!$field) {
            return [];
        }

        return array_map(fn ($name) => trim((string) $name), App::i()->conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :key AND object_id IN (:ids)',
            ['key' => $field, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        ));
    }

    /**
     * @param int[] $ids
     * @return array<int, int> inscrição => festejo publicado ligado a ela
     */
    private static function publishedEvents(array $ids): array
    {
        $conn = App::i()->conn;
        $links = $ids ? $conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :event AND object_id IN (:ids)',
            ['event' => FestivityPublication::EVENT, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        ) : [];
        $links = array_map('intval', array_filter($links, fn ($event) => ctype_digit((string) $event)));

        if (!$links) {
            return [];
        }

        // O evento publicado que aponta de volta para a mesma inscrição.
        $back = $conn->fetchAllKeyValue(
            'SELECT e.id, m.value FROM event e JOIN event_meta m ON m.object_id = e.id AND m.key = :registration
             WHERE e.id IN (:events) AND e.status = :enabled',
            ['registration' => FestivityPublication::REGISTRATION, 'events' => array_values($links), 'enabled' => Event::STATUS_ENABLED],
            ['events' => ArrayParameterType::INTEGER]
        );

        return array_filter($links, fn ($event, $registration) => ($back[$event] ?? null) === (string) $registration, ARRAY_FILTER_USE_BOTH);
    }
}
