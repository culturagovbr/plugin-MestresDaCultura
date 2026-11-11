<?php

namespace MDC\Services;

use MapasCulturais\Entities\EvaluationMethodConfiguration;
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

    /** @return FixedOpportunity[] as que têm a chave configurada */
    private function configured(): array
    {
        return array_filter($this->all(), fn (FixedOpportunity $candidate) => $candidate->isConfigured());
    }

    // A oportunidade do programa de que esta é a raiz ou uma fase; null fora do programa. Não avisa no log sem chave.
    function of(?Opportunity $opportunity): ?FixedOpportunity
    {
        foreach ($this->configured() as $candidate) {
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

    /** @return array<int, EvaluationMethodConfiguration> a configuração da moderação de cada oportunidade, pelo id */
    function moderations(): array
    {
        $moderations = [];

        foreach ($this->configured() as $candidate) {
            $configuration = $candidate->get()?->evaluationMethodConfiguration;

            if ($configuration) {
                $moderations[$configuration->id] = $configuration;
            }
        }

        return $moderations;
    }

    function isModeration(?EvaluationMethodConfiguration $configuration): bool
    {
        return $configuration !== null && isset($this->moderations()[$configuration->id]);
    }

    // O usuário logado controla alguma oportunidade do programa.
    function controlsAny(): bool
    {
        foreach ($this->configured() as $candidate) {
            if ($candidate->get()?->canUser('@control')) {
                return true;
            }
        }

        return false;
    }

    /** @return int[] as oportunidades do programa que o usuário logado não controla, com as fases */
    function uncontrolledIds(): array
    {
        $ids = [];

        foreach ($this->configured() as $candidate) {
            $opportunity = $candidate->get();

            if ($opportunity && !$opportunity->canUser('@control')) {
                array_push($ids, ...$candidate->ids());
            }
        }

        return $ids;
    }

    /**
     * As duas oportunidades e as fases delas, em qualquer status.
     *
     * @return int[]
     */
    function ids(): array
    {
        $ids = array_map(fn (FixedOpportunity $candidate) => $candidate->ids(), $this->configured());

        return array_values(array_unique(array_merge(...$ids)));
    }
}
