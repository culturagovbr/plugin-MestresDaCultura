<?php

namespace Tests\MDC;

/**
 * Subsites gravados direto no banco, desfeitos com a transação do teste.
 */
trait CreatesSubsites
{
    /** Grava um subsite com o tema dado e devolve o id. */
    private function createSubsite(string $namespace): int
    {
        $id = (int) $this->app->conn->fetchOne("SELECT nextval('subsite_id_seq')");

        $this->app->conn->insert('subsite', [
            'id' => $id,
            'name' => $namespace,
            'create_timestamp' => date('Y-m-d H:i:s'),
            'status' => 1,
            'agent_id' => (int) $this->app->conn->fetchOne('SELECT id FROM agent ORDER BY id LIMIT 1'),
            'url' => strtolower($namespace) . "-{$id}.localhost",
            'namespace' => $namespace,
        ]);

        return $id;
    }
}
