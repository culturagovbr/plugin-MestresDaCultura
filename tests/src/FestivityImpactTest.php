<?php

namespace Tests\MDC;

use MDC\Services\FestivityFields;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\UserDirector;

// A etapa 3: o festejo liga só mestras e mestres da Rede, libras e audiodescrição marcam também os campos do core, e
// cada "Sim" pede o seu detalhe.
class FestivityImpactTest extends TestCase
{
    use BuildsFestivities;
    use UserDirector;

    function testLibrasAndAudiodescriptionMarkTheCoreFields()
    {
        $event = $this->draft();
        $event->{FestivityFields::HAS_ACCESSIBILITY} = 'Sim';
        $event->{FestivityFields::ACCESSIBILITY} = ['Rampas', 'Intérprete de libras', 'Audiodescrição'];
        $this->asSystem(fn () => $event->save(true));
        $this->assertSame(['Sim', 'Sim'], [$event->traducaoLibras, $event->descricaoSonora]);

        $event->{FestivityFields::ACCESSIBILITY} = ['Rampas'];
        $this->asSystem(fn () => $event->save(true));
        $this->assertEmpty($event->traducaoLibras, 'Desmarcado, volta a não informado');
        $this->assertEmpty($event->descricaoSonora);
    }

}
