<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Services\FestivityFields;
use Tests\Abstract\TestCase;
use Tests\Traits\UserDirector;

// As etapas 1 e 2: um segmento e até duas tipologias dele (o "Outro" conta como uma), mesmo no rascunho; a UF, a
// cidade e a região saem do primeiro local da agenda; a lei própria pede o arquivo.
class FestivityStepsTest extends TestCase
{
    use BuildsFestivities;
    use UserDirector;

    private function classify(Event $event, array $typologies, ?string $other = null): array
    {
        $event->{FestivityFields::SEGMENT} = 'Celebrações e Rituais';
        $event->{FestivityFields::TYPOLOGIES} = $typologies;
        $event->{FestivityFields::OTHER_TYPOLOGY} = $other;

        return $event->getValidationErrors();
    }

    function testUfCityAndRegionComeFromTheFirstPlace()
    {
        $event = $this->draft();
        $aracaju = $this->period($event, $this->place($event, 'Aracaju', 'SE'), '2026-12-10');
        $this->period($event, $this->place($event, 'Cachoeira', 'BA'), '2026-12-03');

        $this->app->em->refresh($event);
        $this->assertSame(['BA', 'Cachoeira', 'Nordeste'], [$event->{FestivityFields::UF}, $event->{FestivityFields::CITY}, $event->{FestivityFields::REGION}], 'O primeiro período, pela data');

        $place = $this->place($event, 'Belém', 'PA');
        $this->asSystem(fn () => $aracaju->delete(true));
        $this->period($event, $place, '2026-11-20');
        $this->app->em->refresh($event);
        $this->assertSame(['PA', 'Belém', 'Norte'], [$event->{FestivityFields::UF}, $event->{FestivityFields::CITY}, $event->{FestivityFields::REGION}]);

        $place->En_Municipio = 'Ananindeua';
        $this->asSystem(fn () => $place->save(true));
        $this->app->em->refresh($event);
        $this->assertSame('Ananindeua', $event->{FestivityFields::CITY}, 'Mudar o endereço do local muda o festejo');

        // Só a UF e a cidade do local regravam o festejo; o nome não.
        $saves = 0;
        $this->app->hook('entity(Event).save:before', function () use (&$saves) {
            $saves++;
        });
        // Recarrega o local como numa requisição nova.
        $this->app->em->clear();
        $place = $this->app->repo('Space')->find($place->id);
        $place->name = 'Praça renomeada';
        $this->asSystem(fn () => $place->save(true));
        $this->assertSame(0, $saves, 'Renomear o local não regrava o festejo');
    }

}
