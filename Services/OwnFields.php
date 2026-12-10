<?php

namespace MDC\Services;

// Os tipos de campo próprios do programa: cada um valida, lê no v1, no PDF e na planilha pelos mesmos métodos.
final class OwnFields
{
    const TYPES = [
        ActingField::class,
        FestivityClassificationField::class,
        FestivityEconomyField::class,
        FestivityAccessibilityField::class,
        FestivityShelterField::class,
        FestivityYearsField::class,
        FestivityPeriodField::class,
        FestivityMastersField::class,
        FestivityAgendaField::class,
        FestivityPhotosField::class,
        FestivityVideoField::class,
    ];
}
