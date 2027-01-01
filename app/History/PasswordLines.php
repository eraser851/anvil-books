<?php

namespace App\History;

use Anvil\Platform\Password\PasswordWasChanged;
use Anvil\Platform\Password\PasswordWasReset;

/**
 * The history's line for a password changed or reset. The platform sets the password and
 * says so inside the same transaction, so the line and the new password are saved together
 * or not at all. The name is kept beside the account's id, as it was on the day.
 */
final class PasswordLines
{
    public static function changed(PasswordWasChanged $event): void
    {
        History::record(Action::PASSWORD_CHANGED, Action::SUBJECT_USER, $event->userId, null, ['name' => $event->name, 'signed_out' => 'others']);
    }

    /** By nobody signed in, also when the browser that opened the page still was. */
    public static function reset(PasswordWasReset $event): void
    {
        History::record(Action::PASSWORD_RESET, Action::SUBJECT_USER, $event->userId, null, ['name' => $event->name, 'how' => $event->how, 'signed_out' => 'all'], byNobody: true);
    }
}
