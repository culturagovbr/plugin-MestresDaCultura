<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;

/**
 * A aprovação na fase de cadastro do programa: nas mestras, o selo, os dados públicos e o aviso com o certificado.
 * Nos festejos, nas outras fases e fora do programa, a aprovação não tem efeito aqui.
 */
class ProgramApproval
{
    function __construct(
        private ProgramOpportunities $program = new ProgramOpportunities(),
        private ProgramSeal $seal = new ProgramSeal(),
    ) {
    }

    // Nesta ordem: o selo, os dados públicos e o aviso com o link do certificado.
    function approve(Registration $registration): void
    {
        if ($this->isMastersRegistrationPhase($registration)) {
            $this->seal->apply($registration);
            (new MasterPublicData)->publish($registration);
            (new Moderation)->notifyApproved($registration, $this->seal->relationOf($registration)?->singleUrl);
        }
    }

    // O cadastro deixou de estar aprovado ou foi excluído aprovado.
    function revoke(Registration $registration): void
    {
        if ($this->isMastersRegistrationPhase($registration)) {
            $this->seal->remove($registration);
            (new MasterPublicData)->clear($registration->owner);
        }
    }

    // A inscrição está na fase de cadastro (a raiz) da oportunidade das mestras.
    private function isMastersRegistrationPhase(Registration $registration): bool
    {
        $program = $this->program->of($registration->opportunity);

        return $program !== null && !$program instanceof FestivityOpportunity && $program->get()?->id === $registration->opportunity->id;
    }
}
