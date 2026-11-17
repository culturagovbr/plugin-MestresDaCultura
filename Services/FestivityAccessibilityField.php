<?php

namespace MDC\Services;

use MapasCulturais\i;

// Campo dos requisitos de acessibilidade do festejo, agrupados por tipo, com o "Outro".
class FestivityAccessibilityField extends FestivityChoiceListField
{
    const SLUG = 'mdc-festejo-acessibilidade';

    // As chaves do evento que a lista aprovada preenche: a lista e o "Outro".
    const COPIED_EVENT_KEYS = [FestivityFields::ACCESSIBILITY, FestivityFields::OTHER_ACCESSIBILITY];

    static function groups(): array
    {
        return array_map(fn ($type) => ['label' => $type['tipo'], 'items' => $type['requisitos']], FestivityFields::accessibility());
    }

    static function name(): string
    {
        return i::__('Requisitos de acessibilidade do festejo');
    }

    static function invalidMessage(): string
    {
        return i::__('A acessibilidade tem itens que não estão na lista. Recarregue a página e confira a seleção.');
    }

    protected static function otherLabel(): string
    {
        return i::__('Outro recurso de acessibilidade: %s');
    }
}
