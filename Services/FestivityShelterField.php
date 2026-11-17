<?php

namespace MDC\Services;

use MapasCulturais\i;

// Campo dos espaços de acolhimento do festejo, com o "Outro".
class FestivityShelterField extends FestivityChoiceListField
{
    const SLUG = 'mdc-festejo-acolhimento';

    // As chaves do evento que a lista aprovada preenche: a lista e o "Outro".
    const COPIED_EVENT_KEYS = [FestivityFields::SHELTER, FestivityFields::OTHER_SHELTER];

    static function groups(): array
    {
        return [['label' => '', 'items' => FestivityFields::shelter()]];
    }

    static function name(): string
    {
        return i::__('Espaços de acolhimento do festejo');
    }

    static function invalidMessage(): string
    {
        return i::__('O acolhimento tem itens que não estão na lista. Recarregue a página e confira a seleção.');
    }

    protected static function otherLabel(): string
    {
        return i::__('Outro espaço de acolhimento: %s');
    }
}
