<?php

namespace Tests\MDC;

use Laminas\Diactoros\ServerRequest;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Request;
use MDC\Services\EvaluationsTable;
use MDC\Services\Moderation;
use MDC\Services\ApprovedVersion;
use MDC\Services\ProgramOpportunities;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\ConcurrentEndingAfter;
use Tests\Builders\PhasePeriods\Open;
use Tests\Enums\EvaluationMethods;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

// Lista de avaliações do programa na gestão: a data de envio de cada parecer; as outras oportunidades não aparecem
// no subsite.
class EvaluationsTableTest extends TestCase
{
    use MastersAsProgram;
    use OpportunityBuilder;
    use UserDirector;

    /** A fase de avaliação, com um cadastro distribuído a um moderador e o parecer dele enviado em 20/10/2026 14:35. */
    private function evaluationPhaseWithASentEvaluation(bool $asProgram = true): Opportunity
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);

        $phase = $this->opportunityBuilder
            ->reset(owner: $manager->profile, owner_entity: $manager->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->createSentRegistrations(number_of_registrations: 1)
            ->addEvaluationPhase(EvaluationMethods::documentary)
                ->setEvaluationPeriod(new ConcurrentEndingAfter)
                ->setCommitteeValuersPerRegistration('Moderação', 1)
                ->save();
        $moderator = $phase->addValuer('Moderação', 'Moderadora')->getInstance();
        $phase->redistributeCommitteeRegistrations();
        $evaluationPhase = $phase->getInstance()->opportunity;
        if ($asProgram) {
            $this->useAsProgram($this->opportunityBuilder->getInstance()->id);
        }

        $this->app->disableAccessControl();
        $evaluation = new RegistrationEvaluation;
        $evaluation->registration = $this->app->repo('Registration')->findOneBy(['opportunity' => $evaluationPhase]);
        $evaluation->user = $this->app->repo('User')->find($moderator->agent->user->id);
        $evaluation->committee = 'Moderação';
        $evaluation->evaluationData = ['1' => ['label' => 'Campo', 'obsItems' => '', 'obs' => 'Não comprova.', 'evaluation' => 'invalid']];
        $evaluation->status = RegistrationEvaluation::STATUS_SENT;
        $evaluation->save(true);
        $this->app->enableAccessControl();
        $this->app->conn->executeStatement("UPDATE registration_evaluation SET sent_timestamp = '2026-10-20 14:35:00' WHERE id = :id", ['id' => $evaluation->id]);
        $this->login($manager);

        return $this->app->repo('Opportunity')->find($evaluationPhase->id);
    }

    /** @return array[] as linhas da lista, como a tela pede */
    private function listRows(Opportunity $phase): array
    {
        $user = $this->app->user;
        $this->app->em->clear();
        $this->app->reset();
        $this->login($this->app->repo('User')->find($user->id));
        $this->app->run(new ServerRequest(method: 'GET', uri: '/api/opportunity/findEvaluations', queryParams: [
            '@opportunity' => $phase->id,
            '@select' => 'id,number',
        ]), false);

        return json_decode((string) $this->app->response->getBody(), true) ?: [];
    }

    // Os textos falam de moderação, saem as colunas que o programa não usa e a data de envio vem depois do resultado.
    function testTheProgramColumnsAndTexts()
    {
        $headers = fn () => [
            ['text' => 'inscrição', 'value' => 'number', 'slug' => 'number'],
            ['text' => 'Agente coletivo', 'value' => 'coletivo', 'slug' => 'coletivo'],
            ['text' => 'Status das metas', 'value' => 'goalStatuses', 'slug' => 'goalStatuses'],
            ['text' => 'Faixa', 'value' => 'range', 'slug' => 'range'],
            ['text' => 'Nº avaliador', 'value' => 'valuer?.committeeSequentialNumber', 'slug' => 'committeeSequentialNumber'],
            ['text' => 'ID usuário avaliador', 'value' => 'valuer?.user', 'slug' => 'valuerUserId'],
            ['text' => 'ID agente avaliador', 'value' => 'valuer?.id', 'slug' => 'valuerAgentId'],
            ['text' => 'avaliador', 'value' => 'valuer?.name', 'slug' => 'evaluator'],
            ['text' => 'Resultado do avaliador', 'value' => 'evaluation?.resultString', 'slug' => 'result'],
            ['text' => 'Ações', 'value' => '', 'slug' => 'delete'],
        ];

        $all = $headers();
        EvaluationsTable::adjust($all, false);
        $this->assertSame(
            ['inscrição', 'Nº moderador', 'ID usuário do moderador', 'ID agente do moderador', 'Moderador', 'Resultado da moderação', 'Data de envio', 'Ações'],
            array_column($all, 'text'),
            'A lista de todas as avaliações, do gestor'
        );

        // Na lista do próprio moderador, saem as colunas sobre o moderador.
        $own = $headers();
        EvaluationsTable::adjust($own, true);
        $this->assertSame(['Número do cadastro', 'Resultado da sua moderação', 'Data de envio', 'Ações'], array_column($own, 'text'), 'A lista do próprio moderador, com o vocabulário da moderação');
        $this->assertSame('inscrição', $all[0]['text'], 'O gestor segue com o termo do core');

        $festivity = $headers();
        EvaluationsTable::adjust($festivity, true, true);
        $this->assertSame('Número do festejo', $festivity[0]['text'], 'Na comissão dos festejos');
    }

    // A lista de avaliações da oportunidade em teste recebe as colunas do programa e a configuração da tela.
    function testTheListOfTheProgramGetsTheProgramColumns()
    {
        $phase = $this->evaluationPhaseWithASentEvaluation();
        $other = $this->evaluationPhaseWithASentEvaluation(asProgram: false);

        $headersOf = function (Opportunity $phase): array {
            $this->app->request = new Request(new ServerRequest(method: 'GET', uri: '/'), 'opportunity', 'allEvaluations', ['id' => $phase->id]);
            $controller = $this->app->controller('opportunity');
            $controller->action = 'allEvaluations';
            $controller->setRequestData(['id' => $phase->id]);
            $this->app->view->controller = $controller;

            $headers = [['text' => 'Resultado do avaliador', 'value' => 'evaluation?.resultString', 'slug' => 'result']];
            $this->app->applyHook('component(opportunity-evaluations-table).additionalHeaders', [&$headers]);

            return array_column($headers, 'text');
        };

        $this->assertNotContains('Data de envio', $headersOf($other), 'Fora do programa, a lista fica como o core monta');
        $this->assertArrayNotHasKey('mdcEvaluationsTable', $this->app->view->jsObject['config'] ?? []);

        $this->assertContains('Data de envio', $headersOf($phase));
        $config = $this->app->view->jsObject['config']['mdcEvaluationsTable'];
        $this->assertSame([true, false], [in_array(EvaluationsTable::CHANGE, $config['visible'], true), in_array(EvaluationsTable::CHANGE, $config['hidden'], true)], 'O tipo do cadastro à vista nas mestras e nos festejos');
        $this->assertContains(EvaluationsTable::SITUATION, $config['visible'], 'A situação do cadastro à vista');
        $this->assertSame($phase->id, $this->app->view->jsObject['config']['mdcEvaluationsTable']['opportunity'] ?? null);
    }

    function testTheListShowsWhenEachEvaluationWasSent()
    {
        $phase = $this->evaluationPhaseWithASentEvaluation();

        [$row] = $this->listRows($phase) + [null];
        $this->assertSame('20/10/2026 14:35', $row['evaluation'][EvaluationsTable::SENT] ?? null);
    }

    // A lista diz se o cadastro em moderação já foi aprovado antes (alteração) ou não, com ou sem parecer.
    function testTheListTellsAChangeOfAnApprovedRegistration()
    {
        $phase = $this->evaluationPhaseWithASentEvaluation();
        $this->app->conn->executeStatement('DELETE FROM registration_evaluation');

        [$row] = $this->listRows($phase) + [null];
        $this->assertNull($row['evaluation'] ?? null, 'Linha ainda sem parecer');
        $this->assertSame('Cadastro novo', $row['registration'][EvaluationsTable::CHANGE] ?? null);

        $this->app->conn->insert('registration_meta', [
            'id' => $this->app->conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
            'object_id' => $row['registration']['id'],
            'key' => ApprovedVersion::FESTIVITY,
            'value' => '{}',
        ]);
        $this->app->conn->executeStatement('UPDATE registration SET edit_sent_timestamp = now() WHERE id = ?', [$row['registration']['id']]);

        [$row] = $this->listRows($phase) + [null];
        $this->assertSame('Alteração de cadastro', $row['registration'][EvaluationsTable::CHANGE] ?? null);
    }

    // Cada linha diz a situação do cadastro, e o recusado não se confunde com o devolvido.
    function testTheListTellsTheSituationOfTheRegistration()
    {
        $phase = $this->evaluationPhaseWithASentEvaluation();
        [$row] = $this->listRows($phase) + [null];
        $id = $row['registration']['id'];

        $this->app->conn->executeStatement('UPDATE registration SET status = 1, editable_fields = \'["field_1"]\', edit_sent_timestamp = NULL WHERE id = ?', [$id]);
        [$row] = $this->listRows($phase) + [null];
        $festivity = (new ProgramOpportunities)->isFestivityOpportunity($phase);
        $this->assertSame(Moderation::situationLabels($festivity)['returned'], $row['registration'][EvaluationsTable::SITUATION] ?? null);

        $this->app->conn->executeStatement('UPDATE registration SET status = 3, editable_fields = \'[]\' WHERE id = ?', [$id]);
        [$row] = $this->listRows($phase) + [null];
        $this->assertSame('Recusado', $row['registration'][EvaluationsTable::SITUATION] ?? null);
    }

    function testOtherOpportunitiesListNothingInTheSubsite()
    {
        $this->evaluationPhaseWithASentEvaluation();
        $phase = $this->evaluationPhaseWithASentEvaluation(asProgram: false);

        // No subsite dos Mestres, nem o saasSuperAdmin vê as inscrições de outra oportunidade (Services\RegistrationScope).
        $this->assertSame([], $this->listRows($phase), 'A lista de outra oportunidade vem vazia');
    }
}
