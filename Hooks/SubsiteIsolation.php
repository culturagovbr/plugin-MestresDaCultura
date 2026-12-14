<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\API;
use MapasCulturais\ApiQuery;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;

/**
 * Fora do subsite dos Mestres, o programa leva ao seu subsite.
 */
final class SubsiteIsolation
{
    // Fora do subsite dos Mestres, as oportunidades do programa saem da busca e da home, e as páginas delas, das
    // inscrições, dos festejos e dos certificados vão para o subsite.
    static function keepTheProgramOnItsSite(Plugin $plugin): void
    {
        $app = App::i();
        $fixedOpportunity = $plugin->fixedOpportunity();
        $program = $plugin->programOpportunities();
        $elsewhere = fn (): bool => $fixedOpportunity->isConfigured()
            && ($fixed = $fixedOpportunity->get())
            && !Services\SubsiteRedirect::isCurrent($fixed->subsite);

        $app->hook('ApiQuery(Opportunity).params', function (&$params) use ($app, $program, $elsewhere) {
            /** @var ApiQuery $this */
            if ($this->parentQuery || !$app->request?->isAjax() || !$elsewhere()) {
                return;
            }

            $referer = $app->request->getReferer();
            $referer = strtok(is_array($referer) ? ($referer[0] ?? '') : (string) $referer, '?#');

            if (!in_array($referer, [$app->createUrl('site', 'index'), $app->createUrl('search', 'opportunities')], true)) {
                return;
            }

            $hidden = API::NOT_IN($program->ids());
            $params['id'] = isset($params['id']) ? API::AND($params['id'], $hidden) : $hidden;
        });

        $app->hook('GET(<<opportunity|registration>>.<<*>>):before', function () use ($app, $program, $fixedOpportunity, $elsewhere) {
            $entity = $this->requestedEntity;
            $opportunity = $entity instanceof Registration ? $entity->opportunity : $entity;

            if (!$opportunity instanceof Opportunity || !$program->matches($opportunity) || !$elsewhere()) {
                return;
            }

            $app->redirect(Services\SubsiteRedirect::urlOn($fixedOpportunity->get()->subsite, $this));
        });

        // O evento de outro subsite abre no subsite dele; o festejo, também fora do subsite dos Mestres.
        $app->hook('GET(event.<<single|edit>>):before', function () use ($app) {
            $event = $this->requestedEntity;

            if ($event instanceof Event && $event->id && (Plugin::isTheme() || Plugin::isFestivity($event)) && !Services\SubsiteRedirect::isCurrent($event->subsite)) {
                $app->redirect(Services\SubsiteRedirect::urlOn($event->subsite, $this));
            }
        });

        $app->hook('GET(seal.<<sealRelation|printSealRelation>>):before', function () use ($app, $plugin, $fixedOpportunity, $elsewhere) {
            $seal = $app->repo('SealRelation')->find((int) ($this->data['id'] ?? 0))?->seal;

            if ($seal && ($plugin->programSeal()->isTheProgramSeal($seal) || $plugin->festivitySeal()->isTheFestivitySeal($seal)) && $elsewhere()) {
                $app->redirect(Services\SubsiteRedirect::urlOn($fixedOpportunity->get()->subsite, $this));
            }
        });
    }
}
