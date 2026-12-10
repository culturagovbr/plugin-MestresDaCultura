<?php

namespace MDC\Services;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\App;
use MapasCulturais\Entities\Notification;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MapasCulturais\i;

/**
 * Moderação do cadastro: cada campo moderado é marcado ok ou não ok. Com algum "não ok", o cadastro fica pendente, sem
 * prazo, com os campos recusados reabertos; no reenvio, a avaliação volta a quem avaliou.
 */
class Moderation
{
    // Data-limite dos campos reabertos, tão distante que não chega.
    const NO_DEADLINE = '2111-01-01 00:00:00';

    // Na configuração do campo, o bloco que reabre junto quando um dos campos dele é recusado.
    const BLOCK = 'mdcBlock';

    const MAIL_RETURNED = 'mdc_cadastro_pendente';

    const MAIL_RESENT = 'mdc_cadastro_reenviado';

    const MAIL_CORRECTION_RECEIVED = 'mdc_correcao_recebida';

    // Na inscrição, cada passo da moderação: [{step, at, fields?}].
    const HISTORY = 'mdcModerationHistory';

    // Os passos do histórico da moderação.
    const STEP_SENT = 'sent';
    const STEP_RETURNED = 'returned';
    const STEP_RESENT = 'resent';
    const STEP_UPDATED = 'updated';
    const STEP_APPROVED = 'approved';
    const STEP_REFUSED = 'refused';
    const STEP_UNREFUSED = 'unrefused';
    const STEP_UPDATE_REFUSED = 'updateRefused';
    const STEP_UPDATE_DISCARDED = 'updateDiscarded';
    const STEP_UPDATE_APPROVED = 'updateApproved';

    const MAIL_APPROVED = 'mdc_cadastro_aprovado';

    const MAIL_REFUSED = 'mdc_cadastro_recusado';

    const MAIL_UNREFUSED = 'mdc_cadastro_recusa_desfeita';

    // Os e-mails da alteração do cadastro aprovado.
    const MAIL_UPDATE_RECEIVED = 'mdc_alteracao_recebida';
    const MAIL_UPDATE_TO_REVIEW = 'mdc_alteracao_para_analise';
    const MAIL_UPDATE_APPROVED = 'mdc_alteracao_aprovada';
    const MAIL_UPDATE_REFUSED = 'mdc_alteracao_reprovada';

    /**
     * Os campos que o avaliador marcou, ok (`valid`) ou não ok (`invalid`), pelo nome que a inscrição usa (`field_N`
     * ou `rfc_N`), com o motivo (a justificativa e o descumprimento). Fica de fora o que não está no formulário.
     *
     * @param array $evaluationData número => {label, evaluation, obs, obsItems}
     * @param array<string,mixed> $visible nome => "true", os campos liberados para a comissão
     * @param array<string,string> $titles nome => título
     * @return array<array{name: string, label: string, result: string, obs: string}>
     */
    static function evaluatedFields(array $evaluationData, array $visible, array $titles): array
    {
        $evaluated = [];

        foreach ($evaluationData as $id => $item) {
            $item = (array) $item;
            $result = $item['evaluation'] ?? '';

            if (!in_array($result, ['valid', 'invalid'], true) || !($name = self::nameOf($id, $item, $visible, $titles))) {
                continue;
            }

            $evaluated[] = [
                'name' => $name,
                'label' => (string) ($item['label'] ?? $titles[$name]),
                'result' => $result,
                'obs' => implode(' ', array_filter([trim((string) ($item['obs'] ?? '')), trim((string) ($item['obsItems'] ?? ''))])),
            ];
        }

        return $evaluated;
    }

