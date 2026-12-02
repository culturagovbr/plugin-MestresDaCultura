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
    // Festejos por página, como a lista de inscrições do painel do core.
    const PAGE = 20;

    // Devolvido ao dono: enviado, com campos reabertos e sem a correção reenviada (Moderation::situation).
    private const RETURNED = "r.status = 1 AND r.editable_fields IS NOT NULL AND r.editable_fields::text NOT IN ('[]', '{}', 'null', '\"\"')
        AND r.edit_sent_timestamp IS NULL";

    // As abas de "Meus festejos" e a situação da inscrição de cada uma.
    const TABS = [
        'draft' => 'r.status = 0',
        'returned' => self::RETURNED,
        'review' => 'r.status > 0 AND r.status <> 10 AND NOT (' . self::RETURNED . ')',
        'approved' => 'r.status = 10',
    ];

    /** @return array{festivities: list<array<string, mixed>>, more: bool} uma página e se há outra depois */
    static function page(UserInterface $user, int $offset = 0, ?string $tab = null): array
    {
        $festivities = self::of($user, self::PAGE + 1, max(0, $offset), $tab);

        return ['festivities' => array_slice($festivities, 0, self::PAGE), 'more' => count($festivities) > self::PAGE];
    }

    /** @return array<string, int> quantos festejos há em cada aba */
    static function counts(UserInterface $user): array
    {
        if (!$opportunity = self::opportunity($user)) {
            return array_fill_keys(array_keys(self::TABS), 0);
        }

        $columns = implode(', ', array_map(fn ($tab, $condition) => "COUNT(*) FILTER (WHERE {$condition}) AS {$tab}", array_keys(self::TABS), self::TABS));
        $row = App::i()->conn->fetchAssociative(
            "SELECT {$columns} FROM registration r JOIN agent a ON a.id = r.agent_id
             WHERE r.opportunity_id = :opportunity AND a.user_id = :user",
            ['opportunity' => $opportunity->id, 'user' => $user->id]
        );

        return array_map('intval', $row);
    }

    /** @return list<array<string, mixed>> id, title, situation, pending, draft, eventUrl, editUrl e updated */
    static function of(UserInterface $user, ?int $limit = null, int $offset = 0, ?string $tab = null): array
    {
        if (!$opportunity = self::opportunity($user)) {
            return [];
        }

        $app = App::i();
        $condition = self::TABS[$tab] ?? 'r.status >= 0';
        $rows = $app->conn->fetchAllAssociative(
            "SELECT r.id, r.status, r.editable_fields, r.edit_sent_timestamp, COALESCE(r.update_timestamp, r.create_timestamp) AS updated
             FROM registration r JOIN agent a ON a.id = r.agent_id
             WHERE r.opportunity_id = :opportunity AND a.user_id = :user AND {$condition}
             ORDER BY updated DESC, r.id DESC" . ($limit === null ? '' : ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)),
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
                'draft' => (int) $row['status'] === Registration::STATUS_DRAFT,
                'eventUrl' => isset($events[$id]) ? $app->createUrl('event', 'single', [$events[$id]]) : null,
                'editUrl' => $app->createUrl('mdc', 'editFestivity', [$id]),
                'updated' => $row['updated'],
            ];
        }, $rows);
    }

    // A oportunidade dos festejos, para quem tem login; sem ela, null.
    private static function opportunity(UserInterface $user): ?Opportunity
    {
        $festivities = new FestivityOpportunity;

        return $festivities->isConfigured() && !$user->is('guest') ? $festivities->get() : null;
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
     * @return array<int, array{name: string, city: string}> o nome e a cidade respondida em "Estado e cidade" de cada
     *     inscrição; vazia sem resposta
     */
    static function summaries(Opportunity $opportunity, array $ids): array
    {
        $names = self::names($opportunity, $ids);
        $city = MasterAddress::cityIdOf($opportunity);
        $cities = $ids && $city ? App::i()->conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :key AND object_id IN (:ids)',
            ['key' => "field_{$city}", 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        ) : [];
        $text = fn (?string $value) => is_string($decoded = json_decode((string) $value, true)) ? $decoded : (string) $value;

        $updated = FestivityPublication::updatedAtOf($ids);

        return array_combine($ids, array_map(fn (int $id) => ['name' => $names[$id] ?? '', 'city' => $text($cities[$id] ?? null), 'updated' => $updated[$id] ?? ''], $ids));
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
