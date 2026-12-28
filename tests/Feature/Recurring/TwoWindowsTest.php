<?php

namespace Tests\Feature\Recurring;

use App\Journal\JournalDrafts;
use App\Models\Expense;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueDates;
use App\Recurring\SchedulesCheck;
use Closure;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * Every date answered once, however many windows try: two windows are opened
 * on one date, both before either is sent, and then both are sent, the second
 * one twice. The first is the answer; the second is told so and writes
 * nothing. On every engine; DueDatesTwoProcessTest has the same pairs sent at
 * one moment by two processes, which needs a server.
 */
class TwoWindowsTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    private Expense $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
        $this->expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-04', 'amount_minor' => 12000, 'account_id' => $this->accountId('2010')], [['6060', 12000]]), 'the bank showed it');
    }

    /** Open a window as far as its last button, which is what is returned. @return Closure(): TestResponse<Response> */
    private function window(string $what, Schedule $schedule): Closure
    {
        $url = match ($what) {
            'make' => $this->at('recurring.make', $schedule),
            'skip' => $this->at('recurring.skip', $schedule),
            'link' => $this->at('recurring.link', $schedule, '2027-05-05', 1, $this->expense),
            'retire' => route('recurring.schedules.retire', $schedule),
            'change' => route('recurring.schedules.edit', $schedule),
        };
        $form = $this->openForm($url);

        if ($what === 'make') {
            $question = $this->askThe($url, $form);

            return fn (): TestResponse => $this->answerThe($url, $question);
        }

        if ($what === 'change') {
            $form['amount'] = $form['lines'][1]['amount'] = '125.00';
            $form = ['action' => 'save'] + $form;
        }

        return fn (): TestResponse => $this->post($url, $form);
    }

    /** @return array<string, array{string, string, int, string}> the first window, the second, how the second is answered, and what stands */
    public static function pairs(): array
    {
        return [
            'make and make' => ['make', 'make', 302, 'made'],
            'make and skip' => ['make', 'skip', 409, 'made'],
            'make and link' => ['make', 'link', 409, 'made'],
            'skip and make' => ['skip', 'make', 409, 'skipped'],
            'skip and link' => ['skip', 'link', 409, 'skipped'],
            'link and make' => ['link', 'make', 409, 'linked'],
            'link and skip' => ['link', 'skip', 409, 'linked'],
        ];
    }

    #[DataProvider('pairs')]
    public function test_the_first_of_two_windows_is_the_answer(string $first, string $second, int $status, string $answer): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        [$one, $two] = [$this->window($first, $schedule), $this->window($second, $schedule)];

        $one()->assertRedirect();
        $this->assertWritesNothing(function () use ($two, $status): void {
            $two()->assertStatus($status);
            $two()->assertStatus($status);
        });
        $this->assertSame([$answer], ScheduleOccurrence::query()->pluck('answer')->all());
        $this->assertSame($answer === 'made' ? 2 : 1, Expense::query()->count());
        $this->assertSame([], $this->due());
        $this->assertAllChecksPass();
    }

    public function test_one_expense_answers_one_date_of_two_schedules(): void
    {
        [$hosting, $other] = [$this->makeSchedule(Schedule::KIND_EXPENSE), $this->makeSchedule(Schedule::KIND_EXPENSE, ['name' => 'Hosting too'])];
        [$one, $two] = [$this->window('link', $hosting), $this->window('link', $other)];

        $one()->assertRedirect();
        $this->assertWritesNothing(fn () => $two()->assertStatus(409));
        $this->assertSame([['Hosting too', '2027-05-05', 1]], $this->due(), 'the other date is still due');
        $this->assertAllChecksPass();
    }

    public function test_a_date_whose_schedule_is_retired_meanwhile_is_not_made(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        [$one, $two] = [$this->window('retire', $schedule), $this->window('make', $schedule)];

        $one()->assertRedirect();
        $this->assertWritesNothing(fn () => $two()->assertStatus(409));
        $this->assertSame(0, ScheduleOccurrence::query()->count());
        $this->assertAllChecksPass();
    }

    public function test_a_date_whose_schedule_is_changed_meanwhile_is_made_once_as_the_form_shows_it(): void
    {
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        [$one, $two] = [$this->window('change', $schedule), $this->window('make', $schedule)];

        $one()->assertRedirect();
        $this->assertSame(2, $schedule->refresh()->version);
        $two()->assertRedirect();
        $this->assertWritesNothing(fn () => $two()->assertRedirect());
        $this->assertSame(12000, Expense::query()->latest('id')->firstOrFail()->amount_minor, 'what the person saw is what is recorded');
        $this->assertSame(1, ScheduleOccurrence::query()->count());
        $this->assertAllChecksPass();
    }

    public function test_a_schedules_draft_is_posted_once_with_its_reversal_and_only_as_it_was_shown(): void
    {
        $draft = app(DueDates::class)->make($this->makeSchedule(Schedule::KIND_JOURNAL), '2027-05-05', 1)->document;
        $this->assertInstanceOf(JournalDraft::class, $draft);
        $lines = $draft->lines()->get()->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all();
        $save = fn (int $version, string $reverseOn) => app(JournalDrafts::class)->update($draft, $version, '2027-05-05', 'Insurance used', $lines, $reverseOn);
        $save(1, '2027-06-01');
        $old = $this->formFields($this->page(route('journal.confirm', $draft)));
        $save(2, '2027-07-01');
        $entries = LedgerEntry::query()->count();

        // The window that shows June: the draft says July by now.
        $this->assertWritesNothing(fn () => $this->post(route('journal.post', $draft), $old)->assertStatus(409));

        // Two windows that show July.
        $now = $this->formFields($this->page(route('journal.confirm', $draft)));
        $this->post(route('journal.post', $draft), $now)->assertRedirect();
        $this->assertWritesNothing(fn () => $this->post(route('journal.post', $draft), $now)->assertRedirect());
        $this->assertWritesNothing(fn () => $this->post(route('journal.post', $draft), $old)->assertRedirect());
        $this->assertSame($entries + 2, LedgerEntry::query()->count());
        $this->assertSame([], $this->due());
        $this->assertAllChecksPass();
    }

    /** @return array<string, array{string, string, string}> */
    public static function drafts(): array
    {
        return ['an invoice' => [Schedule::KIND_INVOICE, 'sales.drafts.update'], 'an entry' => [Schedule::KIND_JOURNAL, 'journal.update']];
    }

    #[DataProvider('drafts')]
    public function test_a_date_whose_draft_is_discarded_is_made_again_once_and_an_old_window_makes_nothing(string $kind, string $discard): void
    {
        $schedule = $this->makeSchedule($kind);
        [$first, $again] = [$this->at('recurring.make.store', $schedule), $this->at('recurring.make.store', $schedule, '2027-05-05', 2)];
        $this->post($first)->assertRedirect();
        $this->assertWritesNothing(fn () => $this->post($again)->assertStatus(409));

        $this->post(route($discard, ScheduleOccurrence::query()->sole()->document_id), ['action' => 'discard'])->assertRedirect();
        $this->assertSame([[$schedule->name, '2027-05-05', 2]], $this->due());
        $this->assertWritesNothing(fn () => $this->post($first)->assertStatus(409));
        $this->post($again)->assertRedirect();
        $this->assertWritesNothing(fn () => $this->post($again)->assertRedirect());
        $this->assertWritesNothing(fn () => $this->post($first)->assertStatus(409));
        $this->assertSame([1, 2], ScheduleOccurrence::query()->orderBy('attempt')->pluck('attempt')->all());
        $this->assertSame([], $this->due());
        $this->assertAllChecksPass();
    }

    private function assertAllChecksPass(): void
    {
        $this->assertSame([], app(SchedulesCheck::class)->run());
        $this->assertTheBooksCheck();
    }
}
