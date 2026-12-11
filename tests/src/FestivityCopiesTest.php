<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Event;
use MDC\Entities\Node;
use MDC\Jobs\RefreshTreeCopies;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use MDC\Services\TreeCuration;
use MDC\Services\TreeEquivalence;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// O festejo publicado acompanha a árvore atual no que copiou da classificação e da economia aprovadas: o evento e a
// versão aprovada mudam juntos; a resposta aprovada não muda.
class FestivityCopiesTest extends TestCase
{
    use BuildsFestivities;
    use CapturesLog;
    use CreatesSubsites;
    use OpportunityBuilder;
    use RequestFactory;
    use RunsDbUpdate;
    use RunsJobs;
    use UserDirector;

    private const CLASSIFICATION = Node::TREE_FESTIVITY_CLASSIFICATION;

    private const ECONOMY = Node::TREE_FESTIVITY_ECONOMY;

    private const REFRESH = 'mdc: recalcula as cópias das mestras e dos festejos pela árvore atual';

    private int $eventId;

    private int $registrationId;

    /** @var array<string, string> campo => nome do campo na inscrição */
    private array $fields;

    protected function setUp(): void
    {
        parent::setUp();

        $event = $this->draft();
        $this->complete($event);
        $event = $this->publishThroughApproval($event);
        $this->eventId = $event->id;
        $this->registrationId = (int) FestivityPublication::registrationOf($event);

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->createField('economia', FestivityEconomyField::SLUG, title: 'Economia criativa')
                ->done()
            ->save();
        $this->fields = ['classificacao' => $this->opportunityBuilder->getFieldName('classificacao'), 'economia' => $this->opportunityBuilder->getFieldName('economia')];

        $this->approve(
            $this->mirror(self::CLASSIFICATION, ['Celebrações e Rituais', 'Carnaval']),
            $this->mirror(self::ECONOMY, ['Artesanato', 'Artesão'])
        );
    }

    private function node(string $tree, string $name): Node
    {
        $id = $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ? AND status > 0 ORDER BY level LIMIT 1', [$tree, $name]);

        return $this->app->repo(Node::class)->find((int) $id);
    }

