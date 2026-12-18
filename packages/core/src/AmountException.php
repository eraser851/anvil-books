<?php

namespace Anvil\Core;

use InvalidArgumentException;

/**
 * An amount that cannot be read or used, with the reason in plain words that
 * can be shown to the person who typed it.
 */
class AmountException extends InvalidArgumentException {}
