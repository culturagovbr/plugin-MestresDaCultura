<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\UserInterface;

/**
 * A recusa do cadastro devolvido (sem resposta ou reenviado), pelo moderador designado ou pela gestão: status 3,
 * edição fechada, parecer enviado, passo no histórico com quem recusou e o motivo, e o aviso ao dono.
 */
class ModerationRefusal
{
    const REASON_LIMIT = 2000;

    function __construct(
        private ProgramOpportunities $program = new ProgramOpportunities(),
        private FixedOpportunity $masters = new FixedOpportunity(),
    ) {
    }

    /** @return ?array{number: string, at: ?string, reason: string} a última recusa de outro cadastro da pessoa na oportunidade */
    function previousOf(Registration $registration): ?array
    {
        $row = App::i()->conn->fetchAssociative(
            'SELECT r.number, m.value FROM registration r
               JOIN agent a ON a.id = r.agent_id
               LEFT JOIN registration_meta m ON m.object_id = r.id AND m.key = :history
              WHERE r.opportunity_id = :opportunity AND a.user_id = :user AND r.id <> :id AND r.status = :refused
              ORDER BY r.create_timestamp DESC LIMIT 1',
            [
                'history' => Moderation::HISTORY,
                'opportunity' => $registration->opportunity->id,
                'user' => $registration->owner->user->id,
                'id' => (int) $registration->id,
                'refused' => Registration::STATUS_NOTAPPROVED,
            ]
        );

        if (!$row) {
            return null;
        }

        return ['number' => (string) $row['number']] + (self::lastRefusal((array) json_decode((string) $row['value'], true))
            ?? ['at' => null, 'reason' => '']);
    }

    /** @return ?array{at: string, reason: string} a data e o motivo da última recusa do cadastro */
    function refusalOf(Registration $registration): ?array
    {
        return self::lastRefusal(Moderation::stored((int) $registration->id));
    }

    /** @return ?array{at: string, reason: string} o último passo de recusa do histórico */
    private static function lastRefusal(array $steps): ?array
    {
        $steps = array_filter($steps, fn ($step) => ($step['step'] ?? null) === Moderation::STEP_REFUSED);

        if (!$refusal = end($steps)) {
            return null;
        }

        return ['at' => date('d/m/Y', strtotime((string) $refusal['at'])), 'reason' => (string) ($refusal['reason'] ?? '')];
    }

    // A recusa das Mestras e Mestres fica enquanto a pessoa tiver outro cadastro, ainda que em rascunho.
    function staysRefused(Registration $registration): bool
    {
        if ($this->program->isFestivityOpportunity($registration->opportunity)) {
            return false;
        }

        foreach ($this->masters->registrationsOf($registration->owner->user) as $other) {
            if ($other->id !== $registration->id) {
                return true;
            }
        }

        return false;
    }

    function canRefuse(Registration $registration, UserInterface $user): bool
    {
        if ($user->is('guest') || !$this->program->includes($registration)
            || ApprovedVersion::approved($registration) !== null) {
            return false;
        }

        $situation = Moderation::situation($registration->status, $registration->editableFields, $registration->editSentTimestamp);

        if (!in_array($situation, ['returned', 'resent'], true) || $registration->owner->user->equals($user)) {
            return false;
        }

        // O moderador designado é quem tem o parecer da inscrição.
        $moderator = (bool) App::i()->conn->fetchOne(
            'SELECT 1 FROM registration_evaluation WHERE registration_id = :registration AND user_id = :user',
            ['registration' => $registration->id, 'user' => $user->id]
        );

        return $moderator || $registration->opportunity->canUser('@control', $user);
    }

    /** Recusa o cadastro; false quando a inscrição está travada ou, relida, já não pode ser recusada por `$user`. */
    function refuse(Registration $registration, UserInterface $user, string $reason): bool
    {
        $app = App::i();
        $lock = "mdc-refusal-{$registration->id}";

        try {
            $app->lock($lock, wait_for_unlock: 5);
        } catch (\Exception) {
            return false;
        }

        try {
            $app->em->refresh($registration);
            ApprovedVersion::forget($registration->id);

            if (!$this->canRefuse($registration, $user)) {
                return false;
            }

            $app->disableAccessControl();

            try {
                ApprovedVersion::closeEditing($registration);
                $registration->skipSync = true;
                $registration->setStatusToNotApproved();
                $this->closeTheEvaluations($registration);
            } finally {
                $app->enableAccessControl();
            }

            Moderation::record($registration, Moderation::STEP_REFUSED, ['by' => $user->id, 'reason' => $reason]);
            (new Moderation)->notifyRefused($registration, $reason);

            return true;
        } finally {
            $app->unlock($lock);
        }
    }

    // Os pareceres em rascunho ou concluídos voltam a enviados, sem novo envio nem nova aplicação do resultado.
    private function closeTheEvaluations(Registration $registration): void
    {
        $evaluations = App::i()->repo('RegistrationEvaluation')->findBy(['registration' => $registration]);

        foreach ($evaluations as $evaluation) {
            if ($evaluation->status !== RegistrationEvaluation::STATUS_SENT) {
                $evaluation->status = RegistrationEvaluation::STATUS_SENT;
                $evaluation->save(true);
            }
        }
    }
}
