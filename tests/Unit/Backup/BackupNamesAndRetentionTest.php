<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupFile;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\Retention;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * The names backups have, and which old ones retention keeps. Pure logic: no
 * files are touched.
 */
class BackupNamesAndRetentionTest extends TestCase
{
    // Names ----------------------------------------------------------------------

    public function test_a_name_carries_the_time_in_utc_and_is_read_back(): void
    {
        $at = CarbonImmutable::parse('2026-10-22 02:30:05', 'UTC');

        $this->assertSame('anvil-books-backup-20261022-023005.anvilbak', BackupFormat::fileName($at));
        $this->assertSame('anvil-books-backup-20261022-023005-2.anvilbak', BackupFormat::fileName($at, 2));

        // The same moment in another zone gives the same name.
        $this->assertSame('anvil-books-backup-20261022-023005.anvilbak', BackupFormat::fileName($at->setTimezone('America/Chicago')));

        $parsed = BackupFormat::parseName('anvil-books-backup-20261022-023005.anvilbak');
        $this->assertSame('2026-10-22 02:30:05', $parsed['time']->format('Y-m-d H:i:s'));
        $this->assertSame(1, $parsed['serial']);
        $this->assertSame(3, BackupFormat::parseName('anvil-books-backup-20261022-023005-3.anvilbak')['serial']);
    }

    public function test_only_the_exact_name_of_a_backup_of_this_product_is_a_backup(): void
    {
        foreach ([
            'anvil-keep-backup-20261022-023005.anvilbak',
            'anvil-books-export-20261022-023005.zip',
            'anvil-books-backup-20261022-023005.zip',
            'anvil-books-backup-20261022-023005.anvilbak.tmp',
            '.anvil-backup-0123456789abcdef.tmp',
            'anvil-books-backup-20261022-023005-1.anvilbak',
            'anvil-books-backup-20261022-023005-0.anvilbak',
            'anvil-books-backup-20261022-023005-1234.anvilbak',
            'anvil-books-backup-20261322-023005.anvilbak',
            'anvil-books-backup-20261022-256005.anvilbak',
            'anvil-books-backup-20260230-023005.anvilbak',
            'Anvil-Books-Backup-20261022-023005.anvilbak',
            'x-anvil-books-backup-20261022-023005.anvilbak',
            '../anvil-books-backup-20261022-023005.anvilbak',
            'anvil-books-backup-20261022-023005.anvilbak/',
            "anvil-books-backup-20261022-023005.anvilbak\n",
            'backup.key',
            '',
        ] as $name) {
            $this->assertNull(BackupFormat::parseName($name), "'{$name}' is not the name of a backup");
        }
    }

    // Retention ------------------------------------------------------------------

    /**
     * @param  list<string>  $times  UTC times, like "2026-10-22 02:30:00"
     * @return list<BackupFile>
     */
    private function files(array $times): array
    {
        $files = [];

        foreach ($times as $time) {
            $at = CarbonImmutable::parse($time, 'UTC');
            $name = BackupFormat::fileName($at);
            $files[] = new BackupFile($name, '/nowhere/'.$name, 1000, $at, 1);
        }

        return $files;
    }

    /**
     * What a plan keeps, as the times of the files kept, newest first.
     *
     * @param  list<array{file: BackupFile, keep: bool, reasons: list<string>}>  $plan
     * @return list<string>
     */
    private function kept(array $plan): array
    {
        return array_values(array_map(
            static fn (array $entry): string => $entry['file']->time->format('Y-m-d H:i'),
            array_filter($plan, static fn (array $entry): bool => $entry['keep'])
        ));
    }

    /** @return list<string> */
    private function everyDay(string $from, int $days): array
    {
        $times = [];
        $day = CarbonImmutable::parse($from, 'UTC');

        for ($i = 0; $i < $days; $i++) {
            $times[] = $day->subDays($i)->format('Y-m-d').' 02:30:00';
        }

        return $times;
    }

