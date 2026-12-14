<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;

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
        if (self::refusingUpdate($registration)) {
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
            $updating = ApprovedUpdate::inProgress($registration);
            Moderation::record($registration, $updating ? Moderation::STEP_UPDATE_APPROVED : Moderation::STEP_APPROVED);

            if ($updating) {
                ApprovedUpdate::mark($registration, ApprovedUpdate::MARK_APPROVED);
                ApprovedUpdateCopy::discard($registration);
            }
        }
    }

    // A alteração enviada cujo parecer enviado mais recente tem "não ok": segue aprovada como estava, sem aprovar de novo.
    static function refusingUpdate(Registration $registration): bool
    {
        if ((ApprovedUpdate::markOf($registration->id)['situacao'] ?? null) !== ApprovedUpdate::MARK_SENT) {
            return false;
        }

        $data = App::i()->conn->fetchOne(
            'SELECT evaluation_data FROM registration_evaluation WHERE registration_id = :id AND status = :sent ORDER BY sent_timestamp DESC NULLS LAST, id DESC LIMIT 1',
            ['id' => $registration->id, 'sent' => RegistrationEvaluation::STATUS_SENT]
        );
        $items = $data === false ? [] : (array) json_decode((string) $data, true);

        return in_array('invalid', array_map(fn ($item) => is_array($item) ? ($item['evaluation'] ?? null) : null, $items), true);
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
