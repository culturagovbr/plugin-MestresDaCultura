<?php

namespace Tests\MDC;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\TreeCuration;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * O rascunho de festejo com tipologia ou atividade que a curadoria levou para outro segmento: avisado no envio, como o
 * item desativado; o enviado fica como foi gravado.
 */
class FestivityMovedItemTest extends TestCase
{
    use OpportunityBuilder;
    use RegistrationDirector;
    use UserDirector;

    private Registration $registration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->createField('economia', FestivityEconomyField::SLUG, title: 'Economia criativa')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        [$this->registration] = $this->registrationDirector->createDraftRegistrations($opportunity, 1);
    }

    private function nodeOf(string $tree, string $name): Node
    {
        return $this->app->repo(Node::class)->findOneBy(['tree' => $tree, 'name' => $name]);
    }

    private function answer(string $field, array $nodes): void
    {
        $this->registration->opportunity->registerRegistrationMetadata();
        $this->registration->registerFieldsMetadata();
        App::i()->controller('registration')->setEntityProperties($this->registration, [$this->opportunityBuilder->getFieldName($field) => ['nodes' => $nodes, 'others' => []]]);
        $this->registration->save(true);
    }

    /** @return list<string> os erros de envio do campo */
    private function errors(string $field): array
    {
        $this->app->em->clear();
        $registration = $this->app->repo('Registration')->find($this->registration->id);
        $registration->registerFieldsMetadata();

        return $registration->getSendValidationErrors()[$this->opportunityBuilder->getFieldName($field)] ?? [];
    }

    function testAMovedTypologyIsPointedOutInTheDraft()
    {
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $this->answer('classificacao', [$this->nodeOf($tree, 'Celebrações e Rituais')->id, $this->nodeOf($tree, 'Carnaval')->id]);

        (new TreeCuration)->move($this->nodeOf($tree, 'Carnaval'), $this->nodeOf($tree, 'Identidades, Territórios e Comunidades'));

        $this->assertSame(['Mudaram de segmento na lista de classificação: Carnaval. Recarregue a página e confira a seleção.'], $this->errors('classificacao'));
    }

    function testAMovedActivityIsPointedOutInTheDraft()
    {
        $tree = Node::TREE_FESTIVITY_ECONOMY;
        $this->answer('economia', [$this->nodeOf($tree, 'Áreas Técnicas')->id, $this->nodeOf($tree, 'Cenotécnico')->id]);

        (new TreeCuration)->move($this->nodeOf($tree, 'Cenotécnico'), $this->nodeOf($tree, 'Artesanato'));

        $this->assertSame(['Mudaram de segmento na lista de economia criativa: Cenotécnico. Recarregue a página e confira a seleção.'], $this->errors('economia'));
    }

    function testTheSentAnswerStaysAsItWasStored()
    {
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $this->answer('classificacao', [$this->nodeOf($tree, 'Celebrações e Rituais')->id, $this->nodeOf($tree, 'Carnaval')->id]);
        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $this->registration->id]);

        (new TreeCuration)->move($this->nodeOf($tree, 'Carnaval'), $this->nodeOf($tree, 'Identidades, Territórios e Comunidades'));

        $this->assertSame([], $this->errors('classificacao'), 'O enviado não é conferido de novo');
    }

    function testAnUnmarkedMoveOrTheSentEconomyGiveNoWarning()
    {
        $tree = Node::TREE_FESTIVITY_ECONOMY;
        $this->answer('economia', [$this->nodeOf($tree, 'Áreas Técnicas')->id, $this->nodeOf($tree, 'Cenotécnico')->id]);

        (new TreeCuration)->move($this->nodeOf($tree, 'Iluminador'), $this->nodeOf($tree, 'Artesanato'));
        $this->assertSame([], $this->errors('economia'), 'Item não marcado');

        $this->app->conn->executeStatement('UPDATE registration SET status = ? WHERE id = ?', [Registration::STATUS_SENT, $this->registration->id]);
        (new TreeCuration)->move($this->nodeOf($tree, 'Cenotécnico'), $this->nodeOf($tree, 'Artesanato'));
        $this->assertSame([], $this->errors('economia'), 'O enviado não é conferido de novo');
    }

    function testADisabledItemWinsAndAMoveToTheRootIsPointedOut()
    {
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        $segment = $this->nodeOf($tree, 'Celebrações e Rituais');
        $this->answer('classificacao', [$segment->id, $this->nodeOf($tree, 'Carnaval')->id, $this->nodeOf($tree, 'Festas do Ciclo Junino')->id]);
        $curation = new TreeCuration;

        $curation->move($this->nodeOf($tree, 'Carnaval'), null);
        $this->assertSame(['Mudaram de segmento na lista de classificação: Carnaval. Recarregue a página e confira a seleção.'], $this->errors('classificacao'), 'Para a raiz');

        $curation->disable($this->nodeOf($tree, 'Festas do Ciclo Junino'));
        $this->assertSame(['Saíram da lista de classificação: Festas do Ciclo Junino. Recarregue a página e confira a seleção.'], $this->errors('classificacao'), 'O desativado vem antes');
    }

    function testADraftSavedFromAnOldPageAfterTheMoveIsRefused()
    {
        $tree = Node::TREE_FESTIVITY_CLASSIFICATION;
        (new TreeCuration)->move($this->nodeOf($tree, 'Carnaval'), $this->nodeOf($tree, 'Identidades, Territórios e Comunidades'));

        $this->answer('classificacao', [$this->nodeOf($tree, 'Celebrações e Rituais')->id, $this->nodeOf($tree, 'Carnaval')->id]);

        $this->assertNotSame([], $this->errors('classificacao'), 'A página antiga não envia a tipologia em outro segmento');
    }
}
