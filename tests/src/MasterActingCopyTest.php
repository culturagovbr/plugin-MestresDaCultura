<?php

namespace Tests\MDC;

use MDC\Services\MasterPublicData;
use Tests\Abstract\TestCase;

// A atuação aprovada copiada no agente da mestra, lida na árvore atual: atividades do cartão e itens do filtro da busca.
class MasterActingCopyTest extends TestCase
{
    // Saberes (1) › Artesanato (2) › Renda (3); Celebrações (10) › Folia (11).
    private const APPROVED = ['nodes' => [
        ['id' => 1, 'parent' => null, 'name' => 'Saberes'],
        ['id' => 2, 'parent' => 1, 'name' => 'Artesanato'],
        ['id' => 3, 'parent' => 2, 'name' => 'Renda'],
        ['id' => 10, 'parent' => null, 'name' => 'Celebrações'],
        ['id' => 11, 'parent' => 10, 'name' => 'Folia'],
    ], 'others' => []];

    private function tree(array $changes = []): array
    {
        $tree = [
            1 => ['parent' => null, 'name' => 'Saberes', 'enabled' => true],
            2 => ['parent' => 1, 'name' => 'Artesanato', 'enabled' => true],
            3 => ['parent' => 2, 'name' => 'Renda', 'enabled' => true],
            10 => ['parent' => null, 'name' => 'Celebrações', 'enabled' => true],
            11 => ['parent' => 10, 'name' => 'Folia', 'enabled' => true],
        ];

        return array_replace_recursive($tree, $changes);
    }

    function testAnUnchangedTreeKeepsTheCopyOfTheApproval()
    {
        $this->assertSame(
            ['activities' => 'Renda, Folia', 'ids' => '|1|2|3|10|11|'],
            MasterPublicData::actingCopy(self::APPROVED, $this->tree(), [])
        );
    }

    function testFollowsRenamesAndBringsTheNewParentsOfAMovedItem()
    {
        $tree = $this->tree([3 => ['parent' => 4], 11 => ['name' => 'Folia e Festa de Reis']]) + [4 => ['parent' => 2, 'name' => 'Rendas e Bordados', 'enabled' => true]];

        $this->assertSame(
            ['activities' => 'Renda, Folia e Festa de Reis', 'ids' => '|1|2|3|10|11|4|'],
            MasterPublicData::actingCopy(self::APPROVED, $tree, []),
            'Artesanato segue nos itens, mas não vira atividade só porque a Renda desceu um nível'
        );
    }

    function testAJoinedItemBecomesTheOneThatStays()
    {
        $tree = $this->tree([3 => ['enabled' => false]]) + [5 => ['parent' => 2, 'name' => 'Rendas e Bordados', 'enabled' => true]];

        $this->assertSame(
            ['activities' => 'Rendas e Bordados, Folia', 'ids' => '|1|2|5|10|11|'],
            MasterPublicData::actingCopy(self::APPROVED, $tree, [3 => 5])
        );
    }

    function testARemovedItemKeepsItsNameOnTheCardAndLeavesTheFilter()
    {
        $this->assertSame(
            ['activities' => 'Renda, Folia', 'ids' => '|1|2|10|11|'],
            MasterPublicData::actingCopy(self::APPROVED, $this->tree([3 => ['enabled' => false]]), [])
        );
    }

    function testTwoItemsJoinedIntoOneShowItOnce()
    {
        $approved = self::APPROVED;
        $approved['nodes'][] = ['id' => 6, 'parent' => 2, 'name' => 'Bilro'];
        $tree = $this->tree([3 => ['enabled' => false]]) + [6 => ['parent' => 2, 'name' => 'Bilro', 'enabled' => false], 5 => ['parent' => 2, 'name' => 'Rendas e Bordados', 'enabled' => true]];

        $this->assertSame(
            ['activities' => 'Rendas e Bordados, Folia', 'ids' => '|1|2|5|10|11|'],
            MasterPublicData::actingCopy($approved, $tree, [3 => 5, 6 => 5])
        );
    }

    function testAnItemMovedToAnotherSegmentLeavesTheOldPathBehind()
    {
        $this->assertSame(
            ['activities' => 'Renda, Folia', 'ids' => '|3|10|11|'],
            MasterPublicData::actingCopy(self::APPROVED, $this->tree([3 => ['parent' => 10]]), []),
            'Saberes e Artesanato só estavam no filtro como caminho da Renda'
        );
    }

    function testTheOldPathStaysWhileAnotherItemIsStillThere()
    {
        $approved = self::APPROVED;
        $approved['nodes'][] = ['id' => 6, 'parent' => 2, 'name' => 'Bilro'];
        $tree = $this->tree([3 => ['parent' => 10]]) + [6 => ['parent' => 2, 'name' => 'Bilro', 'enabled' => true]];

        $this->assertSame(
            ['activities' => 'Renda, Folia, Bilro', 'ids' => '|1|2|3|10|11|6|'],
            MasterPublicData::actingCopy($approved, $tree, [])
        );
    }

    function testWithoutAnApprovedActingTheCopyIsEmpty()
    {
        $this->assertSame(['activities' => '', 'ids' => ''], MasterPublicData::actingCopy(null, $this->tree(), []));
    }
}
