<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\API;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFile;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\i;

/**
 * Moderação documental do cadastro: uma vaga por moderador, repasse do trabalho de quem foi desabilitado, um envio
 * por parecer, "não ok" só no que o dono corrige, devolução do "não ok" ao dono, reenvio da correção conferido e aviso
 * para o dono.
 */
final class Moderation
{
    static function register(Plugin $plugin): void
    {
        self::sendEachEvaluationOnce($plugin);
        self::refuseWhatTheOwnerCannotFix($plugin);
        self::passOnTheDisabledModeratorsWork($plugin);
        self::keepOnePlacePerModerator($plugin);
        self::returnRefusedRegistrations($plugin);
        self::reopenEvaluationOnResend($plugin);
        self::reopenTheUndoneRefusal($plugin);
        self::recordEachSend($plugin);
        self::warnAboutThePreviousRefusal($plugin);
        self::validateOnlyTheReopenedFields($plugin);
        self::validateTheResend($plugin);
        self::writeOnlyTheReopenedFields($plugin);
        self::showModerationAndPublication($plugin);
        self::showTheModerationHistory();
        self::simplifyTheModerationForm($plugin);
        self::showTheChangeToTheModerator($plugin);
        self::warnTheOwnerOfTheReleasedFields($plugin);
        self::configureTheUpdatePeriod($plugin);
    }

    // Na fase de moderação do programa (mestras e festejos), a gestão libera ou fecha a atualização do cadastro
    // aprovado, com período opcional (Services\ApprovedUpdate::window).
    private static function configureTheUpdatePeriod(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('entity(EvaluationMethodConfiguration).validationErrors', function (&$errors) {
            /** @var \MapasCulturais\Entities\EvaluationMethodConfiguration $this */
            $errors += Services\ApprovedUpdate::periodErrors($this->{Services\ApprovedUpdate::FROM_KEY}, $this->{Services\ApprovedUpdate::UNTIL_KEY});
        });

        $app->hook('component(opportunity-phase-config-evaluation).documentary-config:before', function () use ($plugin) {
            $moderations = Plugin::isTheme() ? array_keys($plugin->programOpportunities()->moderations()) : [];

            if ($moderations) {
                $ids = htmlspecialchars(json_encode($moderations), ENT_QUOTES);
                $this->import('mdc-update-config');
                echo "<section v-if=\"{$ids}.includes(Number(phase.id))\" class=\"evaluation-section col-12\"><mdc-update-config :entity=\"phase\"></mdc-update-config></section>";
            }
        });
    }

    // No formulário da atualização do cadastro aprovado, o aviso de que só os campos liberados para a moderação mudam,
    // e os que deixaram de ser liberados aparecem bloqueados.
    private static function warnTheOwnerOfTheReleasedFields(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('mapas.printJsObject:before', function () use ($program) {
            $registration = $this->controller->requestedEntity ?? null;

            if (Plugin::isTheme() && $this->controller->id === 'registration' && $this->controller->action === 'registrationEdit'
                && $registration instanceof Registration && $program->includes($registration) && isset($this->jsObject['requestedEntity'])) {
                $this->jsObject['requestedEntity']['editableFields'] = Services\ApprovedUpdate::writable($registration);
            }
        });

        App::i()->hook('template(registration.registrationEdit.opportunity-header):after', function () use ($program) {
            $registration = $this->controller->requestedEntity ?? null;

            if (!Plugin::isTheme() || !$registration instanceof Registration || !$program->includes($registration)
                || Services\ApprovedUpdate::situationOf($registration) !== Services\ApprovedUpdate::OPEN) {
                return;
            }

            $html = fn (string $text) => htmlspecialchars($text, ENT_QUOTES);
            $text = i::__('Nesta atualização, só os campos liberados para a moderação podem ser alterados; os demais ficam bloqueados.');
            echo '<div class="mdc-approved-change mdc-approved-change--owner" v-pre role="note"><p class="mdc-approved-change__fields">' . $html($text) . '</p>';

            // Os motivos da tentativa anterior, reprovada.
            if ($reasons = Services\ApprovedUpdate::markOf($registration->id)['tentativaAnterior']['motivos'] ?? []) {
                echo '<p class="mdc-approved-change__fields"><strong>' . $html(i::__('Na tentativa anterior, estes dados não foram comprovados:')) . '</strong></p><ul class="mdc-approved-change__reasons">';

                foreach ($reasons as $reason) {
                    $motive = ($reason['motivo'] ?? '') !== '' ? ': ' . $html($reason['motivo']) : '';
                    echo '<li><strong>' . $html((string) ($reason['titulo'] ?? '')) . '</strong>' . $motive . '</li>';
                }

                echo '</ul>';
            }

            echo '</div>';
        });
    }

