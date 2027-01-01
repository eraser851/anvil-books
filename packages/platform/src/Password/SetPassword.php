<?php

namespace Anvil\Platform\Password;

use Anvil\Platform\Http\Requests\Auth\SignInRequest;
use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\StorageException;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Puts a new password in place of an account's, in the two ways there are: the person
 * signed in changes their own (Settings > Security), or a forgotten one is reset (the
 * desktop app's menu item, or the command).
 *
 * Both, in one database transaction: the new hash, a new remember token, the other
 * sessions' rows deleted where sessions are in the database, any unused pass deleted, and
 * the product told (PasswordWasChanged, PasswordWasReset). If any of it fails, the old
 * password stays, and what the failed statement carried is not logged (see QuietSave).
 * Sessions that are kept elsewhere end at their next page, because the
 * password they are tied to is gone (see SessionTie).
 */
final class SetPassword
{
    /** How a password was reset: the desktop menu's page, or the command, on a server or on a computer with the desktop app. */
    public const FROM_THE_MENU = 'menu';

    public const ON_THE_SERVER = 'server';

    public const ON_THIS_COMPUTER = 'computer';

    public const HOW = [self::FROM_THE_MENU, self::ON_THE_SERVER, self::ON_THIS_COMPUTER];

    /** Flashed for the sign-in page when the database went away in the middle of the commit. */
    public const UNSURE_FLASH = 'anvil_password_unsure';

    public function __construct(private readonly AppLock $lock) {}

    /**
     * The person signed in changes their own. This session goes on, with a new identity;
     * every other one of theirs ends. False, and nothing changed, when the password is no
     * longer the one that was just checked ($checkedHash): another browser was quicker.
     *
     * @throws StorageException
     */
    public function change(User $user, #[\SensitiveParameter] string $checkedHash, #[\SensitiveParameter] string $password, Session $session): bool
    {
        $id = (int) $user->getAuthIdentifier();
        $hash = Hash::make($password);

        $done = QuietSave::inTransaction('password.change_not_saved', $id, function () use ($id, $checkedHash, $hash, $session): bool {
            $account = Accounts::locked($id);

            if ($account === null || ! hash_equals($checkedHash, (string) $account->getAuthPassword())) {
                return false;
            }

            $this->replace($account, $hash, $session->getId());
            ResetNotice::carryOver($id, $checkedHash, $hash);
            Event::dispatch(new PasswordWasChanged($id, (string) $account->getAttribute('name')));

            return true;
        });

        if (! $done) {
            return false;
        }

        ResetPass::removeFile();
        $user->forceFill(['password' => $hash])->syncOriginal();
        $session->regenerate(true);
        SessionTie::renew($session, $hash);
        $this->forgetTries($user);

        Log::info('A password was changed in Settings > Security.', ['event' => 'password.changed', 'user' => $id]);

        return true;
    }

    /**
     * A forgotten password is reset. Every session of the person ends, and nobody is signed
     * in by it. $allowed is asked inside the transaction, and may use something up there;
     * when it says no, nothing is changed and this returns false.
     *
     * @param  value-of<self::HOW>  $how
     * @param  (Closure(): bool)|null  $allowed
     *
     * @throws StorageException
     */
    public function reset(int $userId, #[\SensitiveParameter] string $password, string $how, ?Closure $allowed = null): bool
    {
        $hash = Hash::make($password);

        $account = QuietSave::inTransaction('password.reset_not_saved', $userId, function () use ($userId, $hash, $how, $allowed): ?User {
            if ($allowed !== null && ! $allowed()) {
                return null;
            }

            $account = Accounts::locked($userId);

            if ($account === null) {
                return null;
            }

            $this->replace($account, $hash);
            // Before the commit: a reset that could not leave its notice does not happen.
            ResetNotice::write($userId, $hash, $how);
            Event::dispatch(new PasswordWasReset($userId, (string) $account->getAttribute('name'), $how));

            return $account;
        });

        if ($account === null) {
            return false;
        }

        ResetPass::removeFile();
        $this->forgetTries($account);

        Log::warning('A forgotten password was reset.', ['event' => 'password.reset', 'user' => $userId, 'how' => $how]);

        return true;
    }

    private function replace(User $account, #[\SensitiveParameter] string $hash, ?string $exceptSession = null): void
    {
        $account->forceFill(['password' => $hash, 'remember_token' => Str::random(60)])->save();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table((string) config('session.table'))
                ->where('user_id', $account->getAuthIdentifier())
                ->when($exceptSession !== null, static fn ($query) => $query->where('id', '!=', $exceptSession))
                ->delete();
        }

        ResetPass::forget((string) $account->getAttribute('email'));
    }

    /** The password is set by now: what goes wrong here is logged, and the counts run out by themselves. */
    private function forgetTries(User $account): void
    {
        try {
            $this->lock->forgetWrongTries($account);
            SignInRequest::forgetTries((string) $account->getAttribute('email'));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
