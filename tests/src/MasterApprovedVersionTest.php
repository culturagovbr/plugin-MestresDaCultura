<?php

namespace Tests\MDC;

use MDC\Services\ApprovedVersion;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A aprovação do cadastro da mestra guarda a versão aprovada, como nos festejos; a aprovação de uma atualização marca
 * a data.
 */
class MasterApprovedVersionTest extends TestCase
{
    use CapturesLog;
    use ModeratedRegistration;
    use RunsJobs;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->createModeratedRegistration()->id;
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
    }

    private function version(): ?array
    {
        return ApprovedVersion::read($this->registrationId, ApprovedVersion::MASTER);
    }

    function testTheApprovalStoresTheApprovedAnswers()
    {
        $this->assertNull($this->version(), 'Antes da aprovação, sem versão');

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);

        $version = $this->version();
        $this->assertSame(['123', 'Celina'], [$version['answers'][$this->document] ?? null, $version['answers'][$this->name] ?? null]);
        $this->assertNotEmpty($version['evaluatedAt']);
        $this->assertNull($version['updatedAt'], 'Na primeira aprovação, sem data de atualização');
        $this->assertSame([], ApprovedVersion::updatedAtOf([$this->registrationId]));
    }

    function testANewerApprovalRecordsTheUpdateDate()
    {
        $this->moderate([$this->document => 'valid', $this->name => 'valid']);
        $this->fill($this->name, 'Celina de Oxum');
        $this->app->conn->executeStatement(
            "UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?",
            [$this->registrationId, ApprovedVersion::MASTER]
        );

        $this->moderate([$this->document => 'valid', $this->name => 'valid']);

        $version = $this->version();
        $this->assertSame('Celina de Oxum', $version['answers'][$this->name] ?? null);
        $this->assertSame($version['evaluatedAt'], $version['updatedAt']);
        $this->assertSame([$this->registrationId => date('d/m/Y', strtotime($version['evaluatedAt']))], ApprovedVersion::updatedAtOf([$this->registrationId]));
    }
}
