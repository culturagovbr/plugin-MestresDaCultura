<?php

namespace Tests\MDC;

use MDC\Services\FixedOpportunity;

/**
 * Os testes de FixedOpportunityGuardTest na oportunidade dos festejos: só o saasSuperAdmin arquiva, exclui,
 * despublica ou duplica, com a das mestras ao lado.
 */
class FestivityFixedOpportunityGuardTest extends FixedOpportunityGuardTest
{
    use FestivityAsProgram;

    function testTheMastersOpportunityStaysLockedAlongside()
    {
        $this->useAsProgram($this->createModeratedOpportunity()->id);
        $masters = (new FixedOpportunity)->get();

        $this->assertNotNull($masters);
        $this->assertFalse($masters->canUser('remove', $this->userDirector->createUser('admin')), 'A das mestras segue travada ao gestor');
    }
}
