<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\ApiQuery;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * Gestão do cadastro: lista de inscrições, planilha e data de envio da avaliação, para a comissão e o gestor do
 * subsite dos Mestres.
 */
final class Management
{
    static function register(Plugin $plugin): void
    {
        self::adjustRegistrationsSpreadsheet($plugin);
        self::adjustTheRegistrationsList($plugin);
        self::showEvaluationSentDate($plugin);
    }

    // A planilha ganha a idade (nas mestras), a situação da moderação e, nos festejos, as colunas na ordem do
    // formulário e a cidade; formata atuação, fotos, vídeos e seções (Services\RegistrationsSpreadsheet).
    private static function adjustRegistrationsSpreadsheet(Plugin $plugin): void
    {
        $app = App::i();
        $spreadsheet = new Services\RegistrationsSpreadsheet($plugin->programOpportunities());
        $job = 'SpreadsheetJob(' . Services\RegistrationsSpreadsheet::JOB . ')';

        $app->hook("{$job}.getHeader:after", function ($job, &$header) use ($spreadsheet) {
            $spreadsheet->removeEmptyColumns($job->owner, $header);
            $spreadsheet->arrangeFestivityColumns($job->owner, $header);
            $spreadsheet->addAgeColumn($job->owner, $header);
        });

        $app->hook("{$job}.getBatch:before", function ($job, &$query) use ($spreadsheet) {
            $spreadsheet->startBatch($job->owner, $query);
        });

        $app->hook('entity(Opportunity).registrationMetadata', function () use ($spreadsheet) {
            /** @var Opportunity $this */
            $spreadsheet->readAsCells($this);
        });

        $app->hook("{$job}.getBatch:after", function ($job, &$rows) use ($spreadsheet) {
            $spreadsheet->fillAge($rows);
            $spreadsheet->fillProgramCells($rows);
            $spreadsheet->finishBatch();
        });
    }