    /** O espelho do caminho dado, como a resposta grava. */
    private function mirror(string $tree, array $path): array
    {
        $nodes = [];
        $parent = null;

        foreach ($path as $name) {
            $id = (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ? AND status > 0 AND parent_id IS NOT DISTINCT FROM ?', [$tree, $name, $parent]);
            $nodes[] = ['id' => $id, 'parent' => $parent, 'name' => $name];
            $parent = $id;
        }

        return ['nodes' => $nodes, 'others' => []];
    }

    // A versão aprovada com as respostas e as chaves calculadas, e o evento com as mesmas chaves.
    private function approve(array $classification, array $economy): void
    {
        $copied = FestivityClassificationField::eventFields($classification) + FestivityEconomyField::eventFields($economy);
        $version = (array) ApprovedVersion::read($this->registrationId, ApprovedVersion::FESTIVITY);
        $version['fields'] = $copied + (array) ($version['fields'] ?? []);
        $version['answers'] = [$this->fields['classificacao'] => $classification, $this->fields['economia'] => $economy];
        ApprovedVersion::store($this->registrationId, ApprovedVersion::FESTIVITY, $version);

        $event = $this->app->repo('Event')->find($this->eventId);
        foreach ($copied as $key => $value) {
            $event->$key = $value;
        }
        $this->asSystem(fn () => $event->save(true));
    }

    private function event(): Event
    {
        $this->app->em->clear();

        return $this->app->repo('Event')->find($this->eventId);
    }

    private function version(): array
    {
        return (array) ApprovedVersion::read($this->registrationId, ApprovedVersion::FESTIVITY);
    }

    function testATypologyMovedToAnotherSegmentTakesTheEventWithIt()
    {
        $old = $this->node(self::CLASSIFICATION, 'Celebrações e Rituais')->id;
        $segment = $this->node(self::CLASSIFICATION, 'Expressões, Manifestações e Brincadeiras');
        $answers = $this->version()['answers'];

        (new TreeCuration)->move($this->node(self::CLASSIFICATION, 'Carnaval'), $segment);
        $this->assertSame('Celebrações e Rituais', $this->event()->{FestivityFields::SEGMENT}, 'Até o job rodar, o evento fica como estava');
        $this->runJobs();
        $event = $this->event();

        $this->assertSame('Expressões, Manifestações e Brincadeiras', $event->{FestivityFields::SEGMENT});
        $this->assertSame(['Carnaval'], (array) $event->{FestivityFields::TYPOLOGIES});
        $this->assertStringContainsString("|{$segment->id}|", (string) $event->{FestivityFields::NODES}, 'O filtro do Calendário acha pelo segmento novo');
        $this->assertStringNotContainsString("|{$old}|", (string) $event->{FestivityFields::NODES}, 'E não mais pelo antigo');
        $this->assertSame('Expressões, Manifestações e Brincadeiras', $this->version()['fields'][FestivityFields::SEGMENT], 'A versão aprovada acompanha o evento');
        $this->assertSame($answers, $this->version()['answers'], 'A resposta aprovada não muda');
    }

    function testRenamingAndDisablingReachTheEvent()
    {
        (new TreeCuration)->rename($this->node(self::ECONOMY, 'Artesão'), 'Artesão e Artesã');
        (new TreeCuration)->disable($this->node(self::CLASSIFICATION, 'Carnaval'));
        $this->runJobs();
        $event = $this->event();

        $this->assertSame(['Artesanato: Artesão e Artesã'], (array) $event->{FestivityFields::ECONOMY}, 'O nome novo');
        $this->assertSame(['Carnaval'], (array) $event->{FestivityFields::TYPOLOGIES}, 'O desativado mantém o nome aprovado');
    }

    function testAJoinedTypologyBecomesTheOneThatStays()
    {
        $carnaval = $this->node(self::CLASSIFICATION, 'Carnaval');
        (new TreeCuration)->disable($carnaval);

        (new TreeEquivalence)->mark($carnaval, $this->node(self::CLASSIFICATION, 'Festas do Ciclo Junino'));
        $this->runJobs();

        $this->assertSame(['Festas do Ciclo Junino'], (array) $this->event()->{FestivityFields::TYPOLOGIES});
    }

    function testAnActivityMovedToAnotherSegmentKeepsOnlyTheNewOne()
    {
        (new TreeCuration)->move($this->node(self::ECONOMY, 'Artesão'), $this->node(self::ECONOMY, 'Artes Visuais'));
        $this->runJobs();

        $this->assertSame(['Artes Visuais: Artesão'], (array) $this->event()->{FestivityFields::ECONOMY});
    }

    function testOnlyTheFestivitiesThatMarkedTheItemAreRefreshed()
    {
        $carnaval = $this->node(self::CLASSIFICATION, 'Carnaval')->id;
        $this->app->conn->update('mdc_tree_node', ['name' => 'Carnaval de Rua'], ['id' => $carnaval]);
        $publication = new FestivityPublication;

        $this->assertSame(0, $publication->refreshCopies(self::CLASSIFICATION, [$this->node(self::CLASSIFICATION, 'Festas do Ciclo Junino')->id]));
        $this->assertSame(1, $publication->refreshCopies(self::CLASSIFICATION, [$carnaval]));
        $this->assertSame(0, $publication->refreshCopies(self::CLASSIFICATION, [$carnaval]), 'Recalcular de novo não muda nada');
        $this->assertSame(['Carnaval de Rua'], (array) $this->event()->{FestivityFields::TYPOLOGIES});
    }

    // A republicação usa a versão aprovada guardada: o recálculo não volta atrás.
    function testARepublishedFestivityKeepsTheRefreshedCopy()
    {
        $this->app->conn->update('mdc_tree_node', ['name' => 'Carnaval de Rua'], ['id' => $this->node(self::CLASSIFICATION, 'Carnaval')->id]);
        (new FestivityPublication)->refreshCopies(self::CLASSIFICATION);
        $this->app->conn->executeStatement('UPDATE event SET status = ? WHERE id = ?', [Event::STATUS_DRAFT, $this->eventId]);

        $this->publishThroughApproval($this->event());
        $event = $this->event();

        $this->assertSame(Event::STATUS_ENABLED, $event->status);
        $this->assertSame(['Carnaval de Rua'], (array) $event->{FestivityFields::TYPOLOGIES});
    }

    function testTheUpdateRefreshesWhatTheCurationChangedBefore()
    {
        $this->app->conn->update('mdc_tree_node', ['name' => 'Carnaval de Rua'], ['id' => $this->node(self::CLASSIFICATION, 'Carnaval')->id]);

        $masters = $this->createSubsite('MestresDaCultura');

        $this->runUpdate(self::REFRESH, $this->opportunityBuilder->getInstance());
        $jobs = $this->app->repo('Job')->findBy(['type' => RefreshTreeCopies::SLUG]);

        $this->assertSame(array_fill(0, count(Node::TREES), $masters), array_map(fn ($job) => $job->subsite->id, $jobs), 'Um job por árvore, no subsite dos Mestres');

        foreach ($jobs as $job) {
            $job->execute();
        }

        $this->assertSame(['Carnaval de Rua'], (array) $this->event()->{FestivityFields::TYPOLOGIES});
    }
}
