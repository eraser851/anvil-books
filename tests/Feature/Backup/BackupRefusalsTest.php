<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupKeyFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Everything a restore must refuse, and the proof that a refusal changes
 * nothing: not a row, not a file in the data folder, not the "installed"
 * marker, and no decrypted archive is left behind.
 *
 * Each test backs up a filled install, then wipes it, so the restore goes into
 * an empty install exactly as it would on a new computer.
 */
class BackupRefusalsTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    /** @var array{backup: string, key: string}|null */
    private ?array $made = null;

    /**
     * Back up a filled install with a key file, take the file and the key out of the
     * data folder, and wipe the install.
     *
     * @return array{backup: string, key: string}
     */
    private function backedUpAndWiped(): array
    {
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();

        $result = $this->makeBackup();

        $this->made = [
            'backup' => $this->copyOut($result->path),
            'key' => $this->copyOut($key),
        ];

        $this->wipeInstall();

        return $this->made;
    }

    /**
     * The install as it is, apart from the lock file that a restore may make in the backups
     * folder (a hidden, empty file that only says "a backup is running").
     *
     * @return array<string, mixed>
     */
    private function installAsItIs(): array
    {
        $state = $this->stateOfInstall();

        unset($state['files']['backups/.anvil-backup.lock']);

        return $state;
    }

    /**
     * Restore, expect a refusal that says $message, and prove nothing changed.
     *
     * @param  array<string, mixed>  $options
     */
    private function assertRefused(string $file, array $options, string $message): string
    {
        $before = $this->installAsItIs();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $file, ...$options]);

        $this->assertSame(1, $exit, 'the restore was not refused: '.$output);
        $this->assertStringContainsString($message, $output);
        $this->assertSame($before, $this->installAsItIs(), 'a refused restore changed the install');
        $this->assertSame([], $this->workFilesLeft(), 'a refused restore left a decrypted archive behind');

        return $output;
    }

    // The wrong key ----------------------------------------------------------------

    public function test_another_key_file_is_refused(): void
    {
        $made = $this->backedUpAndWiped();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        $this->assertRefused($made['backup'], ['--key-file' => $other], 'does not open this backup');
    }

    public function test_a_wrong_passphrase_is_refused_and_not_repeated(): void
    {
        $this->usePassphrase();
        $this->makeTransferTables();
        $this->fillInstall();
        $backup = $this->copyOut($this->makeBackup()->path);
        $this->wipeInstall();

        $wrong = $this->scratch().DIRECTORY_SEPARATOR.'wrong.txt';
        file_put_contents($wrong, "this is not the right passphrase\n");

        $output = $this->assertRefused($backup, ['--passphrase-file' => $wrong], 'does not open this backup');

        $this->assertStringNotContainsString('not the right passphrase', $output);
        $this->assertStringNotContainsString(self::BACKUP_PASSPHRASE, $output);
    }

    public function test_the_right_passphrase_with_a_small_slip_is_refused(): void
    {
        $this->usePassphrase();
        $this->makeTransferTables();
        $this->fillInstall();
        $backup = $this->copyOut($this->makeBackup()->path);
        $this->wipeInstall();

        foreach ([self::BACKUP_PASSPHRASE.' ', strtoupper(self::BACKUP_PASSPHRASE), substr(self::BACKUP_PASSPHRASE, 1)] as $slip) {
            $file = $this->scratch().DIRECTORY_SEPARATOR.'slip-'.bin2hex(random_bytes(2)).'.txt';
            file_put_contents($file, $slip);

            $this->assertRefused($backup, ['--passphrase-file' => $file], 'does not open this backup');
        }
    }

    public function test_a_passphrase_given_for_a_key_file_backup_says_which_is_needed(): void
    {
        $made = $this->backedUpAndWiped();

        $phrase = $this->scratch().DIRECTORY_SEPARATOR.'phrase.txt';
        file_put_contents($phrase, self::BACKUP_PASSPHRASE);

        $this->assertRefused($made['backup'], ['--passphrase-file' => $phrase], 'sealed with a key file, but a passphrase was given');
    }

    public function test_a_key_file_given_for_a_passphrase_backup_says_which_is_needed(): void
    {
        $this->usePassphrase();
        $this->makeTransferTables();
        $this->fillInstall();
        $backup = $this->copyOut($this->makeBackup()->path);
        $this->wipeInstall();

        $key = $this->scratch().DIRECTORY_SEPARATOR.'some.key';
        BackupKeyFile::create($key);

        $this->assertRefused($backup, ['--key-file' => $key], 'sealed with a passphrase, but a key file was given');
    }

    public function test_no_key_at_all_says_how_to_give_one(): void
    {
        $made = $this->backedUpAndWiped();

        $this->assertRefused($made['backup'], [], 'sealed with a key file. Give it with --key-file=PATH');
    }

    public function test_a_key_file_that_is_missing_or_damaged_is_refused(): void
    {
        $made = $this->backedUpAndWiped();

        $this->assertRefused($made['backup'], ['--key-file' => $this->scratch().DIRECTORY_SEPARATOR.'missing.key'], 'could not be found');

        $damaged = $this->scratch().DIRECTORY_SEPARATOR.'damaged.key';
        file_put_contents($damaged, "anvil-backup-key:1:AAAA\n");
        $this->assertRefused($made['backup'], ['--key-file' => $damaged], 'does not hold a key of the right size');
    }

    public function test_both_options_at_once_are_refused(): void
    {
        $made = $this->backedUpAndWiped();

        $this->assertRefused($made['backup'], ['--key-file' => $made['key'], '--passphrase-file' => $made['key']], 'either --key-file or --passphrase-file, not both');
    }

    // Damage -------------------------------------------------------------------------

    public function test_a_changed_byte_in_the_header_is_refused(): void
    {
        $made = $this->backedUpAndWiped();
        $bytes = (string) file_get_contents($made['backup']);

        $positions = [
            'in the product' => (int) strpos($bytes, '"product":"') + 12,
            'in the time' => (int) strpos($bytes, '"created_at":"') + 20,
            'in the size of the payload' => (int) strpos($bytes, '"payload_bytes":') + 17,
            'in the key identifier' => (int) strpos($bytes, '"id":"') + 8,
            'in the padding' => 12 + 1010,
            'in the magic' => 3,
        ];

        foreach ($positions as $position) {
            $changed = $this->changedCopy($made['backup'], fn (string $original): string => self::flipped($original, $position));

            $this->assertRefused($changed, ['--key-file' => $made['key']], '');
        }
    }

    public function test_a_header_that_is_still_valid_but_was_changed_is_refused_by_the_key(): void
    {
        $made = $this->backedUpAndWiped();

        $changed = $this->changedCopy($made['backup'], function (string $original): string {
            $original[12 + 1010] = "\t";

            return $original;
        });

        $this->assertRefused($changed, ['--key-file' => $made['key']], 'the header of the backup has been changed');
    }

    public function test_a_changed_byte_in_the_sealed_data_is_refused_by_the_checksum(): void
    {
        $made = $this->backedUpAndWiped();
        $size = filesize($made['backup']);

        foreach ([12 + 1024 + 72, 12 + 1024 + 72 + 100, intdiv($size, 2), $size - 1] as $position) {
            $changed = $this->changedCopy($made['backup'], fn (string $original): string => self::flipped($original, $position));

            $this->assertRefused($changed, ['--key-file' => $made['key']], 'do not match the checksum');
        }
    }

    public function test_a_changed_byte_with_the_checksum_in_the_header_made_to_match_is_refused_too(): void
    {
        $made = $this->backedUpAndWiped();
        $size = filesize($made['backup']);

        // An attacker who can edit the file changes a sealed byte and fixes the header's checksum.
        $changed = $this->changedCopy($made['backup'], function (string $original) use ($size): string {
            $original = self::flipped($original, intdiv($size, 2));
            $payload = substr($original, 12 + 1024 + 72);

            return preg_replace_callback(
                '/"payload_sha256":"[0-9a-f]{64}"/',
                static fn (): string => '"payload_sha256":"'.hash('sha256', $payload).'"',
                $original,
                1
            ) ?? $original;
        });

        // The header changed, so the key refuses it.
        $this->assertRefused($changed, ['--key-file' => $made['key']], 'has been changed');
    }

    public function test_a_file_cut_short_or_with_bytes_added_is_refused(): void
    {
        $made = $this->backedUpAndWiped();
        $size = filesize($made['backup']);

        foreach ([1, 16, 17, 100, 1000] as $cut) {
            $short = $this->changedCopy($made['backup'], fn (string $original): string => substr($original, 0, $size - $cut));

            $this->assertRefused($short, ['--key-file' => $made['key']], 'cut short');
        }

        $longer = $this->changedCopy($made['backup'], fn (string $original): string => $original."\0");
        $this->assertRefused($longer, ['--key-file' => $made['key']], 'extra bytes');

        $stump = $this->changedCopy($made['backup'], fn (string $original): string => substr($original, 0, 500));
        $this->assertRefused($stump, ['--key-file' => $made['key']], 'cut short');

        $empty = $this->changedCopy($made['backup'], fn (): string => '');
        $this->assertRefused($empty, ['--key-file' => $made['key']], 'not an Anvil backup');
    }

    public function test_something_that_is_not_a_backup_is_refused(): void
    {
        $made = $this->backedUpAndWiped();

        $text = $this->scratch().DIRECTORY_SEPARATOR.'notes.txt';
        file_put_contents($text, "Dear diary\n");
        $this->assertRefused($text, ['--key-file' => $made['key']], 'not an Anvil backup');

        // An export is not a backup: it is not sealed, and a restore does not take one.
        $export = $this->exportInstall();
        $this->assertRefused($export, ['--key-file' => $made['key']], 'not an Anvil backup');

        $this->assertRefused($this->scratch().DIRECTORY_SEPARATOR.'missing.anvilbak', ['--key-file' => $made['key']], 'could not be found');
    }

    // Another product, another version -------------------------------------------------

    /** An export archive of the filled install, and the secret that seals backups here. */
    private function archiveAndSecret(): array
    {
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();

        return [$this->exportInstall(), $this->secretFromKeyFile($key), $this->copyOut($key)];
    }

    public function test_a_backup_of_another_product_is_refused(): void
    {
        [$archive, $secret, $key] = $this->archiveAndSecret();
        $keep = $this->sealArchive($archive, $secret, product: 'keep');
        $this->wipeInstall();

        $output = $this->assertRefused($keep, ['--key-file' => $key], 'different product ("keep")');

        $this->assertStringContainsString('cannot be used by Anvil Books', $output);
    }

    public function test_a_backup_of_another_version_is_refused_before_its_key_is_used(): void
    {
        [$archive, $secret, $key] = $this->archiveAndSecret();
        $newer = $this->sealArchive($archive, $secret, version: '9.9.9');
        $this->wipeInstall();

        $output = $this->assertRefused($newer, ['--key-file' => $key], 'different version of Anvil Books (version 9.9.9)');

        $this->assertStringContainsString('Restore between the same version', $output);

        // Even with the wrong key, the answer is about the version: it is read from the header, before any key is tried.
        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);
        $this->assertRefused($newer, ['--key-file' => $other], 'different version');
    }

    public function test_a_backup_made_by_one_version_is_refused_by_another_that_is_set(): void
    {
        config(['anvil.version' => '1.0.0']);
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $backup = $this->copyOut($this->makeBackup()->path);
        $keyCopy = $this->copyOut($key);
        $this->wipeInstall();

        config(['anvil.version' => '1.1.0']);

        $this->assertRefused($backup, ['--key-file' => $keyCopy], 'different version of Anvil Books (version 1.0.0)');

        // The same version restores it.
        config(['anvil.version' => '1.0.0']);
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
    }

    public function test_a_header_and_an_archive_that_disagree_are_refused(): void
    {
        config(['anvil.version' => '1.0.0']);
        [$archive, $secret, $key] = $this->archiveAndSecret();

        // The archive says 1.0.0; the header, which is checked first, says nothing: the install has no version to match.
        config(['anvil.version' => null]);
        $mixed = $this->sealArchive($archive, $secret, version: null);
        $this->wipeInstall();

        $this->assertRefused($mixed, ['--key-file' => $key], 'disagree about where it came from');
    }

    public function test_a_database_whose_layout_differs_is_refused_by_the_import_and_nothing_changes(): void
    {
        $made = $this->backedUpAndWiped();

        Schema::table('zz_test_accounts', function (Blueprint $table): void {
            $table->string('extra_column')->nullable();
        });

        $this->assertRefused($made['backup'], ['--key-file' => $made['key']], 'Export and import between the same version.');
    }

    // The archive inside --------------------------------------------------------------

    public function test_an_archive_that_was_changed_before_it_was_sealed_is_refused_by_its_own_checksums(): void
    {
        [$archive, $secret, $key] = $this->archiveAndSecret();

        // A table file changed after the manifest was made: the seal is genuine, the archive is not.
        $damaged = $this->rewriteZip($archive, function (array &$entries): void {
            $entries['tables/users.jsonl'] .= "\n";
        });

        $sealed = $this->sealArchive($damaged, $secret);
        $this->wipeInstall();

        $this->assertRefused($sealed, ['--key-file' => $key], 'does not match its checksum');
    }

    // The database ----------------------------------------------------------------------

    public function test_a_database_that_already_holds_data_is_refused_and_nothing_is_merged(): void
    {
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $backup = $this->copyOut($this->makeBackup()->path);
        $keyCopy = $this->copyOut($key);

        // The install the backup came from still has all of its rows: a restore into it is refused.
        $output = $this->assertRefused($backup, ['--key-file' => $keyCopy], 'already holds data');

        $this->assertStringContainsString('An export can only be imported into an empty database', $output);
    }

    public function test_one_row_in_one_table_is_enough_to_refuse(): void
    {
        $made = $this->backedUpAndWiped();

        DB::table('users')->insert(['id' => 99, 'name' => 'Already here', 'email' => 'here@example.test', 'password' => 'x']);

        $this->assertRefused($made['backup'], ['--key-file' => $made['key']], 'already holds data (in the table "users")');
    }

    public function test_a_database_with_no_tables_is_refused(): void
    {
        $made = $this->backedUpAndWiped();

        Schema::dropAllTables();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key']]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no tables yet', $output);
    }

    public function test_a_settings_file_that_cannot_be_read_stops_the_restore(): void
    {
        $made = $this->backedUpAndWiped();

        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');

        $this->assertRefused($made['backup'], ['--key-file' => $made['key']], 'settings file in the data folder cannot be read');
        $this->assertSame('{ damaged', file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
    }

    public function test_verifying_makes_the_same_refusals_and_changes_nothing(): void
    {
        $made = $this->backedUpAndWiped();
        $before = $this->stateOfInstall();

        $changed = $this->changedCopy($made['backup'], fn (string $original): string => self::flipped($original, intdiv(strlen($original), 2)));
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $changed, '--key-file' => $made['key']]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('do not match the checksum', $output);

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $made['backup'], '--key-file' => $other]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not open this backup', $output);
        $this->assertSame($before, $this->stateOfInstall());
    }
}
