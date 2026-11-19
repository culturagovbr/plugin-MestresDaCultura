<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MDC\Services\FestivityFields;
use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// As etapas 4 a 6: a instituição só para PJ, grupo ou órgão, os dados da pessoa responsável privados no perfil
// dela e o aceite da publicação carimbado pelo servidor.
class FestivityProducerTest extends TestCase
{
    use BuildsFestivities;
    use RequestFactory;
    use UserDirector;

    function testAVisitorSeesNoPersonalDataOfTheResponsible()
    {
        $event = $this->draft();
        $this->complete($event);
        $owner = $event->owner;
        $owner->nomeCompleto = 'Celina Pereira dos Santos';
        $owner->dataDeNascimento = '1950-02-14';
        $owner->genero = 'Mulher Cisgênero';
        $owner->emailPrivado = 'celina.privado@example.com';
        $owner->telefone1 = '(75) 99999-0000';
        $owner->emailPublico = 'samba.santabarbara@example.com';
        $this->asSystem(fn () => $owner->save(true));
        $event->{FestivityFields::PRODUCER} = 'Pessoa Jurídica sem fins lucrativos';
        $event->{FestivityFields::CNPJ} = '11.222.333/0001-81';
        $event->{FestivityFields::INSTITUTION} = 'Associação Filhas do Recôncavo';
        $this->asSystem(fn () => $event->save(true));
        $event = $this->publishThroughApproval($event);
        $this->logout();

        $agent = (new ApiQuery(Agent::class, ['@select' => 'id,nomeCompleto,dataDeNascimento,genero,emailPrivado,telefone1,emailPublico', 'id' => "EQ({$owner->id})"]))->findOne();
        foreach (['nomeCompleto', 'dataDeNascimento', 'genero', 'emailPrivado', 'telefone1'] as $key) {
            $this->assertNull($agent[$key] ?? null, "{$key} não sai para o visitante");
        }
        $this->assertSame('samba.santabarbara@example.com', $agent['emailPublico'] ?? null, 'O e-mail autorizado sai');

        $festivity = (new ApiQuery(Event::class, ['@select' => 'id,' . FestivityFields::CNPJ . ',' . FestivityFields::INSTITUTION, 'id' => "EQ({$event->id})"]))->findOne();
        $this->assertSame($event->id, $festivity['id'] ?? null, 'O festejo publicado sai');
        $this->assertNull($festivity[FestivityFields::CNPJ] ?? null, 'O CNPJ não sai');
        $this->assertSame('Associação Filhas do Recôncavo', $festivity[FestivityFields::INSTITUTION] ?? null);
    }

    function testTheConsentIsStampedByTheServer()
    {
        $event = $this->draft();
        $event->{FestivityFields::CONSENT} = '1';
        $this->asSystem(fn () => $event->save(true));

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $event->{FestivityFields::CONSENT});
        $this->assertLessThan(60, abs(time() - strtotime($event->{FestivityFields::CONSENT})), 'A hora é a do servidor');

        $stamped = $event->{FestivityFields::CONSENT};
        $this->asSystem(fn () => $event->save(true));
        $this->assertSame($stamped, $event->{FestivityFields::CONSENT}, 'Salvar de novo não muda a data do aceite');

        // Uma data mandada pelo cliente não vale.
        $event->{FestivityFields::CONSENT} = '2019-05-05 10:00:00';
        $this->asSystem(fn () => $event->save(true));
        $this->assertLessThan(60, abs(time() - strtotime($event->{FestivityFields::CONSENT})), 'Nem uma data forjada');
    }

}
