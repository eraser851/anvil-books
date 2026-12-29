<?php

namespace Tests\Support;

use App\Bills\BillVoids;
use App\Expenses\ExpenseVoids;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\YearClose;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\Schedules;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A seeded, deterministic generator of books with schedules, on the small
 * books of MakesSchedules: schedules of the four kinds, first dated now and
 * then on a month's last days, by weeks and by months, ending and not; and
 * random steps through the services only, over many days:
 *
 *  - dates made, with the amount as it is or typed over, each asked for twice;
 *    linked to an expense recorded by hand; and skipped;
 *  - what answered a date taken back: bills and expenses voided, or voided and
 *    copied; drafts discarded; invoices issued, voided, or voided and copied;
 *    entries posted, some with a date to reverse on, and reversed;
 *  - schedules changed (what they say, how often, their first date, their end)
 *    and retired, and new ones made;
 *  - windows that are too old, too early or on another attempt.
 *
 * Beside the books it keeps its own account of every date: which attempt came
 * last, and whether that answer stands. The dates themselves are worked out by
 * walking the calendar a day at a time, not by App\Recurring\ScheduleDates.
 * assertTheSchedulesHold() holds the books to that account: every row of the
 * answers is one the steps gave, once, and what is due is every date without an
 * answer that stands, once each, and nothing else.
 */
trait MakesRandomScheduleBooks
{
    use MakesSchedules;

    private int $scheduleSeed = 0;

    private Randomizer $scheduleRandom;

    private string $scheduleToday = '';

    private int $scheduleSerial = 0;

    /** @var array<int, array{kind: string, form: array<string, mixed>, version: int, retired: bool, answers: array<string, array{attempt: int, stands: bool, answer: string, type: string|null, id: int|null}>}> */
    private array $scheduleBooks = [];

    /** @var list<array{int, string, int, string, string|null, int|null}> every answer given: schedule, date, attempt, answer, what it names */
    private array $scheduleRows = [];

    /** @var array<string, int> what the steps did */
    protected array $scheduleTally = [];

    /** @var list<string> the last steps, for a failure's message */
    private array $scheduleLog = [];

    protected function startRandomScheduleBooks(int $seed): void
    {
        $this->scheduleSeed = $seed;
        $this->scheduleRandom = new Randomizer(new Mt19937($seed));
        [$this->scheduleSerial, $this->scheduleBooks, $this->scheduleRows, $this->scheduleTally, $this->scheduleLog] = [0, [], [], [], []];
        $this->startScheduleBooks();
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
        $this->goToDay('2027-05-20');

        foreach (Schedule::KINDS as $kind) {
            $this->newRandomSchedule($kind);
        }
    }

    /** One random step; returns what it did. */
    protected function randomScheduleStep(): string
    {
        if ($this->luck(45)) {
            $this->goToDay(Dates::addDays($this->scheduleToday, $this->pick([1, 1, 2, 3, 5, 8, 13, 28])));
        }

        $did = match ($this->pick(['make', 'make', 'make', 'make', 'link', 'link', 'skip', 'back', 'back', 'back', 'back', 'change', 'change', 'window', 'window', 'new', 'retire'])) {
            'make' => $this->makeADate(),
            'link' => $this->linkADate(),
            'skip' => $this->skipADate(),
            'back' => $this->workOnAnAnswer(),
            'change' => $this->changeASchedule(),
            'window' => $this->tryAnOldWindow(),
            'retire' => $this->retireASchedule(),
            'new' => $this->newRandomSchedule($this->pick(Schedule::KINDS)),
        };
        $this->scheduleTally[$did] = ($this->scheduleTally[$did] ?? 0) + 1;
        $this->scheduleLog = array_slice([...$this->scheduleLog, "{$this->scheduleToday}: {$did}"], -12);

        return $did;
    }

