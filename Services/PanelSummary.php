<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\i;
use MapasCulturais\UserInterface;

/**
 * Os blocos do painel inicial conforme o papel, um por oportunidade do programa: ao moderador, o resumo do que está
 * com ele (EvaluationMethodConfiguration::getValuerSummary); a quem a controla, os atalhos de gestão e os cadastros por
 * situação da moderação.
 */
class PanelSummary
{
    function __construct(private ProgramOpportunities $program = new ProgramOpportunities())
    {
    }

    /**
     * Os títulos dos blocos e dos atalhos da oportunidade, e os grupos do menu da moderação (do tema) e da gestão.
     *
     * @return array{moderation: string, management: string, moderationGroup: string, managementGroup: string}
     */
    static function titles(FixedOpportunity $opportunity): array
    {
        return $opportunity instanceof FestivityOpportunity
            ? ['moderation' => i::__('Moderação de Festejos Populares'), 'management' => i::__('Gestão de Festejos Populares'), 'moderationGroup' => 'mdc-festejos', 'managementGroup' => 'mdc-gestao-festejos']
            : ['moderation' => i::__('Moderação de Mestras e Mestres'), 'management' => i::__('Gestão de Mestras e Mestres'), 'moderationGroup' => 'mdc-mestres', 'managementGroup' => 'mdc-gestao'];
    }

    /** @return array{moderation: list<array>, management: list<array>} */
    function for(UserInterface $user): array
    {
        if ($user->is('guest')) {
            return ['moderation' => [], 'management' => []];
        }

        return [
            'moderation' => array_values(array_filter(array_map(fn ($candidate) => $this->moderation($candidate, $user), $this->program->configured()))),
            'management' => array_map(fn ($candidate) => $this->management($candidate), $this->program->controlled()),
        ];
    }

    /**
     * Os atalhos da gestão da oportunidade, os mesmos do menu do painel (MDC\Hooks\PanelMenu::addManagementShortcuts).
     *
     * @return array<array{route: string, params?: array, icon: string, label: string}>
     */
    static function shortcuts(Opportunity $opportunity): array
    {
        $items = [['route' => 'opportunity/registrations', 'params' => [$opportunity->id], 'icon' => 'registration', 'label' => i::__('Cadastros')]];

        if ($opportunity->evaluationMethodConfiguration) {
            $items[] = ['route' => 'opportunity/allEvaluations', 'params' => [$opportunity->id], 'icon' => 'check', 'label' => i::__('Moderações')];
            $items[] = ['route' => 'panel/mdc-committee', 'params' => [$opportunity->id], 'icon' => 'agents', 'label' => i::__('Comissão de moderação')];
        }

        return $items;
    }

    /**
     * Quantos cadastros da oportunidade em cada situação da moderação, numa consulta, pela regra de
     * Moderation::situation.
     *
     * @return array<string, int>
     */
    static function countsBySituation(int $opportunityId): array
    {
        $rows = App::i()->conn->fetchAllKeyValue("
            SELECT situation, count(*) FROM (
                SELECT CASE
                    WHEN status = 0 THEN 'draft'
                    WHEN status = 10 THEN 'approved'
                    WHEN status = 3 THEN 'refused'
                    WHEN status = 1 AND (editable_fields IS NULL OR editable_fields::text IN ('null', '[]', '{}', '\"\"')) THEN 'waiting'
                    WHEN status = 1 AND edit_sent_timestamp IS NOT NULL THEN 'resent'
                    WHEN status = 1 THEN 'returned'
                END AS situation
                FROM registration WHERE opportunity_id = :opportunity
            ) situations
            WHERE situation IS NOT NULL
            GROUP BY situation", ['opportunity' => $opportunityId]);

        return array_map('intval', array_replace(array_fill_keys(Moderation::SITUATIONS, 0), array_intersect_key($rows, array_flip(Moderation::SITUATIONS))));
    }

    private function moderation(FixedOpportunity $candidate, UserInterface $user): ?array
    {
        $phase = $candidate->moderatedBy($user);
        $committee = $phase?->evaluationMethodConfiguration;
        $relation = $committee?->getUserRelation($user);

        if (!$relation) {
            return null;
        }

        return [
            'id' => $phase->id,
            'title' => self::titles($candidate)['moderation'],
            'counts' => $committee->getValuerSummary($user, $relation->group),
            'url' => App::i()->createUrl('opportunity', 'userEvaluations', [$phase->id]),
        ];
    }

    private function management(FixedOpportunity $candidate): array
    {
        $app = App::i();
        $opportunity = $candidate->get();
        $shortcuts = array_map(function ($item) use ($app) {
            [$controller, $action] = explode('/', $item['route']);

            return ['label' => $item['label'], 'icon' => $item['icon'], 'url' => $app->createUrl($controller, $action, $item['params'] ?? [])];
        }, self::shortcuts($opportunity));

        return [
            'id' => $opportunity->id,
            'title' => self::titles($candidate)['management'],
            'shortcuts' => $shortcuts,
            'counts' => self::countsBySituation($opportunity->id),
            'labels' => Moderation::situationLabels($candidate instanceof FestivityOpportunity),
        ];
    }
}
