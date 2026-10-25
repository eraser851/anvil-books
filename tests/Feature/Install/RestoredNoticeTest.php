<?php

namespace Tests\Feature\Install;

use Anvil\Platform\Install\RestoredNotice;
use Illuminate\Http\Request;
use Tests\Concerns\StartsSignedOut;
use Tests\TestCase;

/**
 * The message the sign-in page shows once after a restore on the setup pages. It
 * is carried in a cookie, not in the session, because the setup pages and the
 * installed application keep their sessions in different places (a flash message
 * set by the last setup request would be written where the next request, an
 * installed one, does not look). The restore page's tests check that the restore
 * sets the cookie and that the page shows the sentence; these check the cookie
 * and the page on their own.
 */
class RestoredNoticeTest extends TestCase
{
    use StartsSignedOut;

    private const MADE = '2026-10-22T19:56:11Z';

    public function test_a_notice_cookie_makes_the_sign_in_page_say_so_and_the_cookie_is_taken_away(): void
    {
        $response = $this->withCookie(RestoredNotice::COOKIE, self::MADE.'|none')->get(route('login'));

        $response->assertOk()
            ->assertSee('Your books were restored from the backup made on '.self::MADE.'.')
            ->assertSee('Sign in with an account from the install it came from.')
            ->assertSee('This install has no backup key yet');

        // The page deletes the cookie once it has shown the notice.
        $cookie = $response->getCookie(RestoredNotice::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertLessThan(time(), $cookie->getExpiresTime(), 'the cookie is sent back already expired');
    }

    public function test_the_three_outcomes_have_their_own_sentence(): void
    {
        $kept = RestoredNotice::sentence(self::MADE, RestoredNotice::KEPT);
        $failed = RestoredNotice::sentence(self::MADE, RestoredNotice::FAILED);
        $none = RestoredNotice::sentence(self::MADE, RestoredNotice::NONE);

        $this->assertStringContainsString('was kept as this install\'s backup key', $kept);
        $this->assertStringNotContainsString('has no backup key yet', $kept);
        $this->assertStringContainsString('could not be kept', $failed);
        $this->assertStringContainsString('has no backup key yet', $failed);
        $this->assertStringContainsString('has no backup key yet', $none);
        $this->assertStringNotContainsString('kept', $none);

        foreach ([$kept, $failed, $none] as $sentence) {
            $this->assertStringStartsWith('Your books were restored from the backup made on '.self::MADE.'.', $sentence);
        }
    }

    public function test_no_cookie_means_no_notice_and_no_cookie_is_sent(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()->assertDontSee('Your books were restored');
        $this->assertNull($response->getCookie(RestoredNotice::COOKIE, false));
    }

    public function test_a_cookie_that_is_not_one_of_ours_shows_nothing_and_cannot_put_text_on_the_page(): void
    {
        $values = [
            '',
            'restored',
            self::MADE,
            self::MADE.'|',
            self::MADE.'|yes',
            self::MADE.'|kept|extra',
            '<script>alert(1)</script>|kept',
            "x\n".self::MADE.'|kept',
            self::MADE."|kept\n",
            str_repeat('9', 100).'|kept',
            '2026-10-22|kept',
            '"><b>|none',
        ];

        foreach ($values as $value) {
            $response = $this->withCookie(RestoredNotice::COOKIE, $value)->get(route('login'));

            $response->assertOk()->assertDontSee('Your books were restored')->assertDontSee('<script>alert', false)->assertDontSee('<b>', false);
        }
    }

    public function test_a_cookie_that_was_not_encrypted_by_the_application_is_not_trusted(): void
    {
        // Sent as a browser would send one that anyone made up: not encrypted with the application key.
        $response = $this->withUnencryptedCookie(RestoredNotice::COOKIE, self::MADE.'|kept')->get(route('login'));

        $response->assertOk()->assertDontSee('Your books were restored');
    }

    public function test_reading_the_notice_directly(): void
    {
        $request = Request::create('/login', 'GET', [], [RestoredNotice::COOKIE => self::MADE.'|kept']);
        $this->assertStringContainsString('was kept', (string) RestoredNotice::read($request));

        $request = Request::create('/login', 'GET', [], [RestoredNotice::COOKIE => ['not', 'a string']]);
        $this->assertNull(RestoredNotice::read($request));

        $this->assertNull(RestoredNotice::read(Request::create('/login')));
    }

    public function test_the_cookie_is_short_lived_and_not_readable_by_page_scripts(): void
    {
        $cookie = RestoredNotice::cookie(self::MADE, RestoredNotice::KEPT);

        $this->assertSame(RestoredNotice::COOKIE, $cookie->getName());
        $this->assertSame(self::MADE.'|kept', $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(time() + 600, $cookie->getExpiresTime());
        $this->assertLessThanOrEqual(time() + 15 * 60 + 5, $cookie->getExpiresTime());

        $this->assertLessThan(time(), RestoredNotice::forget()->getExpiresTime());
    }

    public function test_the_cookie_holds_a_code_and_no_sentence_and_no_secret(): void
    {
        foreach ([RestoredNotice::KEPT, RestoredNotice::FAILED, RestoredNotice::NONE] as $outcome) {
            $value = RestoredNotice::cookie(self::MADE, $outcome)->getValue();

            $this->assertSame(self::MADE.'|'.$outcome, $value);
            $this->assertLessThan(40, strlen($value));
        }
    }
}
