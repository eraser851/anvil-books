<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\Transfer\ImportSummary;

/**
 * What a restore brought in: the backup's header and the import's summary.
 */
final class RestoreResult
{
    public function __construct(
        public readonly BackupHeader $header,
        public readonly ImportSummary $summary,
    ) {}
}
