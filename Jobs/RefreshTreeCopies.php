<?php

namespace MDC\Jobs;

use MapasCulturais\App;
use MapasCulturais\Definitions\JobType;
use MapasCulturais\Entities\Job;
use MDC\Entities\Node;
use MDC\Services\FestivityPublication;
use MDC\Services\FixedOpportunity;
use MDC\Services\MasterPublicData;

/**
 * Recalcula, em segundo plano e em lotes, as cópias de quem marcou os itens mexidos numa árvore: a atuação no agente
 * das mestras no ar e as chaves dos festejos publicados.
 */
class RefreshTreeCopies extends JobType
{
    const SLUG = 'mdc-refresh-tree-copies';

    /** Tentativas, com intervalo, quando o recálculo falha. */
    const ATTEMPTS = 3;

    const RETRY_AFTER = '+10 minutes';

    /** Agenda o recálculo de quem marcou o item ou os ids dados, na árvore do item. */
    static function queue(Node $node, array $ids = []): void
    {
        App::i()->enqueueJob(self::SLUG, [
            'tree' => $node->getTree(),
            'nodes' => array_values(array_unique(array_map('intval', [$node->id, ...$ids]))),
        ]);
    }

    /** Recalcula todas as cópias da árvore; sem `$nodes`, de todos. Devolve quantas mudaram. */
    static function refresh(string $tree, ?array $nodes = null): int
    {
        if ($tree !== Node::TREE_ACTING) {
            return (new FestivityPublication)->refreshCopies($tree, $nodes);
        }

        $opportunity = (new FixedOpportunity)->get();

        return $opportunity ? (new MasterPublicData)->refreshActing($opportunity, $nodes) : 0;
    }

    /** Cada ação da curadoria tem o seu job. */
    protected function _generateId(array $data, string $start_string, string $interval_string, int $iterations)
    {
        return uniqid('', true);
    }

    // Um erro vai para o log e reagenda o mesmo recálculo, até ATTEMPTS vezes.
    protected function _execute(Job $job)
    {
        $app = App::i();
        $attempt = (int) ($job->attempt ?? 1);

        try {
            self::refresh((string) $job->tree, (array) $job->nodes);
        } catch (\Throwable $e) {
            $app->log->error(sprintf('MDC: o recálculo das cópias da árvore %s falhou (tentativa %d de %d): %s', $job->tree, $attempt, self::ATTEMPTS, $e->getMessage()));

            if ($attempt < self::ATTEMPTS) {
                $app->enqueueJob(self::SLUG, ['tree' => $job->tree, 'nodes' => $job->nodes, 'attempt' => $attempt + 1], self::RETRY_AFTER);
            }
        }

        return true;
    }
}
