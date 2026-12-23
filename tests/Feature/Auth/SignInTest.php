<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Signing in and out, on whichever engine ANVIL_TEST_DB selects.
 */
class SignInTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsSignedOut;

    private const PASSWORD = 'a long and private passphrase';

    private function owner(): User
    {
        return User::query()->create([
            'name' => 'Pat Owner',
            'email' => 'pat@example.test',
            'password' => self::PASSWORD,
        ]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pagesThatNeedSigningIn(): array
    {
        return [
            'home' => ['/'],
            'appearance settings' => ['/settings/appearance'],
            'appearance preview' => ['/settings/appearance/preview'],
        ];
    }

    #[DataProvider('pagesThatNeedSigningIn')]
    public function test_a_signed_out_visitor_is_sent_to_the_sign_in_page(string $address): void
    {
        $this->get($address)->assertRedirect(route('login'));
    }

    public function test_changing_the_look_needs_signing_in_too(): void
    {
        $this->post('/settings/appearance', ['palette' => 'harbor'])->assertRedirect(route('login'));
        $this->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_what_stays_open_without_signing_in(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/appearance/custom.css')->assertNotFound();
        $this->get('/no/such/page')->assertNotFound();
    }

    public function test_the_sign_in_page_has_a_clean_form(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()
            ->assertSee('Sign in to '.config('anvil.name'))
            ->assertSee('action="'.route('login.store').'"', false)
            ->assertSee('name="email"', false)
            ->assertSee('type="password"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('name="_token"', false);

        $this->assertStrictMarkup($response->getContent(), 'sign-in page');
    }

    /** A browser refuses a plain name in an email field, and a phone capitalizes and corrects one in a text field. */
    public function test_the_name_field_takes_a_plain_name_and_is_left_as_typed(): void
    {
        $xpath = new \DOMXPath($this->loadHtml((string) $this->get(route('login'))->assertOk()->getContent()));
        $field = $xpath->query('//input[@name="email"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $field);

        $this->assertSame(
            ['type' => 'text', 'autocomplete' => 'username', 'autocapitalize' => 'none', 'autocorrect' => 'off', 'spellcheck' => 'false'],
            array_combine($names = ['type', 'autocomplete', 'autocapitalize', 'autocorrect', 'spellcheck'], array_map($field->getAttribute(...), $names)),
        );
        $this->assertSame('Sign-in name or email address', trim((string) $xpath->query('//label[@for="'.$field->getAttribute('id').'"]')->item(0)?->textContent));
    }

    public function test_a_plain_sign_in_name_signs_in_when_there_is_such_a_user(): void
    {
        $this->owner();
        $luis = User::query()->create(['name' => 'Luis Example', 'email' => 'luis', 'password' => self::PASSWORD]);

        // As a phone may still send it: capitalized, with a space after it.
        $this->post(route('login.store'), ['email' => 'Luis ', 'password' => self::PASSWORD])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($luis);
    }

    public function test_a_wrong_plain_name_and_a_wrong_password_get_the_same_answer(): void
    {
        User::query()->create(['name' => 'Luis Example', 'email' => 'luis', 'password' => self::PASSWORD]);

        foreach (['luis' => 'wrong password here', 'nobody' => self::PASSWORD] as $name => $password) {
            $this->from(route('login'))
                ->post(route('login.store'), ['email' => $name, 'password' => $password])
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => 'That sign-in name or email address and password do not match an account.']);
        }

        $this->assertGuest();
    }

    public function test_the_right_password_signs_in_and_goes_home(): void
    {
        $owner = $this->owner();

        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::PASSWORD])
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($owner);
        $this->get('/')->assertOk()->assertSee('Signed in as </span>Pat Owner', false);
    }

    public function test_signing_in_returns_to_the_page_that_asked_for_it(): void
    {
        $this->owner();

        $this->get('/settings/appearance')->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::PASSWORD])
            ->assertRedirect('/settings/appearance');
    }

    public function test_the_email_address_is_not_case_sensitive(): void
    {
        $this->owner();

        $this->post(route('login.store'), ['email' => 'PAT@Example.TEST', 'password' => self::PASSWORD])
            ->assertRedirect(route('home'));

        $this->assertAuthenticated();
    }

    public function test_signing_in_starts_a_new_session(): void
    {
        $this->owner();
        $before = app('session.store')->getId();

        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::PASSWORD]);

        $this->assertNotSame($before, app('session.store')->getId());
    }

    public function test_a_wrong_password_and_an_unknown_address_get_the_same_answer(): void
    {
        $this->owner();

        $this->from(route('login'))
            ->post(route('login.store'), ['email' => 'pat@example.test', 'password' => 'wrong password here'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'That sign-in name or email address and password do not match an account.']);

        $this->from(route('login'))
            ->post(route('login.store'), ['email' => 'nobody@example.test', 'password' => self::PASSWORD])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'That sign-in name or email address and password do not match an account.']);

        $this->assertGuest();
    }

    public function test_the_form_asks_for_both_fields(): void
    {
        $this->from(route('login'))
            ->post(route('login.store'), ['email' => '', 'password' => ''])
            ->assertSessionHasErrors(['email' => 'Enter your sign-in name or email address.', 'password' => 'Enter your password.']);

        $this->assertGuest();

        $this->from(route('login'))
            ->post(route('login.store'), ['email' => str_repeat('a', 191), 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => 'That sign-in name or email address is too long.']);
    }

    public function test_the_password_is_never_put_back_into_the_page(): void
    {
        $this->owner();

        $this->from(route('login'))->post(route('login.store'), ['email' => 'pat@example.test', 'password' => 'typed-wrong-password']);

        $this->get(route('login'))
            ->assertSee('value="pat@example.test"', false)
            ->assertDontSee('typed-wrong-password');
    }

    public function test_five_wrong_passwords_lock_that_address_for_a_minute(): void
    {
        $this->owner();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => 'wrong password '.$i])
                ->assertSessionHasErrors('email');
        }

        // Even the right password is refused now.
        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::PASSWORD])
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many tries. Wait ', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_the_sign_in_form_is_limited_to_twenty_posts_a_minute(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->post(route('login.store'), ['email' => "person{$i}@example.test", 'password' => 'whatever'])->assertRedirect();
        }

        $this->post(route('login.store'), ['email' => 'another@example.test', 'password' => 'whatever'])->assertStatus(429);
    }

    public function test_signing_out_ends_the_session(): void
    {
        $this->owner();
        $this->post(route('login.store'), ['email' => 'pat@example.test', 'password' => self::PASSWORD]);
        $this->assertAuthenticated();

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_a_signed_in_person_who_opens_the_sign_in_page_goes_home(): void
    {
        $this->actingAs($this->owner());

        $this->get(route('login'))->assertRedirect(route('home'));
    }
}
