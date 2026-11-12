<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;

/**
 * A aprovação na fase de cadastro do programa: nas mestras, o selo, os dados públicos e o aviso com o certificado; nos
 * festejos, o evento publicado e, na primeira vez, o aviso (FestivityPublication). Nas outras fases, sem efeito aqui.
 */
class ProgramApproval
{
    function __construct(
        private ProgramOpportunities $program = new ProgramOpportunities(),
        private ProgramSeal $seal = new ProgramSeal(),
        private FestivityPublication $publication = new FestivityPublication(),
    ) {
    }

    // Nas mestras, nesta ordem: o selo, os dados públicos e o aviso com o link do certificado.
    function approve(Registration $registration): void
    {
        $program = $this->registrationPhaseOf($registration);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration);
        } elseif ($program) {
            $this->seal->apply($registration);
            (new MasterPublicData)->publish($registration);
            (new Moderation)->notifyApproved($registration, $this->seal->relationOf($registration)?->singleUrl);
        }
    }

    // O cadastro deixou de estar aprovado.
    function revoke(Registration $registration): void
    {
        $program = $this->registrationPhaseOf($registration);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration);
        } elseif ($program) {
            $this->seal->remove($registration);
            (new MasterPublicData)->clear($registration->owner);
        }
    }

    // O cadastro vai ser excluído: o festejo vai para a lixeira; a mestra aprovada perde o selo e os dados públicos.
    function removing(Registration $registration): void
    {
        $program = $this->registrationPhaseOf($registration);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration, removing: true);
        } elseif ($program && $registration->status === Registration::STATUS_APPROVED) {
            $this->revoke($registration);
        }
    }

    // A oportunidade do programa cuja fase de cadastro (a raiz) recebeu a inscrição.
    private function registrationPhaseOf(Registration $registration): ?FixedOpportunity
    {
        $program = $this->program->of($registration->opportunity);

        return $program?->get()?->id === $registration->opportunity->id ? $program : null;
    }
}
