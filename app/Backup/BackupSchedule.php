<?php

namespace App\Backup;

use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The daily backup in Laravel's scheduler (see routes/console.php).
 *
 * The scheduler only decides when; something has to run it. On a server that is
 * one cron line that runs "php artisan schedule:run" every minute. The desktop
 * app runs "schedule:work" or the same line for you. A computer that is switched
 * off at the chosen time makes no backup that day: choose a time when it is on.
 *
 * The time comes from config('anvil.backup.time') as HH:MM on a 24-hour clock,
 * and the time zone from config('anvil.backup.timezone') or else the
 * application's. A value that is not valid falls back to 02:30 and the
 * application's time zone, so a typo never switches backups off; the Backups
 * page shows what is in use.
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

        return (string) config('app.timezone', 'UTC');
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
    }
}
