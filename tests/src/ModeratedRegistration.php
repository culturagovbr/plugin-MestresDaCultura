<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityPublication;
use Tests\Builders\PhasePeriods\ConcurrentEndingAfter;
use Tests\Builders\PhasePeriods\Open;
use Tests\Enums\EvaluationMethods;

/**
 * Um cadastro enviado numa oportunidade com moderação documental e autoaplicação: dois campos obrigatórios que a
 * moderadora vê e o parecer dela em rascunho. Requer o OpportunityBuilder, o RequestFactory e o UserDirector.
 */
trait ModeratedRegistration
{
    private int $registrationId;
    private int $evaluationId;
    private User $moderator;
    private string $document;
    private string $name;

    // Com `$eventFields`, o formulário ganha o nome do festejo e o "Sobre", marcados com a chave do evento.
    private function createModeratedRegistration(bool $eventFields = false): Opportunity
    {
        $superAdmin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($superAdmin);

        $form = $this->opportunityBuilder
            ->reset(owner: $superAdmin->profile, owner_entity: $superAdmin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Dados')
                ->createField('documento', 'text', title: 'Documento', required: true)
                ->createField('nome', 'text', title: 'Nome artístico', required: true);

        if ($eventFields) {
            $form->createField('festejo', 'text', title: 'Nome do festejo', config: [FestivityPublication::EVENT_KEY => 'name'])
                ->createField('sobre', 'textarea', title: 'Sobre o festejo', config: [FestivityPublication::EVENT_KEY => 'longDescription']);
        }

        $valuer = $form->done()
            ->save()
            ->createSentRegistrations(number_of_registrations: 1)
            ->addEvaluationPhase(EvaluationMethods::documentary)
                ->setEvaluationPeriod(new ConcurrentEndingAfter)
                ->setAutoApplicationAllowed(true)
                ->setCommitteeValuersPerRegistration('Moderação', 1)
                ->save()
                ->addValuer('Moderação', 'Moderadora')->done()
                ->redistributeCommitteeRegistrations()
                ->withValuer('Moderação', 'Moderadora')
                    ->createDraftEvaluation();

        $opportunity = $this->opportunityBuilder->getInstance();
        $this->document = $this->opportunityBuilder->getFieldName('documento');
        $this->name = $this->opportunityBuilder->getFieldName('nome');

        $this->moderator = $valuer->getInstance()->agent->user;
        $evaluation = $this->app->repo('RegistrationEvaluation')->findOneBy(['user' => $this->moderator]);
        $this->evaluationId = $evaluation->id;
        $this->registrationId = $evaluation->registration->id;

        // O moderador vê os dois campos, gravados direto no banco.
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->document => 'true', $this->name => 'true']),
            'id' => $opportunity->id,
        ]);

        return $opportunity;
    }

    /** O parecer da moderadora: campo => 'valid' | 'invalid', pelo envio do core. */
    private function moderate(array $results): void
    {
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($this->moderator->id));
        $evaluation = $this->app->repo('RegistrationEvaluation')->find($this->evaluationId);

        $data = [];
        foreach ($results as $field => $result) {
            $data += $this->evaluationItem($field, $field === $this->document ? 'Documento' : 'Nome artístico', $result);
        }

        $this->app->disableAccessControl();
        try {
            $evaluation->status = RegistrationEvaluation::STATUS_DRAFT;
            $evaluation->evaluationData = $data;
            $evaluation->save(true);
            $evaluation->send(true);
        } finally {
            $this->app->enableAccessControl();
        }
    }

    private function registration(): Registration
    {
        $this->app->em->clear();

        return $this->app->repo('Registration')->find($this->registrationId);
    }

    private function jobs(string $name, string $like = '%'): array
    {
        return $this->app->conn->fetchFirstColumn('SELECT metadata::text FROM job WHERE name = :name AND metadata::text LIKE :like', ['name' => $name, 'like' => $like]);
    }

    // A ficha do cadastro como a página a entrega a quem a abre.
    private function singlePageFor(User $user): string
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'single', [$this->registrationId]), false);

        // Segue o redirecionamento da ficha para o endereço dela (/inscricao/ID/).
        if ($location = $this->app->response->getHeaderLine('Location')) {
            $this->app->reset();
            $this->app->run(new ServerRequest(method: 'GET', uri: parse_url($location, PHP_URL_PATH)), false);
        }

        return (string) $this->app->response->getBody();
    }

    /** @return ?array o `:moderation` do aviso na ficha */
    private function noticeFor(User $user): ?array
    {
        if (!preg_match('/<mdc-moderation-notice :moderation="([^"]*)"/', $this->singlePageFor($user), $match)) {
            return null;
        }

        return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
    }

    /** Grava o valor do campo como o dono, sem passar pela tela. */
    private function fill(string $field, string $value): void
    {
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->$field = $value;
            $registration->save(true);
        } finally {
            $this->app->enableAccessControl();
        }
    }

    /** O reenvio da correção pelo POST do core, como `$user`; devolve o status da resposta. */
    private function resendAs(User $user): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', 'sendEditableFields', [$this->registrationId], ['id' => $this->registrationId]), false);

        return $this->app->response->getStatusCode();
    }

    /** Um item do parecer, pelo número do campo ou anexo. */
    private function evaluationItem(string $field, string $label, string $result): array
    {
        return [preg_replace('/^(field|rfc)_/', '', $field) => ['label' => $label, 'evaluation' => $result, 'obs' => $result === 'invalid' ? 'Não comprova.' : '', 'obsItems' => '']];
    }

    // O status do parecer da moderadora, lido no banco.
    private function evaluationStatus(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT status FROM registration_evaluation WHERE id = ?', [$this->evaluationId]);
    }

    /** O parecer pela rota do core, como a moderadora; devolve o status da resposta. */
    private function evaluateAs(string $action, array $params = [], array $data = []): int
    {
        $this->login($this->app->repo('User')->find($this->moderator->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registration', $action, [$this->registrationId, ...$params], ['id' => $this->registrationId, 'data' => $data]), false);

        return $this->app->response->getStatusCode();
    }

    // A faixa que a moderadora vê acima da ficha na avaliação.
    private function banner(): string
    {
        ob_start();
        $this->app->applyHookBoundTo($this->app->view, 'template(registration.evaluation.registration-evaluation-view):before', ['entity' => $this->registration()]);

        return (string) ob_get_clean();
    }

    // O PATCH do dono no cadastro; devolve o status da resposta.
    private function patchAs(User $user, array $data): int
    {
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$this->registrationId], $data), false);

        return $this->app->response->getStatusCode();
    }

    // Grava a configuração da atualização na fase de moderação da oportunidade.
    private function configureUpdate(array $values): void
    {
        $phase = $this->registration()->opportunity->evaluationMethodConfiguration->id;

        foreach ($values as $key => $value) {
            $this->app->conn->executeStatement('DELETE FROM evaluationmethodconfiguration_meta WHERE object_id = ? AND key = ?', [$phase, $key]);

            if ($value !== null) {
                $this->app->conn->insert('evaluationmethodconfiguration_meta', [
                    'id' => $this->app->conn->fetchOne("SELECT nextval('evaluationmethodconfiguration_meta_id_seq')"),
                    'object_id' => $phase,
                    'key' => $key,
                    'value' => $value,
                ]);
            }
        }

        $this->app->em->clear();
    }
}
