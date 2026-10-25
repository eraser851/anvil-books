<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupRuns;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * php artisan anvil:backup:prune: retention on real files, with a dry run.
 */
class BackupPruneCommandTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private function folder(): string
    {
        $folder = $this->backupsFolder();

        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        return $folder;
    }

    /** A file named like a backup made at this UTC time. Returns its name. */
    private function backupAt(string $time, string $contents = 'a backup'): string
    {
        $name = BackupFormat::fileName(CarbonImmutable::parse($time, 'UTC'));

        file_put_contents($this->folder().DIRECTORY_SEPARATOR.$name, $contents);

        return $name;
    }

    /** @return array<string, string> name => contents of every file in the folder */
    private function everything(): array
    {
        $files = [];

        foreach (array_diff(scandir($this->folder()) ?: [], ['.', '..']) as $name) {
            $files[$name] = (string) file_get_contents($this->folder().DIRECTORY_SEPARATOR.$name);
        }

        ksort($files);

        return $files;
    }

    private function keep(int $daily, int $weekly, int $monthly): void
    {
        config(['anvil.backup.keep' => ['daily' => $daily, 'weekly' => $weekly, 'monthly' => $monthly]]);
    }

    public function test_a_dry_run_says_what_it_would_do_and_changes_nothing(): void
    {
        $this->keep(2, 0, 0);
        $names = [$this->backupAt('2026-10-22 02:30:00'), $this->backupAt('2026-10-21 02:30:00'), $this->backupAt('2026-10-20 02:30:00'), $this->backupAt('2026-10-19 02:30:00')];
        $before = $this->everything();

        [$exit, $output] = $this->artisanRun('anvil:backup:prune', ['--dry-run' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Keeping the newest backup of each of the last 2 days, 0 weeks and 0 months, and always the newest backup.', $output);
        $this->assertMatchesRegularExpression('/keep\s+'.preg_quote($names[0], '/').'/', $output);
        $this->assertMatchesRegularExpression('/keep\s+'.preg_quote($names[1], '/').'/', $output);
        $this->assertMatchesRegularExpression('/delete\s+'.preg_quote($names[2], '/').'/', $output);
        $this->assertMatchesRegularExpression('/delete\s+'.preg_quote($names[3], '/').'/', $output);
        $this->assertStringContainsString('(daily, newest)', $output);
        $this->assertStringContainsString('2 backups would be deleted. Nothing was changed.', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_a_real_run_deletes_exactly_those_files(): void
    {
        $this->keep(2, 0, 0);
        $keptNames = [$this->backupAt('2026-10-22 02:30:00'), $this->backupAt('2026-10-21 02:30:00')];
        $gone = [$this->backupAt('2026-10-20 02:30:00'), $this->backupAt('2026-10-19 02:30:00')];

        [$exit, $output] = $this->artisanRun('anvil:backup:prune');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Deleted 2 old backups.', $output);
        $this->assertMatchesRegularExpression('/deleted\s+'.preg_quote($gone[0], '/').'/', $output);
        $this->assertSame([$keptNames[1], $keptNames[0]], array_keys($this->everything()));
    }

    public function test_days_weeks_and_months_each_keep_their_own(): void
    {
        $this->keep(2, 2, 2);

        $all = [
            '2026-10-22 02:30:00', '2026-10-21 02:30:00', // two days
            '2026-10-14 02:30:00',                         // the week before
            '2026-09-30 02:30:00',                         // last month
            '2026-09-01 02:30:00', '2026-08-15 02:30:00',  // too old
        ];
        $names = array_map(fn (string $time): string => $this->backupAt($time), $all);

        $this->artisanRun('anvil:backup:prune');

        $this->assertSame([$names[3], $names[2], $names[1], $names[0]], array_keys($this->everything()));
    }

    public function test_with_every_number_at_zero_the_newest_backup_is_still_kept(): void
    {
        $this->keep(0, 0, 0);
        $this->backupAt('2026-10-20 02:30:00');
        $newest = $this->backupAt('2026-10-22 02:30:00');
        $this->backupAt('2026-10-21 02:30:00');

        [$exit, $output] = $this->artisanRun('anvil:backup:prune');

        $this->assertSame(0, $exit, $output);
        $this->assertSame([$newest], array_keys($this->everything()));
        $this->assertStringContainsString('always the newest backup', $output);
    }

    public function test_a_single_backup_is_never_deleted(): void
    {
        $this->keep(0, 0, 0);
        $only = $this->backupAt('2020-01-01 00:00:00');

        $this->artisanRun('anvil:backup:prune');

        $this->assertSame([$only], array_keys($this->everything()));
    }

    public function test_the_last_backup_the_run_log_calls_successful_is_kept_as_well(): void
    {
        $this->keep(0, 0, 0);
        $older = $this->backupAt('2026-10-10 02:30:00');
        $this->backupAt('2026-10-11 02:30:00');
        $newest = $this->backupAt('2026-10-22 02:30:00');

        app(BackupRuns::class)->record(['at' => '2026-10-10T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'verified', 'file' => $older, 'bytes' => 8, 'error' => null]);

        $this->artisanRun('anvil:backup:prune');

        $this->assertSame([$older, $newest], array_keys($this->everything()));
    }

    public function test_only_files_named_like_this_products_backups_are_ever_touched(): void
    {
        $this->keep(0, 0, 0);
        $folder = $this->folder();

        $strangers = [
            'anvil-keep-backup-20200101-000000.anvilbak',
            'anvil-books-export-20200101-000000.zip',
            'anvil-books-backup-20200101-000000.zip',
            'anvil-books-backup-20200101-000000.anvilbak.old',
            'backup.key',
            'notes.txt',
            '.anvil-backup-0123456789abcdef.tmp',
            '.anvil-backup.lock',
            'anvil-books-backup-20201301-000000.anvilbak',
        ];

        foreach ($strangers as $name) {
            file_put_contents($folder.DIRECTORY_SEPARATOR.$name, 'not a backup of ours');
        }

        mkdir($folder.DIRECTORY_SEPARATOR.'anvil-books-backup-20190101-000000.anvilbak');

        $this->backupAt('2020-01-01 00:00:00');
        $this->backupAt('2026-10-22 02:30:00');

        $this->artisanRun('anvil:backup:prune');

        foreach ($strangers as $name) {
            $this->assertFileExists($folder.DIRECTORY_SEPARATOR.$name, $name.' was deleted');
        }

        $this->assertDirectoryExists($folder.DIRECTORY_SEPARATOR.'anvil-books-backup-20190101-000000.anvilbak');
        $this->assertFileDoesNotExist($folder.DIRECTORY_SEPARATOR.BackupFormat::fileName(CarbonImmutable::parse('2020-01-01', 'UTC')));
    }

    public function test_a_symbolic_link_named_like_a_backup_is_not_followed_or_deleted(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symbolic links need extra rights on Windows.');
        }

        $this->keep(0, 0, 0);
        $target = $this->scratch().DIRECTORY_SEPARATOR.'precious.txt';
        file_put_contents($target, 'precious');

        $link = $this->folder().DIRECTORY_SEPARATOR.BackupFormat::fileName(CarbonImmutable::parse('2020-01-01', 'UTC'));
        symlink($target, $link);
        $this->backupAt('2026-10-22 02:30:00');

        $this->artisanRun('anvil:backup:prune');

        $this->assertTrue(is_link($link), 'the link was removed');
        $this->assertSame('precious', file_get_contents($target));
    }

    public function test_an_empty_or_missing_folder_is_not_an_error(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:backup:prune');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('There are no backups in the backups folder.', $output);

        mkdir($this->backupsFolder(), 0700, true);
        [$exit] = $this->artisanRun('anvil:backup:prune', ['--dry-run' => true]);
        $this->assertSame(0, $exit);
    }

    public function test_nothing_to_delete_says_so(): void
    {
        $this->keep(7, 4, 12);
        $this->backupAt('2026-10-22 02:30:00');
        $this->backupAt('2026-10-21 02:30:00');

        [, $output] = $this->artisanRun('anvil:backup:prune', ['--dry-run' => true]);
        $this->assertStringContainsString('Nothing would be deleted.', $output);

        [, $output] = $this->artisanRun('anvil:backup:prune');
        $this->assertStringContainsString('Nothing to delete.', $output);
        $this->assertCount(2, $this->everything());
    }

    public function test_the_numbers_come_from_the_settings(): void
    {
        config(['anvil.backup.keep' => ['daily' => '1', 'weekly' => '0', 'monthly' => '0']]);
        $this->backupAt('2026-10-22 02:30:00');
        $this->backupAt('2026-10-21 02:30:00');

        [, $output] = $this->artisanRun('anvil:backup:prune', ['--dry-run' => true]);

        $this->assertStringContainsString('of the last 1 days, 0 weeks and 0 months', $output);
        $this->assertStringContainsString('1 backup would be deleted.', $output);
    }
}
