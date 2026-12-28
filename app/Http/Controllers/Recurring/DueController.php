<?php

namespace App\Http\Controllers\Recurring;

use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Recurring\DuePage;
use App\Http\Recurring\ScheduleWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Expense;
use App\Models\Schedule;
use App\Recurring\DueDates;
use App\Recurring\ExpensesThatFit;
use App\Recurring\ScheduleForms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What is due, and the two answers that make nothing (mockups/books-0.12): a
 * skip, and "This is the one", an expense recorded already. Each asks one
 * question first, for both are final. Making it is MakeController's.
 */
class DueController extends Controller
{
    public function __construct(
        private readonly DuePage $page,
        private readonly DueDates $dates,
        private readonly ScheduleForms $forms,
        private readonly ExpensesThatFit $fit,
    ) {}

    public function index(): Response
    {
        return $this->page->show();
    }

    public function skipForm(Schedule $schedule, string $date, string $attempt): Response
    {
        $asked = $this->dates->preview($schedule, $date, (int) $attempt);

        return $asked['form'] === []
            ? $this->page->refused('Nothing was skipped.', $asked['refusals'], $schedule, $date, (int) $attempt)
            : $this->askSkip($schedule, $date, (int) $attempt, '', new Problems);
    }

    public function skip(Request $request, Schedule $schedule, string $date, string $attempt): Response|RedirectResponse
    {
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';

        try {
            $answer = $this->dates->skip($schedule, $date, (int) $attempt, $reason === '' ? null : $reason);
        } catch (Refused $refused) {
            if (in_array(Reasons::TOO_LONG, $refused->reasons(), true) && ! DuePage::isOfTheDate($refused->refusals())) {
                $problems = new Problems;
                Settling::refused($refused->refusals(), $problems, [Reasons::TOO_LONG => 'sk-reason']);

                return $this->askSkip($schedule, $date, (int) $attempt, $reason, $problems);
            }

            return $this->page->refused('Nothing was skipped.', $refused->refusals(), $schedule, $date, (int) $attempt);
        }

        $done = "{$schedule->name} for ".Dates::words($date);

        return redirect()->route('recurring')->with('due', $answer->wasRecentlyCreated
            ? ['again' => false, 'words' => "{$done} is skipped."]
            : ['again' => true, 'words' => "{$done} was skipped already. Nothing new was recorded."]);
    }

    public function linkForm(Schedule $schedule, string $date, string $attempt, Expense $expense): Response
    {
        $asked = $this->dates->preview($schedule, $date, (int) $attempt);
        $refusals = $asked['form'] === [] ? $asked['refusals'] : $this->fit->refusals($schedule, $this->forms->amount($schedule), $date, $expense);

        if ($refusals !== []) {
            return $this->page->refused('Nothing was linked.', $refusals, $schedule, $date, (int) $attempt);
        }

        return response()->view('recurring.link', ['schedule' => $schedule, 'date' => $date, 'attempt' => (int) $attempt, 'expense' => $expense, 'amount' => $this->forms->amount($schedule)]);
    }

    public function link(Schedule $schedule, string $date, string $attempt, Expense $expense): Response|RedirectResponse
    {
        try {
            $answer = $this->dates->link($schedule, $date, (int) $attempt, $expense);
        } catch (Refused $refused) {
            return $this->page->refused('Nothing was linked.', $refused->refusals(), $schedule, $date, (int) $attempt);
        }

        $done = "{$schedule->name} for ".Dates::words($date);

        return redirect()->route('recurring')->with('due', $answer->wasRecentlyCreated
            ? ['again' => false, 'words' => "{$done} is answered by {$expense->label()}."]
            : ['again' => true, 'words' => "{$done} was answered by {$expense->label()} already. Nothing new was recorded."]);
    }

    private function askSkip(Schedule $schedule, string $date, int $attempt, string $reason, Problems $problems): Response
    {
        $amount = $this->forms->amount($schedule);
        $title = "Skip {$schedule->name} for ".Dates::words($date).'?';

        return response()->view('recurring.question', [
            'eyebrow' => 'Recurring',
            'title' => $title,
            'facts' => array_values(array_filter([
                ['Schedule', $schedule->name, null, route('recurring.schedules.show', $schedule)],
                ['What', ScheduleWords::KINDS[$schedule->kind], null, null],
                $schedule->contact === null ? null : [ScheduleWords::who($schedule->kind), $schedule->contact->name, null, null],
                ['Date due', Dates::words($date), $date, null],
                ['Amount', $amount === null ? 'Asked for each time' : Settling::words($amount), null, null],
            ])),
            'points' => [
                'Nothing posts, and the schedule goes on: its next date comes as usual.',
                match ($schedule->kind) {
                    Schedule::KIND_BILL => 'If the bill turns up after all, record it as a bill in the usual way.',
                    Schedule::KIND_EXPENSE => 'If the cost turns up after all, record it as an expense in the usual way.',
                    Schedule::KIND_INVOICE => 'If it is to be billed after all, write a new invoice in the usual way.',
                    default => 'If it is wanted after all, write a new journal entry in the usual way.',
                },
                'A skip is final. It can\'t be taken back, and this date is never offered again.',
            ],
            'action' => route('recurring.skip.store', [$schedule, $date, $attempt]),
            'hidden' => [],
            'reason' => $reason,
            'button' => 'Skip',
            'back' => ['Back to what is due', route('recurring')],
            'problems' => $problems,
            'refused' => 'Nothing was skipped.',
        ], $problems->any() ? 422 : 200);
    }
}