    // Na avaliação do cadastro já aprovado, a faixa acima da ficha com as datas e os campos alterados
    // (Services\ApprovedChange).
    private static function showTheChangeToTheModerator(Plugin $plugin): void
    {
        App::i()->hook('template(registration.evaluation.registration-evaluation-view):before', function ($entity = null) {
            $change = Plugin::isTheme() && $entity instanceof Registration ? Services\ApprovedChange::of($entity) : null;

            if (!$change) {
                return;
            }

            $dates = array_filter([
                i::__('Cadastrado em') => $change['registeredAt'],
                i::__('Aprovado em') => $change['approvedAt'],
                i::__('Alteração enviada em') => $change['sentAt'],
            ]);
            $changed = $change['changed'] ? i::__('Campos alterados: ') . implode(', ', $change['changed']) : i::__('Nenhum campo da ficha foi alterado.');
            $html = fn (string $text) => htmlspecialchars($text, ENT_QUOTES);

            echo '<div class="mdc-approved-change" v-pre role="note">';
            echo '<strong class="mdc-approved-change__title">' . $html(i::__('Alteração de cadastro')) . '</strong>';
            echo '<ul class="mdc-approved-change__dates">';

            foreach ($dates as $label => $date) {
                echo '<li>' . $html($label) . ' <b>' . $html($date) . '</b></li>';
            }

            echo '</ul><p class="mdc-approved-change__fields">' . $html($changed) . '</p></div>';
        });
    }

    // Na avaliação de cadastro do programa, o parecer de cada item fica só com Válida, Inválida e a justificativa
    // (moderation-form.js), e o envio diz o efeito: aprovar e publicar ou pedir ajuste; na alteração enviada, aprovar ou
    // reprovar a alteração (moderation-actions.js).
    private static function simplifyTheModerationForm(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('mapas.printJsObject:before', function () use ($plugin) {
            $controller = $this->controller;
            $registration = $controller->requestedEntity ?? null;

            if (Plugin::isTheme() && $controller->id === 'registration' && $controller->action === 'evaluation'
                && $registration instanceof Registration && $plugin->programOpportunities()->includes($registration)) {
                $update = (Services\ApprovedUpdate::markOf($registration->id)['situacao'] ?? null) === Services\ApprovedUpdate::MARK_SENT;
                $festivity = $plugin->programOpportunities()->isFestivityOpportunity($registration->opportunity);
                $this->jsObject['config']['mdcModerationForm'] = ($update ? [
                    'approve' => i::__('Aprovar alteração'),
                    'approveText' => $festivity ? i::__('As mudanças vão para a página do festejo no Calendário.') : i::__('As mudanças vão para o perfil na Rede.'),
                    'return' => i::__('Reprovar alteração'),
                    'returnText' => $festivity
                        ? i::__('A alteração inteira é reprovada: o festejo segue como foi aprovado e o responsável recebe os motivos.')
                        : i::__('A alteração inteira é reprovada: o cadastro segue como foi aprovado e a pessoa recebe os motivos.'),
                ] : [
                    'approve' => i::__('Aprovar e publicar'),
                    'approveText' => $festivity
                        ? i::__('O festejo será aprovado e publicado no Calendário de Festejos Populares.')
                        : i::__('O cadastro será aprovado e publicado na Rede Nacional de Mestras e Mestres.'),
                    'return' => i::__('Enviar pedido de ajuste'),
                    'returnText' => i::__('O cadastro volta para ajuste nos campos marcados como inválidos.'),
                ]) + [
                    'refuse' => (new Services\ModerationRefusal)->canRefuse($registration, App::i()->user) ? [
                        'label' => i::__('Recusar cadastro'),
                        'text' => $festivity
                            ? i::__('O cadastro do festejo será recusado e não poderá mais ser corrigido. O responsável recebe o motivo por e-mail.')
                            : i::__('O cadastro será recusado e não poderá mais ser corrigido. A Mestra ou o Mestre recebe o motivo por e-mail.'),
                        'reason' => i::__('Motivo da recusa'),
                        'cancel' => i::__('Cancelar'),
                        'confirm' => i::__('Recusar'),
                        'sending' => i::__('Recusando...'),
                        'required' => i::__('Informe o motivo da recusa.'),
                        'error' => i::__('Não foi possível recusar o cadastro.'),
                    ] : null,
                ];
            }
        });

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'documentary-evaluation-form' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-moderation-form', 'js/moderation-form.js', ['documentary-evaluation-form']);
            }

