<?php

namespace Anvil\Platform\Password;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;

/**
 * The accounts whose password can be changed or reset, through the application's own
 * user model (auth.providers.users.model).
 */
final class Accounts
{
    public static function find(int $id): ?User
    {
        return self::query()->find($id);
    }

    /** By exactly what the account holds. */
    public static function withEmail(string $email): ?User
    {
        return self::query()->where('email', $email)->first();
    }

    /** By sign-in name or email address, as the sign-in page reads it: in lower case. */
    public static function named(string $email): ?User
    {
        return self::withEmail(Str::lower(trim($email)));
    }

    /** The first account, which is the owner's (see Anvil\Platform\Support\Owner). */
    public static function first(): ?User
    {
        return self::query()->orderBy('id')->first();
    }

    public static function count(): int
    {
        return self::query()->count();
    }

    /** The account's row, locked until the transaction ends. */
    public static function locked(int $id): ?User
    {
        return self::query()->lockForUpdate()->find($id);
    }

    /** @return Builder<Model> */
    private static function query(): Builder
    {
        return ((string) config('auth.providers.users.model'))::query();
    }
}
