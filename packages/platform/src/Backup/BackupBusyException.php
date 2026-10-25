<?php

namespace Anvil\Platform\Backup;

/**
 * Another backup or restore is running right now, so this one did not start.
 * Nothing was changed and nothing is recorded as a failure: the run that holds
 * the lock records itself.
 */
final class BackupBusyException extends BackupException {}
