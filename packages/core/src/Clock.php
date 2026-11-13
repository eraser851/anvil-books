<?php

namespace Anvil\Core;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * The one clock every product asks for "today", "this month" and a time to show.
 *
 * An install has one time zone (Settings > General, chosen at setup). What is
 * stored does not follow it: a date is a plain date (2026-11-10), and a moment is
 * a timestamp in UTC, as Laravel writes them (config('app.timezone') stays UTC).
 * Only three things follow the install's time zone, and they come from here:
 *
 *  - which date is today (today(), date(), isToday());
 *  - which month this is (month(), monthStart(), monthEnd());
 *  - how a stored moment reads on a page (local(), shown()).
 *
 * So no page works "today" out for itself. A direct now(), today(), Carbon::now()
 * or date() in product or package code is refused by scripts/check-clock.php: at
 * 11 p.m. in Chicago those say it is already tomorrow. Code that only stamps a
 * moment for storage asks utc().
 *
 * Where the time zone comes from is given by the platform (zoneFrom(): the
 * "timezone" field of settings.json in the data folder). Without one, or with a
 * name PHP does not know, the clock is on UTC.
 */
final class Clock
{
    public const DEFAULT_ZONE = 'UTC';

    /** @var (Closure(): ?string)|null */
    private static ?Closure $source = null;

    /**
     * Say where the install's time zone is read from. The platform does this once
     * when the application starts (see Anvil\Platform\PlatformServiceProvider).
     *
     * @param  (Closure(): ?string)|null  $source
     */
    public static function zoneFrom(?Closure $source): void
    {
        self::$source = $source;
    }

    /** The install's time zone, as PHP names it ("America/Chicago"), or UTC. */
    public static function zone(): string
    {
        try {
            $zone = self::$source === null ? null : (self::$source)();
        } catch (Throwable) {
            // A settings file that cannot be read never stops a page.
            $zone = null;
        }

        return is_string($zone) && self::isZone($zone) ? $zone : self::DEFAULT_ZONE;
    }

    /** Whether PHP knows this time zone by this exact name. */
    public static function isZone(string $name): bool
    {
        return in_array($name, self::zones(), true);
    }

    /**
     * Every time zone PHP knows, by name, UTC last.
     *
     * @return list<string>
     */
    public static function zones(): array
    {
        static $zones = null;

        return $zones ??= array_values(array_unique([...DateTimeZone::listIdentifiers(), self::DEFAULT_ZONE]));
    }

    /** This moment, on the install's clock. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::zone());
    }

    /** This moment in UTC, for a timestamp that is stored. It never decides what today is. */
    public static function utc(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /** The start of today, on the install's clock. */
    public static function today(): CarbonImmutable
    {
        return self::now()->startOfDay();
    }

    /** Today's date as it is stored: 2026-11-10. */
    public static function date(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** This month as 2026-11. */
    public static function month(): string
    {
        return self::now()->format('Y-m');
    }

    /** The first day of this month, at its start, on the install's clock. */
    public static function monthStart(): CarbonImmutable
    {
        return self::now()->startOfMonth();
    }

    /** The last day of this month, at its start, on the install's clock. */
    public static function monthEnd(): CarbonImmutable
    {
        return self::now()->endOfMonth()->startOfDay();
    }

    /**
     * Whether a stored date (2026-11-10, or a date object's own date) is today.
     * A date has no time zone: it is compared as written.
     */
    public static function isToday(DateTimeInterface|string $date): bool
    {
        return self::plainDate($date) === self::date();
    }

    /** Whether a stored date falls in this month. */
    public static function isThisMonth(DateTimeInterface|string $date): bool
    {
        return substr(self::plainDate($date), 0, 7) === self::month();
    }

    /**
     * A stored moment (a UTC timestamp, as text or as an object) on the install's
     * clock, for showing. The moment itself does not change.
     */
    public static function local(DateTimeInterface|string $moment): CarbonImmutable
    {
        $at = is_string($moment) ? CarbonImmutable::parse($moment, 'UTC') : CarbonImmutable::instance($moment);

        return $at->setTimezone(self::zone());
    }

    /**
     * A stored moment as a page shows it, with the clock it is read on: by default
     * "2026-11-10 21:12 CST" (and "... UTC" for an install on UTC).
     */
    public static function shown(DateTimeInterface|string $moment, string $format = 'Y-m-d H:i T'): string
    {
        return self::local($moment)->format($format);
    }

    private static function plainDate(DateTimeInterface|string $date): string
    {
        return is_string($date) ? substr(trim($date), 0, 10) : $date->format('Y-m-d');
    }
}
