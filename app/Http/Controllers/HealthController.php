<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The health check at /up. It replaces the framework's own page, which loads
 * a font and a script from other sites and so cannot work under the strict
 * Content Security Policy.
 *
 * It answers with the plain text "OK". Anything that listens for the
 * DiagnosingHealth event can make it fail by throwing.
 */
class HealthController extends Controller
{
    public function __invoke(): Response
    {
        try {
            Event::dispatch(new DiagnosingHealth);
        } catch (Throwable $e) {
            if (app()->hasDebugModeEnabled()) {
                throw $e;
            }

            report($e);

            return $this->plain('Unavailable', 500);
        }

        return $this->plain('OK', 200);
    }

    private function plain(string $body, int $status): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
