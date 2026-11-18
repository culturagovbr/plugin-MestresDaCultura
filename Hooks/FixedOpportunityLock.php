<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\App;
use MapasCulturais\Entities\EvaluationMethodConfiguration;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\i;

/**
 * Oportunidades do programa: nenhuma outra no subsite dos Mestres, estrutura alterada só pelo saasSuperAdmin e
 * importação completa.
 */
final class FixedOpportunityLock
{
    /** Chave que marca, no arquivo exportado, as oportunidades do programa (ver completeOpportunityImport). */
    private const IMPORT_MARK = 'mdcOpportunity';

    static function register(Plugin $plugin): void
    {
        self::blockOpportunityBrowsing($plugin);
        self::protectFixedOpportunity($plugin);
        self::lockFixedOpportunityStructure($plugin);
        self::completeOpportunityImport($plugin);
    }

    private static function blockOpportunityBrowsing(Plugin $plugin): void
    {
        $app = \MapasCulturais\App::i();

        // No subsite, só o saasSuperAdmin cria oportunidade nova.
        $app->hook('entity(Opportunity).canUser(create)', function ($user, &$result) {
            /** @var Opportunity $this */
            if (!$this->id && Plugin::isTheme() && !$user->is('saasSuperAdmin')) {
                $result = false;
            }
        });

        // No subsite, só o saasSuperAdmin lista oportunidades.
        $app->hook('GET(<<search|panel>>.opportunities):before', function () use ($app) {
            if (Plugin::isTheme() && !$app->user->is('saasSuperAdmin')) {
                $app->pass();
            }
        });

        // No subsite, abrem as oportunidades do programa e as fases delas; o saasSuperAdmin abre as do subsite dos
        // Mestres.
        $isOpen = function (?Opportunity $opportunity) use ($app, $plugin): bool {
            if ($app->user->is('saasSuperAdmin')) {
                return !$opportunity || $opportunity->subsite?->id === $plugin->fixedOpportunity()->subsiteId();
            }

            return $plugin->programOpportunities()->matches($opportunity);
        };

        // A oportunidade vem no endereço ou, em ações como reabrir avaliações, em `opportunityId`.
        $app->hook('ALL(opportunity.<<*>>):before', function () use ($app, $isOpen) {
            $requested = $this->urlData['id'] ?? $this->data['opportunityId'] ?? null;

            if (Plugin::isTheme() && $requested && (!is_scalar($requested) || !$isOpen($app->repo('Opportunity')->find((int) $requested)))) {
                $app->pass();
            }
        });

        // As ações de API do controlador conferem cada oportunidade pedida, em `@opportunity` e em `id`.
        $app->hook('API(opportunity.<<*>>):before', function () use ($app, $isOpen) {
            if (!Plugin::isTheme()) {
                return;
            }

            foreach (['@opportunity', 'id'] as $key) {
                $requested = $this->data[$key] ?? null;

                if ($requested === null) {
                    continue;
                }

                $id = is_scalar($requested) ? (int) $requested : 0;
                $malformed = !is_scalar($requested) || ($key === '@opportunity' && !is_numeric($requested));

                if ($malformed || ($id > 0 && !$isOpen($app->repo('Opportunity')->find($id)))) {
                    $app->pass();
                }
            }
        });
    }

