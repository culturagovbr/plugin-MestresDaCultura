<?php

namespace MDC\Jobs;

use MapasCulturais\App;
use MapasCulturais\Definitions\JobType;
use MapasCulturais\Entities\Job;
use MDC\Entities\Node;
use MDC\Services\FixedOpportunity;
use MDC\Services\MasterPublicData;

/** Recalcula, em segundo plano e em lotes, a atuação copiada no agente das mestras no ar que marcaram os itens mexidos. */
class RefreshMasterActing extends JobType
{
    const SLUG = 'mdc-refresh-master-acting';

    /** Tentativas, com intervalo, quando o recálculo falha. */
    const ATTEMPTS = 3;

    const RETRY_AFTER = '+10 minutes';

    /** Agenda o recálculo de quem marcou o item ou os ids dados; só na árvore de atuação. */
    static function queue(Node $node, array $ids = []): void
    {
        if ($node->getTree() !== Node::TREE_ACTING) {
            return;
        }

        App::i()->enqueueJob(self::SLUG, ['nodes' => array_values(array_unique(array_map('intval', [$node->id, ...$ids])))]);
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
            if ($opportunity = (new FixedOpportunity)->get()) {
                (new MasterPublicData)->refreshActing($opportunity, (array) $job->nodes);
            }
        } catch (\Throwable $e) {
            $app->log->error(sprintf('MDC: o recálculo da atuação das mestras falhou (tentativa %d de %d): %s', $attempt, self::ATTEMPTS, $e->getMessage()));

            if ($attempt < self::ATTEMPTS) {
                $app->enqueueJob(self::SLUG, ['nodes' => $job->nodes, 'attempt' => $attempt + 1], self::RETRY_AFTER);
            }
        }

        return true;
    }
}
