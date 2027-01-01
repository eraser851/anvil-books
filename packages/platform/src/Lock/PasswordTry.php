<?php

namespace Anvil\Platform\Lock;

/**
 * What AppLock::tryPassword() found: whether the password is right, and how many wrong ones
 * there have been. They are two answers on purpose. Only $right says that someone may go on;
 * the count is for the words on the page, and for signing out. No count means "right".
 */
final readonly class PasswordTry
{
    private function __construct(
        public bool $right,
        /** Wrong ones in the last 15 minutes, this one included; 0 after a right one. */
        public int $count,
    ) {}

    public static function right(): self
    {
        return new self(true, 0);
    }

    public static function wrong(int $count): self
    {
        return new self(false, max(1, $count));
    }

    /** Whether this was one wrong password too many. */
    public function signsOut(): bool
    {
        return ! $this->right && $this->count >= AppLock::MAX_WRONG;
    }
}
