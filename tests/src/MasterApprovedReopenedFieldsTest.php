<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O cadastro aprovado da mestra que ficou com campos de uma correção reabertos é fechado; a correção em andamento
 * segue aberta.
 */
class MasterApprovedReopenedFieldsTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use RunsDbUpdate;
    use RunsJobs;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const UPDATE = 'mdc: fecha os campos reabertos que ficaram nos cadastros aprovados das mestras';

    private function reopen(int $status): void
    {
        $this->app->conn->executeStatement('UPDATE registration SET status = :status, editable_fields = :fields, editable_until = :until WHERE id = :id', [
            'status' => $status,
            'fields' => json_encode([$this->document]),
            'until' => '2111-01-01 00:00:00',
            'id' => $this->registrationId,
        ]);
    }

    private function editableFields(): string
    {
        return (string) $this->app->conn->fetchOne('SELECT editable_fields FROM registration WHERE id = ?', [$this->registrationId]);
    }

    function testTheApprovedMasterGetsTheLeftoverFieldsClosed()
    {
        $opportunity = $this->createModeratedRegistration();
        $this->reopen(Registration::STATUS_APPROVED);

        $this->runUpdate(self::UPDATE, $opportunity);

        $this->assertSame('[]', $this->editableFields());
    }

    function testAMasterInCorrectionKeepsTheFieldsOpen()
    {
        $opportunity = $this->createModeratedRegistration();
        $this->reopen(Registration::STATUS_SENT);

        $this->runUpdate(self::UPDATE, $opportunity);

        $this->assertSame(json_encode([$this->document]), $this->editableFields());
    }
}
