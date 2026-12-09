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
    // Nos dois programas, por fim, o passo no histórico da moderação.
    function approve(Registration $registration): void
    {
        if (isset(self::$refusedUpdates[$registration->id])) {
            unset(self::$refusedUpdates[$registration->id]);

            return;
        }

        $program = $this->program->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration, approving: true);
        } elseif ($program) {
            ApprovedVersion::writeMaster($registration);
            $this->seal->apply($registration);
            ApprovedUpdate::forget($registration->id);
            (new MasterPublicData)->publish($registration);
            (new Moderation)->notifyApproved($registration, $this->seal->relationOf($registration)?->singleUrl);
        }

        if ($program) {
            Moderation::record($registration, Moderation::STEP_APPROVED);

            if (ApprovedUpdate::inProgress($registration)) {
                ApprovedUpdate::mark($registration, ApprovedUpdate::MARK_APPROVED);
                ApprovedUpdateCopy::discard($registration);
            }
        }
    }

    /** @var array<int, true> as inscrições com a alteração reprovada nesta requisição: seguem aprovadas como estavam */
    private static array $refusedUpdates = [];

    // A alteração reprovada mantém o cadastro aprovado sem aprovar de novo; `$refusing` falso tira a marca.
    static function refuseUpdate(Registration $registration, bool $refusing = true): void
    {
        if ($refusing) {
            self::$refusedUpdates[$registration->id] = true;
        } else {
            unset(self::$refusedUpdates[$registration->id]);
        }
    }

    // O cadastro deixou de estar aprovado.
    function revoke(Registration $registration): void
    {
        $this->takeOffTheAir($registration);
    }

    // Tira do ar: o festejo sai do Calendário; a mestra perde o selo e os dados públicos, salvo com outro cadastro no ar.
    private function takeOffTheAir(Registration $registration): void
    {
        $program = $this->program->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration);
        } elseif ($program) {
            ApprovedUpdate::forget($registration->id);

            if (!ApprovedVersion::anotherIsPublic($registration)) {
                $this->seal->remove($registration);
                (new MasterPublicData)->clear($registration->owner);
            }
        }
    }

    // O cadastro vai ser excluído: o festejo vai para a lixeira; a mestra no ar perde o selo e os dados públicos.
    function removing(Registration $registration): void
    {
        $program = $this->program->registrationPhaseOf($registration->opportunity);

        if ($program instanceof FestivityOpportunity) {
            $this->publication->sync($registration, removing: true);
        } elseif ($program && ApprovedVersion::isPublic($registration)) {
            $this->takeOffTheAir($registration);
        }
    }
}
