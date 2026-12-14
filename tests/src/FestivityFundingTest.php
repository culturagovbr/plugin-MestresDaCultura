<?php

namespace Tests\MDC;

use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivityYearsField;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As fontes de recurso do festejo na inscrição: a pergunta e os anos de cada fonte, do ano da primeira realização até
 * o atual.
 */
class FestivityFundingTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    /** @return array<string, string> a pergunta da Lei Rouanet, os anos dela e o ano da primeira realização */
    private function addSource(): array
    {
        $firstYear = $this->addFestivityField('number', visible: true, config: [FestivityPublication::EVENT_KEY => FestivityFields::FIRST_YEAR]);
        $question = $this->addFestivityField('select', visible: false, config: [FestivityPublication::EVENT_KEY => 'mdcFestejoRouanet'], options: ['Sim', 'Não']);
        $years = $this->addFestivityField(FestivityYearsField::SLUG, visible: false, condition: [$question, 'Sim'], config: [FestivityPublication::EVENT_KEY => 'mdcFestejoRouanetAnos'], required: true);

        return compact('firstYear', 'question', 'years');
    }

    /** @return string[] os erros dos anos com o primeiro ano e os anos dados */
    private function yearErrors(array $fields, string $firstYear, string $years): array
    {
        $this->fill($fields['firstYear'], $firstYear);
        $this->fill($fields['years'], $years);

        return $this->registration()->getSendValidationErrors()[$fields['years']] ?? [];
    }

    function testTheSourceAndItsYearsReachTheEventAndNoClearsThem()
    {
        $this->createFestivityRegistration();
        $fields = $this->addSource();
        $this->fill($fields['question'], 'Sim');
        $this->fill($fields['years'], '2024, 2023');

        $this->approve();
        $event = $this->event();

        $this->assertSame(['Sim', '2023, 2024'], [$event->mdcFestejoRouanet, $event->mdcFestejoRouanetAnos]);

        $this->fill($fields['question'], 'Não');
        $this->approveAgain();
        $event = $this->event();

        $this->assertSame(['Não', ''], [$event->mdcFestejoRouanet, (string) $event->mdcFestejoRouanetAnos]);
    }

    function testYesAsksForTheYears()
    {
        $this->createFestivityRegistration();
        $fields = $this->addSource();

        $this->fill($fields['question'], 'Sim');

        $this->assertSame(['O campo é obrigatório.'], $this->registration()->getSendValidationErrors()[$fields['years']] ?? null);
    }

    function testTheYearsGoFromTheFirstEditionToTheCurrentYear()
    {
        $this->createFestivityRegistration();
        $fields = $this->addSource();
        $this->fill($fields['question'], 'Sim');
        $current = (int) date('Y');

        $fromFirst = [sprintf('Marque anos entre %d e %d.', 2010, $current)];
        $fromMin = [sprintf('Marque anos entre %d e %d.', FestivityFields::FIRST_YEAR_MIN, $current)];

        $this->assertSame([], $this->yearErrors($fields, '2010', "2010, {$current}"));
        $this->assertSame($fromFirst, $this->yearErrors($fields, '2010', '2009'), 'Antes da primeira realização');
        $this->assertSame($fromFirst, $this->yearErrors($fields, '2010', (string) ($current + 1)), 'Depois do ano atual');
        $this->assertSame(['Marque os anos nos botões do campo.'], $this->yearErrors($fields, '2010', '20x0'), 'Fora do formato');
        $this->assertSame([], $this->yearErrors($fields, '', '1500'), 'Sem primeiro ano, desde 1500');
        $this->assertSame([], $this->yearErrors($fields, '1200', '1500'), 'Primeiro ano inválido, desde 1500');
        $this->assertSame($fromMin, $this->yearErrors($fields, '', '1499'));
    }

    function testAHiddenFirstYearLeavesTheRangeFromTheMinimum()
    {
        $this->createFestivityRegistration();
        $fields = $this->addSource();
        $gate = $this->addFestivityField('select', visible: false, options: ['Sim', 'Não']);
        $this->app->conn->executeStatement(
            "UPDATE registration_field_configuration SET conditional = true, conditional_field = ?, conditional_value = 'Sim' WHERE id = ?",
            [$gate, (int) substr($fields['firstYear'], strlen('field_'))]
        );
        $this->app->em->clear();
        $this->fill($fields['question'], 'Sim');

        $this->assertSame([], $this->yearErrors($fields, '2010', '1600'));
    }

    function testStoresTheYearsInOrderWithoutRepetition()
    {
        $this->createFestivityRegistration();
        $fields = $this->addSource();
        $this->fill($fields['question'], 'Sim');

        $this->fill($fields['years'], ' 2024,2023, 2024 ');

        $this->assertSame('2023, 2024', $this->registration()->{$fields['years']});
        $this->assertSame([null, null], [FestivityYearsField::serialize([['2023']]), FestivityYearsField::serialize(new \stdClass)], 'Valor que não é texto, nulo');
    }

    function testTheYearsKeysTakeOnlyTheYearsField()
    {
        foreach (FestivityFields::fundingSources() as $key => $label) {
            $this->assertTrue(FestivityPublication::acceptsEventKey('select', $key), $key);
            $this->assertTrue(FestivityPublication::acceptsEventKey(FestivityYearsField::SLUG, "{$key}Anos"), "{$key}Anos");
            $this->assertFalse(FestivityPublication::acceptsEventKey('text', "{$key}Anos"), "text não vai a {$key}Anos");
        }
    }
}
