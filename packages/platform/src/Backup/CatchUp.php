<?php

namespace Anvil\Platform\Backup;

use Carbon\CarbonImmutable;

/**
 * When a backup that the daily schedule missed is made up: the rules of the
 * catch-up check, in one place and with no side effects, so they can be tested
 * with any clock.
 *
 * A computer that is switched off at the daily time (02:30 by default) makes no
 * backup that day. The check that follows these rules runs every hour while the
 * scheduler runs, and once each time the desktop app starts. It makes a backup
 * only when ALL of these hold, checked in this order:
 *
 *  1. the daily backup and the catch-up are both switched on (OFF);
 *  2. a backup key is set, because without one there is nothing to make a
 *     backup with and the daily run already records that (NO_KEY);
 *  3. today's backup time has passed, in the schedule's time zone (TOO_EARLY);
 *  4. there is no backup from the last 24 hours (ANVIL_BACKUP_CATCH_UP_HOURS)
 *     in the backups folder (RECENT);
 *  5. no catch-up has been tried since today's backup time (TRIED). A failed
 *     catch-up counts as tried, so a broken setup is not retried every hour and
 *     does not fill the run log; the next day's time starts a new period.
 *
 * Two backups never run at once (BackupService takes its lock and checks the
 * rules again under it), and a server whose scheduler made the daily backup
 * never catches up, because that backup is then less than 24 hours old: it
 * still has one backup a day.
 */
final class CatchUp
{
    public const DEFAULT_HOURS = 24;

    /** The longest gap that can be set: a year. */
    public const MAX_HOURS = 8760;

    /** Whether the catch-up check is on. It needs the daily backup to be on. */
    public static function enabled(): bool
    {
        return BackupSchedule::enabled() && BackupFormat::flag('catch_up', true);
    }

    /**
     * How old the newest backup may be, in hours, before the check makes one.
     * A value that is not a whole number from 1 to 8760 is the default, so a
     * typo never switches the check off or makes a backup every hour.
     */
    public static function hours(): int
    {
        $value = config('anvil.backup.catch_up_hours');

        if (is_int($value) || (is_string($value) && preg_match('/^\s*\d{1,5}\s*$/D', $value) === 1)) {
            $hours = (int) $value;

            if ($hours >= 1 && $hours <= self::MAX_HOURS) {
                return $hours;
            }
        }

        return self::DEFAULT_HOURS;
    }

    /**
     * The minute of each hour that the hourly check runs at: half an hour away
     * from the daily backup's minute, so the two never start together.
     */
    public static function minute(): int
    {
        [, $minute] = explode(':', BackupSchedule::time());

        return ((int) $minute + 30) % 60;
    }

    /**
     * @param  list<array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}>  $runs  the run log, newest first
     * @param  list<CarbonImmutable>  $backups  when each backup in the backups folder was made (from its name)
     * @param  bool  $keySet  whether a backup key is set
     */
    public static function decide(array $runs, array $backups, CarbonImmutable $now, bool $keySet): CatchUpDecision
    {
        if (! self::enabled()) {
            return new CatchUpDecision(CatchUpDecision::OFF, 'The daily backup or the catch-up check is switched off, so nothing is made up.');
        }

        if (! $keySet) {
            return new CatchUpDecision(CatchUpDecision::NO_KEY, 'No backup key is set, so no backup can be made.');
        }

        [$hour, $minute] = array_map('intval', explode(':', BackupSchedule::time()));
        $zone = BackupSchedule::timezone();
        $local = $now->setTimezone($zone);
        $slot = $local->setTime($hour, $minute, 0);

        if ($local < $slot) {
            return new CatchUpDecision(CatchUpDecision::TOO_EARLY, sprintf("Today's backup time (%s, %s) has not come yet.", BackupSchedule::time(), $zone));
        }

        $hours = self::hours();
        $since = $now->subHours($hours);
        $newest = null;

        foreach ($backups as $time) {
            if ($time <= $now && $time > $since && ($newest === null || $time > $newest)) {
                $newest = $time;
            }
        }

        if ($newest !== null) {
            return new CatchUpDecision(CatchUpDecision::RECENT, sprintf(
                'There is a backup from %s, within the last %d %s, so nothing is missing.',
                $newest->format('Y-m-d H:i').' UTC',
                $hours,
                $hours === 1 ? 'hour' : 'hours'
            ));
        }

        foreach ($runs as $run) {
            if ($run['trigger'] === 'catch-up' && CarbonImmutable::parse($run['at'], 'UTC') >= $slot) {
                return new CatchUpDecision(CatchUpDecision::TRIED, "A catch-up was already tried since today's backup time, so it will not be tried again until tomorrow's.");
            }
        }

        return new CatchUpDecision(CatchUpDecision::DUE, sprintf(
            "Today's backup time (%s, %s) has passed and there is no backup from the last %d %s.",
            BackupSchedule::time(),
            $zone,
            $hours,
            $hours === 1 ? 'hour' : 'hours'
        ));
    }
}
