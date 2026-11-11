<?php

namespace MDC\Services;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;

/**
 * As oportunidades do programa: a das mestras e a dos festejos, com as fases de cada uma. Sem a dos festejos
 * configurada, é só a das mestras.
 */
class ProgramOpportunities
{
    function __construct(
        private FixedOpportunity $masters = new FixedOpportunity(),
        private FestivityOpportunity $festivities = new FestivityOpportunity(),
    ) {
    }

    /** @return FixedOpportunity[] */
    function all(): array
    {
        return [$this->masters, $this->festivities];
    }

    // A oportunidade do programa de que esta é a raiz ou uma fase; null fora do programa.
    function of(?Opportunity $opportunity): ?FixedOpportunity
    {
        foreach ($this->all() as $candidate) {
            if ($candidate->matches($opportunity)) {
                return $candidate;
            }
        }

        return null;
    }

    function matches(?Opportunity $opportunity): bool
    {
        return $this->of($opportunity) !== null;
    }

    function includes(Registration $registration): bool
    {
        return $this->matches($registration->opportunity);
    }

    /**
     * As duas oportunidades e as fases delas, em qualquer status.
     *
     * @return int[]
     */
    function ids(): array
    {
        return array_values(array_unique([...$this->masters->ids(), ...$this->festivities->ids()]));
    }
}
