<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Registration;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Na inscrição de festejo devolvida, o dono só altera o que foi reaberto, por qualquer rota; fechada, não altera nada.
 */
class FestivityDoorsOfTheRegistrationTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $this->login($this->app->repo('User')->find($this->registration()->owner->user->id));
    }

    private const DOORS = ['PATCH', 'PUT', 'POST', 'POST index'];

    private function send(string $method, array $data): int
    {
        $this->app->reset();
        $request = match ($method) {
            'POST' => $this->requestFactory->POST('registration', 'single', [$this->registrationId], $data),
            'POST index' => $this->requestFactory->POST('registration', 'index', [$this->registrationId], ['opportunityId' => $this->registration()->opportunity->id] + $data),
            default => $this->requestFactory->PATCH('registration', 'single', [$this->registrationId], $data)->withMethod($method),
        };
        $this->app->run($request, false);

        return $this->app->response->getStatusCode();
    }

    private function stored(string $field): string
    {
        return (string) $this->meta('registration_meta', $this->registrationId, $field);
    }

    function testOnlyTheReopenedFieldIsWritten()
    {
        $this->assertSame([$this->name], array_values((array) $this->registration()->editableFields));

        foreach (self::DOORS as $method) {
            $this->login($this->app->repo('User')->find($this->registration()->owner->user->id));
            $this->send($method, [$this->festivityName => "Trocado por {$method}", $this->name => "Nome {$method}"]);
            $this->assertSame(self::NAME, $this->stored($this->festivityName), "{$method}: o campo ok não muda");
            $this->assertSame("Nome {$method}", $this->stored($this->name), "{$method}: o reaberto muda");
        }
    }

    function testTheOwnerTheStatusAndTheCategoryAreNotChanged()
    {
        $owner = $this->registration()->owner;
        $other = new Agent;
        $other->name = 'Outro agente da dona';
        $other->type = 1;
        $other->owner = $owner;
        $this->asSystem(fn () => $other->save(true));

        foreach (self::DOORS as $method) {
            $this->login($this->app->repo('User')->find($owner->user->id));
            $this->send($method, ['ownerId' => $other->id, 'owner' => $other->id, 'status' => Registration::STATUS_APPROVED, 'category' => 'x', $this->name => "Nome {$method}"]);
            $this->assertSame("Nome {$method}", $this->stored($this->name), "{$method}: a requisição gravou");
            $this->assertSame($owner->id, (int) $this->app->conn->fetchOne('SELECT agent_id FROM registration WHERE id = ?', [$this->registrationId]), $method);
            $this->assertSame([Registration::STATUS_SENT, ''], [$this->registration()->status, (string) $this->registration()->category], $method);
        }
    }

    function testTheWindowIsClosedAfterAManualApproval()
    {
        $owner = $this->registration()->owner->user->id;
        $this->approveWithoutEvaluation();
        $this->login($this->app->repo('User')->find($owner));

        $this->assertSame(Registration::STATUS_APPROVED, $this->registration()->status);
        $this->assertFalse($this->registration()->canUser('sendEditableFields'));
        $this->send('POST', [$this->festivityName => 'Trocado depois']);
        $this->assertSame(self::NAME, $this->stored($this->festivityName));
    }
}
