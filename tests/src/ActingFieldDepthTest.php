<?php

namespace Tests\MDC;

use MDC\Services\ActingField;
use Tests\Abstract\TestCase;

// O `more` da Atuação e a cobrança até a Tipologia, só com o espelho, sem banco.
class ActingFieldDepthTest extends TestCase
{
    private const SABERES = ['id' => 1, 'parent' => null, 'name' => 'Saberes'];
    private const ARTESANATO = ['id' => 4, 'parent' => 1, 'name' => 'Artesanato'];
    private const COURO = ['id' => 9, 'parent' => 4, 'name' => 'Couro'];
    private const BRUACAS = ['id' => 10, 'parent' => 9, 'name' => 'Bruacas'];
    private const CERAMICA = ['id' => 20, 'parent' => 1, 'name' => 'Cerâmica'];

    // Textos abaixo de texto até a Atividade.
    private function complete(): array
    {
        return [
            'nodes' => [self::SABERES, self::CERAMICA],
            'others' => [['parent' => 1, 'text' => 'Renda'], ['parent' => 20, 'text' => 'Barro']],
            'more' => [
                ['at' => 'n1.t', 'text' => 'Bilro'],
                ['at' => 'n1.t.t', 'text' => 'Fuso'],
                ['at' => 'n20.t', 'text' => 'Pote'],
            ],
        ];
    }

    function testAcceptsTextsDownToTheActivity()
    {
        $this->assertTrue(ActingField::isValid($this->complete()));
        $this->assertSame([], ActingField::incompletePaths($this->complete()));
    }

    function testRefusesMoreEntriesOutOfPlace()
    {
        $base = ['nodes' => [self::SABERES, self::CERAMICA], 'others' => []];
        $cases = [
            'Não identificado na Tipologia' => ['nodes' => [self::SABERES], 'others' => [], 'more' => [['at' => 'n1', 'unidentified' => true]]],
            'Não identificado abaixo de texto' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20.t', 'unidentified' => true]]],
            'Texto abaixo de Não identificado' => [...$base, 'more' => [['at' => 'n20', 'unidentified' => true], ['at' => 'n20.u', 'text' => 'x']]],
            'Texto abaixo de texto que não existe' => [...$base, 'more' => [['at' => 'n20.t', 'text' => 'x']]],
            'Texto além da Atividade' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20.t', 'text' => 'y'], ['at' => 'n20.t.t', 'text' => 'z']]],
            'Item não marcado' => [...$base, 'more' => [['at' => 'n99.t', 'text' => 'x']]],
            'Lista repetida' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20.t', 'text' => 'y'], ['at' => 'n20.t', 'text' => 'z']]],
            'Texto direto abaixo do item' => [...$base, 'more' => [['at' => 'n20', 'text' => 'x']]],
            'Texto longo' => [...$base, 'others' => [['parent' => 20, 'text' => 'x']], 'more' => [['at' => 'n20.t', 'text' => str_repeat('a', ActingField::OTHER_MAX_LENGTH + 1)]]],
            'Lista mal escrita' => [...$base, 'more' => [['at' => 'x20.t', 'text' => 'x']]],
            'Texto abaixo da Atividade' => ['nodes' => [self::SABERES, self::ARTESANATO, self::COURO, self::BRUACAS], 'others' => [['parent' => 10, 'text' => 'x']]],
        ];

        foreach ($cases as $case => $value) {
            $this->assertFalse(ActingField::isValid($value), $case);
        }
    }

    function testRequiresOnlyTheTypology()
    {
        $value = [
            'nodes' => [self::SABERES, self::ARTESANATO, ['id' => 30, 'parent' => null, 'name' => 'Celebrações'], ['id' => 31, 'parent' => null, 'name' => 'Música']],
            'others' => [['parent' => 31, 'text' => 'Orquestras'], ['parent' => null, 'text' => 'Benzedura']],
        ];

        $this->assertSame(['Celebrações'], ActingField::incompletePaths($value));
        $this->assertSame('Escolha a Tipologia de: Celebrações', ActingField::incompleteMessage(ActingField::incompletePaths($value)));
    }

    function testTheStoredUnidentifiedIsInvalidAndLeftOutOfTheView()
    {
        $value = [
            'nodes' => [self::SABERES, self::CERAMICA],
            'others' => [['parent' => 20, 'text' => 'Barro']],
            'more' => [['at' => 'n20.t', 'unidentified' => true]],
        ];

        $this->assertFalse(ActingField::isValid($value));
        $this->assertSame('Saberes › Cerâmica › Outro: Barro', ActingField::toText($value));
    }

    function testListsTheNestedTextsWithTheItemAndThePathAboveThem()
    {
        $this->assertSame([
            ['node' => 1, 'path' => ['Outro: Renda'], 'text' => 'Bilro'],
            ['node' => 1, 'path' => ['Outro: Renda', 'Outro: Bilro'], 'text' => 'Fuso'],
            ['node' => 20, 'path' => ['Outro: Barro'], 'text' => 'Pote'],
        ], ActingField::nestedTexts($this->complete()));
    }

    function testShowsTheTextsOnTheirPaths()
    {
        $this->assertSame(
            "Saberes › Cerâmica › Outro: Barro › Outro: Pote\n"
            . "Saberes › Outro: Renda › Outro: Bilro › Outro: Fuso",
            ActingField::toText($this->complete())
        );

        $this->assertSame(
            '<div class="mdc-acting-view"><div class="mdc-acting-view__segment"><div class="mdc-acting-view__title">Saberes</div>'
            . '<ul class="mdc-acting-view__tree"><li>Cerâmica<ul>'
            . '<li class="mdc-acting-view__other">Outro: Barro<ul><li class="mdc-acting-view__other">Outro: Pote</li></ul></li>'
            . '</ul></li>'
            . '<li class="mdc-acting-view__other">Outro: Renda<ul><li class="mdc-acting-view__other">Outro: Bilro<ul>'
            . '<li class="mdc-acting-view__other">Outro: Fuso</li></ul></li></ul></li>'
            . '</ul></div></div>',
            ActingField::toHtml($this->complete())
        );
    }
}
