<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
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
    use OwnFieldRegistration;
    use UserDirector;

    private const SEGMENT = 'Celebrações e Rituais';

    private const REVISE = 'Revise a classificação: "Não identificado" saiu da lista; marque uma opção ou "Outro (informar)".';

    private function idOf(string $name, string $tree = Node::TREE_FESTIVITY_CLASSIFICATION): int
    {
        return (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ?', [$tree, $name]);
    }

    /** @return array{0: Registration, 1: string} rascunho numa oportunidade só com a classificação */
    private function draftWithField(): array
    {
        return $this->registrationWithOwnField(FestivityClassificationField::SLUG, 'Classificação');
    }

    private function choice(array $typologies = [], string $other = '', string $segment = self::SEGMENT): array
    {
        $segmentId = $this->idOf($segment);

        return [
            'nodes' => [$segmentId, ...array_map(fn ($name) => $this->idOf($name), $typologies)],
            'others' => $other === '' ? [] : [['parent' => $segmentId, 'text' => $other]],
        ];
    }

    // Cria a subtipologia abaixo da tipologia, como a curadoria.
    private function subtypology(string $name, string $typology): int
    {
        $this->app->disableAccessControl();

        try {
            $node = new Node;
            $node->parent = $this->app->repo(Node::class)->find($this->idOf($typology));
            $node->name = $name;
            $node->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        $this->app->em->clear();

        return $node->id;
    }

    function testASubtypologyStaysUnderItsTypologyAndDoesNotCountAsOne()
    {
        $frevo = $this->subtypology('Frevo', 'Carnaval');
        [$registration, $field] = $this->draftWithField();
        $choice = $this->choice(['Carnaval', 'Congadas']);
        $choice['nodes'][] = $frevo;

        $registration = $this->answer($registration, $field, $choice);

        $this->assertSame(['id' => $frevo, 'parent' => $this->idOf('Carnaval'), 'name' => 'Frevo'], $registration->$field['nodes'][3]);
        $this->assertArrayNotHasKey($field, $registration->getSendValidationErrors(), 'Duas tipologias e uma subtipologia');
        $this->assertSame(
            "Segmento: Celebrações e Rituais\nTipologias: Carnaval, Congadas\nSubtipologias: Carnaval › Frevo",
            FestivityClassificationField::toText($registration->$field)
        );
    }

    function testSavingRefusesASubtypologyOutOfPlace()
    {
        $frevo = $this->subtypology('Frevo', 'Carnaval');
        $passo = $this->subtypology('Passo', 'Frevo');
        [$registration, $field] = $this->draftWithField();
        $carnaval = $this->idOf('Carnaval');
        $invalid = 'A classificação tem itens inválidos. Recarregue a página e confira a seleção.';
        $with = fn (array $extra) => array_merge_recursive($this->choice(['Carnaval']), $extra);

        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['nodes' => [$frevo, $passo]])), 'Abaixo da subtipologia');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['nodes' => [$frevo], 'others' => [['parent' => $frevo, 'text' => 'X']]])), 'Texto abaixo da subtipologia');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['others' => [['parent' => $carnaval, 'text' => 'A'], ['parent' => $carnaval, 'text' => 'B']]])), 'Dois textos na tipologia');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['nodes' => [$frevo], 'more' => [['at' => "n{$carnaval}", 'unidentified' => true]]])), '"Não identificado" com a subtipologia');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['more' => [['at' => 'n' . $this->idOf('Congadas'), 'unidentified' => true]]])), '"Não identificado" em tipologia não marcada');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $with(['more' => [['at' => 'n' . $this->idOf(self::SEGMENT), 'unidentified' => true]]])), '"Não identificado" no segmento');
        $this->assertSame([], $this->errorsOf($registration, $field, $with(['others' => [['parent' => $carnaval, 'text' => 'Bloco de rua']]])), 'Um texto na tipologia');
    }

    function testSendingRequiresTheSubtypologyWhereTheTypologyHasThem()
    {
        $this->subtypology('Frevo', 'Carnaval');
        [$registration, $field] = $this->draftWithField();
        $carnaval = $this->idOf('Carnaval');
        $missing = 'Escolha a subtipologia de: Carnaval. Se não estiver na lista, marque "Outro (informar)".';

        $registration = $this->answer($registration, $field, $this->choice(['Carnaval', 'Congadas']));
        $this->assertContains($missing, $registration->getSendValidationErrors()[$field] ?? [], 'Congadas não tem subtipologia');

        $unidentified = $this->answer($registration, $field, $this->choice(['Carnaval']) + ['more' => [['at' => "n{$carnaval}", 'unidentified' => 1]]]);
        $this->assertSame([['at' => "n{$carnaval}", 'unidentified' => true]], $unidentified->$field['more']);
        $this->assertContains(self::REVISE, $unidentified->getSendValidationErrors()[$field] ?? [], 'O "Não identificado" antigo não vale no envio');
        $this->assertSame("Segmento: Celebrações e Rituais\nTipologias: Carnaval\nSubtipologias: Carnaval › Não identificado", FestivityClassificationField::toText($unidentified->$field));

        $written = $this->choice(['Carnaval']);
        $written['others'][] = ['parent' => $carnaval, 'text' => 'Bloco de rua'];
        $written = $this->answer($registration, $field, $written);
        $this->assertArrayNotHasKey($field, $written->getSendValidationErrors(), 'O texto basta');
        $this->assertSame("Segmento: Celebrações e Rituais\nTipologias: Carnaval\nSubtipologias: Carnaval › Outra: Bloco de rua", FestivityClassificationField::toText($written->$field));

        $this->curation('UPDATE mdc_tree_node SET status = ? WHERE name = ? AND tree = ?', [Node::STATUS_DISABLED, 'Frevo', Node::TREE_FESTIVITY_CLASSIFICATION]);
        $this->assertArrayNotHasKey($field, $this->answer($this->reload($registration), $field, $this->choice(['Carnaval']))->getSendValidationErrors(), 'A subtipologia desativada não cobra');
    }

    function testTheOldUnidentifiedTypologyIsReadButNotSent()
    {
        [$registration, $field] = $this->draftWithField();
        $segment = $this->idOf(self::SEGMENT);
        $invalid = 'A classificação tem itens inválidos. Recarregue a página e confira a seleção.';
        $unidentified = ['more' => [['at' => "n{$segment}", 'unidentified' => true]]];

        $registration = $this->answer($registration, $field, $this->choice() + $unidentified);

        $this->assertSame([['at' => "n{$segment}", 'unidentified' => true]], $registration->$field['more']);
        $this->assertContains(self::REVISE, $registration->getSendValidationErrors()[$field] ?? [], 'O "Não identificado" antigo não vale no envio');
        $this->assertSame("Segmento: Celebrações e Rituais\nTipologias: Não identificado", FestivityClassificationField::toText($registration->$field));
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $this->choice(other: 'Festa do Divino') + $unidentified), 'Sozinho, sem o "Outro"');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $this->choice() + ['more' => [['at' => "n{$segment}", 'unidentified' => true], ['at' => "n{$segment}.t", 'text' => 'X']]]), 'Nada abaixo dele');
    }

    function testAWrittenTypologyMayHaveAWrittenSubtypology()
    {
        [$registration, $field] = $this->draftWithField();
        $segment = $this->idOf(self::SEGMENT);
        $carnaval = $this->idOf('Carnaval');
        $invalid = 'A classificação tem itens inválidos. Recarregue a página e confira a seleção.';
        $below = ['more' => [['at' => "n{$segment}.t", 'text' => ' Folia ']]];

        $registration = $this->answer($registration, $field, $this->choice(other: 'Festa do Divino') + $below);

        $this->assertSame([['at' => "n{$segment}.t", 'text' => 'Folia']], $registration->$field['more']);
        $this->assertArrayNotHasKey($field, $registration->getSendValidationErrors());
        $this->assertSame(
            "Segmento: Celebrações e Rituais\nOutra tipologia: Festa do Divino\nSubtipologias: Festa do Divino › Outra: Folia",
            FestivityClassificationField::toText($registration->$field)
        );
        $this->assertArrayNotHasKey($field, $this->answer($registration, $field, $this->choice(other: 'Festa do Divino'))->getSendValidationErrors(), 'Sem a subtipologia, o caminho termina no texto');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $this->choice(['Carnaval']) + $below), 'Sem a tipologia escrita');
        $withText = $this->choice(['Carnaval'], 'Festa do Divino');
        $withText['others'][] = ['parent' => $carnaval, 'text' => 'Bloco de rua'];
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $withText + ['more' => [['at' => "n{$carnaval}.t", 'text' => 'X']]]), 'Abaixo da subtipologia escrita, nada');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, $this->choice(other: 'Festa do Divino') + ['more' => [['at' => "n{$segment}.t", 'unidentified' => true]]]), 'Abaixo de texto, só texto');
    }

    function testTheDraftSavesWithoutTheSubtypology()
    {
        $this->subtypology('Frevo', 'Carnaval');
        [$registration, $field] = $this->draftWithField();
        $choice = $this->choice(['Carnaval']);

        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registration', 'single', [$registration->id], [$field => $choice]), false);

        $this->assertSame(200, $this->app->response->getStatusCode(), 'O rascunho grava sem a subtipologia');
        $this->assertSame($choice['nodes'], array_column($this->reload($registration)->$field['nodes'], 'id'));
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
        $rules = sprintf('Escolha um segmento e de 1 a %d tipologias dele; "Outro" conta como uma.', FestivityClassificationField::MAX_TYPOLOGIES);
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
        $field = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true);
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
        $seen = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true);
        $hidden = $this->addFestivityField(FestivityClassificationField::SLUG, visible: false);
        $this->fill($seen, json_encode($this->choice(['Carnaval'], 'Festa do Divino')));
        $this->fill($hidden, json_encode($this->choice(['Congadas'])));

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationevaluationtionformview';
        $this->app->view->controller = $controller;
        $result = $this->registration()->jsonSerialize();

        $this->assertSame(
            '<ul class="mdc-festivity-tree-view"><li>Segmento: Celebrações e Rituais</li><li>Tipologias: Carnaval</li><li>Outra tipologia: Festa do Divino</li></ul>',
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
        $field = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true);
        $this->fill($field, json_encode($this->choice(['Carnaval', 'Congadas'])));

        $this->approve();
        $event = $this->event();

        $this->assertSame(self::SEGMENT, $event->{FestivityFields::SEGMENT});
        $this->assertSame(['Carnaval', 'Congadas'], (array) $event->{FestivityFields::TYPOLOGIES}, 'As tipologias em lista');
        $this->assertSame(
            [FestivityFields::SEGMENT => self::SEGMENT, FestivityFields::TYPOLOGIES => ['Carnaval', 'Congadas'], FestivityFields::OTHER_TYPOLOGY => '', FestivityFields::NODES => "|{$this->idOf(self::SEGMENT)}|{$this->idOf('Carnaval')}|{$this->idOf('Congadas')}|", FestivityFields::SUBTYPOLOGIES => []],
            array_intersect_key($this->approvedVersion()['fields'], array_flip(FestivityClassificationField::COPIED_EVENT_KEYS)),
            'A versão guarda o que foi ao evento'
        );
    }

    function testTheApprovedSubtypologyReachesTheEventAndThePageWithoutTheUnidentified()
    {
        $frevo = $this->subtypology('Frevo', 'Carnaval');
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true);
        $choice = $this->choice(['Carnaval', 'Congadas']);
        $choice['nodes'][] = $frevo;
        $choice['others'][] = ['parent' => $this->idOf('Carnaval'), 'text' => 'Bloco de rua'];
        $choice['more'] = [['at' => 'n' . $this->idOf('Congadas'), 'unidentified' => true]];
        $this->fill($field, json_encode($choice));

        $this->approve();
        $event = $this->event();

        $this->assertSame(['Carnaval', 'Congadas'], (array) $event->{FestivityFields::TYPOLOGIES}, 'A subtipologia não entra nas tipologias');
        $this->assertSame(['Carnaval › Frevo', 'Carnaval › Bloco de rua'], (array) $event->{FestivityFields::SUBTYPOLOGIES}, 'Sem o "Não identificado"');
        $this->assertStringContainsString("|{$frevo}|", $event->{FestivityFields::NODES}, 'A busca acha pela subtipologia');

        $this->logout();
        $profile = (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($event);
        $this->assertSame(['Carnaval' => ['Frevo', 'Bloco de rua']], $profile['subtypologies']);
    }

    function testTheWrittenSubtypologyReachesTheEventAndTheUnidentifiedTypologyDoesNot()
    {
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true);
        $segment = $this->idOf(self::SEGMENT);
        $this->fill($field, json_encode($this->choice(other: 'Festa do Divino') + ['more' => [['at' => "n{$segment}.t", 'text' => 'Folia']]]));

        $this->approve();
        $event = $this->event();

        $this->assertSame('Festa do Divino', $event->{FestivityFields::OTHER_TYPOLOGY});
        $this->assertSame(['Festa do Divino › Folia'], (array) $event->{FestivityFields::SUBTYPOLOGIES}, 'Com o nome da tipologia escrita');

        $this->fill($field, json_encode($this->choice() + ['more' => [['at' => "n{$segment}", 'unidentified' => true]]]));
        $this->approveAgain();
        $event = $this->event();

        $this->assertSame([], (array) $event->{FestivityFields::TYPOLOGIES}, '"Não identificado" fica fora do evento');
        $this->assertSame('', (string) $event->{FestivityFields::OTHER_TYPOLOGY});
        $this->assertSame([], (array) $event->{FestivityFields::SUBTYPOLOGIES});
    }

    function testAnUnansweredClassificationLeavesTheEventAndAHiddenOneClearsIt()
    {
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityClassificationField::SLUG, visible: true, condition: [$this->name, 'Samba de Roda']);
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