    /**
     * Close 2027: the drafts dated in it are posted, issued or discarded first,
     * as the close asks. The close itself changes no answer and nothing that is due.
     */
    protected function closeTheYearOfTheSchedules(): void
    {
        $this->goToDay(max($this->scheduleToday, '2028-01-03'));

        foreach ($this->standing() as [$id, $date]) {
            $answer = $this->scheduleBooks[$id]['answers'][$date];

            if (in_array($answer['type'], [ScheduleOccurrence::INVOICE_DRAFT, JournalDrafts::SOURCE_TYPE], true)) {
                $this->finishOrDiscard($id, $date);
            }
        }

        $due = $this->whatIsDue();
        $rows = DB::table('schedule_occurrences')->orderBy('id')->get()->toJson();
        app(YearClose::class)->close(2027);
        $this->assertSame($due, $this->whatIsDue(), $this->scheduleContext('a year close changes nothing that is due'));
        $this->assertSame($rows, DB::table('schedule_occurrences')->orderBy('id')->get()->toJson(), $this->scheduleContext('nor any answer'));
        $this->scheduleLog[] = "{$this->scheduleToday}: 2027 closed";
    }

    /** The books against the generator's own account of them. */
    protected function assertTheSchedulesHold(string $when): void
    {
        $context = $this->scheduleContext($when);
        $rows = ScheduleOccurrence::query()->orderBy('id')->get()->map(static fn (ScheduleOccurrence $row): array => [$row->schedule_id, Dates::plain((string) $row->due_date), $row->attempt, $row->answer, $row->document_type, $row->document_id])->all();
        $this->assertSame($this->scheduleRows, $rows, "each answer is one a step gave, once {$context}");
        $this->assertCount(count($rows), array_unique(array_map(static fn (array $row): string => "{$row[0]} {$row[1]} {$row[2]}", $rows)), "each date and attempt is answered at most once {$context}");

        $due = [];

        foreach ($this->scheduleBooks as $id => $schedule) {
            foreach ($schedule['retired'] ? [] : $this->datesOf($schedule['form'], $this->scheduleToday) as $date) {
                if (! ($schedule['answers'][$date]['stands'] ?? false)) {
                    $due[] = [$date, $id, ($schedule['answers'][$date]['attempt'] ?? 0) + 1];
                }
            }
        }

        sort($due);
        $this->assertSame($due, $this->whatIsDue(), "nothing due is lost or doubled {$context}");
    }

