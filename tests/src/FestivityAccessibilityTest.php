<?php

namespace Tests\MDC;

use MDC\Services\FestivityAccessibilityField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivityShelterField;
use MDC\Services\Moderation;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Acessibilidade e acolhimento do festejo na inscrição: a pergunta e a lista com o "Outro" de cada bloco, as regras,
 * a reabertura na moderação, a leitura e a cópia ao evento.
 */
class FestivityAccessibilityTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use OwnFieldRegistration;
    use UserDirector;

    private const FAMILY = 'Espaço família: fraldário e amamentação';

    /** @return array<string, string> os campos dos dois blocos: pergunta e lista de cada um */
    private function addBlocks(): array
    {
        $question = $this->addFestivityField('select', visible: true, config: [FestivityPublication::EVENT_KEY => FestivityFields::HAS_ACCESSIBILITY, Moderation::BLOCK => 'acessibilidade'], options: ['Sim', 'Não']);
        $accessibility = $this->addFestivityField(FestivityAccessibilityField::SLUG, visible: true, condition: [$question, 'Sim'], config: [Moderation::BLOCK => 'acessibilidade'], required: true);
        $shelterQuestion = $this->addFestivityField('select', visible: true, config: [FestivityPublication::EVENT_KEY => FestivityFields::HAS_SHELTER, Moderation::BLOCK => 'acolhimento'], options: ['Sim', 'Não']);
        $shelter = $this->addFestivityField(FestivityShelterField::SLUG, visible: true, condition: [$shelterQuestion, 'Sim'], config: [Moderation::BLOCK => 'acolhimento'], required: true);

        return compact('question', 'accessibility', 'shelterQuestion', 'shelter');
    }

    function testStoresTheItemsInTheOrderOfTheListAndRefusesAnItemOutsideIt()
    {
        [$registration, $field] = $this->registrationWithOwnField(FestivityAccessibilityField::SLUG, 'Acessibilidade', required: false);

        $registration = $this->answer($registration, $field, ['items' => ['Audiodescrição', 'Rampas'], 'other' => ' Cão-guia ']);

        $this->assertSame(['items' => ['Rampas', 'Audiodescrição'], 'other' => 'Cão-guia'], $registration->$field);
        $this->assertContains(FestivityAccessibilityField::invalidMessage(), $this->errorsOf($registration, $field, ['items' => ['Teleporte'], 'other' => '']));
        $this->assertSame([], $this->errorsOf($registration, $field, ['items' => [], 'other' => 'Cão-guia']), 'Só o "Outro" basta');
        $this->assertContains(FestivityAccessibilityField::invalidMessage(), $this->errorsOf($registration, $field, ['items' => [], 'other' => str_repeat('a', 256)]), 'Outro longo demais');
        $this->assertNull($this->answer($registration, $field, ['items' => [['Rampas']], 'other' => ''])->$field, 'Item que não é texto sai na gravação');
    }

    // Com "Sim", a lista ou o "Outro" é obrigatório no envio; com "Não", nada.
    function testYesAsksForTheListOrTheOtherOnSending()
    {
        $this->createFestivityRegistration();
        $fields = $this->addBlocks();

        $this->fill($fields['question'], 'Sim');
        $this->assertSame(['O campo é obrigatório.'], $this->registration()->getSendValidationErrors()[$fields['accessibility']] ?? null, 'Sim sem nada');

        $this->fill($fields['accessibility'], json_encode(['items' => [], 'other' => 'Cão-guia']));
        $this->assertArrayNotHasKey($fields['accessibility'], $this->registration()->getSendValidationErrors(), 'O "Outro" basta');

        $this->fill($fields['shelterQuestion'], 'Não');
        $this->assertArrayNotHasKey($fields['shelter'], $this->registration()->getSendValidationErrors(), 'Não, nada');
    }

    function testRefusingTheListReopensTheWholeBlockAndTheBuilderKeepsIt()
    {
        $this->createFestivityRegistration();
        $fields = $this->addBlocks();
        $opportunity = $this->registration()->opportunity;

        $this->assertEqualsCanonicalizing([$fields['question'], $fields['accessibility']], Moderation::fieldsToReopen($opportunity, [$fields['accessibility']]));
        $this->assertEqualsCanonicalizing([$fields['shelterQuestion'], $fields['shelter']], Moderation::fieldsToReopen($opportunity, [$fields['shelter']]));

        $this->login($this->app->repo('User')->find($opportunity->owner->user->id));
        $field = $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($fields['accessibility'], strlen('field_')));
        $data = $field->jsonSerialize();
        $data['title'] = 'Requisitos';
        $data['config'] = (array) $field->config;
        $data['step'] = $field->step->id;
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registrationfieldconfiguration', 'single', [$field->id], $data), false);

        $this->app->em->clear();
        $this->assertSame('acessibilidade', $this->app->repo('RegistrationFieldConfiguration')->find($field->id)->config[Moderation::BLOCK] ?? null, 'O construtor mantém o bloco');
    }

    function testTheApprovedListsReachTheEventAndLibrasAndAudioDescriptionMarkTheCore()
    {
        $this->createFestivityRegistration();
        $fields = $this->addBlocks();
        $this->fill($fields['question'], 'Sim');
        $this->fill($fields['accessibility'], json_encode(['items' => ['Intérprete de libras', 'Audiodescrição', 'Rampas'], 'other' => 'Cão-guia']));
        $this->fill($fields['shelterQuestion'], 'Sim');
        $this->fill($fields['shelter'], json_encode(['items' => [self::FAMILY], 'other' => '']));

        $this->approve();
        $event = $this->event();

        $this->assertSame('Sim', $event->{FestivityFields::HAS_ACCESSIBILITY});
        $this->assertSame(['Rampas', 'Intérprete de libras', 'Audiodescrição'], (array) $event->{FestivityFields::ACCESSIBILITY});
        $this->assertSame('Cão-guia', $event->{FestivityFields::OTHER_ACCESSIBILITY});
        $this->assertSame([self::FAMILY], (array) $event->{FestivityFields::SHELTER}, 'O item com dois-pontos fica inteiro');
        $this->assertSame(['Sim', 'Sim'], [$event->traducaoLibras, $event->descricaoSonora], 'Libras e audiodescrição no core');

        $this->fill($fields['question'], 'Não');
        $this->approveAgain();
        $event = $this->event();

        $this->assertSame([[], '', ''], [(array) $event->{FestivityFields::ACCESSIBILITY}, (string) $event->{FestivityFields::OTHER_ACCESSIBILITY}, (string) $event->traducaoLibras], 'Com "Não", a lista sai do evento');
    }

    function testTheCommissionReadsTheListsGrouped()
    {
        $this->createFestivityRegistration();
        $fields = $this->addBlocks();
        $this->fill($fields['question'], 'Sim');
        $this->fill($fields['accessibility'], json_encode(['items' => ['Rampas', 'Intérprete de libras'], 'other' => 'Cão-guia']));

        $this->login($this->app->repo('User')->find($this->moderator->id));
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationevaluationtionformview';
        $this->app->view->controller = $controller;

        $this->assertSame(
            '<ul class="mdc-festivity-tree-view"><li>Mobilidade: Rampas</li><li>Comunicacional e Informações: Intérprete de libras</li><li>Outro recurso de acessibilidade: Cão-guia</li></ul>',
            $this->registration()->jsonSerialize()[$fields['accessibility']] ?? null
        );
    }

    function testThePdfReadsTheListsGrouped()
    {
        [$registration, $field] = $this->registrationWithOwnField(FestivityAccessibilityField::SLUG, 'Acessibilidade', required: false);
        $registration = $this->answer($registration, $field, ['items' => ['Rampas', 'Intérprete de libras'], 'other' => 'Cão-guia']);

        $controller = $this->app->controller('registration');
        $controller->action = 'exportPDF';
        $this->app->view->controller = $controller;

        $this->assertSame(
            "Mobilidade: Rampas\nComunicacional e Informações: Intérprete de libras\nOutro recurso de acessibilidade: Cão-guia",
            $this->reload($registration)->$field
        );
    }

    function testTheMarkOfASimpleFieldDoesNotReachTheListKeys()
    {
        foreach ([...FestivityAccessibilityField::COPIED_EVENT_KEYS, ...FestivityShelterField::COPIED_EVENT_KEYS] as $key) {
            foreach (['text', 'select', 'checkboxes'] as $type) {
                $this->assertFalse(FestivityPublication::acceptsEventKey($type, $key), "{$type} não vai a {$key}");
            }
        }
    }
}
