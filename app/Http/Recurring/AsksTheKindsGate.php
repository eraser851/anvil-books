<?php

namespace App\Http\Recurring;

use App\Models\Schedule;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whoever writes a schedule, or answers one of its dates, must be allowed to
 * write the document it fills in: a bill or an expense asks record-expenses, an
 * invoice manage-sales, a journal entry post-entries (ScheduleWords::GATES).
 * The kind is the address's own for a new schedule, and the schedule's
 * otherwise, so no route can name one gate for all four.
 */
final class AsksTheKindsGate
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $schedule = $request->route('schedule');
        $kind = $schedule instanceof Schedule ? $schedule->kind : $request->route('kind');
        abort_unless(is_string($kind) && isset(ScheduleWords::GATES[$kind]), 404);
        Gate::authorize(ScheduleWords::GATES[$kind]);

        return $next($request);
    }
}
