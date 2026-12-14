<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * A pergunta de gênero das mestras e dos festejos grava o valor da lista do agente; as respostas e a cópia do agente nas
 * inscrições delas passam para esse valor, sem mexer no agente nem em outra oportunidade. No envio, a cópia leva a
 * resposta.
 */
class GenderOptionsUpdateTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: grava o gênero da lista do agente nas inscrições das mestras e dos festejos';

    private const OLD_OPTIONS = [
        'Feminina:Mulher cisgênera',
        'Masculina:Homem cisgênero',
        'Mulher transgênera',
        'Homem transgênero',
        'Não binárie:Pessoa não binária',
        'Travesti',
        'Prefiro não declarar:Não desejo informar',
        'Outro',
    ];

    private const NEW_OPTIONS = [
        'Mulher cisgênero:Mulher cisgênera',
        'Homem cisgênero',
        'Mulher trans:Mulher transgênera',
        'Homem trans:Homem transgênero',
        'Não binário:Pessoa não binária',
        'Travesti',
        'Prefiro não declarar:Não desejo informar',
        'Outro',
    ];

    private Opportunity $masters;
    private Opportunity $festivity;
    private Opportunity $other;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->masters = $this->withGenderQuestion($admin);
        $this->festivity = $this->withGenderQuestion($admin);
        $this->other = $this->withGenderQuestion($admin);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->masters->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->festivity->id;
    }

    private function withGenderQuestion($admin): Opportunity
    {
        return $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Etapa 1', 1)
                    ->createField('genero', 'agent-owner-field', title: 'Gênero', options: self::OLD_OPTIONS, config: ['entityField' => 'genero'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
    }

    private function field(Opportunity $opportunity): string
    {
        return $this->opportunityBuilder->getFieldName('genero', $opportunity);
    }

    private function meta(string $table, int $object, string $key, string $value): void
    {
        $this->app->conn->executeStatement("INSERT INTO {$table} (id, object_id, key, value) VALUES (nextval('{$table}_id_seq'), ?, ?, ?)", [$object, $key, $value]);
    }

    /** Inscrição com a resposta, a cópia do agente e o gênero do dono gravados com o valor dado. */
    private function registration(Opportunity $opportunity, string $value): int
    {
        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $conn = $this->app->conn;
        $this->meta('registration_meta', $registration->id, $this->field($opportunity), $value);
        $conn->update('registration', ['agents_data' => json_encode(['owner' => ['id' => $registration->owner->id, 'genero' => $value]])], ['id' => $registration->id]);
        $conn->executeStatement("DELETE FROM agent_meta WHERE object_id = :id AND key = 'genero'", ['id' => $registration->owner->id]);
        $this->meta('agent_meta', $registration->owner->id, 'genero', $value);

        return $registration->id;
    }

    /** @return array{answer:string,copy:string,agent:string} */
    private function stored(Opportunity $opportunity, int $registration): array
    {
        $conn = $this->app->conn;
        $agent = (int) $conn->fetchOne('SELECT agent_id FROM registration WHERE id = :id', ['id' => $registration]);

        return [
            'answer' => $conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration, 'key' => $this->field($opportunity)]),
            'copy' => json_decode($conn->fetchOne('SELECT agents_data FROM registration WHERE id = :id', ['id' => $registration]), true)['owner']['genero'],
            'agent' => $conn->fetchOne("SELECT value FROM agent_meta WHERE object_id = :id AND key = 'genero'", ['id' => $agent]),
        ];
    }

    private function options(Opportunity $opportunity): array
    {
        $id = (int) substr($this->field($opportunity), 6);

        return json_decode($this->app->conn->fetchOne('SELECT field_options FROM registration_field_configuration WHERE id = :id', ['id' => $id]), true);
    }

    function testOnlyTheProgramRegistrationsChange()
    {
        $masculina = $this->registration($this->masters, 'Masculina');
        $trans = $this->registration($this->masters, 'Mulher transgênera');
        $travesti = $this->registration($this->masters, 'Travesti');
        $feminina = $this->registration($this->festivity, 'Feminina');
        $other = $this->registration($this->other, 'Masculina');
        $withoutCopy = $this->registrationDirector->createDraftRegistrations($this->masters, 1)[0]->id;
        $this->app->conn->update('registration', ['agents_data' => '[]'], ['id' => $withoutCopy]);

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->masters));

        $this->assertSame(self::NEW_OPTIONS, $this->options($this->masters));
        $this->assertSame(self::NEW_OPTIONS, $this->options($this->festivity));
        $this->assertSame(self::OLD_OPTIONS, $this->options($this->other), 'Outra oportunidade fica como está');
        $this->assertSame(['answer' => 'Homem cisgênero', 'copy' => 'Homem cisgênero', 'agent' => 'Masculina'], $this->stored($this->masters, $masculina));
        $this->assertSame(['answer' => 'Mulher trans', 'copy' => 'Mulher trans', 'agent' => 'Mulher transgênera'], $this->stored($this->masters, $trans));
        $this->assertSame(['answer' => 'Travesti', 'copy' => 'Travesti', 'agent' => 'Travesti'], $this->stored($this->masters, $travesti));
        $this->assertSame(['answer' => 'Mulher cisgênero', 'copy' => 'Mulher cisgênero', 'agent' => 'Feminina'], $this->stored($this->festivity, $feminina));
        $this->assertSame(['answer' => 'Masculina', 'copy' => 'Masculina', 'agent' => 'Masculina'], $this->stored($this->other, $other), 'Inscrição de outra oportunidade fica como está');
        $this->assertSame('[]', $this->app->conn->fetchOne('SELECT agents_data FROM registration WHERE id = :id', ['id' => $withoutCopy]), 'Inscrição sem a cópia do agente fica como está');

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->masters), 'Rodar de novo não reclama');
        $this->assertSame(['answer' => 'Homem cisgênero', 'copy' => 'Homem cisgênero', 'agent' => 'Masculina'], $this->stored($this->masters, $masculina));
    }

    function testTheSentCopyTakesTheGenderAnswerOnlyInTheProgram()
    {
        $program = $this->registration($this->masters, 'Mulher cisgênero');
        $other = $this->registration($this->other, 'Mulher cisgênero');
        $this->app->conn->executeStatement(
            "UPDATE agent_meta SET value = 'Feminina' WHERE key = 'genero' AND object_id IN (SELECT agent_id FROM registration WHERE id IN (:ids))",
            ['ids' => [$program, $other]],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );
        $this->app->em->clear();
        $this->app->disableAccessControl();

        try {
            foreach ([$program, $other] as $id) {
                $this->app->repo('Registration')->find($id)->send();
            }
        } finally {
            $this->app->enableAccessControl();
        }

        $this->assertSame(['answer' => 'Mulher cisgênero', 'copy' => 'Mulher cisgênero', 'agent' => 'Feminina'], $this->stored($this->masters, $program));
        $this->assertSame('Feminina', $this->stored($this->other, $other)['copy'], 'Fora do programa, a cópia segue o agente');
    }

    function testWithoutTheFestivityItStaysPending()
    {
        $masculina = $this->registration($this->masters, 'Masculina');
        unset($this->app->config[FestivityOpportunity::CONFIG_KEY]);
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        $this->assertFalse($updates[self::UPDATE]());
        $this->assertSame('Masculina', $this->stored($this->masters, $masculina)['answer']);
    }
}
