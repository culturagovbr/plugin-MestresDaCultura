<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;

/**
 * A oportunidade dos festejos: raiz, diferente da das mestras e no subsite dela. Sem a chave, fica desligada em
 * silêncio; com outra configuração, é ignorada com um aviso por requisição.
 */
class FestivityOpportunity extends FixedOpportunity
{
    const CONFIG_KEY = 'mdc.festivityOpportunityId';

    const NOT_FOUND_MESSAGE = 'MDC: a oportunidade dos festejos %d não existe nesta instalação. Confira MDC_FESTIVITY_OPPORTUNITY_ID.';

    /** A conferência da requisição, pelo id dos festejos e pelo das mestras. */
    private static array $checked = [];

    function get(): ?Opportunity
    {
        $id = $this->configuredId();

        if (!$id) {
            return null;
        }

        $masters = new FixedOpportunity();
        $key = "{$id}:{$masters->configuredId()}";

        if ((self::$checked[$key] ?? null) === false) {
            return null;
        }

        $opportunity = parent::get();
        self::$checked[$key] ??= $opportunity !== null && $this->isValid($opportunity, $masters);

        return self::$checked[$key] ? $opportunity : null;
    }

    private function isValid(Opportunity $opportunity, FixedOpportunity $masters): bool
    {
        $problem = match (true) {
            !$masters->isConfigured() || !$masters->get() => 'está configurada sem a oportunidade das mestras',
            $masters->matches($opportunity) => 'é a oportunidade das mestras ou uma fase dela',
            $masters->get()->firstPhase?->id === $opportunity->id => 'tem a oportunidade das mestras como fase',
            (bool) $opportunity->parent => 'é uma fase; vale só a oportunidade raiz',
            $opportunity->subsite?->id !== FixedOpportunity::configuredSubsiteId() => 'está fora do subsite da oportunidade das mestras',
            default => null,
        };

        if ($problem) {
            App::i()->log->warning(sprintf('MDC: a oportunidade dos festejos %d %s. Confira MDC_FESTIVITY_OPPORTUNITY_ID.', $opportunity->id, $problem));
        }

        return !$problem;
    }
}
