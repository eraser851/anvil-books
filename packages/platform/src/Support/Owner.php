<?php

namespace Anvil\Platform\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Who the owner is.
 *
 * There are no roles yet. Until there are, the owner is the first account: the
 * one with the lowest id in the users table, which is the account that setup
 * makes (and, in an install that came from an export or a backup, the first
 * account of the install it came from). Pages that only the owner may use ask
 * a gate ("manage-backups", "manage-updates", "manage-appearance",
 * "manage-export" or "manage-branding"; see PlatformServiceProvider), so when
 * roles arrive the rule changes in one place.
 */
final class Owner
{
    public static function is(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            $first = DB::table('users')->orderBy('id')->value('id');
        } catch (Throwable) {
            return false;
        }

        return $first !== null && (string) $first === (string) $user->getAuthIdentifier();
    }
}
