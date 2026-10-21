<?php

namespace Anvil\Platform;

use InvalidArgumentException;

/**
 * A picture that cannot be used as the logo.
 *
 * The message is plain language for the person who chose the picture, so it can
 * be shown as it is. It never repeats the file's name or any of its contents.
 */
final class InvalidLogoException extends InvalidArgumentException {}
