<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Exceptions\PermissionDenied;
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
        self::refuseTheRefusalByStatus($plugin);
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

    // Nas inscrições do programa, a recusa sai só pela moderação (POST mdc/refuseRegistration), nunca pela troca
    // de status; a gestão desfaz a recusa só sem outro cadastro da pessoa.
    private static function refuseTheRefusalByStatus(Plugin $plugin): void
    {
        $app = App::i();
        $refusal = new Services\ModerationRefusal($plugin->programOpportunities(), $plugin->fixedOpportunity());
        $final = i::__('A recusa não pode ser desfeita: a pessoa já tem outro cadastro.');

        $refuse = function ($controller, $status) use ($plugin, $refusal, $final) {
            $registration = $controller->requestedEntity;

            if (!$registration instanceof Registration || $status === null || !$plugin->programOpportunities()->includes($registration)) {
                return;
            }

            if ($registration->status === Registration::STATUS_NOTAPPROVED && (int) $status !== Registration::STATUS_NOTAPPROVED
                && $refusal->staysRefused($registration)) {
                $controller->errorJson($final, 403);
            }

            if ($registration->status !== Registration::STATUS_NOTAPPROVED && (int) $status === Registration::STATUS_NOTAPPROVED) {
                $controller->errorJson(i::__('Nas oportunidades do programa, o cadastro é recusado pela moderação.'), 403);
            }
        };

        $app->hook('POST(registration.setStatusTo):before', function () use ($refuse) {
            $refuse($this, $this->postData['status'] ?? null);
        });

        $app->hook('<<PUT|PATCH>>(registration.single):data', function (&$data) use ($refuse) {
            $refuse($this, $data['status'] ?? null);
        });

        // Por qualquer caminho, a recusa gravada no banco fica enquanto a pessoa tiver outro cadastro.
        $app->hook('entity(Registration).save:before', function () use ($app, $plugin, $refusal, $final) {
            /** @var Registration $this */
            if (!$this->id || $this->status === Registration::STATUS_NOTAPPROVED || !$plugin->programOpportunities()->includes($this)) {
                return;
            }

            $stored = $app->conn->fetchOne('SELECT status FROM registration WHERE id = :id', ['id' => $this->id]);

            if ((int) $stored === Registration::STATUS_NOTAPPROVED && $refusal->staysRefused($this)) {
                $this->status = Registration::STATUS_NOTAPPROVED;
                throw new PermissionDenied($app->user, $this, 'changeStatus', $final);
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
            unset($data[Services\ApprovedVersion::FESTIVITY], $data[Services\ApprovedVersion::MASTER], $data[Services\FestivityPublication::EVENT], $data[Services\ApprovedUpdate::MARK], $data[Services\ApprovedUpdateCopy::META]);
        });

        // A versão aprovada e a marca da alteração não saem pela API, nem para quem vê os dados privados da inscrição.
        $app->hook('ApiQuery(Registration).init:after', function () {
            /** @var \MapasCulturais\ApiQuery $this */
            $this->registeredMetadata = array_values(array_diff($this->registeredMetadata, [Services\ApprovedVersion::FESTIVITY, Services\ApprovedVersion::MASTER, Services\ApprovedUpdate::MARK, Services\ApprovedUpdateCopy::META]));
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
                $registration = $opportunity ? Services\MasterProfile::publicRegistrationOf($relation->owner, $opportunity)?->id : null;
            } else {
                return;
            }

            $date = $registration ? (Services\ApprovedVersion::updatedAtOf([$registration])[$registration] ?? null) : null;

            if ($date) {
                $message .= '<br/>' . sprintf(i::__('Última atualização em %s.'), $date);
            }
        });

        // O certificado do selo do programa sai na arte da Rede, com os dados da mestra ou do mestre (views/seal).
        $app->hook('controller(seal).render(sealrelation)', function (&$template, &$data) use ($plugin) {
            $relation = $data['relation'] ?? null;

            if (!Plugin::isTheme() || !$relation?->owner instanceof \MapasCulturais\Entities\Agent || !$plugin->programSeal()->isTheProgramSeal($relation->seal)) {
                return;
            }

            if ($certificate = (new Services\MasterPortfolio)->certificateOf($relation->owner)) {
                $template = 'mdc-certificate';
                $data['certificate'] = $certificate;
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
