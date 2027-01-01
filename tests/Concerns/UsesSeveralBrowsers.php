<?php

namespace Tests\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\TestResponse;

/**
 * For tests with more than one browser at the same time, each with cookies of its own
 * and its session kept where the application keeps it (files or the database), as real
 * browsers have. Every request starts as a new process would: nobody is signed in and no
 * session is open until the cookies say so.
 *
 * Say first where sessions are kept: sessionsAreKeptIn('database') or ('file').
 */
trait UsesSeveralBrowsers
{
    /** @var array<string, array<string, string>> each browser's cookies, by the browser's name */
    private array $jars = [];

    /** @return array<string, array{string}> */
    public static function sessionDrivers(): array
    {
        return ['sessions in the database' => ['database'], 'sessions in files' => ['file']];
    }

    protected function sessionsAreKeptIn(string $driver): void
    {
        $files = $this->dataDirectory().DIRECTORY_SEPARATOR.'sessions';
        @mkdir($files);
        config(['session.driver' => $driver, 'session.files' => $files]);

        // A session's file has the time it was really written, so the clock is held at the real time.
        if ($driver === 'file') {
            Carbon::setTestNow(Carbon::createFromTimestamp(time()));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $server
     */
    protected function browser(string $name, string $method, string $address, array $data = [], array $server = []): TestResponse
    {
        app('session')->forgetDrivers();
        Auth::forgetGuards();
        app('cookie')->flushQueuedCookies();

        foreach (['session.store', 'redirect', 'auth.driver'] as $held) {
            app()->forgetInstance($held);
        }

        Facade::clearResolvedInstances();

        $this->defaultCookies = $this->jars[$name] ?? [];
        $response = $this->call($method, $address, $data, $this->prepareCookiesForRequest(), [], $server);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->jars[$name][$cookie->getName()]);
            } elseif (($value = $response->getCookie($cookie->getName())?->getValue()) !== null) {
                $this->jars[$name][$cookie->getName()] = $value;
            }
        }

        // The next address a test makes is the application's own again, whatever name this request asked for.
        app('url')->setRequest(Request::create((string) config('app.url')));

        return $response;
    }

    /** What a browser's session is called, as the server knows it. */
    protected function sessionOf(string $name): ?string
    {
        return $this->jars[$name][config('session.cookie')] ?? null;
    }

    protected function signInWith(string $name, string $email, string $password): TestResponse
    {
        return $this->browser($name, 'POST', route('login.store'), ['email' => $email, 'password' => $password]);
    }
}
