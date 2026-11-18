<?php

namespace Tests\MDC;

use MDC\Services\FestivityFields;
use MDC\Services\FestivityPeriodField;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Quando o festejo costuma acontecer: a periodicidade e os meses que ela pede, conferidos na inscrição e levados ao
 * evento em texto.
 */
class FestivityPeriodTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private function addPeriod(?array $condition = null): string
    {
        return $this->addFestivityField(FestivityPeriodField::SLUG, visible: true, condition: $condition);
    }

    private function usualPeriodOfTheEvent(): string
    {
        return (string) $this->event()->{FestivityFields::USUAL_PERIOD};
    }

    function testTheTextOfThePeriodReachesTheEventAndThePage()
    {
        $this->createFestivityRegistration();
        $period = $this->addPeriod();
        $this->fill($period, json_encode(['periodicidade' => 'semestral', 'meses' => [12, 6]]));

        $this->approve();

        $this->assertSame('Semestral, em junho e dezembro', $this->usualPeriodOfTheEvent());
        $this->assertSame('Semestral, em junho e dezembro', (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->event())['usualPeriod']);

        $this->fill($period, json_encode(['periodicidade' => 'mensal', 'meses' => []]));
        $this->approveAgain();

        $this->assertSame('Mensal', $this->usualPeriodOfTheEvent());
    }

    function testEachPeriodicityAsksForItsMonths()
    {
        $this->createFestivityRegistration();
        $period = $this->addPeriod();
        $error = function (array $value) use ($period) {
            $this->fill($period, json_encode($value));

            return $this->registration()->getSendValidationErrors()[$period] ?? null;
        };

        $this->assertNull($error(['periodicidade' => 'anual', 'meses' => [12]]));
        $this->assertNull($error(['periodicidade' => 'mensal', 'meses' => []]));
        $this->assertSame(['Escolha dois meses diferentes do festejo semestral.'], $error(['periodicidade' => 'semestral', 'meses' => [6]]));
        $this->assertSame(['Escolha dois meses diferentes do festejo semestral.'], $error(['periodicidade' => 'semestral', 'meses' => [6, 6]]), 'O mês repetido conta uma vez');
        $this->assertSame(['Escolha o mês do festejo anual.'], $error(['periodicidade' => 'anual', 'meses' => []]));
        $this->assertSame(['O festejo mensal não tem mês.'], $error(['periodicidade' => 'mensal', 'meses' => [3]]));
        $this->assertSame(['Escolha os meses na lista.'], $error(['periodicidade' => 'anual', 'meses' => [13]]));
        $this->assertSame(['Escolha se o festejo é mensal, semestral ou anual.'], $error(['periodicidade' => 'quinzenal', 'meses' => []]));
    }

    function testAHiddenPeriodClearsTheEvent()
    {
        $this->createFestivityRegistration();
        $question = $this->addFestivityField('select', visible: true, options: ['Sim', 'Não']);
        $period = $this->addPeriod(condition: [$question, 'Sim']);
        $this->fill($question, 'Sim');
        $this->fill($period, json_encode(['periodicidade' => 'anual', 'meses' => [12]]));
        $this->approve();
        $this->assertSame('Anual, em dezembro', $this->usualPeriodOfTheEvent());

        $this->fill($question, 'Não');
        $this->approveAgain();

        $this->assertSame('', $this->usualPeriodOfTheEvent());
    }

    function testTheAnswerReadsAsTextOutsideTheForm()
    {
        $value = ['periodicidade' => 'anual', 'meses' => [12]];

        $this->assertSame('Anual, em dezembro', FestivityPeriodField::toCell($value), 'Na planilha');
        $this->assertSame('Anual, em dezembro', FestivityPeriodField::toHtml($value), 'No parecer');
        $this->assertSame('Anual, em dezembro', FestivityPeriodField::unserializeAsText(FestivityPeriodField::serialize($value)), 'No PDF');
        $this->assertNull(FestivityPeriodField::serialize(['periodicidade' => '', 'meses' => [1]]), 'Sem periodicidade, sem resposta');
    }

    function testTheAnswerIsStoredWithWholeMonthsInOrder()
    {
        $stored = fn (mixed $value) => FestivityPeriodField::unserialize(FestivityPeriodField::serialize($value));

        $this->assertSame(['periodicidade' => 'semestral', 'meses' => [6, 12]], $stored(['periodicidade' => 'semestral', 'meses' => ['12', '6']]), 'Os meses do formulário vêm em texto');
        $this->assertSame(['periodicidade' => 'anual', 'meses' => [12]], $stored((object) ['periodicidade' => 'anual', 'meses' => [12]]));
        $this->assertSame(['periodicidade' => 'anual', 'meses' => [0]], $stored(['periodicidade' => 'anual', 'meses' => ['6.5']]), 'Mês fracionado não vira mês');
        $this->assertNull(FestivityPeriodField::serialize('não é JSON'));
        $this->assertSame('', FestivityPeriodField::toText(['periodicidade' => 'anual', 'meses' => []]), 'Resposta fora da regra não vira texto');
    }
}
