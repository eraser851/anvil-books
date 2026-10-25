<?php

namespace Anvil\Platform\Transfer;

use RuntimeException;

/**
 * An export or an import cannot go ahead, or went wrong and was undone.
 *
 * The message is plain language, safe to show to a person and to write to a
 * log. It never repeats a value from the data or the text of a database
 * error (those can name the host and the user); it names only things that
 * were checked first, such as a table, a column or a file of the export.
 */
final class TransferException extends RuntimeException {}
