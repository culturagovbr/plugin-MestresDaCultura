<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use Tests\Builders\PhasePeriods\Open;

/**
 * Rascunho numa oportunidade com um só campo do tipo dado, respondido pelo caminho do formulário.
 * Requer o OpportunityBuilder, o RegistrationDirector e o UserDirector.
 */
trait TreeFieldRegistration
{
    /** @return array{0: Registration, 1: string} o rascunho e o nome do campo */
    private function registrationWithTreeField(string $type, string $title, bool $required = true): array
    {
        // No tema, só o super administrador do SaaS cria oportunidade.
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        /** @var Opportunity $opportunity */
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('arvore', $type, title: $title, required: $required)
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $field = $this->opportunityBuilder->getFieldName('arvore');
        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];

        return [$this->reload($registration), $field];
    }

    private function answer(Registration $registration, string $field, array $value): Registration
    {
        $this->app->controller('registration')->setEntityProperties($registration, [$field => $value]);
        $registration->save(true);

        return $this->reload($registration);
    }

    /** @return string[] os erros do campo na gravação da inscrição */
    private function errorsOf(Registration $registration, string $field, array $value): array
    {
        $this->app->controller('registration')->setEntityProperties($registration, [$field => $value]);

        return $registration->getValidationErrors()[$field] ?? [];
    }

    // Muda a árvore direto no banco, como a curadoria.
    private function curation(string $sql, array $params): void
    {
        $this->app->conn->executeStatement($sql, $params);
        $this->app->em->clear();
    }

    private function reload(Registration $registration): Registration
    {
        $registration = $this->app->repo('Registration')->find($registration->id);
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();

        return $registration;
    }
}
