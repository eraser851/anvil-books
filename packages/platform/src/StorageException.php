<?php

namespace Anvil\Platform;

use RuntimeException;

/**
 * A file in the data folder could not be read, created or replaced.
 *
 * The message is plain language and never contains a value that was being
 * saved, so it is safe to show to a person and to write to a log.
 */
final class StorageException extends RuntimeException {}
