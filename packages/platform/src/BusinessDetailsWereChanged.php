<?php

namespace Anvil\Platform;

/**
 * The business's (or household's) details were changed in Settings › Branding. Told to
 * the product inside the save, before anything is kept, so that its history can have a
 * line of it: a listener that fails takes the change back. Both hold only what changed,
 * under the same keys (name, address, phone, email), and null where there was or is none.
 */
final readonly class BusinessDetailsWereChanged
{
    /**
     * @param  non-empty-array<string, string|null>  $before
     * @param  non-empty-array<string, string|null>  $after
     */
    public function __construct(public array $before, public array $after) {}
}
