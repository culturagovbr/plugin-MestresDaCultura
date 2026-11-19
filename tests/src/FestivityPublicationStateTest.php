<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A situação da publicação do festejo, gravada na inscrição: "publicada" só quando todos os passos concluem; na falha,
 * o passo e um texto fixo, com a mensagem do erro só no log.
 */
class FestivityPublicationStateTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use RunsJobs;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
    }

    // Arma uma falha no gancho dado enquanto `$step` roda.
    private function failingOn(string $hook, callable $step): void
    {
        $armed = true;
        $this->app->hook($hook, function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('falha simulada com CNPJ 12.345.678/0001-90');
            }
        });

        try {
            $step();
        } finally {
            $armed = false;
        }
    }

    function testAConcludedPublicationIsMarkedPublished()
    {
        $this->approve();

        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status);
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);
    }

    function testAFailureKeepsTheStepAndAFixedTextWithTheErrorOnlyInTheLog()
    {
        $this->failingOn('entity(Event).save:before', fn () => $this->approve());

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(['falhou', 'evento'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
        $this->assertStringNotContainsString('CNPJ', json_encode($state, JSON_UNESCAPED_UNICODE), 'A mensagem crua não vai para a situação');
        $this->assertSame('O evento do festejo não foi gravado ou não ficou no ar.', FestivityPublication::stepText($state['passo']), 'Texto fixo do passo');
        $this->assertTrue($this->log->hasErrorThatContains('falha simulada'), 'A mensagem crua vai ao log');

        $this->approveWithoutEvaluation();
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null, 'Concluída, deixa de ser falha');
    }

    function testAnInvalidNameIsAFailureOfItsStep()
    {
        $this->fill($this->festivityName, '  ');

        $this->approve();

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertNull($this->event());
        $this->assertSame(['falhou', 'nome'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testAFailedPublicationStillClosesTheReopenedFields()
    {
        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->about]), $this->registrationId]);
        $this->fill($this->festivityName, '  ');

        $this->approve();

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertEmpty((array) $this->registration()->editableFields, 'Aprovada, nada fica reaberto');
        $this->assertSame(['falhou', 'nome'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testTheApprovalAndTheClosedFieldsAreStoredBeforeTheEventIsWritten()
    {
        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->about]), $this->registrationId]);
        $seen = null;
        $conn = $this->app->conn;
        $id = $this->registrationId;
        $this->app->hook('entity(Event).save:before', function () use (&$seen, $conn, $id) {
            $seen ??= $conn->fetchAssociative('SELECT status, editable_fields FROM registration WHERE id = ?', [$id]);
        });

        $this->approve();

        $this->assertSame(\MapasCulturais\Entities\Registration::STATUS_APPROVED, (int) ($seen['status'] ?? 0), 'A aprovação já está gravada');
        $this->assertSame([], json_decode((string) ($seen['editable_fields'] ?? 'null'), true), 'Os campos reabertos já estão fechados');
    }

    function testAFailedNoticeIsAFailureOfItsStep()
    {
        $this->failingOn('entity(Notification).save:before', fn () => $this->approve());

        $state = FestivityPublication::stateOf($this->registrationId);
        $this->assertSame(Event::STATUS_ENABLED, $this->event()?->status, 'O festejo fica no ar');
        $this->assertSame(['falhou', 'aviso'], [$state['situacao'] ?? null, $state['passo'] ?? null]);
    }

    function testAnUnexpectedStepHasAGenericText()
    {
        $this->assertSame('Erro inesperado; veja o log do servidor.', FestivityPublication::stepText('inesperado'));
    }

    function testOutOfApprovedTheStateIsUntouched()
    {
        $this->approve();
        $before = FestivityPublication::stateOf($this->registrationId);

        $registration = $this->registration();
        $this->app->disableAccessControl();

        try {
            $registration->setStatusToDraft();
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame('publicada', $before['situacao'] ?? null);
        $this->assertSame(Event::STATUS_DRAFT, $this->event()?->status, 'A saída do ar rodou');
        $this->assertSame($before, FestivityPublication::stateOf($this->registrationId));
    }

    function testTheStateIsNotAFieldOfTheRegistration()
    {
        $this->approve();

        $this->assertNull($this->app->getRegisteredMetadataByMetakey(FestivityPublication::STATE, \MapasCulturais\Entities\Registration::class), 'Fora dos metadados: não sai pela API nem pela ficha');
        $this->assertArrayNotHasKey(FestivityPublication::STATE, (array) $this->registration()->jsonSerialize());
    }
}
