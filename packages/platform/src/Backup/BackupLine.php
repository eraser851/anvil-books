<?php

namespace Anvil\Platform\Backup;

use Anvil\Core\Clock;
use Carbon\CarbonImmutable;

/**
 * The quiet line at the top of the sidebar footer (BM14), for people who may
 * manage backups. The words carry the state; the color only repeats it:
 *
 *  - "Backed up today at 9:12 PM" (yesterday, or a date): the newest backup is in time;
 *  - "Last backup 9 days ago", in the warning color, linking to Settings › Backups:
 *    the newest successful backup is more than a day past the daily backup that
 *    should have followed it;
 *  - "Backup failed Oct 26", in the danger color, linking there: the newest run failed;
 *  - "No backups yet", with the link "Set up" under it: no backup key, so nothing is being made;
 *  - "First backup tonight at 2:30 AM": a key, and the daily backup still to come.
 *
 * It reads the run log (backup-runs.json: at most 60 runs, under 256 KB) and
 * whether a key is set (a setting or one file's presence), and the schedule from
 * the configuration: one small read per page, never the backups folder. The times
 * and the words "today" and "yesterday" are on the install's own clock (Settings >
 * General; see Anvil\Core\Clock), which is the clock the reader keeps. Whether a
 * backup is overdue is counted from the daily backup's own time, which is in the
 * schedule's time zone (ANVIL_BACKUP_TIMEZONE, or else the install's as well). It
 * is worked out when the page loads, so it is not a live region.
 */
final class BackupLine
{
    /**
     * @param  list<array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}>  $runs  the run log, newest first
     * @param  string  $href  the address of Settings › Backups
     * @return array{text: string, link: string|null, href: string|null, tone: string|null}
     */
    public static function describe(array $runs, bool $keySet, CarbonImmutable $now, string $href): array
    {
        $zone = Clock::zone();
        $local = $now->setTimezone($zone);
        $last = $runs[0] ?? null;

        if ($last !== null && $last['status'] === BackupRuns::STATUS_FAILED) {
            $when = CarbonImmutable::parse($last['at'], 'UTC')->setTimezone($zone);

            return self::line('', 'Backup failed '.$when->format('M j'), $href, 'danger');
        }

        $success = null;

        foreach ($runs as $run) {
            if ($run['status'] !== BackupRuns::STATUS_FAILED) {
                $success = CarbonImmutable::parse($run['at'], 'UTC')->setTimezone($zone);
                break;
            }
        }

        if ($success !== null) {
            $days = (int) $success->startOfDay()->diffInDays($local->startOfDay(), true);

            if (BackupSchedule::enabled() && $local > self::nextSlot($success)->addDay()) {
                return self::line('', 'Last backup '.($days <= 1 ? 'yesterday' : $days.' days ago'), $href, 'warning');
            }

            $day = match (true) {
                $days === 0 => 'today',
                $days === 1 => 'yesterday',
                default => $success->format('M j'),
            };

            return self::line('Backed up '.$day.' at '.$success->format('g:i A'));
        }

        if (! $keySet) {
            return self::line('No backups yet', 'Set up', $href.'#key-title');
        }

        if (! BackupSchedule::enabled()) {
            return self::line('No backups yet', 'Back up now', $href.'#now-title');
        }

        $next = self::nextSlot($local)->setTimezone($zone);
        $day = match (true) {
            $next->isSameDay($local) => 'today',
            $next->hour < 6 => 'tonight',
            default => 'tomorrow',
        };

        return self::line('First backup '.$day.' at '.$next->format('g:i A'));
    }

    /** The first daily backup time after the given moment: a time of day in the schedule's time zone. */
    private static function nextSlot(CarbonImmutable $after): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', BackupSchedule::time()));
        $after = $after->setTimezone(BackupSchedule::timezone());
        $slot = $after->setTime($hour, $minute);

        return $slot > $after ? $slot : $slot->addDay();
    }

    /**
     * @return array{text: string, link: string|null, href: string|null, tone: string|null}
     */
    private static function line(string $text, ?string $link = null, ?string $href = null, ?string $tone = null): array
    {
        return ['text' => $text, 'link' => $link, 'href' => $link === null ? null : $href, 'tone' => $tone];
    }
}
