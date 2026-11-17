<?php

namespace Tests\MDC;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MDC\Entities\Node;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A classificação do festejo na inscrição: o espelho da árvore, as regras ao salvar e enviar, a leitura da comissão,
 * do PDF e da planilha e a cópia ao evento.
 */
class FestivityClassificationFieldTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use TreeFieldRegistration;
    use UserDirector;

    private const SEGMENT = 'Celebrações e Rituais';

    private function idOf(string $name, string $tree = Node::TREE_FESTIVITY_CLASSIFICATION): int
    {
        return (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ?', [$tree, $name]);
    }

    private function curation(string $sql, array $params): void
    {
        $this->app->conn->executeStatement($sql, $params);
        $this->app->em->clear();
    }

    /** @return array{0: Registration, 1: string} rascunho numa oportunidade só com a classificação */
    private function draftWithField(): array
    {
        return $this->registrationWithTreeField(FestivityClassificationField::SLUG, 'Classificação');
    }

    private function choice(array $typologies = [], string $other = '', string $segment = self::SEGMENT): array
    {
        $segmentId = $this->idOf($segment);

        return [
            'nodes' => [$segmentId, ...array_map(fn ($name) => $this->idOf($name), $typologies)],
            'others' => $other === '' ? [] : [['parent' => $segmentId, 'text' => $other]],
        ];
    }

    /**
     * Cria a classificação na oportunidade do festejo, visível ou não para a comissão e, com `$condition`
     * ([campo, valor]), só quando o campo tem o valor; devolve o nome do campo.
     */
    private function addField(bool $visible, ?array $condition = null): string
    {
        $opportunity = $this->registration()->opportunity;
        $field = new RegistrationFieldConfiguration;
        $field->owner = $opportunity;
        $field->step = $opportunity->registrationSteps[0];
        $field->title = 'Classificação';
        $field->fieldType = FestivityClassificationField::SLUG;
        $field->required = false;

        if ($condition) {
            [$field->conditionalField, $field->conditionalValue] = $condition;
            $field->conditional = true;
        }

        $this->app->disableAccessControl();

        try {
            $field->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        if ($visible) {
            $fields = (array) json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = ?', [$opportunity->id]), true);
            $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = ? WHERE id = ?', [json_encode([$field->fieldName => 'true'] + $fields), $opportunity->id]);
        }

        $this->app->em->clear();
        $this->registration()->opportunity->registerRegistrationMetadata();

        return $field->fieldName;
    }

    /** @return string[] os erros do campo na gravação da inscrição */
    private function errorsOf(Registration $registration, string $field, array $value): array
    {
        App::i()->controller('registration')->setEntityProperties($registration, [$field => $value]);

        return $registration->getValidationErrors()[$field] ?? [];
    }

    function testStoresTheMirrorWithTheNamesOfTheTree()
    {
        [$registration, $field] = $this->draftWithField();
        $choice = $this->choice(['Carnaval'], 'Festa do Divino');
        $choice['nodes'] = array_map(fn ($id) => ['id' => $id, 'parent' => null, 'name' => 'do navegador'], $choice['nodes']);

        $registration = $this->answer($registration, $field, $choice);
        $segment = $this->idOf(self::SEGMENT);

        $this->assertSame([
            'nodes' => [
                ['id' => $segment, 'parent' => null, 'name' => self::SEGMENT],
                ['id' => $this->idOf('Carnaval'), 'parent' => $segment, 'name' => 'Carnaval'],
            ],
            'others' => [['parent' => $segment, 'text' => 'Festa do Divino']],
        ], $registration->$field);
        $this->assertArrayNotHasKey($field, $registration->getSendValidationErrors());
    }

    function testSavingRefusesATypologyOfAnotherSegmentMoreThanTwoAndAnItemOfAnotherTree()
    {
        [$registration, $field] = $this->draftWithField();
        $rules = sprintf('Escolha um segmento e de 1 a %d tipologias dele; a outra tipologia conta como uma.', FestivityClassificationField::MAX_TYPOLOGIES);
        $outside = $this->idOf('Carnaval');
        $otherSegment = $this->app->conn->fetchOne('SELECT name FROM mdc_tree_node WHERE tree = ? AND parent_id IS NULL AND name <> ? ORDER BY id LIMIT 1', [Node::TREE_FESTIVITY_CLASSIFICATION, self::SEGMENT]);

        $invalid = 'A classificação tem itens inválidos. Recarregue a página e confira a seleção.';
        $this->assertContains($invalid, $this->errorsOf($registration, $field, ['nodes' => [$this->idOf($otherSegment), $outside], 'others' => []]), 'Tipologia de outro segmento, sem o segmento dela');
        $this->assertContains($rules, $this->errorsOf($registration, $field, $this->choice(['Carnaval', 'Congadas'], 'Festa do Divino')), 'Duas e a outra');
        $this->assertContains($rules, $this->errorsOf($registration, $field, ['nodes' => [$this->idOf(self::SEGMENT), $this->idOf($otherSegment)], 'others' => []]), 'Dois segmentos');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, ['nodes' => [$this->idOf(self::SEGMENT, Node::TREE_ACTING)], 'others' => []]), 'Item da árvore de atuação');
        $this->assertContains($rules, $this->errorsOf($registration, $field, $this->choice()), 'Só o segmento');
        $this->assertSame([], $this->errorsOf($registration, $field, $this->choice(other: 'Festa do Divino')), 'A outra basta');
        $this->assertSame([], $this->errorsOf($registration, $field, $this->choice(['Carnaval', 'Congadas'])), 'Duas tipologias do segmento');
    }

    function testADisabledTypologyIsRefusedInTheDraft()
    {
        [$registration, $field] = $this->draftWithField();
        $registration = $this->answer($registration, $field, $this->choice(['Carnaval']));

        $this->curation('UPDATE mdc_tree_node SET status = ? WHERE id = ?', [Node::STATUS_DISABLED, $this->idOf('Carnaval')]);

        $this->assertContains(
            'Saíram da lista de classificação: Carnaval. Recarregue a página e confira a seleção.',
            $this->reload($registration)->getSendValidationErrors()[$field] ?? []
        );
    }

    // Na correção reaberta, o que já estava gravado fica; só o item desativado que entra é recusado.
    function testTheCorrectionKeepsTheStoredItemAndRefusesANewDisabledOne()
    {
        $this->createFestivityRegistration();
        $field = $this->addField(visible: true);
        $this->fill($field, json_encode($this->choice(['Carnaval'])));
        $this->moderate([$this->document => 'valid', $field => 'invalid']);
        $this->curation('UPDATE mdc_tree_node SET status = ? WHERE id IN (?, ?)', [Node::STATUS_DISABLED, $this->idOf('Carnaval'), $this->idOf('Congadas')]);

        $registration = $this->registration();
        $registration->registerFieldsMetadata();

        $this->assertNotSame(Registration::STATUS_DRAFT, $registration->status, 'A correção não é rascunho');
        $this->assertSame([], $this->errorsOf($registration, $field, $this->choice(['Carnaval'])), 'O gravado fica');
        $this->assertContains(
            'Saíram da lista de classificação: Congadas. Recarregue a página e confira a seleção.',
            $this->errorsOf($registration, $field, $this->choice(['Carnaval', 'Congadas'])),
            'O novo desativado é recusado'
        );
    }

    function testSendingFreezesTheNames()
    {
        [$registration, $field] = $this->draftWithField();
        $choice = $this->choice(['Carnaval']);
        $carnaval = $this->idOf('Carnaval');
        $registration = $this->answer($registration, $field, $choice);

        $this->curation('UPDATE mdc_tree_node SET name = ? WHERE id = ?', ['Carnaval de Rua', $carnaval]);
        $this->reload($registration)->send();
        $this->curation('UPDATE mdc_tree_node SET name = ? WHERE id = ?', ['Carnavais', $carnaval]);

        $this->assertSame('Carnaval de Rua', $this->reload($registration)->{$field}['nodes'][1]['name'], 'O nome do envio');
        $this->assertSame('Carnaval de Rua', $this->answer($this->reload($registration), $field, $choice)->{$field}['nodes'][1]['name'], 'Regravado, não muda');
    }

    function testTheCommissionReadsTheClassificationAndNotAHiddenField()
    {
        $this->createFestivityRegistration();
        $seen = $this->addField(visible: true);
        $hidden = $this->addField(visible: false);
        $this->fill($seen, json_encode($this->choice(['Carnaval'], 'Festa do Divino')));
        $this->fill($hidden, json_encode($this->choice(['Congadas'])));

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationevaluationtionformview';
        $this->app->view->controller = $controller;
        $result = $this->registration()->jsonSerialize();

        $this->assertSame(
            '<ul class="mdc-festivity-classification-view"><li>Segmento: Celebrações e Rituais</li><li>Tipologias: Carnaval</li><li>Outra tipologia: Festa do Divino</li></ul>',
            $result[$seen] ?? null
        );
        $this->assertArrayNotHasKey($hidden, $result, 'O que a comissão não vê não vem');
    }

    function testThePdfReadsTheClassificationAsText()
    {
        [$registration, $field] = $this->draftWithField();
        $registration = $this->answer($registration, $field, $this->choice(['Carnaval', 'Congadas']));

        $controller = $this->app->controller('registration');
        $controller->action = 'exportPDF';
        $this->app->view->controller = $controller;
        $registration->opportunity->registerRegistrationMetadata();

        $this->assertSame([FestivityClassificationField::class, 'unserializeAsText'], $this->app->getRegisteredMetadata(Registration::class)[$field]->unserialize);
        $this->assertSame("Segmento: Celebrações e Rituais\nTipologias: Carnaval, Congadas", $this->reload($registration)->$field);
    }

    function testTheMarkOfASimpleFieldDoesNotReachTheClassificationKeys()
    {
        foreach (FestivityClassificationField::COPIED_EVENT_KEYS as $key) {
            foreach (['text', 'select', 'checkbox', FestivityClassificationField::SLUG] as $type) {
                $this->assertFalse(FestivityPublication::acceptsEventKey($type, $key), "{$type} não vai a {$key}");
            }
        }
    }

    function testTheApprovedClassificationReachesTheEvent()
    {
        $this->createFestivityRegistration();
        $field = $this->addField(visible: true);
        $this->fill($field, json_encode($this->choice(['Carnaval', 'Congadas'])));

        $this->approve();
        $event = $this->event();

        $this->assertSame(self::SEGMENT, $event->{FestivityFields::SEGMENT});
        $this->assertSame(['Carnaval', 'Congadas'], (array) $event->{FestivityFields::TYPOLOGIES}, 'As tipologias em lista');
        $this->assertSame(
            [FestivityFields::SEGMENT => self::SEGMENT, FestivityFields::TYPOLOGIES => ['Carnaval', 'Congadas'], FestivityFields::OTHER_TYPOLOGY => ''],
            array_intersect_key($this->approvedVersion()['fields'], array_flip(FestivityClassificationField::COPIED_EVENT_KEYS)),
            'A versão guarda o que foi ao evento'
        );
    }

    function testAnUnansweredClassificationLeavesTheEventAndAHiddenOneClearsIt()
    {
        $this->createFestivityRegistration();
        $field = $this->addField(visible: true, condition: [$this->name, 'Samba de Roda']);
        $this->fill($this->name, 'Samba de Roda');
        $this->fill($field, json_encode($this->choice(['Carnaval'])));
        $this->approve();
        $this->assertSame(self::SEGMENT, $this->event()->{FestivityFields::SEGMENT}, 'Aprovada, chega ao evento');

        $this->fill($field, '');
        $this->approveAgain();
        $this->assertSame(self::SEGMENT, $this->event()->{FestivityFields::SEGMENT}, 'Sem resposta, o evento fica como estava');

        $this->fill($this->name, 'Reisado');
        $this->approveAgain();
        $event = $this->event();

        $this->assertSame(
            ['', [], ''],
            [(string) $event->{FestivityFields::SEGMENT}, (array) $event->{FestivityFields::TYPOLOGIES}, (string) $event->{FestivityFields::OTHER_TYPOLOGY}],
            'Escondida, limpa as chaves'
        );
    }

    function testTheTreeRouteServesTheFestivityTreeAndRefusesAnUnknownOne()
    {
        $this->app->run($this->requestFactory->GET('mdc', 'tree', ['tree' => Node::TREE_FESTIVITY_CLASSIFICATION]), false);
        $tree = json_decode((string) $this->app->response->getBody(), true);
        $segment = array_column($tree, null, 'name')[self::SEGMENT] ?? [];

        $this->assertContains('Carnaval', array_column($segment['children'] ?? [], 'name'));

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', 'tree', ['tree' => 'outra']), false);
        $this->assertSame(404, $this->app->response->getStatusCode());
    }
}
