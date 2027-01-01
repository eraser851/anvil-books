<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Console\Terminal;
use Anvil\Platform\InstallState;
use Anvil\Platform\Password\Accounts;
use Anvil\Platform\Password\PasswordRule;
use Anvil\Platform\Password\ResetPass;
use Anvil\Platform\Password\SetPassword;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\DesktopApp;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Foundation\Auth\User;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Question\Question;

/**
 * Resets a forgotten password.
 *
 *   php artisan anvil:password:reset
 *       In a terminal: says whose password it is, and asks for the new one twice. What is
 *       typed is not shown. This is the only way on a server.
 *   php artisan anvil:password:reset --account=NAME
 *       The same for one account of several, by sign-in name or email address.
 *   php artisan anvil:password:reset --launcher
 *       For the desktop app's launcher: asks nothing, and leaves a one-time pass in a small
 *       local page the launcher opens next (see Anvil\Platform\Password\ResetPass). It answers
 *       NOTHING_TO_RESET when setup has not finished or there is no account.
 *
 * The password is never an argument or an option, because every program on a computer can
 * read a command line, and the shell keeps it. Nothing printed here is secret.
 */
#[Signature('anvil:password:reset
    {--account= : The sign-in name or email address of the account, when there are several}
    {--launcher : For the desktop app: leave a one-time pass for the page it opens, and ask nothing}')]
#[Description('Reset a forgotten password: asks for a new one in the terminal')]
class PasswordResetCommand extends Command
{
    /** The launcher then opens the app as usual. */
    public const NOTHING_TO_RESET = 3;

    public function handle(InstallState $state, SetPassword $set, Terminal $terminal): int
    {
        $forTheLauncher = (bool) $this->option('launcher');

        if ($forTheLauncher && ! DesktopApp::isThis()) {
            return $this->refuse('The --launcher option is for the desktop app. Run this command without it, in a terminal.');
        }

        if (! $state->isInstalled() || Accounts::count() === 0) {
            return $forTheLauncher ? self::NOTHING_TO_RESET : $this->refuse('There is no password to reset: setup has not finished, or there is no account.');
        }

        return $forTheLauncher ? $this->leaveAPass() : $this->askInTheTerminal($set, $terminal);
    }

    private function leaveAPass(): int
    {
        // The menu names nobody, so the pass is for the owner, whose app this is.
        $user = $this->option('account') === null ? Accounts::first() : Accounts::named((string) $this->option('account'));

        if ($user === null) {
            return $this->refuse('No account has that sign-in name or email address.');
        }

        try {
            ResetPass::make($user);
        } catch (StorageException $exception) {
            return $this->refuse($exception->getMessage());
        }

        $this->line('The page that resets the password can be opened once, for 15 minutes.');

        return self::SUCCESS;
    }

    private function askInTheTerminal(SetPassword $set, Terminal $terminal): int
    {
        if (! $this->input->isInteractive() || ! $terminal->isThere()) {
            return $this->refuse('This command asks for the new password, so it has to be run in a terminal by someone who can type it.');
        }

        $user = $this->account();

        if ($user === null) {
            return self::FAILURE;
        }

        $this->line(sprintf('This sets a new password for %s (%s). Every browser signed in as this person is signed out.', $user->getAttribute('name'), $user->getAttribute('email')));

        try {
            $password = $this->askFor('New password, at least '.PasswordRule::MIN.' characters (what you type is not shown)');
            $again = $this->askFor('The new password again');
        } catch (RuntimeException) {
            // The terminal cannot hide what is typed, or the input ended.
            return $this->refuse('The password could not be asked for without showing it on this terminal.');
        }

        $problems = PasswordRule::problems($password, $again);

        if ($problems !== []) {
            return $this->refuse(implode(' ', $problems));
        }

        try {
            $done = $set->reset((int) $user->getAuthIdentifier(), $password, DesktopApp::isThis() ? SetPassword::ON_THIS_COMPUTER : SetPassword::ON_THE_SERVER);
        } catch (StorageException $exception) {
            if ($exception->mayBeSaved()) {
                $this->components->error($exception->getMessage());

                return self::FAILURE;
            }

            return $this->refuse($exception->getMessage());
        }

        if (! $done) {
            return $this->refuse('The account is gone.');
        }

        $this->components->info('The password was changed. Sign in with the new one.');

        return self::SUCCESS;
    }

    /** What was typed, exactly, as the pages take it: a space at either end is part of a password. Only the end of the line is not. */
    private function askFor(string $question): string
    {
        $typed = $this->output->askQuestion((new Question($question))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false));

        return (string) preg_replace('/\r?\n\z/', '', (string) $typed);
    }

    /** The one account there is, or the one --account names. */
    private function account(): ?User
    {
        $name = $this->option('account');

        if ($name !== null) {
            $user = Accounts::named((string) $name);

            if ($user === null) {
                $this->refuse('No account has that sign-in name or email address.');
            }

            return $user;
        }

        if (Accounts::count() > 1) {
            $this->refuse('There is more than one account. Say whose password it is with --account=, and the sign-in name or email address.');

            return null;
        }

        return Accounts::first();
    }

    private function refuse(string $why): int
    {
        $this->components->error($why.' Nothing was changed.');

        return self::FAILURE;
    }
}
