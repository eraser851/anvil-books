<?php

namespace Anvil\Platform\Console\Commands\Concerns;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupOpener;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\KeySource;

/**
 * For the commands that open an existing backup (verify and restore): which
 * secret opens it.
 *
 * In this order:
 *
 *  1. --key-file=PATH or --passphrase-file=PATH, when given (one of them);
 *  2. the secret this install is set up with (see KeySource), when it is of the
 *     kind the backup was sealed with;
 *  3. when the backup was sealed with a passphrase and the command is
 *     interactive, a prompt that does not show what is typed.
 *
 * There is deliberately no option that takes the passphrase itself: it would
 * be kept in the shell's history and shown in the list of running programs.
 * Nothing is printed, logged or kept.
 */
trait ChoosesBackupSecret
{
    /**
     * @throws BackupException
     */
    protected function secretFor(string $file, KeySource $keys, BackupOpener $opener): BackupSecret
    {
        $keyFile = $this->option('key-file');
        $passphraseFile = $this->option('passphrase-file');

        $keyFile = is_string($keyFile) && $keyFile !== '' ? $keyFile : null;
        $passphraseFile = is_string($passphraseFile) && $passphraseFile !== '' ? $passphraseFile : null;

        if ($keyFile !== null && $passphraseFile !== null) {
            throw new BackupException('Give either --key-file or --passphrase-file, not both.');
        }

        if ($keyFile !== null) {
            return KeySource::fromKeyFile($keyFile);
        }

        if ($passphraseFile !== null) {
            return KeySource::fromPassphraseFile($passphraseFile);
        }

        // The header says which kind of secret it needs. Reading it needs no key.
        $kind = $opener->inspect($file)->header->keyType;

        if ($keys->describe()['set']) {
            $secret = $keys->resolve();

            if ($secret->kind() === $kind) {
                return $secret;
            }
        }

        if ($kind === BackupSecret::PASSPHRASE && $this->input->isInteractive()) {
            $typed = (string) $this->secret('The passphrase this backup was made with (what you type is not shown)');

            try {
                return BackupSecret::passphrase($typed);
            } finally {
                sodium_memzero($typed);
            }
        }

        throw new BackupException($kind === BackupSecret::PASSPHRASE
            ? 'This backup was sealed with a passphrase. Give it with --passphrase-file=PATH (a file that holds it), or set '.KeySource::PASSPHRASE_SETTING.', or run this command where you can type it.'
            : 'This backup was sealed with a key file. Give it with --key-file=PATH, or set '.KeySource::KEY_FILE_SETTING.'.');
    }
}
