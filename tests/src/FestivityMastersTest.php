<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityMastersField;
use MDC\Services\FestivityPublication;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As mestras e os mestres da Rede no festejo: a pergunta e, no "Sim", quem tem o selo do programa, levados ao evento
 * nas chaves que a busca, a página e o perfil da mestra leem.
 */
class FestivityMastersTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const NOT_FROM_THE_NETWORK = 'Escolha só mestras e mestres da Rede';

    private int $programSeal;

    /** @return array{question: string, masters: string} a pergunta e o campo das mestras, só no "Sim" */
    private function addMasters(): array
    {
        $question = $this->addFestivityField('select', visible: true, config: [FestivityPublication::EVENT_KEY => FestivityFields::WITH_MASTERS], options: ['Sim', 'Não']);
        $masters = $this->addFestivityField(FestivityMastersField::SLUG, visible: true, condition: [$question, 'Sim'], required: true);

        return compact('question', 'masters');
    }

    private function master(string $name, bool $sealed = true, string $artistic = ''): Agent
    {
        $agent = $this->userDirector->createUser()->profile;
        $agent->name = $name;
        $agent->mdcNomeArtistico = $artistic;
        $this->asSystem(fn () => $agent->save(true));

        if ($sealed) {
            $this->asSystem(fn () => $agent->createSealRelation($this->app->repo('Seal')->find($this->programSeal), true, true));
        }

        return $agent;
    }

    private function createWithProgramSeal(): void
    {
        $this->createFestivityRegistration();
        $admin = $this->userDirector->createUser('admin');
        $this->programSeal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance()->id;
        $this->app->config[ProgramSeal::CONFIG_KEY] = $this->programSeal;
    }

    private function choose(array $fields, string $answer, Agent ...$masters): void
    {
        $this->fill($fields['question'], $answer);
        $this->fill($fields['masters'], json_encode(array_map(fn (Agent $agent) => $agent->id, $masters)));
    }

    /** @return list<string> os erros de envio das mestras */
    private function errors(array $fields): array
    {
        return $this->registration()->getSendValidationErrors()[$fields['masters']] ?? [];
    }

    private function keysOfTheEvent(): array
    {
        return [(string) $this->event()->{FestivityFields::WITH_MASTERS}, (string) $this->event()->{FestivityFields::MASTERS}];
    }

    function testTheAnswerAndTheMastersReachTheEventInBothKeys()
    {
        $this->createWithProgramSeal();
        $fields = $this->addMasters();
        $celina = $this->master('Celina');
        $joao = $this->master('João');
        $this->choose($fields, 'Sim', $celina, $joao);

        $this->approve();
        $this->assertSame(['Sim', "|{$celina->id}|{$joao->id}|"], $this->keysOfTheEvent());

        $this->choose($fields, 'Não');
        $this->approveAgain();
        $this->assertSame(['Não', ''], $this->keysOfTheEvent(), 'O "Não" limpa o vínculo');
    }

    function testYesAsksForSomeoneFromTheNetwork()
    {
        $this->createWithProgramSeal();
        $fields = $this->addMasters();
        $this->fill($fields['question'], 'Sim');

        $this->assertSame(['O campo é obrigatório.'], $this->errors($fields), '"Sim" sem ninguém');

        $this->choose($fields, 'Sim', $this->master('Sem selo', sealed: false));
        $this->assertSame([self::NOT_FROM_THE_NETWORK], $this->errors($fields));

        $archived = $this->master('Arquivada');
        $this->app->conn->executeStatement('UPDATE agent SET status = -2 WHERE id = ?', [$archived->id]);
        $this->choose($fields, 'Sim', $archived);
        $this->assertSame([self::NOT_FROM_THE_NETWORK], $this->errors($fields), 'Com o selo, mas fora do ar');

        $this->choose($fields, 'Sim', $this->master('Celina'));
        $this->assertSame([], $this->errors($fields));
    }

    function testAForcedSaveDoesNotLetSomeoneWithoutTheSealIn()
    {
        $this->createWithProgramSeal();
        $fields = $this->addMasters();
        $celina = $this->master('Celina');
        $this->choose($fields, 'Sim', $celina);
        $this->approve();

        $this->choose($fields, 'Sim', $celina, $this->master('Sem selo', sealed: false));

        $this->assertSame([self::NOT_FROM_THE_NETWORK], $this->errors($fields), 'A base é a versão aprovada, não o gravado');
    }

    function testWhoLosesTheSealStaysInTheApprovedFestivity()
    {
        $this->createWithProgramSeal();
        $fields = $this->addMasters();
        $celina = $this->master('Celina');
        $this->choose($fields, 'Sim', $celina);
        $this->approve();

        $this->app->conn->executeStatement('DELETE FROM seal_relation WHERE object_id = ? AND seal_id = ?', [$celina->id, $this->programSeal]);

        $this->assertSame([], $this->errors($fields), 'Fica');
        $this->approveAgain();
        $this->assertSame(['Sim', "|{$celina->id}|"], $this->keysOfTheEvent(), 'E segue no evento na nova aprovação');
    }

    function testTheMastersReadAsTextWithThePublicName()
    {
        $this->createWithProgramSeal();
        $celina = $this->master('Celina Pereira dos Santos', artistic: 'Mestra <Celina>');
        $joao = $this->master('João', sealed: false);
        $gone = $this->master('Removida');
        $this->app->conn->executeStatement('UPDATE agent SET status = -10 WHERE id = ?', [$gone->id]);
        $value = [$celina->id, $joao->id, $gone->id];

        $this->assertSame('Mestra <Celina>; João (sem o selo); agente removido', FestivityMastersField::toCell($value), 'Nome artístico, sem o nome civil');
        $this->assertSame('Mestra &lt;Celina&gt;; João (sem o selo); agente removido', FestivityMastersField::toHtml($value));
        $this->assertSame('Mestra <Celina>; João (sem o selo); agente removido', FestivityMastersField::unserializeAsText(FestivityMastersField::serialize($value)));
    }

    function testTheMastersAreStoredAsWholeIdsOnce()
    {
        $this->assertSame('[12,34]', FestivityMastersField::serialize(['12', 34, 12, 0, -3, 'x']));
        $this->assertSame('[12]', FestivityMastersField::serialize('[12]'));
        $this->assertNull(FestivityMastersField::serialize([]));
        $this->assertNull(FestivityMastersField::serialize('não é JSON'));
        $this->assertSame('[7]', FestivityMastersField::serialize([['id' => 7], true]), 'Em {id}; booleano não vira agente');
    }

    function testADraftAgentHasNoName()
    {
        $this->createWithProgramSeal();
        $draft = $this->userDirector->createUser()->profile;
        $draft->name = 'Nome em rascunho';
        $this->asSystem(fn () => $draft->save(true));
        $this->app->conn->executeStatement('UPDATE agent SET status = 0 WHERE id = ?', [$draft->id]);

        $this->assertSame('agente removido', FestivityMastersField::toCell([$draft->id]));
    }
}
