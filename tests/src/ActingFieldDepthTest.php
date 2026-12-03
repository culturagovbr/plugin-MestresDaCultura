<?php

namespace Tests\MDC;

use MDC\Services\ActingField;
use Tests\Abstract\TestCase;

// O `more` da Atuação e a cobrança até a Atividade, só com o espelho, sem banco.
class ActingFieldDepthTest extends TestCase
{
    private const SABERES = ['id' => 1, 'parent' => null, 'name' => 'Saberes'];
    private const ARTESANATO = ['id' => 4, 'parent' => 1, 'name' => 'Artesanato'];
    private const COURO = ['id' => 9, 'parent' => 4, 'name' => 'Couro'];
    private const BRUACAS = ['id' => 10, 'parent' => 9, 'name' => 'Bruacas'];
    private const CERAMICA = ['id' => 20, 'parent' => 1, 'name' => 'Cerâmica'];

    // Formato antigo, ainda lido: "Não identificado" abaixo de texto e texto abaixo de "Não identificado".
    private function complete(): array
    {
        return [
            'nodes' => [self::SABERES, self::CERAMICA],
            'others' => [['parent' => 1, 'text' => 'Renda']],
            'more' => [
                ['at' => 'n1.t', 'text' => 'Bilro'],
                ['at' => 'n1.t.t', 'unidentified' => true],
                ['at' => 'n20', 'unidentified' => true],
                ['at' => 'n20.u', 'text' => 'Pote'],
            ],
        ];
    }

    function testAcceptsTextsAndUnidentifiedDownToTheActivity()
    {
        $this->assertTrue(ActingField::isValid($this->complete()));
        $this->assertSame([], ActingField::incompletePaths($this->complete()));
    }

    function testRefusesMoreEntriesOutOfPlace()
    {
        $base = ['nodes' => [self::SABERES, self::CERAMICA], 'others' => []];
        $cases = [
            'Não identificado além da Atividade' => [...$base, 'more' => [['at' => 'n1', 'unidentified' => true], ['at' => 'n1.u', 'unidentified' => true], ['at' => 'n1.u.u', 'unidentified' => true], ['at' => 'n1.u.u.u', 'unidentified' => true]]],
            'Não identificado com item na lista' => [
                'nodes' => [self::SABERES, self::ARTESANATO, self::COURO],
                'others' => [],
                'more' => [['at' => 'n4', 'unidentified' => true]],
            ],
            'Não identificado com texto na lista' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20', 'unidentified' => true]]],
            'Texto abaixo de texto que não existe' => [...$base, 'more' => [['at' => 'n20.t', 'text' => 'x']]],
            'Abaixo de Não identificado que não existe' => [...$base, 'more' => [['at' => 'n20.u', 'text' => 'x']]],
            'Depois da Atividade' => [...$base, 'more' => [['at' => 'n20', 'unidentified' => true], ['at' => 'n20.u', 'unidentified' => true], ['at' => 'n20.u.u', 'unidentified' => true]]],
            'Item não marcado' => [...$base, 'more' => [['at' => 'n99', 'unidentified' => true]]],
            'Lista repetida' => [...$base, 'more' => [['at' => 'n20', 'unidentified' => true], ['at' => 'n20', 'unidentified' => true]]],
            'Texto direto abaixo do item' => [...$base, 'more' => [['at' => 'n20', 'text' => 'x']]],
            'Texto e Não identificado juntos' => [...$base, 'more' => [['at' => 'n20', 'unidentified' => true, 'text' => 'x']]],
            'Texto longo' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20.t', 'text' => str_repeat('a', ActingField::OTHER_MAX_LENGTH + 1)]]],
            'Lista mal escrita' => [...$base, 'more' => [['at' => 'x20', 'unidentified' => true]]],
            'Texto abaixo da Atividade' => ['nodes' => [self::SABERES, self::ARTESANATO, self::COURO, self::BRUACAS], 'others' => [['parent' => 10, 'text' => 'x']]],
        ];

        foreach ($cases as $case => $value) {
            $this->assertFalse(ActingField::isValid($value), $case);
        }
    }

    function testPointsOutEachPathThatStopsBeforeTheActivity()
    {
        $value = [
            'nodes' => [self::SABERES, self::ARTESANATO, self::COURO, self::BRUACAS, self::CERAMICA],
            'others' => [['parent' => 1, 'text' => 'Renda'], ['parent' => null, 'text' => 'Benzedura']],
            'more' => [['at' => 'n1.t', 'text' => 'Bilro']],
        ];

        $this->assertSame(['Saberes › Cerâmica'], ActingField::incompletePaths($value), 'O texto encerra o caminho');
        $this->assertSame('Complete até a Atividade: Saberes › Cerâmica', ActingField::incompleteMessage(ActingField::incompletePaths($value)));
    }

    function testUnidentifiedEndsThePathFromTheTypology()
    {
        $value = ['nodes' => [self::SABERES], 'others' => [], 'more' => [['at' => 'n1', 'unidentified' => true]]];

        $this->assertTrue(ActingField::isValid($value));
        $this->assertSame([], ActingField::incompletePaths($value));
        $this->assertSame([], ActingField::outdatedPaths($value));
        $this->assertSame('Saberes › Não identificado', ActingField::toText($value));
    }

    function testPointsOutWhatTheOldRuleAllowedBelowUnidentifiedAndBelowTexts()
    {
        $this->assertSame(
            ['Saberes › Outro: Renda › Outro: Bilro › Não identificado', 'Saberes › Cerâmica › Não identificado › Outro: Pote'],
            ActingField::outdatedPaths($this->complete())
        );

        $current = [
            'nodes' => [self::SABERES, self::CERAMICA],
            'others' => [['parent' => 1, 'text' => 'Renda']],
            'more' => [['at' => 'n1.t', 'text' => 'Bilro'], ['at' => 'n1.t.t', 'text' => 'Fuso'], ['at' => 'n20', 'unidentified' => true]],
        ];

        $this->assertSame([], ActingField::outdatedPaths($current));
    }

    function testListsTheNestedTextsWithTheItemAndThePathAboveThem()
    {
        $this->assertSame([
            ['node' => 1, 'path' => ['Outro: Renda'], 'text' => 'Bilro'],
            ['node' => 20, 'path' => ['Não identificado'], 'text' => 'Pote'],
        ], ActingField::nestedTexts($this->complete()));
    }

    function testShowsTextsAndUnidentifiedOnTheirPaths()
    {
        $this->assertSame(
            "Saberes › Cerâmica › Não identificado › Outro: Pote\n"
            . "Saberes › Outro: Renda › Outro: Bilro › Não identificado",
            ActingField::toText($this->complete())
        );

        $this->assertSame(
            '<div class="mdc-acting-view"><div class="mdc-acting-view__segment"><div class="mdc-acting-view__title">Saberes</div>'
            . '<ul class="mdc-acting-view__tree"><li>Cerâmica<ul>'
            . '<li class="mdc-acting-view__other">Não identificado<ul><li class="mdc-acting-view__other">Outro: Pote</li></ul></li>'
            . '</ul></li>'
            . '<li class="mdc-acting-view__other">Outro: Renda<ul><li class="mdc-acting-view__other">Outro: Bilro<ul>'
            . '<li class="mdc-acting-view__other">Não identificado</li></ul></li></ul></li>'
            . '</ul></div></div>',
            ActingField::toHtml($this->complete())
        );
    }
}
