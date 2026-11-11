<?php

namespace Tests\MDC;

use MDC\Services\FixedOpportunity;

/**
 * Os testes de FixedOpportunityStructureTest na oportunidade dos festejos: fases, datas, formulário e
 * comissão travados ao gestor, com a das mestras ao lado.
 */
class FestivityFixedOpportunityStructureTest extends FixedOpportunityStructureTest
{
    use FestivityAsProgram;

    function testTheMastersOpportunityStaysLockedAlongside()
    {
        $this->useAsProgram($this->createModeratedOpportunity()->id);
        $masters = (new FixedOpportunity)->get();

        $this->assertNotNull($masters);
        $this->assertFalse($masters->canUser('modifyRegistrationFields', $this->userDirector->createUser('admin')), 'A das mestras segue travada ao gestor');
    }
}
