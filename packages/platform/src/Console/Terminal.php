<?php

namespace Anvil\Platform\Console;

/** Whether someone is there to answer a command's questions. (A test binds another one.) */
class Terminal
{
    public function isThere(): bool
    {
        return defined('STDIN') && @stream_isatty(STDIN);
    }
}
