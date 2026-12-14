<?php

namespace MDC\Exceptions;

/** Ação de curadoria recusada por uma regra da árvore; a mensagem vai como está para quem fez a ação. */
class CurationRefused extends \DomainException
{
    // O item é de outra árvore que a da ação.
    static function otherTree(string $name): self
    {
        return new self(sprintf(\MapasCulturais\i::__('"%s" é de outra árvore.'), $name));
    }
}
