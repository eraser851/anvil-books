<?php

namespace Anvil\Platform\Statements;

use RuntimeException;

/**
 * Carries a refusal from the part of the reader that found it up to
 * StatementReader, which returns it. No caller of StatementReader sees this.
 *
 * @internal
 */
final class StatementRefused extends RuntimeException
{
    public function __construct(public readonly StatementRefusal $refusal)
    {
        parent::__construct('The statement file was refused: '.$refusal->reason.'.');
    }

    public static function because(string $reason, ?int $fileLine = null, ?int $number = null, ?string $text = null, ?int $limit = null): self
    {
        return new self(new StatementRefusal($reason, $fileLine, $number, $text, $limit));
    }
}
