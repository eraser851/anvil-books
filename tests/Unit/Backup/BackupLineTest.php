<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupLine;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The sidebar's backup line (BM14): the words carry the state; the color repeats it.
 */
class BackupLineTest extends TestCase
{
    use RunsOnEngines;

    private const HREF = '/settings/backups';

    protected function setUp(): void
    {
        parent::setUp();

        config(['anvil.backup.schedule' => true, 'anvil.backup.time' => '02:30', 'anvil.backup.timezone' => 'America/New_York']);

        // The line is read on the install's own clock (Settings > General).
        $this->installZone('America/New_York');
    }

    private function installZone(string $zone): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => $zone]);
    }

    /** A run as the log keeps it. */
    private function backupRun(string $at, string $status = 'verified'): array
    {
        return ['at' => $at, 'trigger' => 'scheduled', 'status' => $status, 'file' => null, 'bytes' => null, 'error' => $status === 'failed' ? 'No key.' : null];
    }

    private function line(array $runs, bool $keySet, string $now): array
    {
        return BackupLine::describe($runs, $keySet, CarbonImmutable::parse($now, 'UTC'), self::HREF);
    }

    public function test_a_backup_in_time_says_when_on_the_installs_clock(): void
    {
        // 2026-10-28 01:12 UTC is 9:12 PM on October 27 in New York.
        $this->assertSame(['text' => 'Backed up today at 9:12 PM', 'link' => null, 'href' => null, 'tone' => null], $this->line([$this->backupRun('2026-10-28T01:12:00Z')], true, '2026-10-28T02:00:00Z'));
        $this->assertSame('Backed up yesterday at 2:30 AM', $this->line([$this->backupRun('2026-10-27T06:30:00Z')], true, '2026-10-28T12:00:00Z')['text']);
    }

    public function test_at_11_pm_in_chicago_a_backup_from_this_evening_is_from_today(): void
    {
        // The install is in Chicago and nothing names a time zone for the backups.
        config(['anvil.backup.timezone' => null]);
        $this->installZone('America/Chicago');

        // 11 p.m. on November 10 in Chicago is 05:00 on November 11 in UTC; the backup was at 9:12 p.m.
        $this->assertSame('Backed up today at 9:12 PM', $this->line([$this->backupRun('2026-11-11T03:12:00Z')], true, '2026-11-11T05:00:00Z')['text']);

        // One made at 2:30 that morning (08:30 UTC) is also from today, not from yesterday.
        $this->assertSame('Backed up today at 2:30 AM', $this->line([$this->backupRun('2026-11-10T08:30:00Z')], true, '2026-11-11T05:00:00Z')['text']);

        // With no backup yet, the first one is tonight's 2:30 a.m., on the same clock.
        $this->assertSame('First backup tonight at 2:30 AM', $this->line([], true, '2026-11-11T05:00:00Z')['text']);
    }

    public function test_a_time_zone_named_for_the_backups_decides_when_they_run_and_the_line_is_still_on_the_installs_clock(): void
    {
        // The backups run at 02:30 UTC (ANVIL_BACKUP_TIMEZONE); the business keeps Chicago time.
        config(['anvil.backup.timezone' => 'UTC']);
        $this->installZone('America/Chicago');

        // 02:30 UTC on November 11 is 8:30 p.m. on November 10 in Chicago.
        $this->assertSame('Backed up today at 8:30 PM', $this->line([$this->backupRun('2026-11-11T02:30:00Z')], true, '2026-11-11T05:00:00Z')['text']);
        $this->assertSame('First backup today at 8:30 PM', $this->line([], true, '2026-11-10T20:00:00Z')['text']);

        // Overdue is counted from the daily time in the backups' own time zone: the run after
        // November 9, 02:30 UTC was due on November 10 at 02:30 UTC, and a day after that it is late.
        $this->assertNull($this->line([$this->backupRun('2026-11-09T02:30:00Z')], true, '2026-11-11T02:29:00Z')['tone']);
        $this->assertSame('warning', $this->line([$this->backupRun('2026-11-09T02:30:00Z')], true, '2026-11-11T02:31:00Z')['tone']);
    }

    public function test_an_install_with_no_time_zone_reads_the_line_in_utc(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio']]);

        $this->assertSame('Backed up today at 1:12 AM', $this->line([$this->backupRun('2026-10-28T01:12:00Z')], true, '2026-10-28T02:00:00Z')['text']);
    }

    public function test_a_backup_more_than_a_day_past_the_next_daily_one_is_overdue(): void
    {
        $line = $this->line([$this->backupRun('2026-10-18T06:30:00Z')], true, '2026-10-27T16:00:00Z');

        $this->assertSame(['text' => '', 'link' => 'Last backup 9 days ago', 'href' => self::HREF, 'tone' => 'warning'], $line);
    }

    public function test_a_failed_last_run_says_so_in_the_danger_color(): void
    {
        $line = $this->line([$this->backupRun('2026-10-26T06:30:00Z', 'failed'), $this->backupRun('2026-10-25T06:30:00Z')], true, '2026-10-26T12:00:00Z');

        $this->assertSame(['text' => '', 'link' => 'Backup failed Oct 26', 'href' => self::HREF, 'tone' => 'danger'], $line);
    }

    public function test_no_key_and_no_backups_offers_to_set_up(): void
    {
        $this->assertSame(['text' => 'No backups yet', 'link' => 'Set up', 'href' => self::HREF.'#key-title', 'tone' => null], $this->line([], false, '2026-10-27T16:00:00Z'));
    }

    public function test_a_key_and_no_backup_yet_says_when_the_first_one_comes(): void
    {
        // 4 PM in New York: the next 2:30 AM is tomorrow morning, "tonight".
        $this->assertSame('First backup tonight at 2:30 AM', $this->line([], true, '2026-10-27T20:00:00Z')['text']);

        config(['anvil.backup.schedule' => false]);
        $this->assertSame(['text' => 'No backups yet', 'link' => 'Back up now', 'href' => self::HREF.'#now-title', 'tone' => null], $this->line([], true, '2026-10-27T20:00:00Z'));
    }

    public function test_only_people_who_may_manage_backups_see_it_in_the_sidebar(): void
    {
        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->actingAs(User::query()->findOrFail(1));
        $this->get('/')->assertOk()->assertSee('<p class="sidebar-status">No backups yet<br><a href="/settings/backups#key-title" >Set up</a></p>', false);

        $this->actingAs(User::query()->findOrFail(2));
        $this->get('/')->assertOk()->assertDontSee('sidebar-status', false);
    }
}
