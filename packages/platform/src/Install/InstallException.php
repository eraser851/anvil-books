<?php

namespace Anvil\Platform\Install;

use RuntimeException;

/**
 * Setup could not finish for a reason the person can act on. The message is
 * plain language, safe to show, and never contains a value they typed.
 */
final class InstallException extends RuntimeException {}
