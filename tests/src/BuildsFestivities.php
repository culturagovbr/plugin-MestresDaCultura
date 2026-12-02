<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\Seal;
use MapasCulturais\Entities\Space;
use MapasCulturais\Entities\User;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPlace;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use Tests\Builders\SealBuilder;

/**
 * Monta o festejo dos testes, gravado como sistema: o selo, o rascunho, os dados do festejo, um local, um período e a
 * publicação pela inscrição aprovada ligada a ele. Requer o UserDirector.
 */
trait BuildsFestivities
{
    private ?Seal $festivitySeal = null;

    // Cria e configura o selo dos festejos na primeira chamada, dentro da transação do teste.
    private function festivitySeal(): Seal
    {
        if (!$this->festivitySeal) {
            $admin = $this->userDirector->createUser('admin');
            $this->login($admin);
            $this->festivitySeal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
            $this->app->config[FestivitySeal::CONFIG_KEY] = $this->festivitySeal->id;
            $this->logout();
        }

        return $this->festivitySeal;
    }

    private function draft(?User $user = null): Event
    {
        $this->festivitySeal();
        $user ??= $this->userDirector->createUser();
        $this->login($user);
        $event = new Event;
        $event->name = 'Samba de Roda de Santa Bárbara';
        $event->owner = $user->profile;
        $event->status = Event::STATUS_DRAFT;
        $this->asSystem(fn () => $event->save(true));

        return $event;
    }

    private function asSystem(callable $write): mixed
    {
        $this->app->disableAccessControl();

        try {
            return $write();
        } finally {
            $this->app->enableAccessControl();
        }
    }

    /**
     * Publica o festejo pela inscrição aprovada do mesmo dono, ligada a ele, com o nome e o "Sobre" do evento como
     * versão aprovada; o festejo já ligado volta ao ar pela mesma inscrição.
     */
    private function publishThroughApproval(Event $event): Event
    {
        $conn = $this->app->conn;
        $user = $this->app->auth->authenticatedUser;
        $registrationId = (int) $conn->fetchOne('SELECT value FROM event_meta WHERE object_id = ? AND key = ?', [$event->id, FestivityPublication::REGISTRATION]);

        if (!$registrationId) {
            $registrationId = $this->linkedRegistration($event);
        }

        $conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_APPROVED, $registrationId]);
        $this->app->em->clear();
        (new FestivityPublication)->sync($this->app->repo('Registration')->find($registrationId));
        $this->app->em->clear();

        $user ? $this->login($this->app->repo('User')->find($user->id)) : $this->logout();

        return $this->app->repo('Event')->find($event->id);
    }

    // A inscrição do dono do festejo, ligada a ele dos dois lados, com a versão aprovada.
    private function linkedRegistration(Event $event): int
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $opportunity = (new \Tests\Builders\OpportunityBuilder)->reset(owner: $admin->profile, owner_entity: $admin->profile)->fillRequiredProperties()->save()->getInstance();

        $registration = new Registration;
        $registration->opportunity = $opportunity;
        $registration->owner = $event->owner;
        $this->asSystem(fn () => $registration->save(true));

        $version = json_encode(['evaluatedAt' => null, 'fields' => ['name' => $event->name, 'longDescription' => $event->longDescription]]);
        $insert = "INSERT INTO %1\$s (id, object_id, key, value) VALUES (nextval('%1\$s_id_seq'), ?, ?, ?)";
        $this->app->conn->executeStatement(sprintf($insert, 'registration_meta'), [$registration->id, FestivityPublication::EVENT, (string) $event->id]);
        $this->app->conn->executeStatement(sprintf($insert, 'registration_meta'), [$registration->id, ApprovedVersion::FESTIVITY, $version]);
        $this->app->conn->executeStatement(sprintf($insert, 'event_meta'), [$event->id, FestivityPublication::REGISTRATION, (string) $registration->id]);

        return $registration->id;
    }

    private function place(Event $event, string $city = 'Cachoeira', string $uf = 'BA'): Space
    {
        $space = new Space;
        $space->name = "Praça de {$city}";
        $space->owner = $event->owner;
        $space->type = FestivityPlace::type();
        $space->En_Municipio = $city;
        $space->En_Estado = $uf;
        $this->asSystem(fn () => $space->save(true));

        return $space;
    }

    private function period(Event $event, Space $space, string $startsOn = '2026-12-03'): EventOccurrence
    {
        $occurrence = new EventOccurrence;
        $occurrence->event = $event;
        $occurrence->space = $space;
        $occurrence->rule = ['startsOn' => $startsOn, 'startsAt' => '18:00', 'duration' => 300, 'frequency' => 'once'];
        $this->asSystem(fn () => $occurrence->save(true));

        return $occurrence;
    }

    // Preenche os dados do festejo; com `$withPeriod`, também um local e um período.
    private function complete(Event $event, bool $withPeriod = true): void
    {
        $event->longDescription = 'Todo 4 de dezembro, as sambadeiras do Recôncavo saem em louvor a Santa Bárbara.';
        $event->{FestivityFields::SEGMENT} = 'Celebrações e Rituais';
        $event->{FestivityFields::TYPOLOGIES} = ['Festas de Santos/Devocional'];
        $event->{FestivityFields::SIZE} = 'Médio';
        $event->{FestivityFields::VENUE} = 'Espaço público';
        $event->{FestivityFields::TERRITORY} = 'Comunidade Quilombola';
        $event->{FestivityFields::PRODUCER} = 'Grupo/Coletivo Cultural';
        $event->{FestivityFields::INSTITUTION} = 'Samba de Roda Filhas do Recôncavo';
        $event->{FestivityFields::CONSENT} = '2026-10-27 12:00:00';
        $this->asSystem(fn () => $event->save(true));

        $event->owner->nomeCompleto = 'Celina Pereira dos Santos';
        $this->asSystem(fn () => $event->owner->save(true));

        if ($withPeriod) {
            $this->period($event, $this->place($event));
        }

        $this->app->em->refresh($event);
    }
}
