<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * Aprovação do cadastro nas oportunidades do programa (Services\ProgramApproval), barra do certificado, cópia para a
 * fase final, recusa do status em lote e a marca da chave do evento nos campos da inscrição.
 */
final class Approval
{
    static function register(Plugin $plugin): void
    {
        self::applyTheApproval($plugin);
        self::allowFinalPhaseSync($plugin);
        self::refuseTheBatchStatusRoute($plugin);
        self::checkTheEventKeyOfTheField($plugin);
    }

    // A marca da chave do evento num campo da inscrição segue a lista e as opções do festejo (FestivityPublication).
    private static function checkTheEventKeyOfTheField(Plugin $plugin): void
    {
        App::i()->hook('entity(RegistrationFieldConfiguration).validationErrors', function (array &$errors) {
            /** @var \MapasCulturais\Entities\RegistrationFieldConfiguration $this */
            if ($message = Services\FestivityPublication::markError($this)) {
                $errors['config'][] = $message;
            }
        });
    }

    // Nas inscrições do programa, a rota de status em lote do core é recusada.
    private static function refuseTheBatchStatusRoute(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('POST(registration.setMultipleStatus):before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            $ids = array_values(array_unique(array_filter(array_map('intval', array_column((array) ($this->data['evaluations'] ?? []), 'reg_id')))));
            $program = $ids ? $plugin->programOpportunities()->ids() : [];

            if (!$program) {
                return;
            }

            $inProgram = (int) $app->conn->fetchOne(
                'SELECT count(*) FROM registration WHERE id IN (:ids) AND opportunity_id IN (:program)',
                ['ids' => $ids, 'program' => $program],
                ['ids' => ArrayParameterType::INTEGER, 'program' => ArrayParameterType::INTEGER]
            );

            if ($inProgram) {
                $this->errorJson(i::__('Nas oportunidades do programa, o status muda pela aplicação dos resultados ou por inscrição.'), 403);
            }
        });
    }

    // A aprovação da fase de cadastro do programa entra e sai com o status da inscrição.
    private static function applyTheApproval(Plugin $plugin): void
    {
        $app = App::i();
        $approval = new Services\ProgramApproval($plugin->programOpportunities(), $plugin->programSeal());

        $app->hook('entity(Registration).status(approved)', function () use ($approval) {
            /** @var Registration $this */
            $approval->approve($this);
        });

        $app->hook('entity(Registration).status(<<draft|sent|invalid|notapproved|waitlist>>)', function () use ($approval) {
            /** @var Registration $this */
            $approval->revoke($this);
        });

        // A versão aprovada e o vínculo com o evento nunca vêm da requisição.
        $app->hook('<<PATCH|PUT>>(registration.single):data, POST(registration.index):data', function (&$data) {
            unset($data[Services\ApprovedVersion::FESTIVITY], $data[Services\ApprovedVersion::MASTER], $data[Services\FestivityPublication::EVENT]);
        });

        // A versão aprovada não sai pela API, nem para quem vê os dados privados da inscrição.
        $app->hook('ApiQuery(Registration).init:after', function () {
            /** @var \MapasCulturais\ApiQuery $this */
            $this->registeredMetadata = array_values(array_diff($this->registeredMetadata, [Services\ApprovedVersion::FESTIVITY, Services\ApprovedVersion::MASTER]));
        });

        // A inscrição gravada é lida de novo na mesma requisição: a versão aprovada e se está no ar.
        $app->hook('entity(Registration).save:after', function () {
            /** @var Registration $this */
            if ($this->id) {
                Services\ApprovedUpdate::forget($this->id);
            }
        });

        $app->hook('entity(Registration).remove:before', function () use ($approval) {
            /** @var Registration $this */
            $approval->removing($this);
        });

        // Certificado de vínculo de selo inexistente responde "não encontrado".
        $app->hook('GET(seal.sealRelation):before', function () use ($app) {
            if (Plugin::isTheme() && !$app->repo('SealRelation')->find((int) ($this->data['id'] ?? 0))) {
                $app->pass();
            }
        });

        // O certificado do festejo fora do ar não abre, em qualquer domínio.
        $app->hook('GET(seal.<<sealRelation|printSealRelation>>):before', function () use ($app, $plugin) {
            $relation = $app->repo('SealRelation')->find((int) ($this->data['id'] ?? 0));

            if ($relation?->owner instanceof Event && $plugin->festivitySeal()->isTheFestivitySeal($relation->seal) && $relation->owner->status !== Event::STATUS_ENABLED) {
                $app->pass();
            }
        });

        // No certificado do festejo e no da mestra, a data da última atualização aprovada, quando há.
        $app->hook('sealRelation.certificateText', function (&$message, $relation) use ($app, $plugin) {
            if ($relation->owner instanceof Event && $plugin->festivitySeal()->isTheFestivitySeal($relation->seal)) {
                $registration = Services\FestivityPublication::registrationOf($relation->owner);
            } elseif ($relation->owner instanceof \MapasCulturais\Entities\Agent && $plugin->programSeal()->isTheProgramSeal($relation->seal)) {
                $opportunity = $plugin->fixedOpportunity()->isConfigured() ? $plugin->fixedOpportunity()->get() : null;
                $registration = $opportunity ? (int) $app->conn->fetchOne(
                    'SELECT id FROM registration WHERE agent_id = :agent AND opportunity_id = :opportunity ORDER BY id DESC LIMIT 1',
                    ['agent' => $relation->owner->id, 'opportunity' => $opportunity->id]
                ) : null;
            } else {
                return;
            }

            $date = $registration ? (Services\ApprovedVersion::updatedAtOf([$registration])[$registration] ?? null) : null;

            if ($date) {
                $message .= '<br/>' . sprintf(i::__('Última atualização em %s.'), $date);
            }
        });

        // Barra de ações do certificado logo após o cabeçalho, só no selo do programa e no dos festejos.
        $app->hook('template(seal.sealRelation.main-header):after', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Themes\BaseV2\Theme $this */
            $relation = $app->repo('SealRelation')->find((int) ($this->controller->data['id'] ?? 0));

            if ($relation && ($plugin->programSeal()->isTheProgramSeal($relation->seal) || $plugin->festivitySeal()->isTheFestivitySeal($relation->seal))) {
                $this->import('mdc-certificate-actions');
                echo '<mdc-certificate-actions></mdc-certificate-actions>';
            }
        });
    }

    // Nas oportunidades do programa, o job de cópia para a fase final roda sem controle de acesso, religado ao fim de
    // qualquer execução do job.
    private static function allowFinalPhaseSync(Plugin $plugin): void
    {
        $app = App::i();
        $disabled = false;

        $app->hook('job(' . \OpportunityPhases\Jobs\SyncPhaseRegistrations::SLUG . ').execute:before', function () use ($app, $plugin, &$disabled) {
            /** @var \MapasCulturais\Entities\Job $this */
            if ($plugin->programOpportunities()->matches($this->opportunity)) {
                $app->disableAccessControl();
                $disabled = true;
            }
        });

        $app->hook('app.executeJob:after', function () use ($app, &$disabled) {
            if ($disabled) {
                $app->enableAccessControl();
                $disabled = false;
            }
        });
    }
}
