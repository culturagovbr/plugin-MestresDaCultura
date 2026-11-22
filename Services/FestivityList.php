<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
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
        $events = FestivityPublication::publishedEventsOf($ids);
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

    // O nome do festejo da inscrição do cadastro, inclusive nas fases seguintes, ou o título genérico.
    static function titleOf(Registration $registration): string
    {
        $first = $registration->opportunity->firstPhase;
        $root = $first->id === $registration->opportunity->id
            ? $registration
            : App::i()->repo('Registration')->findOneBy(['opportunity' => $first, 'number' => $registration->number]);
        $name = $root ? self::names($first, [$root->id])[$root->id] ?? '' : '';

        return $name !== '' ? $name : i::__('Festejo sem nome');
    }

    /**
     * @param int[] $ids
     * @return array<int, array{name: string, city: string}> o nome e a cidade do primeiro período de cada inscrição
     */
    static function summaries(Opportunity $opportunity, array $ids): array
    {
        $names = self::names($opportunity, $ids);
        $agenda = array_values(array_map(fn ($field) => $field->fieldName, array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === FestivityAgendaField::SLUG)));
        $agendas = $ids && $agenda ? App::i()->conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :key AND object_id IN (:ids)',
            ['key' => $agenda[0], 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        ) : [];

        return array_combine($ids, array_map(fn (int $id) => ['name' => $names[$id] ?? '', 'city' => FestivityAgendaField::cityOf((array) FestivityAgendaField::unserialize($agendas[$id] ?? null))], $ids));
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
            if (FestivityPublication::markOf($candidate) === 'name') {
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
}