    // Colunas do programa e da moderação na lista de inscrições das oportunidades do programa e, para a gestão dos
    // festejos, a da publicação (Services\RegistrationsTable).
    private static function adjustTheRegistrationsList(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();
        $isProgram = fn (?Opportunity $opportunity): bool => Plugin::isTheme() && $program->matches($opportunity);

        // A publicação do festejo só para a gestão e só na fase de cadastro dos festejos.
        $showsPublication = fn (?Opportunity $opportunity): bool => Plugin::isTheme()
            && $program->registrationPhaseOf($opportunity) instanceof Services\FestivityOpportunity && Services\Curators::includes();

        $app->hook('entity(Registration).propertiesMetadata', function (&$result) {
            if (Plugin::isTheme()) {
                $result[Services\RegistrationsTable::MODERATION] = Services\RegistrationsTable::property();
                $result[Services\RegistrationsTable::PUBLICATION] = Services\RegistrationsTable::publicationProperty();
                $result += Services\RegistrationsTable::festivityProperties();
            }
        });

        $app->hook('component(opportunity-registrations-table).additionalHeaders', function (&$headers, &$select) use ($app, $program, $isProgram, $showsPublication) {
            $opportunity = $app->view->controller->requestedEntity ?? null;

            if ($isProgram($opportunity)) {
                Services\RegistrationsTable::adjust($headers, $select);
                $after = Services\RegistrationsTable::PLACED_AFTER;
                $added = [];

                if ($program->registrationPhaseOf($opportunity) instanceof Services\FestivityOpportunity) {
                    Services\RegistrationsTable::addFestivity($headers);
                    $after += [Services\RegistrationsTable::FESTIVITY => 'number', Services\RegistrationsTable::CITY => Services\RegistrationsTable::FESTIVITY, Services\RegistrationsTable::UPDATED => 'updateTimestamp', Services\RegistrationsTable::CHANGE => Services\RegistrationsTable::UPDATED];
                    $added = [Services\RegistrationsTable::FESTIVITY, Services\RegistrationsTable::CITY, Services\RegistrationsTable::UPDATED, Services\RegistrationsTable::CHANGE];
                } else {
                    Services\RegistrationsTable::addUpdated($headers);
                    $after[Services\RegistrationsTable::UPDATED] = 'updateTimestamp';
                    $after[Services\RegistrationsTable::CHANGE] = Services\RegistrationsTable::UPDATED;
                    array_push($added, Services\RegistrationsTable::UPDATED, Services\RegistrationsTable::CHANGE);
                }

                if ($showsPublication($opportunity)) {
                    Services\RegistrationsTable::addPublication($headers);
                    $after[Services\RegistrationsTable::PUBLICATION] = Services\RegistrationsTable::MODERATION;
                    $added[] = Services\RegistrationsTable::PUBLICATION;
                }

                $headers = array_values(array_filter($headers, fn ($header) => !in_array($header['value'] ?? null, [Services\EvaluationsTable::CHANGE, Services\EvaluationsTable::SITUATION], true)));
                $app->view->jsObject['config']['mdcRegistrationsTable'] = [
                    'after' => $after,
                    'hidden' => Services\RegistrationsTable::UNUSED,
                    'added' => $added,
                    'refused' => Registration::STATUS_NOTAPPROVED,
                ];
            }
        });

        // Cada linha da lista ganha a situação da moderação, a data da última atualização aprovada e, para a gestão, a
        // da publicação.
        $app->hook('ApiQuery(Registration).findResult', function (&$result) use ($app, $program, $showsPublication) {
            $request = $app->request;

            if (!$request || $request->controllerId !== 'opportunity' || $request->action !== 'findRegistrations') {
                return;
            }

            $opportunity = $app->repo('Opportunity')->find((int) $request->get('@opportunity'));
            $candidate = Plugin::isTheme() ? $program->of($opportunity) : null;

            if ($candidate) {
                $festivity = $candidate instanceof Services\FestivityOpportunity;
                $publication = $festivity && $showsPublication($opportunity);
                $ids = $festivity ? array_values(array_filter(array_map(fn ($row) => is_array($row) ? (int) ($row['id'] ?? 0) : 0, $result))) : [];
                $states = $publication ? Services\FestivityPublication::statesOf($ids) : [];
                $all = array_map(fn ($row) => is_array($row) ? (int) ($row['id'] ?? 0) : 0, $result);
                $updated = Services\ApprovedVersion::updatedAtOf($all);
                $marks = Services\ApprovedUpdate::marksOf($all);
                $summaries = $ids && $program->registrationPhaseOf($opportunity) && $opportunity->canUser('@control')
                    ? Services\FestivityList::summaries($opportunity, $ids)
                    : [];

                foreach ($result as &$row) {
                    if (is_array($row) && isset($summaries[$row['id'] ?? 0])) {
                        $row = Services\RegistrationsTable::festivityCells($summaries[$row['id']]) + $row;
                    }

                    if (is_array($row) && array_key_exists('status', $row)) {
                        $row[Services\RegistrationsTable::MODERATION] = Services\RegistrationsTable::label($row, $festivity);
                        $row[Services\RegistrationsTable::CHANGE] = Services\RegistrationsTable::changeLabel($marks[(int) ($row['id'] ?? 0)] ?? null, $row);
                    }

                    if (is_array($row) && isset($row['id'])) {
                        $row[Services\RegistrationsTable::UPDATED] = $updated[(int) $row['id']] ?? '';
                    }

                    if ($publication && is_array($row) && isset($row['id']) && array_key_exists('status', $row)) {
                        $row[Services\RegistrationsTable::PUBLICATION] = Services\RegistrationsTable::publicationLabel($states[(int) $row['id']] ?? null);
                    }
                }
                unset($row);
            }
        });

        // O padrão de colunas do programa (registrations-table.js), junto do script do componente.
        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'opportunity-registrations-table' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-registrations-table', 'js/registrations-table.js', ['opportunity-registrations-table']);
            }
        }, 1000);
    }

    // Data de envio da avaliação, o tipo do cadastro (novo ou alteração) e a situação dele, na lista de avaliações do
    // programa (Services\EvaluationsTable).
    private static function showEvaluationSentDate(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();
        $isProgramList = function () use ($app, $program): bool {
            $request = $app->request;

            return Plugin::isTheme() && $request && $request->controllerId === 'opportunity' && $request->action === 'findEvaluations'
                && $program->matches($app->repo('Opportunity')->find((int) $request->get('@opportunity')));
        };

        $app->hook('ApiQuery(RegistrationEvaluation).params', function (&$params) use ($isProgramList) {
            if (!empty($params['@select']) && !str_contains($params['@select'], 'sentTimestamp') && $isProgramList()) {
                $params['@select'] .= ',sentTimestamp';
            }
        });

        $app->hook('ApiQuery(RegistrationEvaluation).findResult', function (&$result) use ($isProgramList) {
            if ($isProgramList()) {
                Services\EvaluationsTable::format($result);
            }
        });

        $app->hook('entity(Registration).propertiesMetadata', function (&$result) {
            if (Plugin::isTheme()) {
                $result[Services\EvaluationsTable::CHANGE] = Services\EvaluationsTable::changeProperty();
                $result[Services\EvaluationsTable::SITUATION] = Services\EvaluationsTable::situationProperty();
            }
        });

        $app->hook('ApiQuery(Registration).findResult', function (&$result) use ($app, $isProgramList, $program) {
            if ($isProgramList()) {
                Services\EvaluationsTable::markChanges($result);
                $opportunity = $app->repo('Opportunity')->find((int) $app->request->get('@opportunity'));
                Services\EvaluationsTable::markSituations($result, $program->isFestivityOpportunity($opportunity));
            }
        });

        $app->hook('component(opportunity-evaluations-table).additionalHeaders', function (&$headers) use ($app, $program) {
            $phase = $app->view->controller->requestedEntity ?? null;

            if (Plugin::isTheme() && $program->matches($phase)) {
                $festivity = $program->isFestivityOpportunity($phase);
                Services\EvaluationsTable::adjust($headers, $app->view->controller->action === 'userEvaluations', $festivity);
                // A coluna do tipo vem da propriedade da inscrição, à vista nas mestras e nos festejos.
                $app->view->jsObject['config']['mdcEvaluationsTable'] = ['opportunity' => $phase->id, 'visible' => [Services\EvaluationsTable::SLUG, Services\EvaluationsTable::CHANGE, Services\EvaluationsTable::SITUATION], 'tables' => Services\EvaluationsTable::TABLES, 'hidden' => Services\EvaluationsTable::UNUSED];
            }
        });

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'opportunity-evaluations-table' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-evaluations-table', 'js/evaluations-table.js', ['opportunity-evaluations-table']);
            }
        }, 1000);
    }
}
