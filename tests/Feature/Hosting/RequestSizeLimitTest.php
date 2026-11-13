<?php

namespace Tests\Feature\Hosting;

use Anvil\Platform\Http\Middleware\LimitRequestSize;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * How big a request may be. The server lets through very large uploads, because
 * a backup, an export or an update package can be large; but only three
 * addresses take such a file. Everywhere else, the sign-in form included, a
 * request of more than 10 MB is refused with "413" before the app looks at it,
 * so nobody who is not signed in can make the server take in a gigabyte.
 *
 * (A test's request says how big it is in its Content-Length header, as a
 * browser's does; the test does not send that many bytes.)
 */
class RequestSizeLimitTest extends TestCase
{
    use RunsOnEngines;

    private const ELEVEN_MB = 11 * 1048576;

    /** @param  array<string, mixed>  $fields */
    private function postSaying(string $address, int $bytes, array $fields = []): TestResponse
    {
        return $this->call('POST', $address, $fields, [], [], ['CONTENT_LENGTH' => $bytes]);
    }

    /**
     * The request is refused by the 10 MB limit itself. (PHP has a limit of its own,
     * post_max_size, which Laravel also answers with 413; where that one is small, as
     * on a developer's computer, the status alone would not say which of the two refused.)
     */
    private function assertRefusedByTheLimit(string $address, int $bytes): void
    {
        $this->withoutExceptionHandling();

        try {
            $this->postSaying($address, $bytes);
            $this->fail('A request of '.$bytes.' bytes to '.$address.' was let through.');
        } catch (PostTooLargeException $exception) {
            $this->assertSame(LimitRequestSize::MESSAGE, $exception->getMessage(), 'refused, but not by the 10 MB limit');
            $this->assertSame(413, $exception->getStatusCode());
        } finally {
            $this->withExceptionHandling();
        }
    }

    /** @return array<string, array{string}> */
    public static function ordinaryAddresses(): array
    {
        return [
            'the sign-in form' => ['/login'],
            'signing out' => ['/logout'],
            'the logo upload' => ['/settings/branding/logo'],
            'the export' => ['/settings/export'],
            'a backup' => ['/settings/backups'],
            'an address that does not exist' => ['/no-such-page'],
            'the health check' => ['/up'],
        ];
    }

    #[DataProvider('ordinaryAddresses')]
    public function test_more_than_ten_megabytes_is_refused_everywhere_else(string $address): void
    {
        auth()->logout();

        $this->assertRefusedByTheLimit($address, self::ELEVEN_MB);
        $this->assertRefusedByTheLimit($address, LimitRequestSize::BYTES + 1);
        $this->postSaying($address, self::ELEVEN_MB)->assertStatus(413);
    }

    public function test_the_refusal_is_the_plain_error_page(): void
    {
        auth()->logout();

        $response = $this->postSaying('/login', self::ELEVEN_MB, ['email' => 'pat@example.test', 'password' => 'whatever']);

        $response->assertStatus(413);
        $this->assertNotNull($response->headers->get('Content-Security-Policy'));
        $this->assertGuest();
    }

    public function test_ten_megabytes_or_less_is_let_through_to_the_page(): void
    {
        auth()->logout();

        // Let through by this limit. (PHP's own limit may still refuse the larger one: see assertRefusedByTheLimit().)
        $this->withoutExceptionHandling();

        try {
            $this->postSaying('/login', LimitRequestSize::BYTES, ['email' => 'pat@example.test', 'password' => 'whatever']);
        } catch (PostTooLargeException $exception) {
            $this->assertNotSame(LimitRequestSize::MESSAGE, $exception->getMessage(), 'exactly 10 MB was refused by the 10 MB limit');
        } catch (\Throwable) {
            // The page's own answer (no such account), which is what "let through" means.
        } finally {
            $this->withExceptionHandling();
        }

        $this->postSaying('/login', 2048, ['email' => 'pat@example.test', 'password' => 'whatever'])->assertRedirect();
    }

    public function test_the_updates_page_still_takes_a_large_package(): void
    {
        // Not refused by the 10 MB limit: the page answers for itself (someone who is not the owner gets
        // its own 403; where PHP's own limit is smaller, its own "too big for this server" message).
        $this->withoutExceptionHandling();

        try {
            $this->postSaying('/settings/updates', 300 * 1048576);
        } catch (PostTooLargeException $exception) {
            $this->assertNotSame(LimitRequestSize::MESSAGE, $exception->getMessage(), 'the updates page was held to 10 MB');
        } catch (\Throwable) {
            // Its own answer.
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertNotSame(413, $this->postSaying('/settings/updates', 300 * 1048576)->getStatusCode());
    }

    public function test_only_the_three_upload_addresses_take_a_large_request(): void
    {
        $this->assertSame(['install/restore', 'install/import', 'settings/updates'], LimitRequestSize::LARGE_UPLOADS);
        $this->assertSame(10 * 1048576, LimitRequestSize::BYTES);

        // And each of them is an address this app has, which takes a POST.
        foreach (LimitRequestSize::LARGE_UPLOADS as $path) {
            $found = false;

            foreach (app('router')->getRoutes() as $route) {
                $found = $found || ($route->uri() === $path && in_array('POST', $route->methods(), true));
            }

            $this->assertTrue($found, $path.' is not a POST address of this app');
        }
    }
}
