<?php

namespace MDC\Hooks;

use MDC\Entities;
use MapasCulturais\App;

/**
 * Árvore de Atuação: o tipo da entidade da árvore no enum do banco.
 */
final class Tree
{
    // Registra `TreeNode` na lista PHP do enum `object_type`.
    static function registerTreeNodeObjectType(): void
    {
        App::i()->hook('doctrine.emum(object_type).values', function (&$values) {
            $values['TreeNode'] = Entities\Node::class;
        });
    }
}
