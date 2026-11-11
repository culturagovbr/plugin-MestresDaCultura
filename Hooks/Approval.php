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
 * fase final e recusa do status em lote.
 */
final class Approval
{
    static function register(Plugin $plugin): void
    {
        self::applyTheApproval($plugin);
        self::allowFinalPhaseSync($plugin);
        self::refuseTheBatchStatusRoute($plugin);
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
            unset($data[Services\FestivityPublication::APPROVED], $data[Services\FestivityPublication::EVENT]);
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
