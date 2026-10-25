<?php

namespace Anvil\Platform\Backup;

use RuntimeException;

/**
 * A backup could not be made, opened or restored.
 *
 * The message is a plain sentence that is safe to show on a page, print in a
 * terminal and write to the run log: it never holds a passphrase, a key, or
 * anything the backup file said about itself. Messages that need to point at a
 * thing name it from what this application checked, not from the file.
 */
class BackupException extends RuntimeException {}