    public function test_daily_keeps_the_newest_backup_of_each_of_the_last_n_days(): void
    {
        $plan = (new Retention(3, 0, 0))->plan($this->files([
            '2026-10-22 02:30:00', '2026-10-22 14:00:00', '2026-10-22 23:59:59',
            '2026-10-21 02:30:00', '2026-10-21 03:00:00',
            '2026-10-20 02:30:00',
            '2026-10-19 02:30:00',
        ]));

        $this->assertSame(['2026-10-22 23:59', '2026-10-21 03:00', '2026-10-20 02:30'], $this->kept($plan));
    }

    public function test_a_day_with_no_backup_does_not_count(): void
    {
        // Three backups on three days with gaps between them: all three are "the last 3 days that have a backup".
        $plan = (new Retention(3, 0, 0))->plan($this->files(['2026-10-22 02:30:00', '2026-10-15 02:30:00', '2026-10-01 02:30:00', '2026-09-01 02:30:00']));

        $this->assertSame(['2026-10-22 02:30', '2026-10-15 02:30', '2026-10-01 02:30'], $this->kept($plan));
    }

    public function test_weekly_keeps_the_newest_of_each_iso_week(): void
    {
        // 2026-10-19 is a Monday. Week of Oct 19: 19..25. Week of Oct 12: 12..18.
        $plan = (new Retention(0, 2, 0))->plan($this->files([
            '2026-10-25 20:00:00', '2026-10-20 08:00:00',
            '2026-10-18 09:00:00', '2026-10-13 09:00:00',
            '2026-10-11 09:00:00',
        ]));

        // The newest backup is always kept as well, here the same as the first of the week.
        $this->assertSame(['2026-10-25 20:00', '2026-10-18 09:00'], $this->kept($plan));
    }

    public function test_the_iso_week_year_is_used_so_a_new_year_does_not_split_a_week(): void
    {
        // 2026-12-31 (Thursday) and 2027-01-01 (Friday) are in the same ISO week.
        $plan = (new Retention(0, 2, 0))->plan($this->files(['2027-01-01 10:00:00', '2026-12-31 10:00:00', '2026-12-24 10:00:00']));

        $this->assertSame(['2027-01-01 10:00', '2026-12-24 10:00'], $this->kept($plan));
    }

    public function test_monthly_keeps_the_newest_of_each_month(): void
    {
        $plan = (new Retention(0, 0, 2))->plan($this->files(['2026-10-30 10:00:00', '2026-10-02 10:00:00', '2026-09-30 23:00:00', '2026-09-01 10:00:00', '2026-08-31 10:00:00']));

        $this->assertSame(['2026-10-30 10:00', '2026-09-30 23:00'], $this->kept($plan));
    }

    public function test_a_backup_kept_by_any_rule_is_kept_and_its_reasons_are_named(): void
    {
        $plan = (new Retention(2, 2, 2))->plan($this->files(['2026-10-22 02:30:00', '2026-10-21 02:30:00', '2026-10-14 02:30:00', '2026-09-30 02:30:00', '2026-08-31 02:30:00']));

        $reasons = [];

        foreach ($plan as $entry) {
            $reasons[$entry['file']->time->format('Y-m-d')] = $entry['reasons'];
        }

        $this->assertSame(['daily', 'weekly', 'monthly', 'newest'], $reasons['2026-10-22']);
        $this->assertSame(['daily'], $reasons['2026-10-21']);
        $this->assertSame(['weekly'], $reasons['2026-10-14']);
        $this->assertSame(['monthly'], $reasons['2026-09-30']);
        $this->assertSame([], $reasons['2026-08-31']);
    }

    public function test_the_newest_backup_is_kept_whatever_the_numbers_say(): void
    {
        $plan = (new Retention(0, 0, 0))->plan($this->files($this->everyDay('2026-10-22', 10)));

        $this->assertSame(['2026-10-22 02:30'], $this->kept($plan));
        $this->assertSame(['newest'], $plan[0]['reasons']);
    }

    public function test_the_last_backup_the_run_log_calls_successful_is_kept_too(): void
    {
        $files = $this->files($this->everyDay('2026-10-22', 5));
        $successful = $files[3]->name;

        $plan = (new Retention(0, 0, 0))->plan($files, $successful);

        $this->assertSame(['2026-10-22 02:30', '2026-10-19 02:30'], $this->kept($plan));
        $this->assertSame(['last successful'], $plan[3]['reasons']);
    }

