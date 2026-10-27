<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupLine;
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

    public function test_a_backup_in_time_says_when_in_the_schedules_time_zone(): void
    {
        // 2026-10-28 01:12 UTC is 9:12 PM on October 27 in New York.
        $this->assertSame(['text' => 'Backed up today at 9:12 PM', 'link' => null, 'href' => null, 'tone' => null], $this->line([$this->backupRun('2026-10-28T01:12:00Z')], true, '2026-10-28T02:00:00Z'));
        $this->assertSame('Backed up yesterday at 2:30 AM', $this->line([$this->backupRun('2026-10-27T06:30:00Z')], true, '2026-10-28T12:00:00Z')['text']);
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
        $this->get('/')->assertOk()->assertSee('<p class="sidebar-status">No backups yet · <a href="/settings/backups#key-title" >Set up</a></p>', false);

        $this->actingAs(User::query()->findOrFail(2));
        $this->get('/')->assertOk()->assertDontSee('sidebar-status', false);
    }
}