    // O campo ou anexo do formulário com o número marcado; no número repetido, vale o título e depois a comissão.
    private static function nameOf(int|string $id, array $item, array $visible, array $titles): ?string
    {
        $candidates = array_values(array_filter(["field_{$id}", "rfc_{$id}"], fn ($name) => isset($titles[$name])));

        if (count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn ($name) => $titles[$name] === ($item['label'] ?? null))) ?: $candidates;
        }

        if (count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn ($name) => in_array($visible[$name] ?? null, [true, 'true'], true))) ?: $candidates;
        }

        return $candidates[0] ?? null;
    }

    /**
     * Os campos não ok que o dono não tem como corrigir, pelo título: fora do formulário e, na atualização do cadastro
     * aprovado, fora dos que ele grava nela (ApprovedUpdate::formFields).
     *
     * @param array $evaluationData número => {label, evaluation, obs, obsItems}
     * @return list<string>
     */
    function uncorrectable(Registration $registration, array $evaluationData): array
    {
        $visible = $this->visibleFields($registration);
        $titles = $this->titles($registration);
        $correctable = ApprovedUpdate::inProgress($registration) ? ApprovedUpdate::formFields($registration) : null;
        $labels = [];

        foreach ($evaluationData as $id => $item) {
            $item = (array) $item;

            if (($item['evaluation'] ?? '') !== 'invalid') {
                continue;
            }

            $name = self::nameOf($id, $item, $visible, $titles);

            if ($name === null || ($correctable !== null && !in_array($name, $correctable, true))) {
                $labels[] = (string) ($item['label'] ?? $name ?? $id);
            }
        }

        return $labels;
    }

    /** @param list<string> $labels */
    static function uncorrectableMessage(array $labels): string
    {
        return sprintf(i::__('Não é possível pedir correção de: %s. Marque como válido ou deixe sem avaliar.'), implode(', ', array_unique($labels)));
    }

    /**
     * Os campos não ok, que voltam ao dono.
     *
     * @return array<array{name: string, label: string, obs: string}>
     */
    static function refusedFields(array $evaluationData, array $visible, array $titles): array
    {
        $refused = array_filter(self::evaluatedFields($evaluationData, $visible, $titles), fn ($field) => $field['result'] === 'invalid');

        return array_values(array_map(fn ($field) => array_diff_key($field, ['result' => true]), $refused));
    }

    /** Situações da moderação, na ordem do caminho do cadastro. */
    const SITUATIONS = ['draft', 'waiting', 'returned', 'resent', 'approved', 'refused'];

    /** @return array<string, string> o nome de cada situação, na gestão das mestras ou dos festejos */
    static function situationLabels(bool $festivity = false): array
    {
        return [
            'draft' => i::__('Rascunho'),
            'waiting' => i::__('Aguardando moderação'),
            'returned' => $festivity ? i::__('Devolvido ao dono') : i::__('Devolvido à Mestra ou ao Mestre'),
            'resent' => i::__('Reenviado'),
            'approved' => i::__('Aprovado'),
            'refused' => i::__('Recusado'),
        ];
    }

    /**
     * Em que ponto da moderação o cadastro está, pelos valores da linha. Enviado: devolvido com campos reabertos e a
     * correção não enviada, reenviado depois disso, aguardando sem campos reabertos. Fora dos status do programa, null.
     */
    static function situation(int $status, mixed $editableFields, mixed $editSentTimestamp): ?string
    {
        return match ($status) {
            Registration::STATUS_DRAFT => 'draft',
            Registration::STATUS_APPROVED => 'approved',
            Registration::STATUS_NOTAPPROVED => 'refused',
            Registration::STATUS_SENT => !$editableFields ? 'waiting' : ($editSentTimestamp ? 'resent' : 'returned'),
            default => null,
        };
    }

    /** Enviado e aguardando a moderação: o primeiro envio ou a correção reenviada. */
    static function underReview(int $status, mixed $editableFields, mixed $editSentTimestamp): bool
    {
        return in_array(self::situation($status, $editableFields, $editSentTimestamp), ['waiting', 'resent'], true);
    }

    /** Devolvido e ainda não reenviado: há campos reabertos e a correção não foi enviada. */
    static function isPending(Registration $registration): bool
    {
        return self::situation($registration->status, $registration->editableFields, $registration->editSentTimestamp) === 'returned';
    }

    /**
     * O que o dono vê enquanto o cadastro está pendente: o resultado de cada campo moderado, com o motivo, e o
     * caminho para corrigir, já na etapa do primeiro campo recusado. O nome de quem avaliou não vai.
     *
     * @return ?array{status: 'pending', fields: array<array{name: string, label: string, result: string, obs: string, section: string}>, editUrl: string}
     */
    function pendingView(Registration $registration): ?array
    {
        if (!self::isPending($registration)) {
            return null;
        }

        $app = App::i();
        $visible = $this->visibleFields($registration);
        $titles = $this->titles($registration);
        $fields = [];

        foreach ($app->repo('RegistrationEvaluation')->findBy(['registration' => $registration, 'status' => RegistrationEvaluation::STATUS_SENT]) as $evaluation) {
            array_push($fields, ...self::evaluatedFields((array) $evaluation->evaluationData, $visible, $titles));
        }

        if (!$fields) {
            return null;
        }

        $sections = $this->sections($registration);
        $position = array_flip(array_keys($sections));
        $fields = array_map(fn ($field) => $field + ['section' => $sections[$field['name']] ?? ''], $fields);
        usort($fields, fn ($a, $b) => ($position[$a['name']] ?? PHP_INT_MAX) <=> ($position[$b['name']] ?? PHP_INT_MAX));

        // Cada seção aprovada uma vez; a seção com campo recusado, só pelos recusados.
        $withRefusal = array_column(array_filter($fields, fn ($field) => $field['result'] === 'invalid'), 'section');
        $shown = [];
        $fields = array_values(array_filter($fields, function ($field) use ($withRefusal, &$shown) {
            if ($field['result'] === 'invalid' || $field['section'] === '') {
                return true;
            }

            if (in_array($field['section'], $withRefusal, true) || isset($shown[$field['section']])) {
                return false;
            }

            return $shown[$field['section']] = true;
        }));

        $refused = array_values(array_filter($fields, fn ($field) => $field['result'] === 'invalid'));
        $url = $app->createUrl('registration', 'registrationEdit', [$registration->id]);
        $step = $refused ? $this->stepNumber($registration, $refused[0]['name']) : null;

        return ['status' => 'pending', 'fields' => $fields, 'editUrl' => $step ? "{$url}#etapa_{$step}" : $url];
    }

    /**
     * O título da seção de cada campo e anexo ("Reconhecimento pela comunidade"), na ordem das etapas e do formulário.
     *
     * @return array<string,string> nome => título da seção
     */
    private function sections(Registration $registration): array
    {
        $items = [];

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            $items[] = [$field->step?->displayOrder, $field->step?->id, $field->displayOrder, $field->fieldName, $field->fieldType === 'section' ? (string) $field->title : null];
        }

        foreach ($registration->opportunity->registrationFileConfigurations as $file) {
            $items[] = [$file->step?->displayOrder, $file->step?->id, $file->displayOrder, $file->fileGroupName, null];
        }

        usort($items, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $sections = [];
        $current = [];

        foreach ($items as [, $step, , $name, $section]) {
            if ($section !== null) {
                $current[$step] = $section;
            } else {
                $sections[$name] = $current[$step] ?? '';
            }
        }

        return $sections;
    }

    // A edição do core abre na etapa de `#etapa_N`, contada na ordem das etapas a partir de 1.
    private function stepNumber(Registration $registration, string $name): ?int
    {
        $opportunity = $registration->opportunity;
        $step = null;

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $step = $field->fieldName === $name ? $field->step : $step;
        }

        foreach ($opportunity->registrationFileConfigurations as $file) {
            $step = $file->fileGroupName === $name ? $file->step : $step;
        }

        $steps = $opportunity->registrationSteps;
        $steps = is_array($steps) ? $steps : ($steps?->toArray() ?? []);
        usort($steps, fn ($a, $b) => $a->displayOrder <=> $b->displayOrder);

        foreach (array_values($steps) as $index => $candidate) {
            if ($step && $candidate->id === $step->id) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * Os campos que reabrem na devolução: os recusados, os que dependem deles, em cascata, o ID do painel junto com o
     * "não localizei" e o bloco inteiro de um campo recusado.
     *
     * @param string[] $refused
     * @return string[]
     */
    static function fieldsToReopen(Opportunity $opportunity, array $refused): array
    {
        $conditions = [];
        $prizeId = [];
        $blocks = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            if ($field->conditional && $field->conditionalField) {
                $conditions[$field->fieldName] = $field->conditionalField;
            }

            if (in_array($field->config['mdcRole'] ?? null, [PrizeId::ROLE_ID, PrizeId::ROLE_NOT_FOUND], true)) {
                $prizeId[] = $field->fieldName;
            }

            if (is_string($block = $field->config[self::BLOCK] ?? null)) {
                $blocks[$block][] = $field->fieldName;
            }
        }

        foreach ($opportunity->registrationFileConfigurations as $file) {
            if ($file->conditional && $file->conditionalField) {
                $conditions[$file->fileGroupName] = $file->conditionalField;
            }

            // O comprovante da premiação sem o ID vai junto com o par do ID.
            if (in_array($file->conditionalField, $prizeId, true)) {
                $prizeId[] = $file->fileGroupName;
            }
        }

        $names = array_values(array_unique($refused));

        // Até nada mudar: o par do ID de premiação, o bloco inteiro e os que dependem de um campo reaberto.
        do {
            $before = count($names);
            $groups = [$prizeId, ...array_values($blocks)];

            foreach ($groups as $group) {
                if (array_intersect($names, $group)) {
                    $names = array_values(array_unique([...$names, ...$group]));
                }
            }

            foreach ($conditions as $name => $parent) {
                if (in_array($parent, $names, true) && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        } while (count($names) > $before);

        return $names;
    }

    /** @return array<string, array<string, mixed>> o metadado do histórico da moderação */
    static function metadata(): array
    {
        return [self::HISTORY => ['label' => i::__('Histórico da moderação'), 'type' => 'json', 'private' => true]];
    }

    /**
     * O caminho do cadastro na moderação, por data: os passos guardados e, sem envio guardado, o último envio.
     *
     * @return list<array{step: string, at: string, fields?: int}> com a data em d/m/Y H:i
     */
    static function history(Registration $registration): array
    {
        $stored = array_values(array_filter(self::stored($registration->id), fn ($entry) => !empty($entry['at'])));

        if (!in_array(self::STEP_SENT, array_column($stored, 'step'), true) && $registration->sentTimestamp) {
            array_unshift($stored, ['step' => self::STEP_SENT, 'at' => $registration->sentTimestamp->format(DATE_ATOM)]);
        }

        usort($stored, fn ($a, $b) => strtotime($a['at']) <=> strtotime($b['at']));

        return array_map(fn ($entry) => ['step' => (string) ($entry['step'] ?? ''), 'at' => date('d/m/Y H:i', strtotime($entry['at']))]
            + (isset($entry['fields']) ? ['fields' => (int) $entry['fields']] : []), $stored);
    }

    /** Acrescenta ao histórico da inscrição um passo da moderação, com a data de agora, numa só instrução. */
    static function record(Registration $registration, string $step, array $more = []): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = (registration_meta.value::jsonb || EXCLUDED.value::jsonb)::text",
            ['id' => $registration->id, 'key' => self::HISTORY, 'value' => json_encode([['step' => $step, 'at' => date(DATE_ATOM)] + $more], JSON_THROW_ON_ERROR)]
        );
    }

    /** @return list<array<string, mixed>> os passos guardados, lidos do banco */
    static function stored(int $registrationId): array
    {
        $value = App::i()->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registrationId, 'key' => self::HISTORY]);
        $history = $value === false ? null : json_decode((string) $value, true);

        return is_array($history) ? array_values($history) : [];
    }

    /** Devolve o cadastro ao dono: reabre os campos recusados e os ligados a eles, e o avisa, com o motivo de cada um. */
    function returnToOwner(Registration $registration, RegistrationEvaluation $evaluation): void
    {
        $refused = self::refusedFields((array) $evaluation->evaluationData, $this->visibleFields($registration), $this->titles($registration));

        if (!$refused) {
            return;
        }

        $app = App::i();
        $app->disableAccessControl();

        try {
            $reopened = self::fieldsToReopen($registration->opportunity, array_column($refused, 'name'));
            $registration->editableFields = $reopened;
            $registration->editableUntil = self::NO_DEADLINE;
            $registration->save(true);

            // Reabre a correção já reenviada, para o dono reenviar de novo.
            if ($registration->editSentTimestamp) {
                $registration->reopenEditableFields();
            }

            self::record($registration, self::STEP_RETURNED, ['fields' => count($reopened)]);
            $this->notifyOwner($registration, $refused);
        } finally {
            $app->enableAccessControl();
        }
    }

    /** Reprova a alteração: devolve o cadastro aprovado como estava e grava os motivos de cada campo. */
    function refuseUpdate(Registration $registration, RegistrationEvaluation $evaluation): void
    {
        $refused = self::refusedFields((array) $evaluation->evaluationData, $this->visibleFields($registration), $this->titles($registration));
        $app = App::i();
        $app->disableAccessControl();

        try {
            ApprovedUpdateCopy::restore($registration);
            $reasons = array_map(fn ($field) => ['campo' => $field['name'], 'titulo' => $field['label'], 'motivo' => $field['obs']], $refused);
            ApprovedUpdate::mark($registration, ApprovedUpdate::MARK_REFUSED, ['motivos' => $reasons]);
            self::record($registration, self::STEP_UPDATE_REFUSED, ['fields' => count($refused)]);
            $this->notifyUpdateRefused($registration, $reasons);
        } finally {
            $app->enableAccessControl();
        }
    }

    /** Avisa o dono da alteração reprovada, com os motivos, por e-mail e no sino. */
    private function notifyUpdateRefused(Registration $registration, array $reasons): void
    {
        $mails = new ProgramMails();
        App::i()->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, self::MAIL_UPDATE_REFUSED),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl, 'campos' => $reasons],
        ]);

        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, self::MAIL_UPDATE_REFUSED), $registration->singleUrl);
        $notification->save(true);
    }

    /**
     * O dono reenviou a correção: as avaliações enviadas desta inscrição voltam a rascunho, com as marcações, e quem
     * avaliou é avisado, salvo com `$notify` falso; a de moderador desabilitado passa a outro. Na alteração (`$update`),
     * as marcações saem e o aviso é o da alteração.
     */
    function sendBackToValuers(Registration $registration, bool $notify = true, bool $update = false): void
    {
        $app = App::i();
        $evaluations = $app->repo('RegistrationEvaluation')->findBy(['registration' => $registration, 'status' => RegistrationEvaluation::STATUS_SENT]);
        $queue = new ModerationQueue;

        // Altera a avaliação sem checar a permissão do dono que reenviou.
        $app->disableAccessControl();

        try {
            if (!$evaluations) {
                $queue->queueApproved($registration);
            }

            foreach ($evaluations as $evaluation) {
                // A correção do moderador desabilitado vai para outro.
                if (!$queue->isActive($evaluation)) {
                    $queue->releaseEvaluation($evaluation);
                    continue;
                }

                $evaluation->status = RegistrationEvaluation::STATUS_DRAFT;

                if ($update) {
                    $evaluation->evaluationData = (object) [];
                }

                $evaluation->save(true);

                if ($notify) {
                    $this->notifyValuer($registration, $evaluation->user, $update);
                }
            }
        } finally {
            $app->enableAccessControl();
        }
    }

    // Avisa quem avaliou por e-mail direto e no sino.
    private function notifyValuer(Registration $registration, User $valuer, bool $update = false): void
    {
        $app = App::i();
        $link = $app->createUrl('registration', 'evaluation', [$registration->id]);
        $kind = $update ? self::MAIL_UPDATE_TO_REVIEW : self::MAIL_RESENT;

        $mails = new ProgramMails();
        $message = $app->renderMailerTemplate($mails->template($registration, $kind), [
            'siteName' => $app->siteName,
            'baseUrl' => $app->getBaseUrl(),
            'valuerName' => $valuer->profile->name,
            'registrationNumber' => $registration->number,
            'evaluationLink' => $link,
        ]);

        $app->sendMailMessage($app->createMailMessage([
            'to' => $valuer->profile->emailPrivado ?: $valuer->email,
            'subject' => $message['title'],
            'body' => $message['body'],
        ]), true);

        $notification = new Notification;
        $notification->user = $valuer;
        $notification->message = sprintf($mails->notice($registration, $kind), $registration->number, $link);
        $notification->save(true);
    }

    /** Confirma ao dono o reenvio da correção ou da alteração (`$update`), por e-mail e no sino, uma vez por reenvio. */
    function confirmResend(Registration $registration, bool $update = false): void
    {
        $app = App::i();
        $kind = $update ? self::MAIL_UPDATE_RECEIVED : self::MAIL_CORRECTION_RECEIVED;

        $mails = new ProgramMails();
        $app->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, $kind),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl],
        ]);

        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, $kind), $registration->singleUrl);
        $notification->save(true);
    }

    /** Avisa o dono da aprovação do cadastro ou da alteração em andamento, por e-mail com o certificado e no sino. */
    function notifyApproved(Registration $registration, ?string $certificateUrl = null): void
    {
        $app = App::i();
        $kind = ApprovedUpdate::inProgress($registration) ? self::MAIL_UPDATE_APPROVED : self::MAIL_APPROVED;

        $mails = new ProgramMails();
        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, $kind), $registration->singleUrl);

        // Grava o aviso no sino sem controle de acesso; o e-mail sai depois.
        $app->disableAccessControl();

        try {
            $notification->save(true);
        } finally {
            $app->enableAccessControl();
        }

        $app->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, $kind),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl, 'certificateLink' => $certificateUrl],
        ]);
    }

    /** Avisa o dono da recusa, com o motivo, por e-mail e no sino. */
    function notifyRefused(Registration $registration, string $reason): void
    {
        $app = App::i();

        $mails = new ProgramMails();
        $app->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, self::MAIL_REFUSED),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl, 'motivo' => $reason],
        ]);

        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, self::MAIL_REFUSED), $registration->singleUrl);
        $notification->save(true);
    }

    // A recusa desfeita: o dono sabe por e-mail e no sino se o cadastro voltou para análise ou para ele editar.
    function notifyUnrefused(Registration $registration): void
    {
        $app = App::i();
        $mails = new ProgramMails();
        $draft = $registration->status === Registration::STATUS_DRAFT;

        $app->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, self::MAIL_UNREFUSED),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl, 'rascunho' => $draft],
        ]);

        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, $draft ? ProgramMails::UNREFUSED_DRAFT : self::MAIL_UNREFUSED), $registration->singleUrl);
        $notification->save(true);
    }

    /** @param array<array{name: string, label: string, obs: string}> $refused */
    private function notifyOwner(Registration $registration, array $refused): void
    {
        $app = App::i();

        $mails = new ProgramMails();
        $app->enqueueJob(SendMailNotification::SLUG, [
            'template' => $mails->template($registration, self::MAIL_RETURNED),
            'registrationId' => $registration->id,
            'params' => ['registrationLink' => $registration->singleUrl, 'campos' => $refused],
        ]);

        $notification = new Notification;
        $notification->user = $registration->owner->user;
        $notification->message = sprintf($mails->notice($registration, self::MAIL_RETURNED), $registration->singleUrl);
        $notification->save(true);
    }

    /** @return array<string,mixed> */
    private function visibleFields(Registration $registration): array
    {
        $visible = $registration->opportunity->avaliableEvaluationFields;

        return is_array($visible) || is_object($visible) ? (array) $visible : [];
    }

    /** @return array<string,string> */
    private function titles(Registration $registration): array
    {
        $titles = [];

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            $titles[$field->fieldName] = (string) $field->title;
        }

        foreach ($registration->opportunity->registrationFileConfigurations as $file) {
            $titles[$file->fileGroupName] = (string) $file->title;
        }

        return $titles;
    }
}