    public function test_the_backup_made_before_the_last_update_is_kept_too(): void
    {
        $files = $this->files($this->everyDay('2026-10-22', 5));
        $beforeUpdate = $files[4]->name;

        $plan = (new Retention(0, 0, 0))->plan($files, null, $beforeUpdate);

        $this->assertSame(['2026-10-22 02:30', '2026-10-18 02:30'], $this->kept($plan));
        $this->assertSame(['before the last update'], $plan[4]['reasons']);
    }

    public function test_the_run_log_names_the_newest_good_backup_made_before_an_update(): void
    {
        $runs = app(BackupRuns::class);
        $this->assertNull($runs->lastBeforeUpdate());

        $runs->record(['at' => '2026-10-20T09:00:00Z', 'trigger' => 'update', 'status' => 'verified', 'file' => 'anvil-books-backup-20261020-090000.anvilbak', 'bytes' => 10, 'error' => null]);
        $runs->record(['at' => '2026-10-21T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'verified', 'file' => 'anvil-books-backup-20261021-023000.anvilbak', 'bytes' => 10, 'error' => null]);
        $runs->record(['at' => '2026-10-22T09:00:00Z', 'trigger' => 'update', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'No key.']);

        // A failed one names no file; the newest good one counts, and it is still read back from the file (the trigger is known).
        $this->assertSame('anvil-books-backup-20261020-090000.anvilbak', $runs->lastBeforeUpdate());
        $this->assertSame('update', $runs->all()[0]['trigger']);
    }

    public function test_a_last_successful_name_that_is_not_in_the_folder_changes_nothing(): void
    {
        $plan = (new Retention(1, 0, 0))->plan($this->files($this->everyDay('2026-10-22', 3)), 'anvil-books-backup-20200101-000000.anvilbak');

        $this->assertSame(['2026-10-22 02:30'], $this->kept($plan));
    }

    public function test_the_defaults_keep_a_week_of_days_a_month_of_weeks_and_a_year_of_months(): void
    {
        $retention = Retention::fromConfig();

        $this->assertSame([7, 4, 12], [$retention->daily, $retention->weekly, $retention->monthly]);

        // 400 days of daily backups: 7 days + weeks and months beyond them, nothing like 400.
        $kept = $this->kept($retention->plan($this->files($this->everyDay('2026-10-22', 400))));

        $this->assertGreaterThanOrEqual(7 + 3, count($kept));
        $this->assertLessThanOrEqual(7 + 4 + 12, count($kept));
        $this->assertSame('2026-10-22 02:30', $kept[0]);
    }

    public function test_the_numbers_come_from_the_configuration_and_a_bad_one_means_its_default(): void
    {
        config(['anvil.backup.keep' => ['daily' => '14', 'weekly' => 0, 'monthly' => '3']]);
        $retention = Retention::fromConfig();
        $this->assertSame([14, 0, 3], [$retention->daily, $retention->weekly, $retention->monthly]);

        config(['anvil.backup.keep' => ['daily' => 'many', 'weekly' => -5, 'monthly' => null]]);
        $retention = Retention::fromConfig();
        $this->assertSame([7, 0, 12], [$retention->daily, $retention->weekly, $retention->monthly], 'text and nothing give the default; a negative number gives zero');
    }

    public function test_no_files_make_an_empty_plan_and_order_does_not_matter(): void
    {
        $this->assertSame([], (new Retention(7, 4, 12))->plan([]));

        $files = $this->files(['2026-10-20 02:30:00', '2026-10-22 02:30:00', '2026-10-21 02:30:00']);
        $plan = (new Retention(1, 0, 0))->plan($files);

        $this->assertSame(['2026-10-22 02:30', '2026-10-21 02:30', '2026-10-20 02:30'], array_map(static fn (array $entry): string => $entry['file']->time->format('Y-m-d H:i'), $plan), 'newest first');
        $this->assertSame(['2026-10-22 02:30'], $this->kept($plan));
    }
}