            if ($component === 'evaluation-actions' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-moderation-actions', 'js/moderation-actions.js', ['evaluation-actions']);
            }
        }, 1000);
    }

    // No programa, cada parecer é enviado uma vez só (Services\EvaluationSendGuard); na tela, uma ação por vez.
    private static function sendEachEvaluationOnce(Plugin $plugin): void
    {
        $app = App::i();
        $guard = new Services\EvaluationSendGuard;

        $app->hook('entity(RegistrationEvaluation).save:before', function () use ($plugin, $guard) {
            /** @var \MapasCulturais\Entities\RegistrationEvaluation $this */
            if ($this->id && $plugin->programOpportunities()->includes($this->registration)) {
                $guard->check($this);
            }
        });

        // Pelo formulário (Salvar, Concluir), o parecer já enviado não muda; `uid` inexistente vale como o usuário logado.
        $app->hook('POST(registration.<<saveEvaluation|saveEvaluationAndChangeStatus>>):before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            $registration = $this->requestedEntity;
            $user = (isset($this->postData['uid']) ? $app->repo('User')->find($this->postData['uid']) : null) ?? $app->user;

            if ($registration && !$user->is('guest') && $plugin->programOpportunities()->includes($registration) && Services\EvaluationSendGuard::isSentBy($registration->id, $user->id)) {
                $this->errorJson(Services\EvaluationSendGuard::message(), 403);
            }
        });

        // Na inscrição recusada, nenhum parecer é enviado.
        $app->hook('entity(RegistrationEvaluation).save:before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Entities\RegistrationEvaluation $this */
            $refused = fn () => (int) $app->conn->fetchOne('SELECT status FROM registration WHERE id = :id', ['id' => $this->registration->id]) === Registration::STATUS_NOTAPPROVED;

            if (Services\EvaluationSendGuard::isSending($this) && $plugin->programOpportunities()->includes($this->registration) && $refused()) {
                throw new PermissionDenied($app->user, $this, 'send', i::__('Este cadastro foi recusado.'));
            }
        });

        $app->hook('entity(Opportunity).sendUserEvaluations:before', function ($user) use ($plugin, $guard) {
            /** @var \MapasCulturais\Entities\Opportunity $this */
            if ($plugin->programOpportunities()->matches($this)) {
                $guard->refreshBatch($this, $user);
            }
        });

        // Na tela, uma ação por vez nos botões da avaliação (evaluation-submit-guard.js).
        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'evaluation-actions' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-evaluation-submit-guard', 'js/evaluation-submit-guard.js', ['evaluation-actions']);
            }
        }, 1000);
    }

    // No programa, o "não ok" é concluído e enviado só com campos que o dono consegue corrigir
    // (Services\Moderation::uncorrectable): pelas rotas, com a mensagem; no envio, por qualquer caminho.
    private static function refuseWhatTheOwnerCannotFix(Plugin $plugin): void
    {
        $app = App::i();

        // Concluir confere o parecer do pedido (`data`); enviar, o do pedido (`data.data`) e o gravado.
        $app->hook('POST(registration.<<saveEvaluation|saveEvaluationAndChangeStatus|sendEvaluation>>):before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            $registration = $this->requestedEntity;
            $sending = $this->action === 'sendEvaluation';

            if ($app->user->is('guest') || !$registration instanceof Registration || !$plugin->programOpportunities()->includes($registration)
                || (!$sending && ($this->urlData['status'] ?? null) !== 'evaluated')) {
                return;
            }

            $moderation = new Services\Moderation;
            $posted = (array) ($this->postData['data'] ?? []);
            $labels = $moderation->uncorrectable($registration, $sending ? (array) ($posted['data'] ?? []) : $posted);

            if ($sending) {
                array_push($labels, ...$moderation->uncorrectable($registration, (array) ($registration->getUserEvaluation($app->user)?->evaluationData ?? [])));
            }

            if ($labels) {
                $this->errorJson([Services\Moderation::uncorrectableMessage($labels)], 400);
            }
        });

        $app->hook('entity(RegistrationEvaluation).save:before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Entities\RegistrationEvaluation $this */
            if (Services\EvaluationSendGuard::isSending($this) && $plugin->programOpportunities()->includes($this->registration)
                && ($labels = (new Services\Moderation)->uncorrectable($this->registration, (array) $this->evaluationData))) {
                throw new PermissionDenied($app->user, $this, 'send', Services\Moderation::uncorrectableMessage($labels));
            }
        });
    }

    // O trabalho do moderador desabilitado volta para a fila da moderação (Services\ModerationQueue).
    private static function passOnTheDisabledModeratorsWork(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('entity(EvaluationMethodConfigurationAgentRelation).disable:after', function () use ($plugin) {
            /** @var \MapasCulturais\Entities\EvaluationMethodConfigurationAgentRelation $this */
            if ($plugin->programOpportunities()->matches($this->owner->opportunity)) {
                (new Services\ModerationQueue($plugin->programOpportunities()))->releaseFrom($this);
            }
        });

        // Antes de cada redistribuição da moderação, libera a fila da fase (ModerationQueue::releasePhase).
        $app->hook('job(' . \Opportunities\Jobs\RedistributeCommitteeRegistrations::SLUG . ').execute:before', function () use ($plugin) {
            /** @var \MapasCulturais\Entities\Job $this */
            $configuration = $this->evaluationMethodConfiguration ?? null;

            if ($plugin->programOpportunities()->isModeration($configuration)) {
                (new Services\ModerationQueue($plugin->programOpportunities()))->releasePhase($configuration);
            }
        });

        // As opções da fila, logo depois das comissões, só nas fases de moderação do programa com a distribuição automática.
        $app->hook('component(opportunity-phase-config-evaluation).documentary-config:before', function () use ($plugin) {
            $moderations = Plugin::isTheme() ? array_keys($plugin->programOpportunities()->moderations()) : [];

            if ($moderations) {
                $ids = htmlspecialchars(json_encode($moderations), ENT_QUOTES);
                $this->import('mdc-moderation-queue-config');
                echo "<section v-if=\"{$ids}.includes(Number(phase.id)) && phase.distributionConfiguration != 'deactivate'\" class=\"evaluation-section col-12\"><mdc-moderation-queue-config :entity=\"phase\"></mdc-moderation-queue-config></section>";
            }
        });
    }

    // Cada moderador ocupa uma só vaga na comissão: recusa no servidor e aviso na tela (Services\CommitteeMembership).
    private static function keepOnePlacePerModerator(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('entity(EvaluationMethodConfigurationAgentRelation).validationErrors', function (&$errors) use ($plugin) {
            /** @var \MapasCulturais\Entities\EvaluationMethodConfigurationAgentRelation $this */
            if ($this->isNew() && $plugin->programOpportunities()->matches($this->owner?->opportunity) && Services\CommitteeMembership::alreadyIn($this->owner, $this->group, $this->agent?->id)) {
                $errors['agent'] = [Services\CommitteeMembership::message()];
            }
        });

        $app->hook('component(<<*>>.<<*>>.opportunity-evaluation-committee).texts', function (&$texts) {
            $texts['mdcAlreadyInCommittee'] = Services\CommitteeMembership::message();
        });

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'opportunity-evaluation-committee' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-committee-duplicate-guard', 'js/committee-duplicate-guard.js', ['opportunity-evaluation-committee']);
            }
        }, 1000);
    }

    // Nas oportunidades do programa, o "não ok" da moderação devolve o cadastro ao dono em vez de recusá-lo.
    private static function returnRefusedRegistrations(Plugin $plugin): void
    {
        $app = App::i();

        // Guarda a avaliação em envio antes da aplicação do resultado.
        $sending = null;

        $app->hook('entity(RegistrationEvaluation).send:after', function () use (&$sending) {
            $sending = $this;
        }, 1);

        // A alteração enviada com "não ok" é reprovada inteira.
        $refusedUpdate = null;

        // Na autoaplicação, a avaliação documental recusada mantém o cadastro pendente; na alteração, aprovado como estava.
        $app->hook('evaluationMethod(documentary).consolidatedAutoApplicationResult', function (&$result) use (&$sending, &$refusedUpdate, $plugin) {
            if ($result === Registration::STATUS_INVALID && $sending && $plugin->programOpportunities()->includes($sending->registration)) {
                $registration = $sending->registration;

                if ($registration->status === Registration::STATUS_APPROVED && (Services\ApprovedUpdate::markOf($registration->id)['situacao'] ?? null) === Services\ApprovedUpdate::MARK_SENT) {
                    $result = Registration::STATUS_APPROVED;
                    $refusedUpdate = $sending;
                } else {
                    $result = Registration::STATUS_SENT;
                }

                // Sem mudança de status, a inscrição não é copiada para a fase seguinte.
                $registration->skipSync = true;
            }
        });

        $app->hook('entity(RegistrationEvaluation).send:after', function () use ($plugin, &$refusedUpdate) {
            /** @var \MapasCulturais\Entities\RegistrationEvaluation $this */
            $registration = $this->registration;

            if ($refusedUpdate === $this) {
                $refusedUpdate = null;
                (new Services\Moderation)->refuseUpdate($registration, $this);

                return;
            }

            if ($plugin->programOpportunities()->includes($registration) && $registration->status === Registration::STATUS_SENT) {
                (new Services\Moderation)->returnToOwner($registration, $this);
            }
        });
    }

    // No reenvio da correção ou da atualização: o passo no histórico, a avaliação de volta a quem avaliou e a confirmação.
    private static function reopenEvaluationOnResend(Plugin $plugin): void
    {
        $app = App::i();

        // O reenvio de um cadastro já recusado, lido no banco, não volta à moderação.
        $app->hook('entity(Registration).sendEditableFields:after', function () use ($app, $plugin) {
            /** @var Registration $this */
            $refused = fn () => (int) $app->conn->fetchOne('SELECT status FROM registration WHERE id = :id', ['id' => $this->id]) === Registration::STATUS_NOTAPPROVED;

            if ($plugin->programOpportunities()->includes($this) && !$refused()) {
                $update = $this->status === Registration::STATUS_APPROVED && Services\ApprovedUpdate::inProgress($this);

                if ($update) {
                    Services\ApprovedUpdate::mark($this, Services\ApprovedUpdate::MARK_SENT);
                }

                Services\Moderation::record($this, $update ? Services\Moderation::STEP_UPDATED : Services\Moderation::STEP_RESENT);
                $moderation = new Services\Moderation;
                $moderation->sendBackToValuers($this, update: $update);
                $moderation->confirmResend($this, $update);
            }
        });
    }

    // No cadastro novo da Mestra recusada, a recusa anterior com o motivo, acima do formulário
    // (registration-previous-refusal.js).
    private static function warnAboutThePreviousRefusal(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) use ($app, $plugin) {
            if ($component !== 'registration-edition' || !Plugin::isTheme() || $app->user->is('guest')) {
                return;
            }

            $registration = $this->controller->requestedEntity ?? null;

            if (!$registration instanceof Registration || $registration->status !== Registration::STATUS_DRAFT
                || !$plugin->fixedOpportunity()->includes($registration) || $registration->owner->user->id !== $app->user->id) {
                return;
            }

            $previous = (new Services\ModerationRefusal)->previousOf($registration);

            if (!$previous) {
                return;
            }

            $this->import('mc-alert');
            $this->jsObject['config']['mdcPreviousRefusal'] = $previous + [
                'title' => i::__('Seu cadastro anterior foi recusado.'),
                'text' => sprintf(i::__('Este é um cadastro novo. O cadastro %s foi recusado pela equipe da Rede em %s.'), $previous['number'], $previous['at']),
                'reasonLabel' => i::__('Motivo da recusa:'),
            ];
            $this->enqueueScript('components', 'mdc-registration-previous-refusal', 'js/registration-previous-refusal.js', ['registration-edition']);
        }, 1000);
    }

    // Cada envio do formulário do programa entra no histórico.
    private static function recordEachSend(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).send:after', function () use ($plugin) {
            /** @var Registration $this */
            if ($plugin->programOpportunities()->registrationPhaseOf($this->opportunity)) {
                Services\Moderation::record($this, Services\Moderation::STEP_SENT);
            }
        });
    }

    // A recusa desfeita entra no histórico; de volta a "Em análise" ou a "Rascunho", o parecer volta ao moderador e o
    // dono é avisado. Para "Aprovado", vale o aviso da aprovação.
    private static function reopenTheUndoneRefusal(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('entity(Registration).status(<<draft|sent|invalid|waitlist|approved>>)', function () use ($plugin) {
            /** @var Registration $this */
            $history = Services\Moderation::history($this);

            if (!$plugin->programOpportunities()->includes($this) || (end($history)['step'] ?? null) !== Services\Moderation::STEP_REFUSED) {
                return;
            }

            Services\Moderation::record($this, Services\Moderation::STEP_UNREFUSED, ['by' => App::i()->user->is('guest') ? null : App::i()->user->id]);

            if (in_array($this->status, [Registration::STATUS_SENT, Registration::STATUS_DRAFT], true)) {
                $moderation = new Services\Moderation;
                $moderation->sendBackToValuers($this, notify: false);
                $moderation->notifyUnrefused($this);
            }
        });
    }

    // Na correção do cadastro devolvido e na atualização do aprovado, dos erros de campo do formulário ficam só os dos
    // campos que o dono grava, nos metadados e no envio; os demais erros seguem.
    private static function validateOnlyTheReopenedFields(Plugin $plugin): void
    {

        $onlyReopened = function (array &$errors) use ($plugin) {
            /** @var Registration $this */
            $inUpdate = $this->status === Registration::STATUS_APPROVED && $this->editableFields && Services\ApprovedUpdate::inProgress($this);

            if (!$plugin->programOpportunities()->includes($this) || (!Services\Moderation::isPending($this) && !$inUpdate)) {
                return;
            }

            $reopened = Services\ApprovedUpdate::writable($this);
            $errors = array_filter($errors, function ($key) use ($reopened) {
                $name = preg_replace('/^file_/', 'rfc_', (string) $key);

                return !preg_match('/^(field|rfc)_\d+$/', $name) || in_array($name, $reopened, true);
            }, ARRAY_FILTER_USE_KEY);
        };

        // Roda depois das validações de campo no envio de Hooks\RegistrationForm.
        App::i()->hook('entity(Registration).<<validationErrors|sendValidationErrors>>', $onlyReopened, 100);
    }

    // Na correção aberta, o PUT, o PATCH e o POST gravam só os campos reabertos e o anexo só o reaberto; no cadastro
    // já aprovado, só os que seguem liberados para a comissão (Services\ApprovedUpdate::writable).
    private static function writeOnlyTheReopenedFields(Plugin $plugin): void
    {
        $app = App::i();

        $isOpen = fn (mixed $registration, $user = null): bool => $registration instanceof Registration && $registration->status > 0
            && $plugin->programOpportunities()->includes($registration) && $registration->canUser('sendEditableFields', $user);

        $app->hook('PUT(registration.single):data, PATCH(registration.single):data, POST(registration.index):data', function (&$data) use ($isOpen) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            if ($isOpen($this->requestedEntity)) {
                $data = array_intersect_key($data, array_flip([...Services\ApprovedUpdate::writable($this->requestedEntity), 'editableFields']));
            }
        });

        // As rotas de validação do core põem os dados na inscrição: na enviada, só os dos campos reabertos.
        $app->hook('POST(registration.<<validateEntity|validateProperties>>):before', function () use ($plugin, $isOpen) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            $registration = $this->requestedEntity;

            if ($registration instanceof Registration && $registration->status > 0 && $plugin->programOpportunities()->includes($registration)) {
                $open = $isOpen($registration) ? Services\ApprovedUpdate::writable($registration) : [];
                $this->postData = array_intersect_key($this->postData, array_flip($open));
            }
        });

        // O grupo do anexo e o grupo gravado no banco; a foto do festejo segue o campo de fotos.
        $isClosed = function (RegistrationFile $file, $user = null) use ($app, $isOpen): bool {
            $groups = array_filter([$file->group, $app->em->getUnitOfWork()->getOriginalEntityData($file)['group'] ?? null]);
            $keys = preg_grep('/^rfc_/', $groups);

            if (in_array(Services\FestivityPhotosField::GROUP, $groups, true) && $file->owner instanceof Registration) {
                $photos = array_map(fn ($field) => $field->fieldName, Services\FestivityPhotosField::fieldsOf($file->owner));
                array_push($keys, ...($photos ?: [Services\FestivityPhotosField::GROUP]));
            }

            return $keys && $isOpen($file->owner, $user) && array_diff($keys, Services\ApprovedUpdate::writable($file->owner));
        };

        // O arquivo aprovado guardado na alteração, e as miniaturas dele, não mudam nem saem por nenhuma rota.
        $app->hook('can(RegistrationFile.<<modify|remove|changePrivacy>>)', function ($user, &$result) {
            /** @var RegistrationFile $this */
            if (Services\ApprovedUpdateCopy::isKept($this->group) || Services\ApprovedUpdateCopy::isKept($this->parent?->group)) {
                $result = false;
            }
        }, 100);

        $app->hook('can(RegistrationFile.<<modify|remove>>)', function ($user, &$result) use ($isClosed) {
            /** @var RegistrationFile $this */
            if ($result && $isClosed($this, $user)) {
                $result = false;
            }
        }, 100);

        $app->hook('entity(RegistrationFile).save:before', function () use ($app, $isClosed) {
            /** @var RegistrationFile $this */
            if ($app->isAccessControlEnabled() && $isClosed($this)) {
                throw new PermissionDenied($app->user, $this, 'modify');
            }
        });
    }

    // Recusa no servidor o reenvio com erro nos campos reabertos, para quem pode reenviar.
    private static function validateTheResend(Plugin $plugin): void
    {
        App::i()->hook('POST(registration.sendEditableFields):before', function () use ($plugin) {
            /** @var \MapasCulturais\Controllers\Registration $this */
            $registration = $this->requestedEntity;

            if ($registration instanceof Registration && $plugin->programOpportunities()->includes($registration) && $registration->canUser('sendEditableFields')
                && ($errors = $registration->getSendValidationErrors())) {
                $this->errorJson($errors);
            }
        });
    }

    // No ponto da moderação da linha do tempo, o caminho do cadastro que o aviso da moderação põe na página.
    private static function showTheModerationHistory(): void
    {
        App::i()->hook('component(opportunity-phases-timeline).registration:end', function () {
            /** @var \MapasCulturais\Themes\BaseV2\Theme $this */
            if (Plugin::isTheme()) {
                $this->import('mdc-moderation-history');
                echo '<mdc-moderation-history v-if="item.__objectType == \'evaluationmethodconfiguration\'"></mdc-moderation-history>';
            }
        });
    }

    // No `tabs-alert`, acima das abas: para o dono e a gestão, o resultado da moderação; para a gestão do festejo, a
    // publicação. Corrigir e atualizar ficam só com o dono.
    private static function showModerationAndPublication(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('template(registration.view.single-tab):begin', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Themes\BaseV2\Theme $this */
            $registration = $this->controller->requestedEntity;

            if (!$registration instanceof Registration || !$plugin->programOpportunities()->includes($registration)) {
                return;
            }

            $isOwner = !$app->user->is('guest') && $registration->owner?->user?->id === $app->user->id;
            $isManager = !$isOwner && !$app->user->is('guest') && $registration->opportunity->canUser('@control');
            $moderation = null;

            // O selo do topo da ficha e o da linha do tempo dizem o mesmo que o aviso, no lugar de "Enviada".
            $label = function (string $text) {
                Services\ProgramVocabulary::apply(['Enviada' => $text]);
                $this->jsObject['config']['mdcModerationHistory']['label'] = $text;
            };

            if ($isOwner || $isManager) {
                $moderation = (new Services\Moderation)->pendingView($registration);

                if ($registration->status > Registration::STATUS_DRAFT) {
                    $this->jsObject['config']['mdcModerationHistory']['steps'] = Services\Moderation::history($registration);
                }

                if ($moderation) {
                    $label(i::__('Pendente de moderação'));
                }

                // Em análise: o aviso do que acontece depois.
                if (!$moderation && Services\Moderation::underReview($registration->status, $registration->editableFields, $registration->editSentTimestamp)) {
                    $label(i::__('Em análise'));
                    $moderation = ['status' => 'review'];
                }

                // Recusado: a data e o motivo da recusa.
                if (!$moderation && $registration->status === Registration::STATUS_NOTAPPROVED) {
                    $label(i::__('Recusado'));
                    $moderation = ['status' => 'refused', 'refusal' => (new Services\ModerationRefusal)->refusalOf($registration)];
                }

                // Aprovado com o certificado: nas mestras, o selo da mestra; no festejo, o do festejo publicado.
                if (!$moderation && $registration->status === Registration::STATUS_APPROVED) {
                    $festivity = $plugin->programOpportunities()->isFestivityOpportunity($registration->opportunity)
                        ? Services\FestivityPublication::publishedEventOf($registration)
                        : null;
                    $seal = $festivity
                        ? $plugin->festivitySeal()->relationOf($festivity)
                        : ($plugin->fixedOpportunity()->includes($registration) ? $plugin->programSeal()->relationOf($registration) : null);

                    if ($seal) {
                        $label(i::__('Aprovado'));
                        $moderation = ['status' => 'approved', 'certificateUrl' => $seal->singleUrl];

                        $moderation['updatedAt'] = Services\ApprovedVersion::updatedAtOf([$registration->id])[$registration->id] ?? null;

                        if (!$festivity && (new Services\MasterPortfolio)->canBeGeneratedBy($app->user, $registration)) {
                            $moderation['cardUrl'] = $app->createUrl('mdc', 'idCard', [$registration->id]);
                            $moderation['portfolioUrl'] = $app->createUrl('mdc', 'portfolio', [$registration->id]);
                        }

                        $mark = Services\ApprovedUpdate::markOf($registration->id);

                        if (($mark['situacao'] ?? null) === Services\ApprovedUpdate::MARK_REFUSED) {
                            $moderation['refusedChange'] = ['at' => date('d/m/Y', strtotime($mark['concluidaEm'] ?? 'now')), 'reasons' => $mark['motivos'] ?? []];
                        }

                        if ($isOwner && ($update = Services\ApprovedUpdate::situationOf($registration))) {
                            $window = Services\ApprovedUpdate::window($registration);
                            $moderation['update'] = ['id' => $registration->id, 'situation' => $update, 'editUrl' => Services\ApprovedUpdate::editUrl($registration), 'opensAt' => $window['opensAt'], 'closedAt' => $window['closedAt']];
                        }
                    }
                }
            }

            // Para a gestão, a situação da publicação do festejo e o "Publicar de novo".
            $publication = $plugin->programOpportunities()->registrationPhaseOf($registration->opportunity) instanceof Services\FestivityOpportunity
                && Services\Curators::includes()
                ? Services\FestivityPublication::view(Services\FestivityPublication::stateOf($registration->id))
                : null;

            if (!$moderation && !$publication) {
                return;
            }

            $blocks = '';

            if ($moderation) {
                $moderation['festivity'] = $plugin->programOpportunities()->isFestivityOpportunity($registration->opportunity);
                $moderation['manager'] = $isManager;

                if ($isManager) {
                    unset($moderation['editUrl']);
                }

                $this->import('mdc-moderation-notice');
                $json = htmlspecialchars(json_encode($moderation), ENT_QUOTES);
                $blocks .= "<mdc-moderation-notice :moderation=\"{$json}\"></mdc-moderation-notice>";
            }

            if ($publication) {
                $this->import('mdc-festivity-publication');
                $json = htmlspecialchars(json_encode($publication + ['id' => $registration->id]), ENT_QUOTES);
                $blocks .= "<mdc-festivity-publication :publication=\"{$json}\"></mdc-festivity-publication>";
            }

            // Um só espaço de aviso acima das abas, com o aviso do dono e o bloco da gestão.
            echo "<template #tabs-alert>{$blocks}</template>";
        });
    }
}