    protected function scheduleContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_RECURRING_SEEDS=%d; the last steps:\n  %s)", $what, $this->scheduleSeed, $this->scheduleSeed, implode("\n  ", $this->scheduleLog));
    }

    // ---- The steps -------------------------------------------------------------------------

    private function newRandomSchedule(string $kind): string
    {
        $form = $this->scheduleForm($kind, [
            'name' => 'Schedule '.(++$this->scheduleSerial),
            'first_date' => $this->luck(40) ? $this->pick(['2027-05-29', '2027-05-30', '2027-05-31']) : Dates::addDays('2027-05-01', $this->scheduleRandom->getInt(0, 300)),
        ] + $this->randomRule());

        if ($kind === Schedule::KIND_BILL || $kind === Schedule::KIND_EXPENSE) {
            // Each its own amount, so that an expense fits one schedule only. Now and then it is asked for each time.
            $form['lines'][0]['amount_minor'] = $this->luck(20) ? null : 10000 + 7 * $this->scheduleSerial;
        }

        $schedule = app(Schedules::class)->create($kind, $form);
        $this->scheduleBooks[$schedule->id] = ['kind' => $kind, 'form' => $form, 'version' => 1, 'retired' => false, 'answers' => []];

        return "new {$kind}";
    }

    private function makeADate(): string
    {
        [$id, $date, $attempt] = $this->dueDate() ?? [null, null, null];

        if ($id === null) {
            return 'nothing due';
        }

        $schedule = $this->scheduleBooks[$id];
        $typed = match (true) {
            ! in_array($schedule['kind'], [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true) => [],
            $schedule['form']['lines'][0]['amount_minor'] === null || $this->luck(20) => [$schedule['kind'] === Schedule::KIND_BILL ? 'total_minor' : 'amount_minor' => $this->scheduleRandom->getInt(100, 9999)],
            default => [],
        };
        $made = app(DueDates::class)->make($id, $date, $attempt, $typed);
        $this->assertTrue($made->document->wasRecentlyCreated, $this->scheduleContext('a date due is made'));
        $this->gave($id, $date, $attempt, ScheduleOccurrence::MADE, $made->occurrence->document_type, $made->document->id);
        $on = match (true) {
            $made->document instanceof VendorBill => $made->document->bill_date,
            $made->document instanceof Expense => $made->document->expense_date,
            $made->document instanceof InvoiceDraft => $made->document->issue_date,
            default => $made->document->entry_date,
        };
        $this->assertSame(max($date, (string) app(Lock::class)->firstOpenDate()), Dates::plain((string) $on), $this->scheduleContext('dated the due date, or the first open one'));

        $this->writesNothing(function () use ($id, $date, $attempt, $typed, $made): void {
            $this->assertSame($made->document->id, app(DueDates::class)->make($id, $date, $attempt, $typed)->document->id);
        }, 'the same form again');

        return "made {$schedule['kind']}".($attempt > 1 ? ' again' : '');
    }

    private function linkADate(): string
    {
        $open = (string) app(Lock::class)->firstOpenDate();
        $fits = array_values(array_filter($this->whatIsDue(), fn (array $due): bool => in_array($this->scheduleBooks[$due[1]]['kind'], [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true)
            && $this->scheduleBooks[$due[1]]['form']['lines'][0]['amount_minor'] !== null && Dates::addDays($due[0], 7) >= $open));

        if ($fits === []) {
            return $this->makeADate();
        }

        [$date, $id, $attempt] = $this->pick($fits);
        $form = $this->scheduleBooks[$id]['form'];
        $on = min($this->scheduleToday, max($open, Dates::addDays($date, $this->scheduleRandom->getInt(-7, 7))));
        $expense = $this->recordExpense([
            'expense_date' => $on, 'contact_id' => $form['contact_id'], 'account_id' => $this->accountId('2010'), 'amount_minor' => $form['lines'][0]['amount_minor'], 'method' => 'card', 'reference' => null, 'memo' => null, 'lines' => $form['lines'],
        ], "by hand {$date} {$id} {$attempt}");
        $line = array_values(array_filter(app(DueList::class)->on($this->scheduleToday), static fn (DueLine $line): bool => [$line->schedule->id, $line->dueDate] === [$id, $date]))[0];
        $this->assertContains($expense->id, array_column($line->mayBe, 'id'), $this->scheduleContext('an expense that fits is offered'));

        $row = app(DueDates::class)->link($id, $date, $attempt, $expense);
        $this->gave($id, $date, $attempt, ScheduleOccurrence::LINKED, Expense::DOCUMENT_TYPE, $expense->id);
        $this->writesNothing(fn () => $this->assertSame($row->id, app(DueDates::class)->link($id, $date, $attempt, $expense)->id), 'the same link again');

        if (($other = $this->dueDate()) !== null) {
            $this->isRefused(fn () => app(DueDates::class)->link($other[0], $other[1], $other[2], $expense), null, 'one expense for two dates');
        }

        return 'linked';
    }

    private function skipADate(): string
    {
        [$id, $date, $attempt] = $this->dueDate() ?? [null, null, null];

        if ($id === null) {
            return 'nothing due';
        }

        $row = app(DueDates::class)->skip($id, $date, $attempt, $this->luck(50) ? 'Not this time' : null);
        $this->gave($id, $date, $attempt, ScheduleOccurrence::SKIPPED, null, null);
        $this->writesNothing(fn () => $this->assertSame($row->id, app(DueDates::class)->skip($id, $date, $attempt)->id), 'the same skip again');

        return 'skipped';
    }

    /** What answers a date goes on, as any document does: it is finished, or taken back. */
    private function workOnAnAnswer(): string
    {
        $on = array_values(array_filter($this->standing(), fn (array $of): bool => $this->scheduleBooks[$of[0]]['answers'][$of[1]]['type'] !== null));

        if ($on === []) {
            return $this->makeADate();
        }

        [$id, $date] = $this->pick($on);
        $answer = $this->scheduleBooks[$id]['answers'][$date];
        $copy = $this->luck(40);

        switch ($answer['type']) {
            case VendorBill::DOCUMENT_TYPE:
                $bill = VendorBill::query()->findOrFail($answer['id']);
                $this->voidBill($bill, $this->scheduleToday, key: "void bill {$bill->id}");
                $this->fell($id, $date);

                return $copy ? $this->copied($id, $date, $this->recordBill($this->asCopied(app(BillVoids::class)->copyForm($bill), 'bill_date', 'total_minor'), "copy of bill {$bill->id}")->id) : 'bill voided';
            case Expense::DOCUMENT_TYPE:
                $expense = Expense::query()->findOrFail($answer['id']);
                $this->voidOf($expense, $this->scheduleToday, key: "void expense {$expense->id}");
                $this->fell($id, $date);

                return $copy ? $this->copied($id, $date, $this->recordExpense($this->asCopied(app(ExpenseVoids::class)->copyForm($expense), 'expense_date', 'amount_minor'), "copy of expense {$expense->id}")->id) : 'expense voided';
            case ScheduleOccurrence::INVOICE_DRAFT:
                $invoice = InvoiceDraft::query()->findOrFail($answer['id'])->issued_invoice_id;

                if ($invoice === null) {
                    return $this->finishOrDiscard($id, $date);
                }

                if ($copy) {
                    $draft = app(DocumentVoids::class)->voidAndCopy($invoice, $this->scheduleToday, 'Wrong lines', md5("void and copy {$invoice}"))->draft->id;
                    $this->fell($id, $date);

                    return $this->copied($id, $date, $draft);
                }

                app(DocumentVoids::class)->voidInvoice($invoice, $this->scheduleToday, 'Not wanted', md5("void invoice {$invoice}"));
                $this->fell($id, $date);

                return 'invoice voided';
            default:
                $entry = JournalDraft::query()->findOrFail($answer['id'])->posted_entry_id;

                if ($entry === null) {
                    return $this->finishOrDiscard($id, $date);
                }

                if (LedgerEntry::query()->where('reverses_entry_id', $entry)->exists()) {
                    return 'reversed already';
                }

                // The date stays answered: an entry is corrected by another, and not made again.
                app(Reversal::class)->reverse($entry, $this->scheduleToday, 'Wrong');

                return 'entry reversed';
        }
    }

    private function finishOrDiscard(int $id, string $date): string
    {
        $answer = $this->scheduleBooks[$id]['answers'][$date];
        $discard = $this->luck(50);

        if ($answer['type'] === ScheduleOccurrence::INVOICE_DRAFT) {
            if (InvoiceDraft::query()->findOrFail($answer['id'])->isIssued()) {
                return 'issued already';
            }

            $discard ? app(InvoiceDrafts::class)->discard($answer['id']) : app(Invoices::class)->issue($answer['id']);
        } else {
            $draft = JournalDraft::query()->findOrFail($answer['id']);

            if ($draft->isPosted()) {
                return 'posted already';
            }

            if (! $discard && $this->luck(50)) {
                $on = Dates::plain((string) $draft->entry_date);
                $lines = $draft->lines()->get()->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all();
                $draft = app(JournalDrafts::class)->update($draft, $draft->version, $on, 'To be reversed', $lines, Dates::addDays($on, $this->scheduleRandom->getInt(1, 40)));
            }

            $discard ? app(JournalDrafts::class)->discard($draft) : app(JournalDrafts::class)->post($draft, $draft->version);
        }

        if ($discard) {
            $this->fell($id, $date);
        }

        return ($answer['type'] === ScheduleOccurrence::INVOICE_DRAFT ? 'invoice draft ' : 'journal draft ').($discard ? 'discarded' : 'finished');
    }

    private function changeASchedule(): string
    {
        $id = $this->aSchedule();

        if ($id === null) {
            return $this->newRandomSchedule($this->pick(Schedule::KINDS));
        }

        $schedule = $this->scheduleBooks[$id];
        $form = $schedule['form'];
        $what = $this->pick(['what it says', 'its rule', 'its first date', 'its end']);
        $form = match ($what) {
            'what it says' => ['memo' => 'Changed '.(++$this->scheduleSerial)] + $form,
            'its rule' => $this->randomRule() + $form,
            'its first date' => ['first_date' => Dates::addDays($form['first_date'], $this->pick([-7, -1, 1, 7, 31, 90])), 'last_date' => null] + $form,
            'its end' => ['last_date' => null, 'times' => $this->scheduleRandom->getInt(1, 12)] + $form,
        };

        if ($form['first_date'] < '2027-05-01') {
            return 'nothing changed';
        }

        // Every date answered must stay a date of it, or lie before its first. A long run answers dates later than 2030.
        $dates = $this->datesOf(['last_date' => null, 'times' => null] + $form, max(['2030-12-31', ...array_keys($schedule['answers'])]));
        $left = array_filter(array_keys(array_filter($schedule['answers'], static fn (array $answer): bool => $answer['stands'])), static fn (string $date): bool => $date >= $form['first_date'] && ! in_array($date, $dates, true));
        $change = static fn (): Schedule => app(Schedules::class)->change($id, $schedule['version'], $form);

        if ($left !== []) {
            $this->isRefused($change, Reasons::ANSWERED_DATE_LEFT_OUT, 'a change that leaves an answered date out');

            return 'change refused';
        }

        $version = $change()->version;
        $this->scheduleBooks[$id]['form'] = $form;
        $this->scheduleBooks[$id]['version'] = $version;

        if ($version !== $schedule['version']) {
            $this->isRefused(static fn () => app(Schedules::class)->change($id, $schedule['version'], ['memo' => 'Late'] + $form), Reasons::SCHEDULE_CHANGED_ELSEWHERE, 'a change from an old page');
        }

        return "changed {$what}";
    }

    private function retireASchedule(): string
    {
        $id = $this->aSchedule();

        // Some are left to go on with.
        if ($id === null || count(array_filter($this->scheduleBooks, static fn (array $schedule): bool => ! $schedule['retired'])) < 5) {
            return $this->newRandomSchedule($this->pick(Schedule::KINDS));
        }

        $this->scheduleBooks[$id]['version'] = app(Schedules::class)->retire($id, $this->scheduleBooks[$id]['version'])->version;
        $this->scheduleBooks[$id]['retired'] = true;
        $this->writesNothing(static fn () => app(Schedules::class)->retire($id, 1), 'retired again');

        return 'retired';
    }

    private function tryAnOldWindow(): string
    {
        $standing = $this->standing();
        $due = $this->dueDate();
        $dates = app(DueDates::class);

        if ($standing !== [] && $this->luck(60)) {
            [$id, $date] = $this->pick($standing);
            $attempt = $this->scheduleBooks[$id]['answers'][$date]['attempt'];
            $this->isRefused(static fn () => $dates->make($id, $date, $attempt + 1), null, 'the next attempt of a date that is answered');
            $this->isRefused(static fn () => $dates->skip($id, $date, $attempt + 1), null, 'a skip of a date that is answered');

            return 'refused answered';
        }

        if ($due === null) {
            return 'nothing due';
        }

        [$id, $date, $attempt] = $due;
        $this->isRefused(static fn () => $dates->skip($id, $date, $attempt + 1), Reasons::ATTEMPT_IS_OVER, 'an attempt not come to yet');
        $next = array_values(array_filter($this->datesOf($this->scheduleBooks[$id]['form'], Dates::addDays($this->scheduleToday, 400)), fn (string $of): bool => $of > $this->scheduleToday))[0] ?? null;

        if ($next !== null) {
            $this->isRefused(static fn () => $dates->make($id, $next, 1), Reasons::DATE_NOT_DUE_YET, 'a date still to come');
        }

        if ($attempt > 1) {
            // The window of the attempt before gets what it made, void as it is, or is refused. It makes nothing.
            $this->writesNothing(function () use ($dates, $id, $date, $attempt): void {
                try {
                    $made = $dates->make($id, $date, $attempt - 1);
                    $this->assertFalse($made->document->wasRecentlyCreated);
                } catch (Refused) {
                    // An answer too.
                }
            }, 'the window of the attempt before');
        }

        return 'refused old window';
    }

    // ---- The generator's own account --------------------------------------------------------

    private function gave(int $id, string $date, int $attempt, string $answer, ?string $type, ?int $document): void
    {
        $this->scheduleRows[] = [$id, $date, $attempt, $answer, $type, $document];
        $this->scheduleBooks[$id]['answers'][$date] = ['attempt' => $attempt, 'stands' => true, 'answer' => $answer, 'type' => $type, 'id' => $document];
    }

    private function fell(int $id, string $date): void
    {
        $this->scheduleBooks[$id]['answers'][$date]['stands'] = false;
    }

    /** The copy of what was voided is the date's next answer, unless the changed schedule no longer has the date. */
    private function copied(int $id, string $date, int $document): string
    {
        ['form' => $form, 'answers' => $answers] = $this->scheduleBooks[$id];

        if ($date >= $form['first_date'] && ! in_array($date, $this->datesOf(['last_date' => null, 'times' => null] + $form, $date), true)) {
            return 'copied, for no date';
        }

        $this->gave($id, $date, $answers[$date]['attempt'] + 1, $answers[$date]['answer'], $answers[$date]['type'], $document);

        return 'voided and copied';
    }

    /** @param array<string, mixed> $form @return array<string, mixed> the copy's form, in open books, now and then with another amount */
    private function asCopied(array $form, string $date, string $amount): array
    {
        $form[$date] = max((string) $form[$date], (string) app(Lock::class)->firstOpenDate());

        if (array_key_exists('due_date', $form)) {
            $form['due_date'] = null;
        }

        if ($this->luck(50)) {
            $form[$amount] = $form['lines'][0]['amount_minor'] = $this->scheduleRandom->getInt(100, 9999);
        }

        return $form;
    }

    /**
     * The dates of a rule up to a day, found by walking the calendar.
     *
     * @param  array<string, mixed>  $form
     * @return list<string>
     */
    private function datesOf(array $form, string $through): array
    {
        $first = new DateTimeImmutable($form['first_date']);
        [$firstMonth, $firstDay] = [12 * (int) $first->format('Y') + (int) $first->format('n'), (int) $first->format('j')];
        $dates = [];

        for ([$day, $passed] = [$first, 0]; ($on = $day->format('Y-m-d')) <= $through && ($form['last_date'] === null || $on <= $form['last_date']) && ($form['times'] === null || count($dates) < $form['times']); [$day, $passed] = [$day->modify('+1 day'), $passed + 1]) {
            $months = 12 * (int) $day->format('Y') + (int) $day->format('n') - $firstMonth;

            if ($form['unit'] === 'week' ? $passed % (7 * $form['every']) === 0 : $months % $form['every'] === 0 && (int) $day->format('j') === min($firstDay, (int) $day->format('t'))) {
                $dates[] = $on;
            }
        }

        return $dates;
    }

    /** @return array{every: int, unit: string, last_date: string|null, times: int|null} */
    private function randomRule(): array
    {
        return ['every' => $this->pick([1, 1, 1, 2, 3]), 'unit' => $this->pick(['month', 'month', 'week']), 'last_date' => null, 'times' => $this->luck(25) ? $this->scheduleRandom->getInt(2, 20) : null];
    }

    /** @return list<array{string, int, int}> what the due list says: date, schedule, attempt */
    private function whatIsDue(): array
    {
        return array_map(static fn (DueLine $line): array => [$line->dueDate, $line->schedule->id, $line->attempt], app(DueList::class)->on($this->scheduleToday));
    }

    /** @return array{int, string, int}|null one date that is due: schedule, date, attempt */
    private function dueDate(): ?array
    {
        $due = $this->whatIsDue();

        if ($due === []) {
            return null;
        }

        [$date, $id, $attempt] = $this->pick($due);

        return [$id, $date, $attempt];
    }

    /** @return list<array{int, string}> every date with an answer that stands */
    private function standing(): array
    {
        $standing = [];

        foreach ($this->scheduleBooks as $id => $schedule) {
            foreach ($schedule['answers'] as $date => $answer) {
                if ($answer['stands']) {
                    $standing[] = [$id, $date];
                }
            }
        }

        return $standing;
    }

    /** A schedule that is not retired. */
    private function aSchedule(): ?int
    {
        $ids = array_keys(array_filter($this->scheduleBooks, static fn (array $schedule): bool => ! $schedule['retired']));

        return $ids === [] ? null : $this->pick($ids);
    }

    private function writesNothing(Closure $does, string $what): void
    {
        $before = $this->rowsWritten();
        $does();
        $this->assertSame($before, $this->rowsWritten(), $this->scheduleContext("{$what} writes nothing"));
    }

    private function isRefused(Closure $does, ?string $reason, string $what): void
    {
        $this->writesNothing(function () use ($does, $reason, $what): void {
            try {
                $does();
            } catch (Refused $refused) {
                $this->assertContains($reason ?? $refused->reasons()[0], $refused->reasons(), $this->scheduleContext("{$what} is refused for its reason"));

                return;
            }

            $this->fail($this->scheduleContext("{$what} must be refused"));
        }, $what);
    }

    private function goToDay(string $day): void
    {
        $this->scheduleToday = $day;
        $this->travelTo("{$day} 12:00:00");
    }

    /**
     * @template T
     *
     * @param  list<T>  $of
     * @return T
     */
    private function pick(array $of): mixed
    {
        return $of[$this->scheduleRandom->getInt(0, count($of) - 1)];
    }

    private function luck(int $percent): bool
    {
        return $this->scheduleRandom->getInt(1, 100) <= $percent;
    }
}
