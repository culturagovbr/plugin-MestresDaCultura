<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MDC\Services\FestivityOpportunity;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityPublication;
use Monolog\Handler\TestHandler;

/**
 * A inscrição de festejo moderada, com nome e "Sobre" marcados com a chave do evento, o selo dos festejos e a
 * oportunidade das mestras. Requer o OpportunityBuilder, o RequestFactory e o UserDirector.
 */
trait FestivityRegistration
{
    use BuildsFestivities;
    use CapturesLog;
    use ModeratedRegistration;
    use ProgramOpportunity;

    private const NAME = 'Samba de Roda de Santa Bárbara';
    private const ABOUT = 'As sambadeiras do Recôncavo saem em louvor a Santa Bárbara.';

    private TestHandler $log;
    private int $masters;
    private string $festivityName;
    private string $about;

    private function createFestivityRegistration(): void
    {
        $this->log = $this->captureLog();

        $this->festivitySeal();
        $this->masters = $this->createProgramOpportunity()->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->createModeratedRegistration(eventFields: true)->id;
        $this->festivityName = $this->opportunityBuilder->getFieldName('festejo');
        $this->about = $this->opportunityBuilder->getFieldName('sobre');
        $this->fill($this->festivityName, self::NAME);
        $this->fill($this->about, self::ABOUT);
    }

    // Libera à comissão os campos dados, além dos já liberados.
    private function releaseToCommittee(string ...$names): void
    {
        $id = $this->registration()->opportunity->id;
        $released = json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = ?', [$id]), true) ?: [];
        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode($released + array_fill_keys($names, 'true')),
            'id' => $id,
        ]);
        $this->app->em->clear();
    }

    private function approve(): void
    {
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
    }

    // Aprova de novo, com um parecer mais novo que a versão guardada.
    private function approveAgain(): void
    {
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, ApprovedVersion::FESTIVITY]
        );
        $this->approve();
    }

    /**
     * Cria um campo do tipo dado na oportunidade do festejo, visível ou não para a comissão e, com `$condition`
     * ([campo, valor]), só quando o campo tem o valor; devolve o nome do campo.
     */
    private function addFestivityField(string $type, bool $visible, ?array $condition = null, array $config = [], array $options = [], bool $required = false): string
    {
        $opportunity = $this->registration()->opportunity;
        $field = new RegistrationFieldConfiguration;
        $field->owner = $opportunity;
        $field->step = $opportunity->registrationSteps[0];
        $field->title = $type;
        $field->fieldType = $type;
        $field->required = $required;
        $field->config = $config;
        $field->fieldOptions = $options;

        if ($condition) {
            [$field->conditionalField, $field->conditionalValue] = $condition;
            $field->conditional = true;
        }

        $this->app->disableAccessControl();

        try {
            $field->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        if ($visible) {
            $fields = (array) json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = ?', [$opportunity->id]), true);
            $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = ? WHERE id = ?', [json_encode([$field->fieldName => 'true'] + $fields), $opportunity->id]);
        }

        $this->app->em->clear();
        $this->registration()->opportunity->registerRegistrationMetadata();

        return $field->fieldName;
    }

    private function meta(string $table, int $id, string $key): string|false
    {
        return $this->app->conn->fetchOne("SELECT value FROM {$table} WHERE object_id = ? AND key = ?", [$id, $key]);
    }

    private function event(): ?Event
    {
        $this->app->em->clear();
        $id = $this->meta('registration_meta', $this->registrationId, FestivityPublication::EVENT);

        return $id ? $this->app->repo('Event')->find((int) $id) : null;
    }

    private function approvedVersion(): ?array
    {
        $version = $this->meta('registration_meta', $this->registrationId, ApprovedVersion::FESTIVITY);

        return $version ? json_decode($version, true) : null;
    }

    private function sealRelationOf(Event $event): mixed
    {
        return $this->app->repo('EventSealRelation')->findOneBy(['seal' => $this->festivitySeal(), 'owner' => $event]);
    }

    private function linkedEvents(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM event_meta WHERE key = ?', [FestivityPublication::REGISTRATION]);
    }

    private function approveWithoutEvaluation(): void
    {
        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->setStatusToApproved();
        } finally {
            $this->app->enableAccessControl();
        }
    }

}