    // As oportunidades do programa só são arquivadas, excluídas, despublicadas ou clonadas pelo saasSuperAdmin.
    private static function protectFixedOpportunity(Plugin $plugin): void
    {
        $app = App::i();
        $guard = new Services\FixedOpportunityGuard($plugin->programOpportunities());

        $app->hook('entity(Opportunity).canUser(<<archive|remove|destroy|unpublish>>)', function ($user, &$result) use ($guard) {
            /** @var Opportunity $this */
            if ($guard->locks($this, $user)) {
                $result = false;
            }
        });

        // A configuração de avaliação do programa também não é excluída.
        $app->hook('entity(EvaluationMethodConfiguration).canUser(<<remove|destroy>>)', function ($user, &$result) use ($guard) {
            if ($guard->locks($this->opportunity, $user)) {
                $result = false;
            }
        });

        // As raízes do programa só saem do ar pelo saasSuperAdmin.
        $app->hook('entity(Opportunity).setStatus(<<*>>)', function ($status) use ($app, $guard) {
            /** @var Opportunity $this */
            if ($status <= 0 && $this->status > 0 && $app->isAccessControlEnabled() && $guard->locks($this, $app->user) && $guard->isRoot($this)) {
                throw new PermissionDenied($app->user, $this, 'unpublish');
            }
        });

        // Com login, clonar, gerar modelo e tornar modelo público são recusados nas oportunidades do programa.
        $app->hook('ALL(opportunity.<<duplicate|generatemodel|generateopportunity|modelpublic>>):before', function () use ($app, $guard) {
            if (!$app->user->is('guest') && $guard->locks($this->requestedEntity, $app->user)) {
                throw new PermissionDenied($app->user, $this->requestedEntity, $this->action);
            }
        });

        // A classe `mdc-structure-locked` deixa o tema esconder os botões e a configuração travados.
        $app->hook('GET(opportunity.<<edit|single|formbuilder>>):before', function () use ($app, $guard) {
            if ($guard->locks($this->requestedEntity, $app->user)) {
                $app->view->bodyClasses[] = 'mdc-structure-locked';
            }
        });
    }

    // Fases, datas e formulário das oportunidades do programa só mudam pelo saasSuperAdmin; na comissão, o gestor
    // inclui e desabilita moderadores, sem excluir nem reabrir.
    private static function lockFixedOpportunityStructure(Plugin $plugin): void
    {
        $app = App::i();
        $guard = new Services\FixedOpportunityGuard($plugin->programOpportunities());

        // Fase nova (oportunidade filha ou configuração de avaliação) não é criada nas oportunidades do programa.
        $app->hook('entity(<<Opportunity|EvaluationMethodConfiguration>>).canUser(create)', function ($user, &$result) use ($guard) {
            $opportunity = $this instanceof Opportunity ? $this : $this->opportunity;

            if (!$this->id && $guard->locks($opportunity, $user)) {
                $result = false;
            }
        });

        // Trava os campos e os anexos do formulário.
        $app->hook('entity(Opportunity).canUser(modifyRegistrationFields)', function ($user, &$result) use ($guard) {
            /** @var Opportunity $this */
            if ($guard->locks($this, $user)) {
                $result = false;
            }
        });

        $app->hook('entity(RegistrationStep).canUser(<<create|modify|remove|destroy>>)', function ($user, &$result) use ($guard) {
            if ($guard->locks($this->opportunity, $user)) {
                $result = false;
            }
        });

        $app->hook('entity(EvaluationMethodConfigurationAgentRelation).canUser(<<remove|destroy>>)', function ($user, &$result) use ($guard) {
            if ($guard->locks($this->owner->opportunity, $user)) {
                $result = false;
            }
        });

        $app->hook('entity(EvaluationMethodConfigurationAgentRelation).reopen:before', function () use ($app, $guard) {
            if ($app->isAccessControlEnabled() && $guard->locks($this->owner->opportunity, $app->user)) {
                throw new PermissionDenied($app->user, $this, 'reopen');
            }
        });

        // Reabrir avaliações pela oportunidade e importar campos são recusados nas oportunidades do programa.
        $app->hook('POST(opportunity.<<importfields|reopenevaluations>>):before', function () use ($app, $guard) {
            $id = strtolower($this->action) === 'importfields' ? ($this->urlData['id'] ?? 0) : ($this->data['opportunityId'] ?? 0);
            $opportunity = $app->repo('Opportunity')->find((int) $id);

            if ($guard->locks($opportunity, $app->user)) {
                throw new PermissionDenied($app->user, $opportunity, $this->action);
            }
        });

        // Cada data mudada em relação à gravada é recusada: erro de validação na tela e recusa ao salvar.
        $lockedDates = function (Opportunity|EvaluationMethodConfiguration $entity) use ($app, $guard): array {
            $opportunity = $entity instanceof Opportunity ? $entity : $entity->opportunity;

            if (!$app->isAccessControlEnabled() || !$guard->locks($opportunity, $app->user)) {
                return [];
            }

            return $guard->changedDates($entity);
        };

        $message = i::__('Só a administração da plataforma altera as datas do programa.');

        $app->hook('entity(<<Opportunity|EvaluationMethodConfiguration>>).validationErrors', function (&$errors) use ($lockedDates, $message) {
            foreach ($lockedDates($this) as $property) {
                $errors[$property][] = $message;
            }
        });

        $app->hook('entity(<<Opportunity|EvaluationMethodConfiguration>>).save:before', function () use ($app, $lockedDates, $message) {
            if ($lockedDates($this)) {
                throw new PermissionDenied($app->user, $this, 'modify', $message);
            }
        });
    }

