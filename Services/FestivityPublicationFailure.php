<?php

namespace MDC\Services;

// A falha de um passo da publicação do festejo, com o nome do passo.
final class FestivityPublicationFailure extends \RuntimeException
{
    function __construct(public readonly string $step, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
