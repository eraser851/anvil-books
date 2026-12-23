<?php

namespace Anvil\Platform\Statements;

use InvalidArgumentException;

/**
 * How large a statement file may be. The application sets both limits; the
 * reader has none of its own, and checks the size before it looks at a byte.
 */
final readonly class ReadLimits
{
    /**
     * @param  int  $maxBytes  the largest file, in bytes
     * @param  int  $maxLines  the most statement lines in one file, every account together
     */
    public function __construct(
        public int $maxBytes,
        public int $maxLines,
    ) {
        if ($maxBytes < 1 || $maxLines < 1) {
            throw new InvalidArgumentException('A limit must be above zero.');
        }
    }
}
