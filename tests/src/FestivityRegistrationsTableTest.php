<?php

namespace Tests\MDC;

/**
 * Os testes de RegistrationsTableTest na oportunidade dos festejos: a situação da moderação e as colunas do
 * programa valem também nela.
 */
class FestivityRegistrationsTableTest extends RegistrationsTableTest
{
    use FestivityAsProgram;

    protected function returnedLabel(): string
    {
        return 'Devolvido ao dono';
    }
}