    // A importação das oportunidades do programa traz a autoaplicação de resultados, os campos que o avaliador vê, o
    // fluxo contínuo e os anexos que vão ao evento, e publica o resultado; a comissão fica de fora.
    private static function completeOpportunityImport(Plugin $plugin): void
    {
        $app = App::i();

        // A marca vai na exportação da fase de avaliação das oportunidades do programa.
        $app->hook('evaluationMethod(<<*>>).export:after', function (&$result) use ($plugin) {
            /** @var \MapasCulturais\Entities\EvaluationMethodConfiguration $this */
            if ($plugin->programOpportunities()->matches($this->opportunity)) {
                $files = Services\FestivityFiles::marked($this->opportunity->firstPhase);
                $result[self::IMPORT_MARK] = [
                    'isContinuousFlow' => (bool) $this->opportunity->firstPhase->isContinuousFlow,
                    'hasEndDate' => (bool) $this->opportunity->firstPhase->hasEndDate,
                ] + ($files ? ['eventFiles' => $files] : []);
            }
        });

        // No arquivo com a marca, a fase de avaliação e a oportunidade importadas recebem o que o exportador gravou.
        $app->hook('evaluationMethod(<<*>>).import:after', function (&$data) {
            /** @var \MapasCulturais\Entities\EvaluationMethodConfiguration $this */
            $mark = $data[self::IMPORT_MARK] ?? null;

            if (!$mark) {
                return;
            }

            foreach (['autoApplicationAllowed', 'publishEvaluationDetails', 'publishValuerNames', 'infos'] as $prop) {
                if (array_key_exists($prop, $data)) {
                    $this->$prop = $data[$prop];
                }
            }

            $opportunity = $this->opportunity;
            $opportunity->avaliableEvaluationFields = $data['avaliableEvaluationFields'] ?? [];
            $opportunity->save(true);

            if (isset($mark['eventFiles'])) {
                $first = $opportunity->firstPhase;
                $first->{Services\FestivityFiles::MARK} = Services\FestivityFiles::valid($first, (array) $mark['eventFiles']);
                $first->save(true);
            }

            // Todas as fases recebem o fluxo contínuo e a data de término marcados.
            foreach ($opportunity->allPhases as $phase) {
                $phase->isContinuousFlow = $mark['isContinuousFlow'];
                $phase->hasEndDate = $mark['hasEndDate'];
                $phase->save(true);
            }

            // A oportunidade importada nasce com o resultado publicado: cada resultado aparece ao inscrito assim que aplicado.
            $opportunity->publishRegistrations();
        });

        // A marca dos anexos que vão ao evento só vem da importação.
        $app->hook('<<PATCH|PUT>>(opportunity.single):data, POST(opportunity.index):data', function (&$data) {
            unset($data[Services\FestivityFiles::MARK]);
        });
    }
}
