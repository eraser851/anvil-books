<?php

namespace Anvil\Platform\Backup;

/**
 * What a catch-up check did: the decision, and the backup it made when it made one.
 */
final class CatchUpResult
{
    public function __construct(
        public readonly CatchUpDecision $decision,
        public readonly ?BackupResult $backup,
    ) {}
}
