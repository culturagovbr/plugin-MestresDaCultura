<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MDC\Entities\Node;
use MDC\Services\FestivityEconomyField;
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
 * A economia criativa do festejo na inscrição: o espelho da árvore, as regras ao salvar e enviar, a leitura da
 * comissão e do PDF e a cópia ao evento e à página.
 */
class FestivityEconomyFieldTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use TreeFieldRegistration;
    use UserDirector;

    private const TECHNICAL = 'Áreas Técnicas';
    private const CRAFTS = 'Artesanato';

    private function idOf(string $name, ?string $segment = null, string $tree = Node::TREE_FESTIVITY_ECONOMY): int
    {
        return (int) $this->app->conn->fetchOne(
            'SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ? AND parent_id IS NOT DISTINCT FROM ?',
            [$tree, $name, $segment === null ? null : $this->idOf($segment, tree: $tree)]
        );
    }

    /** @param array<string, string[]> $activities segmento => atividades */
    private function choice(array $activities, string $other = ''): array
    {
        $nodes = [];

        foreach ($activities as $segment => $names) {
            $nodes[] = $this->idOf($segment);
            array_push($nodes, ...array_map(fn ($name) => $this->idOf($name, $segment), $names));
        }

        return ['nodes' => $nodes, 'others' => $other === '' ? [] : [['parent' => null, 'text' => $other]]];
    }

    private function page(int $eventId): array
    {
        return (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->app->repo('Event')->find($eventId));
    }

    function testStoresTheMirrorWithTheNamesOfTheTree()
    {
        [$registration, $field] = $this->registrationWithTreeField(FestivityEconomyField::SLUG, 'Economia criativa', required: false);
        $choice = $this->choice([self::TECHNICAL => ['Cenotécnico']], 'Bordadeira');
        $choice['nodes'] = array_map(fn ($id) => ['id' => $id, 'parent' => null, 'name' => 'do navegador'], $choice['nodes']);

        $registration = $this->answer($registration, $field, $choice);
        $segment = $this->idOf(self::TECHNICAL);

        $this->assertSame([
            'nodes' => [
                ['id' => $segment, 'parent' => null, 'name' => self::TECHNICAL],
                ['id' => $this->idOf('Cenotécnico', self::TECHNICAL), 'parent' => $segment, 'name' => 'Cenotécnico'],
            ],
            'others' => [['parent' => null, 'text' => 'Bordadeira']],
        ], $registration->$field);
        $this->assertArrayNotHasKey($field, $registration->getSendValidationErrors());
    }

    function testSavingRefusesAnActivityOutsideItsSegmentASegmentAloneAndASecondOther()
    {
        [$registration, $field] = $this->registrationWithTreeField(FestivityEconomyField::SLUG, 'Economia criativa', required: false);
        $invalid = FestivityEconomyField::invalidMessage();
        $rules = 'Marque atividades dentro dos segmentos; a outra atividade é uma só.';
        $technical = $this->idOf(self::TECHNICAL);
        $craftsman = $this->idOf('Artesão', self::CRAFTS);

        $this->assertContains($invalid, $this->errorsOf($registration, $field, ['nodes' => [$technical, $craftsman], 'others' => []]), 'Atividade sem o segmento dela');
        $this->assertContains($invalid, $this->errorsOf($registration, $field, ['nodes' => [$this->idOf('Celebrações e Rituais', tree: Node::TREE_FESTIVITY_CLASSIFICATION)], 'others' => []]), 'Item de outra árvore');
        $this->assertContains($rules, $this->errorsOf($registration, $field, $this->choice([self::TECHNICAL => []])), 'Segmento sem atividade');
        $this->assertContains($rules, $this->errorsOf($registration, $field, ['nodes' => [], 'others' => [['parent' => null, 'text' => 'Um'], ['parent' => null, 'text' => 'Dois']]]), 'Duas outras');
        $this->assertContains($rules, $this->errorsOf($registration, $field, ['nodes' => [$technical, $this->idOf('Cenotécnico', self::TECHNICAL)], 'others' => [['parent' => $technical, 'text' => 'Dentro do segmento']]]), 'Outra dentro do segmento');
        $this->assertSame([], $this->errorsOf($registration, $field, $this->choice([self::TECHNICAL => ['Cenotécnico'], self::CRAFTS => ['Artesão']], 'Bordadeira')), 'Dois segmentos e a outra');
    }

    function testADisabledActivityIsRefusedInTheDraft()
    {
        [$registration, $field] = $this->registrationWithTreeField(FestivityEconomyField::SLUG, 'Economia criativa', required: false);
        $registration = $this->answer($registration, $field, $this->choice([self::TECHNICAL => ['Cenotécnico']]));

        $this->curation('UPDATE mdc_tree_node SET status = ? WHERE id = ?', [Node::STATUS_DISABLED, $this->idOf('Cenotécnico', self::TECHNICAL)]);

        $this->assertContains(
            'Saíram da lista de economia criativa: Cenotécnico. Recarregue a página e confira a seleção.',
            $this->reload($registration)->getSendValidationErrors()[$field] ?? []
        );
    }

    // Na correção reaberta, o que já estava gravado fica; só a atividade desativada que entra é recusada.
    function testTheCorrectionKeepsTheStoredActivityAndRefusesANewDisabledOne()
    {
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityEconomyField::SLUG, visible: true);
        $this->fill($field, json_encode($this->choice([self::TECHNICAL => ['Cenotécnico']])));
        $this->moderate([$this->document => 'valid', $field => 'invalid']);
        $this->curation('UPDATE mdc_tree_node SET status = ? WHERE id IN (?, ?)', [Node::STATUS_DISABLED, $this->idOf('Cenotécnico', self::TECHNICAL), $this->idOf('Artesão', self::CRAFTS)]);

        $registration = $this->registration();
        $registration->registerFieldsMetadata();

        $this->assertSame([], $this->errorsOf($registration, $field, $this->choice([self::TECHNICAL => ['Cenotécnico']])), 'O gravado fica');
        $this->assertContains(
            'Saíram da lista de economia criativa: Artesão. Recarregue a página e confira a seleção.',
            $this->errorsOf($registration, $field, $this->choice([self::TECHNICAL => ['Cenotécnico'], self::CRAFTS => ['Artesão']])),
            'A nova desativada é recusada'
        );
    }

    function testSendingFreezesTheNames()
    {
        [$registration, $field] = $this->registrationWithTreeField(FestivityEconomyField::SLUG, 'Economia criativa', required: false);
        $choice = $this->choice([self::TECHNICAL => ['Cenotécnico']]);
        $segment = $this->idOf(self::TECHNICAL);
        $activity = $this->idOf('Cenotécnico', self::TECHNICAL);
        $registration = $this->answer($registration, $field, $choice);

        $this->curation('UPDATE mdc_tree_node SET name = ? WHERE id = ?', ['Cenotecnia', $activity]);
        $this->reload($registration)->send();
        $this->curation('UPDATE mdc_tree_node SET name = ? WHERE id IN (?, ?)', ['Outro nome', $segment, $activity]);

        $sent = $this->answer($this->reload($registration), $field, $choice);
        $this->assertSame(['Áreas Técnicas', 'Cenotecnia'], array_column($sent->{$field}['nodes'], 'name'), 'Os nomes do envio, mesmo regravado');
    }

    function testTheCommissionReadsTheEconomyAndNotAHiddenField()
    {
        $this->createFestivityRegistration();
        $seen = $this->addFestivityField(FestivityEconomyField::SLUG, visible: true);
        $hidden = $this->addFestivityField(FestivityEconomyField::SLUG, visible: false);
        $this->fill($seen, json_encode($this->choice([self::TECHNICAL => ['Cenotécnico', 'Eletricista de eventos']], 'Bordadeira')));
        $this->fill($hidden, json_encode($this->choice([self::CRAFTS => ['Artesão']])));

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationevaluationtionformview';
        $this->app->view->controller = $controller;
        $result = $this->registration()->jsonSerialize();

        $this->assertSame(
            '<ul class="mdc-festivity-tree-view"><li>Áreas Técnicas: Cenotécnico; Eletricista de eventos</li><li>Outra atividade: Bordadeira</li></ul>',
            $result[$seen] ?? null
        );
        $this->assertArrayNotHasKey($hidden, $result, 'O que a comissão não vê não vem');
    }

    function testThePdfReadsTheEconomyAsText()
    {
        [$registration, $field] = $this->registrationWithTreeField(FestivityEconomyField::SLUG, 'Economia criativa', required: false);
        $registration = $this->answer($registration, $field, $this->choice([self::TECHNICAL => ['Cenotécnico'], self::CRAFTS => ['Artesão']]));

        $controller = $this->app->controller('registration');
        $controller->action = 'exportPDF';
        $this->app->view->controller = $controller;

        $this->assertSame("Áreas Técnicas: Cenotécnico\nArtesanato: Artesão", $this->reload($registration)->$field);
    }

    // As atividades vão agrupadas por segmento, na ordem em que os segmentos aparecem.
    function testTheApprovedEconomyReachesTheEventAndThePageGroupedBySegment()
    {
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityEconomyField::SLUG, visible: true);
        $technical = $this->idOf(self::TECHNICAL);
        $crafts = $this->idOf(self::CRAFTS);
        $nodes = [$technical, $this->idOf('Cenotécnico', self::TECHNICAL), $crafts, $this->idOf('Artesão', self::CRAFTS), $this->idOf('Eletricista de eventos', self::TECHNICAL)];
        $this->fill($field, json_encode(['nodes' => $nodes, 'others' => [['parent' => null, 'text' => 'Bordadeira']]]));

        $this->approve();
        $event = $this->event();

        $this->assertSame(
            ['Áreas Técnicas: Cenotécnico', 'Áreas Técnicas: Eletricista de eventos', 'Artesanato: Artesão'],
            (array) $event->{FestivityFields::ECONOMY}
        );
        $this->assertSame('Bordadeira', $event->{FestivityFields::OTHER_ECONOMY});

        $page = $this->page($event->id);
        $this->assertSame([
            ['segment' => self::TECHNICAL, 'items' => ['Cenotécnico', 'Eletricista de eventos']],
            ['segment' => self::CRAFTS, 'items' => ['Artesão']],
        ], $page['economy'], 'A página agrupa por segmento');
        $this->assertSame('Bordadeira', $page['economyOther']);
    }

    function testAClearedAnswerOrAHiddenFieldClearsTheEvent()
    {
        $this->createFestivityRegistration();
        $field = $this->addFestivityField(FestivityEconomyField::SLUG, visible: true, condition: [$this->name, 'Samba de Roda']);
        $this->fill($this->name, 'Samba de Roda');
        $this->fill($field, json_encode($this->choice([self::TECHNICAL => ['Cenotécnico']], 'Bordadeira')));
        $this->approve();
        $this->assertSame(['Áreas Técnicas: Cenotécnico'], (array) $this->event()->{FestivityFields::ECONOMY}, 'Aprovada, chega ao evento');

        $this->fill($field, '');
        $this->approveAgain();
        $event = $this->event();
        $this->assertSame([[], ''], [(array) $event->{FestivityFields::ECONOMY}, (string) $event->{FestivityFields::OTHER_ECONOMY}], 'Apagada, sai do evento');

        $this->fill($field, json_encode($this->choice([self::TECHNICAL => ['Cenotécnico']])));
        $this->approveAgain();
        $this->fill($this->name, 'Reisado');
        $this->approveAgain();
        $this->assertSame([], (array) $this->event()->{FestivityFields::ECONOMY}, 'Escondida, sai do evento');
    }

    function testTheMarkOfASimpleFieldDoesNotReachTheEconomyKeys()
    {
        foreach (FestivityEconomyField::COPIED_EVENT_KEYS as $key) {
            foreach (['text', 'select', 'checkbox', FestivityEconomyField::SLUG] as $type) {
                $this->assertFalse(FestivityPublication::acceptsEventKey($type, $key), "{$type} não vai a {$key}");
            }
        }
    }
}
