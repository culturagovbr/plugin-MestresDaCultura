<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;

/**
 * A aprovação na fase de cadastro do programa: nas mestras, o selo, os dados públicos e o aviso com o certificado; nos
 * festejos, o evento publicado e o aviso, a cada aprovação (FestivityPublication). Nas outras fases, sem efeito aqui.
 */
class ProgramApproval
{
    function __construct(
        private ProgramOpportunities $program = new ProgramOpportunities(),
        private ProgramSeal $seal = new ProgramSeal(),
        private FestivityPublication $publication = new FestivityPublication(),
    ) {
    }

    // Nas mestras, nesta ordem: a versão aprovada, o selo, os dados públicos e o aviso com o link do certificado.
    function approve(Registration $registration): void
    {
        $program = $this->program->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration, approving: true);
        } elseif ($program) {
            ApprovedVersion::writeMaster($registration);
            $this->seal->apply($registration);
            (new MasterPublicData)->publish($registration);
            (new Moderation)->notifyApproved($registration, $this->seal->relationOf($registration)?->singleUrl);
        }
    }

    // O cadastro deixou de estar aprovado.
    function revoke(Registration $registration): void
    {
        $program = $this->program->registrationPhaseOf($registration->opportunity);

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
        $program = $this->program->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration, removing: true);
        } elseif ($program && $registration->status === Registration::STATUS_APPROVED) {
            $this->revoke($registration);
        }
    }
}
