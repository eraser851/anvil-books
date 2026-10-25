<?php

namespace Anvil\Platform\Update;

use RuntimeException;

/**
 * An update was refused or failed. The message is a plain sentence that is safe
 * to show to a person: it never holds a key, a signature or the text of a system
 * error.
 */
class UpdateException extends RuntimeException {}
