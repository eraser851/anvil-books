<?php

namespace Tests\Unit;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The shared clock: "today", "this month" and a shown time follow the install's
 * time zone (settings.json, "timezone"); stored moments stay in UTC.
 *
 * The hour that matters is late evening in the United States: 11 p.m. in Chicago
 * on November 10 is already 5 a.m. on November 11 in UTC.
 */
class ClockTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function elevenAtNightInChicago(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'America/Chicago']);

        // 23:00 on November 10, 2026, Central Standard Time (UTC-6).
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
    }

    public function test_at_11_pm_in_chicago_today_is_still_today(): void
    {
        $this->elevenAtNightInChicago();

        $this->assertSame('America/Chicago', Clock::zone());
        $this->assertSame('2026-11-10', Clock::date());
        $this->assertSame('2026-11-10 00:00:00', Clock::today()->format('Y-m-d H:i:s'));
        $this->assertSame('11:00 PM on Tuesday, November 10, 2026', Clock::now()->format('g:i A \o\n l, F j, Y'));
        $this->assertTrue(Clock::isToday('2026-11-10'));
        $this->assertFalse(Clock::isToday('2026-11-11'), 'a plain date is compared as written, not moved by the time zone');
    }

    public function test_at_11_pm_on_the_last_day_this_month_is_still_this_month(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'America/Chicago']);

        // 23:00 on November 30, 2026 in Chicago; December 1 in UTC.
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'UTC'));

        $this->assertSame('2026-11', Clock::month());
        $this->assertSame('2026-11-01', Clock::monthStart()->format('Y-m-d'));
        $this->assertSame('2026-11-30', Clock::monthEnd()->format('Y-m-d'));
        $this->assertTrue(Clock::isThisMonth('2026-11-02'));
        $this->assertFalse(Clock::isThisMonth('2026-12-01'));
    }

    public function test_a_stored_moment_is_shown_on_the_installs_clock_and_is_not_changed(): void
    {
        $this->elevenAtNightInChicago();

        $stored = '2026-11-11T03:12:00Z';

        $this->assertSame('9:12 PM', Clock::local($stored)->format('g:i A'));
        $this->assertSame('2026-11-10 21:12 CST', Clock::shown($stored));
        $this->assertSame(CarbonImmutable::parse($stored, 'UTC')->getTimestamp(), Clock::local($stored)->getTimestamp());
    }

    public function test_what_is_stored_stays_in_utc(): void
    {
        $this->elevenAtNightInChicago();

        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertSame('2026-11-11 05:00:00 UTC', Clock::utc()->format('Y-m-d H:i:s T'));
        // The framework's own clock, which stamps created_at and updated_at.
        $this->assertSame('2026-11-11 05:00:00 UTC', now()->format('Y-m-d H:i:s T'));
    }

    public function test_an_install_with_no_time_zone_is_on_utc(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));

        $this->assertSame('UTC', Clock::zone());
        $this->assertSame('2026-11-11', Clock::date());
        $this->assertSame('2026-11-11 03:12 UTC', Clock::shown('2026-11-11T03:12:00Z'));
    }

    public function test_a_time_zone_php_does_not_know_is_read_as_utc(): void
    {
        file_put_contents(app(SettingsStore::class)->path(), json_encode(['business' => ['name' => 'Test Studio'], 'timezone' => 'Mars/Olympus']));

        $this->assertSame('UTC', Clock::zone());
        $this->assertFalse(Clock::isZone('Mars/Olympus'));
        $this->assertFalse(Clock::isZone('america/chicago'), 'the name must be exactly as PHP writes it');
        $this->assertTrue(Clock::isZone('America/Chicago'));
        $this->assertTrue(Clock::isZone('UTC'));
    }

    public function test_a_change_of_the_setting_is_seen_at_once(): void
    {
        $settings = app(SettingsStore::class);
        $settings->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'Asia/Tokyo']);
        $this->assertSame('Asia/Tokyo', Clock::zone());

        // The same length and the same second: the clock must not keep the old one.
        $settings->updateTimezone('Asia/Seoul');
        $this->assertSame('Asia/Seoul', Clock::zone());
    }
}
