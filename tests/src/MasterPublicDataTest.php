<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Jobs\RefreshTreeCopies;
use MDC\Services\ActingField;
use MDC\Services\FixedOpportunity;
use MDC\Services\MasterPublicData;
use MDC\Services\Moderation;
use MDC\Services\ProgramSeal;
use MDC\Services\TreeCuration;
use MDC\Services\TreeEquivalence;
use Psr\Http\Message\ServerRequestInterface;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// Na aprovação, o agente da mestra ganha os dados públicos do programa (nome artístico, UF, cidade, atuação), lidos
// pela API do core; ao deixar de estar aprovado, perde.
class MasterPublicDataTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use RunsDbUpdate;
    use RunsJobs;
    use UserDirector;

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLog();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('atuacao', ActingField::SLUG, title: 'Atuação Cultural')
                ->createField('cidade', 'municipio', title: 'Qual Cidade você vive?')
                ->createField('nome', 'agent-owner-field', title: 'Nome artístico', config: ['entityField' => 'nomeSocial'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->opportunity->id;

        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
    }

    // Enviada, com a atuação (Carnaval e Folia e Festa de Reis, em Celebrações e Rituais), a cidade e o nome artístico; sem
    // resposta no campo do nome, ele fica só no perfil.
    private function registration(bool $answerTheName = true): Registration
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();

        $nodes = [];
        foreach (['Carnaval', 'Folia e Festa de Reis'] as $name) {
            $node = $this->app->conn->fetchAssociative("SELECT id, parent_id FROM mdc_tree_node WHERE name = :name AND tree = 'atuacao' ORDER BY level LIMIT 1", ['name' => $name]);
            $nodes[$node['parent_id']] = ['id' => (int) $node['parent_id'], 'parent' => null, 'name' => 'Celebrações e Rituais'];
            $nodes[$node['id']] = ['id' => (int) $node['id'], 'parent' => (int) $node['parent_id'], 'name' => $name];
        }

        $this->app->disableAccessControl();
        $registration->owner->nomeSocial = 'Mestra Maria';
        $registration->owner->save(true);
        if ($answerTheName) {
            $registration->{$this->opportunityBuilder->getFieldName('nome')} = 'Mestra Maria';
        }
        $registration->{$this->opportunityBuilder->getFieldName('atuacao')} = ['nodes' => array_values($nodes), 'others' => []];
        $registration->{$this->opportunityBuilder->getFieldName('cidade')} = 'Olinda, PE';
        $registration->save(true);
        $registration->send();
        $this->app->enableAccessControl();

        return $registration;
    }

    private function agent(int $id): Agent
    {
        $this->app->em->clear();

        return $this->app->repo('Agent')->find($id);
    }

    private function call(ServerRequestInterface $request): void
    {
        $this->app->reset();
        $this->app->run($request, false);
    }

    private function setStatus(Registration $registration, string $method): void
    {
        $this->app->disableAccessControl();
        $this->app->repo('Registration')->find($registration->id)->$method();
        $this->app->enableAccessControl();
    }

    // A troca de status de outro cadastro da pessoa não tira do ar o cadastro aprovado: o selo e os dados ficam.
    function testAnotherRegistrationOfThePersonDoesNotTakeTheApprovedOneOffTheAir()
    {
        $old = $this->registration();
        $this->setStatus($old, 'setStatusToInvalid');
        $new = $this->registration();
        $agentId = $new->owner->id;
        $this->app->conn->executeStatement('UPDATE registration SET agent_id = :agent WHERE id = :id', ['agent' => $agentId, 'id' => $old->id]);
        $this->setStatus($new, 'setStatusToApproved');
        $this->assertSame('Mestra Maria', $this->agent($agentId)->{MasterPublicData::KNOWN_AS});

        $this->setStatus($old, 'setStatusToSent');

        $agent = $this->agent($agentId);
        $this->assertSame('Mestra Maria', $agent->{MasterPublicData::KNOWN_AS}, 'Os dados públicos seguem');
        $this->assertTrue((new ProgramSeal)->isGivenTo($agentId), 'O selo segue');
    }

    // Sem outro cadastro no ar, a saída do aprovado tira o selo e os dados da pessoa.
    function testTheLastApprovedRegistrationTakesThePersonOffTheAir()
    {
        $old = $this->registration();
        $this->setStatus($old, 'setStatusToInvalid');
        $new = $this->registration();
        $agentId = $new->owner->id;
        $this->app->conn->executeStatement('UPDATE registration SET agent_id = :agent WHERE id = :id', ['agent' => $agentId, 'id' => $old->id]);
        $this->setStatus($new, 'setStatusToApproved');

        $this->setStatus($new, 'setStatusToSent');

        $agent = $this->agent($agentId);
        $this->assertSame('', (string) $agent->{MasterPublicData::KNOWN_AS}, 'Os dados públicos saem');
        $this->assertFalse((new ProgramSeal)->isGivenTo($agentId), 'O selo sai');
    }

    function testTheApprovalPublishesTheProgramData()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;

        $this->setStatus($registration, 'setStatusToApproved');
        $agent = $this->agent($agentId);

        $this->assertSame('Mestra Maria', $agent->{MasterPublicData::KNOWN_AS});
        $this->assertSame('PE', $agent->{MasterPublicData::UF});
        $this->assertSame('Nordeste', $agent->{MasterPublicData::REGION});
        $this->assertSame('Olinda, PE', $agent->{MasterPublicData::CITY});
        $this->assertSame('Carnaval, Folia e Festa de Reis', $agent->{MasterPublicData::ACTIVITIES});
        $carnaval = (int) $this->app->conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Carnaval' AND tree = 'atuacao' ORDER BY level LIMIT 1");
        $this->assertStringContainsString("|{$carnaval}|", (string) $agent->{MasterPublicData::ACTING}, 'Os itens da atuação, para o filtro');
    }

    // A aprovação em outro edital da instalação não dá o selo, não publica dados nem manda o e-mail do programa.
    function testTheApprovalInAnotherOpportunityLeavesTheProgramOut()
    {
        $other = $this->opportunityBuilder
            ->reset(owner: $this->opportunity->owner, owner_entity: $this->opportunity->owner)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->getInstance();
        $registration = $this->registrationDirector->createSentRegistrations($other, 1)[0];
        $agentId = $registration->owner->id;

        $this->setStatus($registration, 'setStatusToApproved');

        $this->assertFalse((new ProgramSeal)->isGivenTo($agentId), 'Sem o selo dos Mestres');
        $this->assertEmpty($this->agent($agentId)->{MasterPublicData::KNOWN_AS}, 'Sem os dados públicos de mestre');
        $mails = $this->app->conn->fetchOne("SELECT count(*) FROM job WHERE metadata::text LIKE '%' || :template || '%'", ['template' => Moderation::MAIL_APPROVED]);
        $this->assertSame(0, (int) $mails, 'Sem o e-mail de aprovação do programa');
    }

    private function assertTheApprovalPublishesTheNameSent(Registration $registration): void
    {
        $agentId = $registration->owner->id;

        $this->app->disableAccessControl();
        $owner = $this->agent($agentId);
        $owner->nomeSocial = 'Nome trocado depois do envio';
        $owner->save(true);
        $this->app->enableAccessControl();

        $this->setStatus($registration, 'setStatusToApproved');

        $this->assertSame('Mestra Maria', $this->agent($agentId)->{MasterPublicData::KNOWN_AS});
    }

    // A aprovação publica a resposta do campo, não o nome trocado depois no perfil.
    function testTheApprovalPublishesTheAnswerNotTheProfileName()
    {
        $this->assertTheApprovalPublishesTheNameSent($this->registration());
    }

    // Sem resposta no campo, a aprovação publica a cópia do perfil feita no envio.
    function testWithoutAnAnswerTheApprovalPublishesTheCopyMadeOnSending()
    {
        $this->assertTheApprovalPublishesTheNameSent($this->registration(answerTheName: false));
    }

    function testAVisitorReadsItThroughTheApi()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $this->app->auth->logout();

        $found = (new ApiQuery(Agent::class, ['@select' => 'id,' . MasterPublicData::UF, MasterPublicData::UF => 'EQ(PE)', 'id' => "EQ({$agentId})"]))->find();

        $this->assertSame('PE', $found[0][MasterPublicData::UF] ?? null, 'A busca filtra e lê a UF como visitante');
    }

    function testLeavingTheApprovalClearsIt()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');

        $this->setStatus($registration, 'setStatusToNotApproved');
        $agent = $this->agent($agentId);

        foreach ([MasterPublicData::KNOWN_AS, MasterPublicData::UF, MasterPublicData::REGION, MasterPublicData::CITY, MasterPublicData::ACTIVITIES, MasterPublicData::ACTING] as $key) {
            $this->assertEmpty($agent->$key, "{$key} sai com a aprovação");
        }
    }

    function testTheApprovedWithAStateGetTheRegion()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $this->app->conn->executeStatement('DELETE FROM agent_meta WHERE object_id = :id AND key = :key', ['id' => $agentId, 'key' => MasterPublicData::REGION]);
        $other = $this->registration();
        $this->setStatus($other, 'setStatusToApproved');
        $this->app->conn->executeStatement('UPDATE agent_meta SET value = :value WHERE object_id = :id AND key = :key', ['id' => $other->owner->id, 'key' => MasterPublicData::REGION, 'value' => 'Sul']);

        $update = 'mdc: publica a região das mestras aprovadas';
        $this->runUpdate($update, $registration->opportunity);
        $region = fn (int $id) => $this->app->conn->fetchOne('SELECT value FROM agent_meta WHERE object_id = ? AND key = ?', [$id, MasterPublicData::REGION]);
        $this->assertSame(['Nordeste', 'Sul'], [$region($agentId), $region($other->owner->id)], 'Só quem tem UF e não tem região');

        $this->runUpdate($update, $registration->opportunity);
        $this->assertSame(1, (int) $this->app->conn->fetchOne('SELECT count(*) FROM agent_meta WHERE object_id = ? AND key = ?', [$agentId, MasterPublicData::REGION]), 'Rodar de novo não grava de novo');
    }

    // A mestra não reescreve os dados públicos pelo PATCH, PUT ou POST do próprio agente; o resto da edição segue.
    function testTheOwnerCannotRewriteThePublicData()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $this->login($registration->owner->user);

        $forged = [MasterPublicData::KNOWN_AS => 'Outro Nome', MasterPublicData::CITY => 'Salvador, BA', MasterPublicData::UF => 'BA',
            MasterPublicData::ACTIVITIES => 'Outra', MasterPublicData::ACTING => '|1|'];
        $this->call($this->requestFactory->PATCH_entity($this->agent($agentId), $forged + ['shortDescription' => 'Editado no PATCH']));
        $this->call($this->requestFactory->PATCH_entity($this->agent($agentId), $forged)->withMethod('PUT'));
        $this->call($this->requestFactory->POST('agent', 'single', [$agentId], $forged));
        $agent = $this->agent($agentId);

        $this->assertSame('Mestra Maria', $agent->{MasterPublicData::KNOWN_AS});
        $this->assertSame('Olinda, PE', $agent->{MasterPublicData::CITY});
        $this->assertSame('PE', $agent->{MasterPublicData::UF});
        $this->assertSame('Carnaval, Folia e Festa de Reis', $agent->{MasterPublicData::ACTIVITIES});
        $this->assertNotSame('|1|', $agent->{MasterPublicData::ACTING});
        $this->assertSame('Editado no PATCH', $agent->shortDescription, 'O resto da edição segue');
    }

    private const REFRESH = 'mdc: recalcula a atuação das mestras aprovadas na árvore v2';

    function testTheApprovedActingFollowsTheTreeAfterTheSwap()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');

        $conn = $this->app->conn;
        $carnaval = (int) $conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Carnaval' AND tree = 'atuacao' ORDER BY level LIMIT 1");
        $folia = (int) $conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Folia e Festa de Reis' AND tree = 'atuacao' ORDER BY level LIMIT 1");
        $saberes = (int) $conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Saberes e Ofícios' AND tree = 'atuacao' AND parent_id IS NULL");
        $conn->update('mdc_tree_node', ['name' => 'Folia Renomeada'], ['id' => $folia]);
        $conn->update('mdc_tree_node', ['parent_id' => $saberes], ['id' => $carnaval]);

        $this->runUpdate(self::REFRESH, $this->opportunity);
        $agent = $this->agent($agentId);

        $this->assertSame('Carnaval, Folia Renomeada', $agent->{MasterPublicData::ACTIVITIES}, 'O nome atual');
        $this->assertStringContainsString("|{$saberes}|", (string) $agent->{MasterPublicData::ACTING}, 'O pai novo entra no filtro');
        $this->assertStringContainsString("|{$carnaval}|", (string) $agent->{MasterPublicData::ACTING});
        $this->assertSame(0, (new MasterPublicData)->refreshActing($this->opportunity), 'Recalcular de novo não muda nada');
    }

    // Atualização devolvida para correção: a mestra segue no ar com a versão aprovada e a cópia acompanha a árvore.
    // Fora de "Aprovado", o cadastro não está no ar e a atualização não o alcança.
    function testTheRefreshDoesNotReachARegistrationThatLeftTheApproval()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $this->app->conn->update('registration', ['status' => Registration::STATUS_SENT], ['id' => $registration->id]);
        $folia = (int) $this->app->conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Folia e Festa de Reis' AND tree = 'atuacao' ORDER BY level LIMIT 1");
        $this->app->conn->update('mdc_tree_node', ['name' => 'Folia Renomeada'], ['id' => $folia]);

        $this->runUpdate(self::REFRESH, $this->opportunity);

        $this->assertSame('Carnaval, Folia e Festa de Reis', $this->agent($agentId)->{MasterPublicData::ACTIVITIES});
    }

    function testADraftOrASentRegistrationNeverApprovedIsLeftOut()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;

        $this->assertSame(0, (new MasterPublicData)->refreshActing($this->opportunity));
        $this->assertSame('', (string) $this->agent($agentId)->{MasterPublicData::ACTIVITIES}, 'Enviada sem aprovação não ganha dado público');
    }

    function testTheRefreshWaitsForTheSwap()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $before = $this->agent($agentId)->{MasterPublicData::ACTIVITIES};
        $folia = (int) $this->app->conn->fetchOne("SELECT id FROM mdc_tree_node WHERE name = 'Folia e Festa de Reis' AND tree = 'atuacao' ORDER BY level LIMIT 1");
        $this->app->conn->update('mdc_tree_node', ['name' => 'Folia Renomeada'], ['id' => $folia]);
        $this->app->conn->delete('db_update', ['name' => 'mdc: troca a árvore de atuação v1 pela v2']);

        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        $this->assertFalse($updates[self::REFRESH](), 'Sem a troca registrada, espera a próxima subida');
        $this->assertSame($before, $this->agent($agentId)->{MasterPublicData::ACTIVITIES});
    }

    // A busca por nome da página de Mestras e Mestres procura também o nome artístico.
    function testTheNameSearchAlsoFindsTheArtisticName()
    {
        $registration = $this->registration();
        $agentId = $registration->owner->id;
        $this->setStatus($registration, 'setStatusToApproved');
        $this->app->auth->logout();

        $found = (new ApiQuery(Agent::class, ['@select' => 'id', '@keyword' => '%mestra maria%', 'id' => "EQ({$agentId})"]))->find();

        $this->assertSame([$agentId], array_column($found, 'id'));
    }

    function testTheSearchPageOpensForVisitors()
    {
        $this->app->auth->logout();
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'masters'), false);
        $body = (string) $this->app->response->getBody();

        $this->assertSame(200, $this->app->response->getStatusCode());
        $this->assertStringContainsString('<mdc-masters-search', $body);
    }

    private function node(string $name, string $tree = Node::TREE_ACTING): Node
    {
        $id = $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE name = :name AND tree = :tree AND status > 0 ORDER BY level LIMIT 1', ['name' => $name, 'tree' => $tree]);

        return $this->app->repo(Node::class)->find((int) $id);
    }

    private function approvedAgent(): int
    {
        $registration = $this->registration();
        $this->setStatus($registration, 'setStatusToApproved');

        return $registration->owner->id;
    }

    private function queuedRefreshes(): int
    {
        return (int) $this->app->conn->fetchOne('SELECT count(*) FROM job WHERE name = ?', [RefreshTreeCopies::SLUG]);
    }

    function testMovingAnItemInTheCurationReachesTheCopyThroughTheJob()
    {
        $agentId = $this->approvedAgent();
        $saberes = $this->node('Saberes e Ofícios')->id;

        (new TreeCuration)->move($this->node('Carnaval'), $this->node('Saberes e Ofícios'));

        $this->assertStringNotContainsString("|{$saberes}|", (string) $this->agent($agentId)->{MasterPublicData::ACTING}, 'Até o job rodar, a cópia fica como estava');
        $this->runJobs();
        $this->assertStringContainsString("|{$saberes}|", (string) $this->agent($agentId)->{MasterPublicData::ACTING}, 'O pai novo entra no filtro');
        $this->assertSame(0, $this->queuedRefreshes(), 'O job sai da fila');
    }

    function testRenamingAndDisablingInTheCurationReachTheCard()
    {
        $agentId = $this->approvedAgent();
        $carnaval = $this->node('Carnaval')->id;

        (new TreeCuration)->rename($this->node('Folia e Festa de Reis'), 'Folia de Reis');
        (new TreeCuration)->disable($this->node('Carnaval'));
        $this->runJobs();
        $agent = $this->agent($agentId);

        $this->assertSame('Carnaval, Folia de Reis', $agent->{MasterPublicData::ACTIVITIES}, 'O nome novo; o desativado mantém o aprovado');
        $this->assertStringNotContainsString("|{$carnaval}|", (string) $agent->{MasterPublicData::ACTING}, 'O desativado sai do filtro');
    }

    function testMarkingAndUndoingAnEquivalenceReachTheCopy()
    {
        $agentId = $this->approvedAgent();
        $carnaval = $this->node('Carnaval');
        $folia = $this->node('Folia e Festa de Reis');
        (new TreeCuration)->disable($carnaval);

        (new TreeEquivalence)->mark($carnaval, $folia);
        $this->runJobs();
        $this->assertSame('Folia e Festa de Reis', $this->agent($agentId)->{MasterPublicData::ACTIVITIES}, 'O juntado vira o que fica');

        (new TreeEquivalence)->undo($this->app->repo(Node::class)->find($carnaval->id));
        $this->runJobs();
        $this->assertSame('Carnaval, Folia e Festa de Reis', $this->agent($agentId)->{MasterPublicData::ACTIVITIES}, 'Desfeita, volta o nome aprovado');
    }

    function testTheRefreshReachesOnlyWhoMarkedTheItems()
    {
        $agentId = $this->approvedAgent();
        $folia = $this->node('Folia e Festa de Reis')->id;
        $this->app->conn->update('mdc_tree_node', ['name' => 'Folia Renomeada'], ['id' => $folia]);
        $refresh = new MasterPublicData;

        $this->assertSame(0, $refresh->refreshActing($this->opportunity, []), 'Sem itens, ninguém');
        $this->assertSame(0, $refresh->refreshActing($this->opportunity, [$this->node('Saberes e Ofícios')->id]), 'Quem não marcou o item fica de fora');
        $this->assertSame(1, $refresh->refreshActing($this->opportunity, [$folia]));
        $this->assertSame('Carnaval, Folia Renomeada', $this->agent($agentId)->{MasterPublicData::ACTIVITIES});
    }

    function testEveryMasterWhoMarkedTheItemIsRefreshed()
    {
        $first = $this->approvedAgent();
        $second = $this->approvedAgent();
        $folia = $this->node('Folia e Festa de Reis')->id;
        $this->app->conn->update('mdc_tree_node', ['name' => 'Folia Renomeada'], ['id' => $folia]);

        $this->assertSame(2, (new MasterPublicData)->refreshActing($this->opportunity, [$folia]));
        $this->assertSame('Carnaval, Folia Renomeada', $this->agent($first)->{MasterPublicData::ACTIVITIES});
        $this->assertSame('Carnaval, Folia Renomeada', $this->agent($second)->{MasterPublicData::ACTIVITIES});
    }

    function testAFestivityTreeQueuesItsOwnRefresh()
    {
        $segment = $this->app->conn->fetchOne("SELECT name FROM mdc_tree_node WHERE tree = 'festejos-classificacao' AND parent_id IS NULL AND status > 0 LIMIT 1");

        (new TreeCuration)->rename($this->node($segment, Node::TREE_FESTIVITY_CLASSIFICATION), $segment . ' Renomeado');
        $metadata = json_decode((string) $this->app->conn->fetchOne('SELECT metadata FROM job WHERE name = ?', [RefreshTreeCopies::SLUG]), true);

        $this->assertSame(Node::TREE_FESTIVITY_CLASSIFICATION, $metadata['tree'], 'O recálculo é da árvore do item');
    }
}
