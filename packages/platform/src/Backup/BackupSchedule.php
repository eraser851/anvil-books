<?php

namespace Anvil\Platform\Backup;

use Anvil\Core\Clock;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The daily backup, and the hourly catch-up check, in Laravel's scheduler (see
 * routes/console.php).
 *
 * The scheduler only decides when; something has to run it. On a server that is
 * one cron line that runs "php artisan schedule:run" every minute. A computer
 * that is switched off at the chosen time makes no backup then, so a second
 * entry runs "anvil:backup:catch-up" every hour, half an hour away from the
 * daily one: it makes the missed backup when there is none from the last 24
 * hours and today's time has passed (see CatchUp). The desktop app also runs
 * that check once each time it starts, because it has no scheduler of its own
 * yet (see packages/platform/desktop/README.md). On a server whose cron line runs, the
 * daily backup is always newer than 24 hours when the check looks, so it still
 * makes one backup a day.
 *
 * The time comes from config('anvil.backup.time') as HH:MM on a 24-hour clock,
 * and the time zone from config('anvil.backup.timezone') (ANVIL_BACKUP_TIMEZONE)
 * or else the install's own (Settings > General; see Anvil\Core\Clock). So
 * "02:30" is half past two at night where the business is, unless the person
 * who runs the server names another clock for the backups. A value that is not
 * valid falls back to 02:30 and the install's time zone, so a typo never
 * switches backups off; the Backups page shows what is in use.
 */
final class BackupSchedule
{
    public const DEFAULT_TIME = '02:30';

    public static function enabled(): bool
    {
        return BackupFormat::flag('schedule', true);
    }

    /** HH:MM, 24-hour. */
    public static function time(): string
    {
        $time = config('anvil.backup.time');

        if (is_string($time) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', trim($time)) === 1) {
            return trim($time);
        }

        return self::DEFAULT_TIME;
    }

    public static function timezone(): string
    {
        $zone = config('anvil.backup.timezone');

        if (is_string($zone) && $zone !== '' && in_array($zone, DateTimeZone::listIdentifiers(), true)) {
            return $zone;
        }

        return Clock::zone();
    }

    /** The cron expression that the schedule entry uses. */
    public static function expression(): string
    {
        [$hour, $minute] = explode(':', self::time());

        return (int) $minute.' '.(int) $hour.' * * *';
    }

    public static function register(Schedule $schedule): void
    {
        if (! self::enabled()) {
            return;
        }

        $schedule->command('anvil:backup', ['--scheduled'])
            ->dailyAt(self::time())
            ->timezone(self::timezone())
            ->description('Make an encrypted backup of this install');

        if (CatchUp::enabled()) {
            $schedule->command('anvil:backup:catch-up', ['--scheduled'])
                ->hourlyAt(CatchUp::minute())
                ->timezone(self::timezone())
                ->description('Make the daily backup now if it was missed');
        }
    }
}
