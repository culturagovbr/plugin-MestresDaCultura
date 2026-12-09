<?php

namespace Tests\MDC;

use MDC\Services\FestivityOpportunity;
use Tests\Abstract\TestCase;

/**
 * Os arquivos de importação das mestras e dos festejos levam, em cada fase, os rótulos dos status do programa.
 */
class ProgramFilesStatusLabelsTest extends TestCase
{
    function testEachPhaseOfTheImportFilesLabelsTheStatuses()
    {
        $data = dirname((new \ReflectionClass(FestivityOpportunity::class))->getFileName(), 2) . '/data';

        foreach (['mestres-oportunidade.json', 'festejos-oportunidade.json'] as $file) {
            $form = json_decode(file_get_contents("{$data}/{$file}"), true, flags: JSON_THROW_ON_ERROR);

            foreach ($form['phases'] as $index => $phase) {
                $this->assertSame(
                    ['Rascunho', 'Em análise', 'Recusado', 'Aprovado'],
                    [$phase['statusLabels']['0'] ?? null, $phase['statusLabels']['1'] ?? null, $phase['statusLabels']['3'] ?? null, $phase['statusLabels']['10'] ?? null],
                    "{$file}, fase {$index}"
                );
            }
        }
    }
}
