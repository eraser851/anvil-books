<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Journal\JournalDrafts;
use App\Ledger\Chart;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\FiscalYear;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\TrialBalance;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\JournalDraft;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Opening\OpeningEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * A seeded, deterministic generator of ledgers (the framework plan's order
 * step 12, "a generated stress set"): from one seed it makes a random chart
 * (the roles the engine needs and a random number of other accounts of every
 * type), contacts, a fiscal year starting in a random month, an opening entry
 * on a random start date, and then random steps through the services only:
 * entries posted straight or through drafts, the same source posted again,
 * reversals and their retries, entries posted together with their reversal on a
 * later date ("Reverse on"), closes, year closes and reopens, accounts
 * added, retired and restored, a role moved, contacts added, drafts made,
 * changed and discarded; mixed with attempts that must be refused.
 *
 * Every step checks its own outcome: what must post posts exactly what was
 * asked and takes the next number; what must be refused is refused for the
 * reason it must be, and writes nothing at all (no entry, line, number, lock
 * change, history line, draft, account or contact); a repeat returns what the
 * first did and writes nothing. Steps whose outcome depends on more than the
 * generator models (retiring an account, an opening entry's correction) may go
 * either way, and a refusal still writes nothing.
 *
 * The same seed gives the same steps on every engine and every run. The clock
 * moves forward a second each step (and days at a time between steps), so no
 * two changes share a moment and the ledger check can order them.
 */
trait MakesRandomLedgers
{
    private Randomizer $stressRandom;

    private int $stressSeed = 0;

    private string $stressToday = '';

    private int $stressSecond = 0;

    private int $stressNextSource = 1;

    /** @var list<array{0: Source, 1: int}> the sources posted straight, and the entry each gave */
    private array $stressSources = [];

    /** @var array<int, array{date: string, memo: string}> entry id => how it was reversed, for a retry */
    private array $stressReversals = [];

    /** @var array<string, int> what each step did, by outcome, for the test's own sanity checks */
    protected array $stressTally = [];

    /** @var list<string> the last steps, for a failure's message */
    protected array $stressLog = [];

    /** The seed, the books' start, and the fiscal year's first month; then the chart, contacts and opening entry. */
    protected function startRandomBooks(int $seed): void
    {
        $this->stressSeed = $seed;
        $this->stressRandom = new Randomizer(new Mt19937($seed));
        $this->stressSecond = 0;
        $this->stressNextSource = 1;
        $this->stressSources = [];
        $this->stressReversals = [];
        $this->stressTally = [];
        $this->stressLog = [];
        $month = $this->stressRandom->getInt(1, 12);
        $this->app->bind(FiscalYear::class, static fn (): FiscalYear => new FiscalYear($month));

        $fiscalYear = new FiscalYear($month);
        $start = $fiscalYear->start($this->stressRandom->getInt(2024, 2026));

        // Most books start on a fiscal year's first day; some move in mid-year.
        if ($this->chance(30)) {
            $start = Dates::addDays($start, $this->stressRandom->getInt(1, 300));
        }

        $this->stressToday = $start;
        $this->tick();

        DB::table('users')->insertOrIgnore(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2024-01-01 12:00:00', 'updated_at' => '2024-01-01 12:00:00']);
        $this->actingAs(User::query()->findOrFail(1));

        $chart = app(ChartOfAccounts::class);
        $chart->create(['code' => '1200', 'name' => 'Receivables', 'type' => 'asset', 'subtype' => 'receivable', 'role' => 'receivables']);
        $chart->create(['code' => '2100', 'name' => 'Payables', 'type' => 'liability', 'subtype' => 'payable', 'role' => 'payables']);
        $chart->create(['code' => '3800', 'name' => 'Retained earnings', 'type' => 'equity', 'subtype' => 'retained_earnings', 'role' => 'retained_earnings']);
        $chart->create(['code' => '3900', 'name' => 'Opening balance equity', 'type' => 'equity', 'subtype' => 'opening_balance_equity', 'role' => 'opening_balance_equity']);

        // At least one account of each type, then more at random.
        foreach (['bank', 'credit_card', 'owners_equity', 'income', 'expense'] as $subtype) {
            $this->addRandomAccount($subtype);
        }

        for ($i = $this->stressRandom->getInt(3, 12); $i > 0; $i--) {
            $this->addRandomAccount();
        }

        for ($i = $this->stressRandom->getInt(2, 7); $i > 0; $i--) {
            $this->addRandomContact();
        }

        // The opening entry: random balance sheet lines, the difference in opening balance equity.
        $lines = $this->randomLines($this->stressRandom->getInt(2, 6), ['asset', 'liability', 'equity'], false);
        $lines[] = new LineInput('3900', -array_sum(array_map(static fn (LineInput $line): int => $line->amountMinor, $lines)));
        $lines = array_values(array_filter($lines, static fn (LineInput $line): bool => $line->amountMinor !== 0));

        if (count($lines) < 2) {
            $lines = [new LineInput($this->accountOfSubtype('bank'), 100000), new LineInput('3900', -100000)];
        }

        app(OpeningEntry::class)->enter($start, $lines, 'Opening balances, generated');
        $this->stressLog[] = "seed {$seed}: fiscal year from month {$month}, books start {$start}";
    }

    /** One random step; returns what it did. */
    protected function randomStep(): string
    {
        $this->advance();

        $steps = [
            'postValid' => 34,
            'postInvalid' => 16,
            'postAgain' => 5,
            'reverse' => 10,
            'reverseInvalid' => 5,
            'reverseAgain' => 3,
            'pair' => 6,
            'pairInvalid' => 3,
            'close' => 6,
            'yearClose' => 4,
            'reopen' => 3,
            'draft' => 6,
            'chart' => 4,
            'contact' => 2,
            'retireOrRestore' => 3,
            'moveRole' => 1,
            'correctOpening' => 1,
        ];

        $pick = $this->stressRandom->getInt(1, array_sum($steps));

        foreach ($steps as $step => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                $did = $this->{'stress'.ucfirst($step)}();
                $this->stressTally[$did] = ($this->stressTally[$did] ?? 0) + 1;
                $this->stressLog[] = "{$this->stressToday}: {$did}";
                $this->stressLog = array_slice($this->stressLog, -12);

                return $did;
            }
        }

        throw new \LogicException('No step was chosen.');
    }

    /** The dates the reports are compared on after a batch: today, the lock date, fiscal year ends and a random date. */
    protected function stressReportDates(): array
    {
        $fiscalYear = app(FiscalYear::class);
        $lock = app(Lock::class);
        $start = (string) $lock->booksStart();
        $dates = [$this->stressToday, $start, $fiscalYear->end($fiscalYear->of($start)), Dates::addDays($start, -1)];

        if (($through = $lock->closedThrough()) !== null) {
            $dates[] = $through;
        }

        $dates[] = Dates::addDays($start, $this->stressRandom->getInt(0, max(0, $this->daysBetween($start, $this->stressToday) + 30)));

        return array_values(array_unique($dates));
    }

    // ---- The steps -------------------------------------------------------------------------

    private function stressPostValid(): string
    {
        $date = $this->openDate();
        $lines = $this->randomLines($this->stressRandom->getInt(2, 5));
        $memo = 'Generated entry '.$this->stressNextSource;
        $before = $this->counts();

        if ($this->chance(50)) {
            $drafts = app(JournalDrafts::class);
            $draft = $drafts->create($date, $memo, array_map(static fn (LineInput $line): array => ['account_id' => (int) $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId, 'memo' => null], $lines));
            $entry = $this->expectPosted(fn (): LedgerEntry => $drafts->post($draft), 'a valid draft');
        } else {
            $source = new Source('stress', $this->stressNextSource++, 'posted');
            $entry = $this->expectPosted(fn (): LedgerEntry => app(Posting::class)->post(new EntryInput($source, $date, $memo, 'journal', $lines)), 'a valid entry');
            $this->stressSources[] = [$source, $entry->id];
        }

        $this->assertPostedAsAsked($entry, $date, $lines, $before);

        return 'posted';
    }

    private function stressPostInvalid(): string
    {
        $lock = app(Lock::class);
        $through = $lock->closedThrough();
        $start = (string) $lock->booksStart();
        $date = $this->openDate();
        $lines = $this->randomLines($this->stressRandom->getInt(2, 4));
        $retired = LedgerAccount::query()->whereNotNull('retired_at')->pluck('id')->all();
        $receivables = (int) LedgerAccount::query()->where('role', $this->chance(50) ? 'receivables' : 'payables')->value('id');

        $kinds = ['unbalanced', 'one_line', 'zero_line', 'unknown_account', 'unknown_contact', 'no_contact', 'before_start', 'draft_without_date'];

        if ($through !== null) {
            array_push($kinds, 'on_the_lock_date', 'in_closed_books', 'draft_in_closed_books');
        }

        if ($retired !== []) {
            $kinds[] = 'retired_account';
        }

        $kind = $kinds[$this->stressRandom->getInt(0, count($kinds) - 1)];
        $last = count($lines) - 1;
        $draft = null;

        switch ($kind) {
            case 'unbalanced':
                $lines[$last] = new LineInput($lines[$last]->account, $lines[$last]->amountMinor + $this->nonZero(1, 9999), $lines[$last]->contactId);
                $reason = Reasons::UNBALANCED;
                break;
            case 'one_line':
                $lines = [$lines[0]];
                $reason = Reasons::FEWER_THAN_TWO_LINES;
                break;
            case 'zero_line':
                $lines[] = new LineInput($this->anyAccount(), 0);
                $reason = Reasons::ZERO_AMOUNT;
                break;
            case 'unknown_account':
                $lines[0] = new LineInput($this->chance(50) ? 999999 : '99999', $lines[0]->amountMinor, $lines[0]->contactId);
                $reason = Reasons::UNKNOWN_ACCOUNT;
                break;
            case 'unknown_contact':
                $lines[0] = new LineInput($lines[0]->account, $lines[0]->amountMinor, 999999);
                $reason = Reasons::UNKNOWN_CONTACT;
                break;
            case 'no_contact':
                $lines[0] = new LineInput($receivables, $lines[0]->amountMinor, null);
                $reason = Reasons::CONTACT_REQUIRED;
                break;
            case 'retired_account':
                $lines[0] = new LineInput($this->oneOf($retired), $lines[0]->amountMinor, $lines[0]->contactId);
                $reason = Reasons::RETIRED_ACCOUNT;
                break;
            case 'before_start':
                $date = Dates::addDays($start, -$this->stressRandom->getInt(1, 400));
                $reason = Reasons::BEFORE_BOOKS_START;
                break;
            case 'on_the_lock_date':
                // The boundary: the lock date itself is closed.
                $date = (string) $through;
                $reason = Reasons::DATE_IN_CLOSED_BOOKS;
                break;
            case 'in_closed_books':
                $date = Dates::addDays($start, $this->stressRandom->getInt(0, max(0, $this->daysBetween($start, (string) $through))));
                $date = $date > $through ? (string) $through : $date;
                $reason = Reasons::DATE_IN_CLOSED_BOOKS;
                break;
            case 'draft_in_closed_books':
            case 'draft_without_date':
                $draft = app(JournalDrafts::class)->create($kind === 'draft_without_date' ? null : (string) $through, 'A draft that must not post', array_map(static fn (LineInput $line): array => ['account_id' => (int) $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId], $lines));
                $reason = $kind === 'draft_without_date' ? Reasons::DATE_REQUIRED : Reasons::DATE_IN_CLOSED_BOOKS;
                break;
        }

        $before = $this->ledgerSnapshot();
        $attempt = $draft !== null
            ? static fn () => app(JournalDrafts::class)->post($draft)
            : fn () => app(Posting::class)->post(new EntryInput(new Source('stress', $this->stressNextSource, 'posted'), $date, 'Must not post', 'journal', $lines));

        $this->expectRefused($attempt, $reason, "an entry with {$kind}", $before);

        // The draft that could not post stays a draft; often it is discarded straight away.
        if ($draft !== null && $this->chance(70)) {
            app(JournalDrafts::class)->discard($draft);
        }

        return "refused {$kind}";
    }

    private function stressPostAgain(): string
    {
        $posted = $this->oneOf(JournalDraft::query()->whereNotNull('posted_entry_id')->orderBy('id')->get()->all());

        if ($this->stressSources === [] && $posted === null) {
            return $this->stressPostValid();
        }

        $before = $this->ledgerSnapshot();

        if ($posted !== null && ($this->stressSources === [] || $this->chance(50))) {
            $entry = app(JournalDrafts::class)->post($posted);
            $this->assertSame((int) $posted->posted_entry_id, $entry->id, $this->stressContext('a posted draft posted again gives its entry'));
        } else {
            [$source, $id] = $this->oneOf($this->stressSources);
            // Other lines and another date: the source event is what counts.
            $entry = app(Posting::class)->post(new EntryInput($source, $this->openDate(), 'Sent again', 'journal', $this->randomLines(2)));
            $this->assertSame($id, $entry->id, $this->stressContext('the same source event posted again gives the first entry'));
        }

        $this->assertNothingWritten($before, $this->stressContext('posting a source event again'));

        return 'posted again';
    }

    private function stressReverse(): string
    {
        // The opening entry is reversed only by its correction (a reversal and a new one together, so
        // the books always have a start date), or refused here once its date is closed.
        $entry = $this->unreversedEntry(notOpening: $this->chance(90));

        if ($entry === null) {
            return $this->stressPostValid();
        }

        $lock = app(Lock::class);
        $through = $lock->closedThrough();
        $original = Dates::plain($entry->entry_date);
        $from = max($original, (string) $lock->firstOpenDate());
        $date = Dates::addDays($from, $this->stressRandom->getInt(0, 20));
        $memo = $this->chance(30) ? "Reverses {$entry->number}" : 'Generated reversal of '.$entry->number;

        if ($entry->kind === 'opening') {
            if ($through === null || $original > $through) {
                return $this->stressCorrectOpening();
            }

            $this->expectRefused(static fn () => app(Reversal::class)->reverse($entry, $date, $memo), Reasons::OPENING_ENTRY_LOCKED, 'reversing the opening entry in closed books', $this->ledgerSnapshot());

            return 'refused opening_entry_locked';
        }

        // A line on an account retired since: the reversal would put a new line on it.
        $retired = DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->where('ledger_lines.entry_id', $entry->id)->whereNotNull('ledger_accounts.retired_at')->exists();

        if ($retired) {
            $this->expectRefused(static fn () => app(Reversal::class)->reverse($entry, $date, $memo), Reasons::RETIRED_ACCOUNT, "reversing {$entry->number}, which has a line on a retired account", $this->ledgerSnapshot());

            return 'refused reversal retired_account';
        }

        $before = $this->counts();
        $reversal = $this->expectPosted(static fn (): LedgerEntry => app(Reversal::class)->reverse($entry, $date, $memo), "a reversal of {$entry->number}");
        $turned = $this->linesOf($entry->id, true);
        $this->assertSame($entry->id, $reversal->reverses_entry_id, $this->stressContext('the reversal names its original'));
        $this->assertSame($turned, $this->linesOf($reversal->id), $this->stressContext("every line of {$entry->number} turned around"));
        $this->assertSame([$before['entries'] + 1, $date], [$this->counts()['entries'], Dates::plain($reversal->entry_date)], $this->stressContext('one reversal, on its date'));
        $this->stressReversals[$entry->id] = ['date' => $date, 'memo' => $memo];

        return 'reversed';
    }

    private function stressReverseInvalid(): string
    {
        $lock = app(Lock::class);
        $through = $lock->closedThrough();
        $kinds = [];
        $entry = $this->unreversedEntry(notOpening: true);

        if ($entry !== null && Dates::addDays(Dates::plain($entry->entry_date), -1) > ($through ?? '0000-00-00') && Dates::addDays(Dates::plain($entry->entry_date), -1) >= (string) $lock->booksStart()) {
            $kinds[] = 'before_original';
        }

        if ($entry !== null && $through !== null && $through >= Dates::plain($entry->entry_date)) {
            $kinds[] = 'on_the_lock_date';
        }

        if ($this->stressReversals !== []) {
            $kinds[] = 'reversed_already';
        }

        if ($kinds === []) {
            return $this->stressPostInvalid();
        }

        $kind = $kinds[$this->stressRandom->getInt(0, count($kinds) - 1)];
        $before = $this->ledgerSnapshot();

        if ($kind === 'reversed_already') {
            $id = $this->oneOf(array_keys($this->stressReversals));
            $original = LedgerEntry::query()->findOrFail($id);
            $date = Dates::addDays(max($this->stressReversals[$id]['date'], (string) $lock->firstOpenDate()), $this->stressRandom->getInt(1, 5));
            $this->expectRefused(static fn () => app(Reversal::class)->reverse($original, $date, 'A second reversal'), Reasons::ALREADY_REVERSED, "a second reversal of {$original->number}", $before);
        } elseif ($kind === 'before_original') {
            $date = Dates::addDays(Dates::plain($entry->entry_date), -1);
            $this->expectRefused(static fn () => app(Reversal::class)->reverse($entry, $date, 'Too early'), Reasons::REVERSAL_BEFORE_ORIGINAL, "a reversal of {$entry->number} dated before it", $before);
        } else {
            $this->expectRefused(static fn () => app(Reversal::class)->reverse($entry, (string) $through, 'Into closed books'), Reasons::DATE_IN_CLOSED_BOOKS, "a reversal of {$entry->number} on the lock date", $before);
        }

        return "refused reversal {$kind}";
    }

    private function stressReverseAgain(): string
    {
        if ($this->stressReversals === []) {
            return $this->stressReverse();
        }

        $id = $this->oneOf(array_keys($this->stressReversals));
        $before = $this->ledgerSnapshot();
        $reversal = app(Reversal::class)->reverse($id, $this->stressReversals[$id]['date'], $this->stressReversals[$id]['memo']);
        $this->assertSame($id, $reversal->reverses_entry_id, $this->stressContext('a retried reversal gives the first'));
        $this->assertNothingWritten($before, $this->stressContext('a retried reversal'));

        return 'reversed again';
    }

    /** A draft with "Reverse on": both entries, each naming the other, and the books the two posted by hand would give. */
    private function stressPair(): string
    {
        $date = $this->openDate();
        $reverseOn = Dates::addDays($date, $this->stressRandom->getInt(1, $this->chance(20) ? 400 : 40));
        $lines = $this->randomLines($this->stressRandom->getInt(2, 5));
        $memo = 'Generated pair '.$this->stressNextSource;
        $drafts = app(JournalDrafts::class);
        $draft = $this->draftToReverse($date, $memo, $lines, $reverseOn);

        // By hand, and taken back: the entry, and then its reversal.
        DB::beginTransaction();
        $byHand = app(Posting::class)->post(new EntryInput(new Source('stress', $this->stressNextSource, 'posted'), $date, $memo, 'journal', $lines));
        app(Reversal::class)->reverse($byHand, $reverseOn);
        $expected = $this->reportsAround($date, $reverseOn);
        DB::rollBack();

        $before = $this->counts();
        $entry = $this->expectPosted(static fn (): LedgerEntry => $drafts->post($draft), 'a draft with a date to reverse on');
        $reversal = LedgerEntry::query()->where('reverses_entry_id', $entry->id)->first();
        $this->assertNotNull($reversal, $this->stressContext('the reversal is posted with its entry'));
        $this->assertSame($reversal->id, $entry->reversedBy?->id, $this->stressContext('each names the other'));
        $this->assertSame(
            [$before['entries'] + 2, $before['lines'] + 2 * count($lines), sprintf('J-%04d', $before['journal']), sprintf('J-%04d', $before['journal'] + 1)],
            [$this->counts()['entries'], $this->counts()['lines'], $entry->number, $reversal->number],
            $this->stressContext('two entries, with the next two numbers'),
        );
        $this->assertSame([$date, $reverseOn], [Dates::plain($entry->entry_date), Dates::plain($reversal->entry_date)], $this->stressContext('each on its date'));
        $this->assertSame($this->linesOf($entry->id, true), $this->linesOf($reversal->id), $this->stressContext('every line turned around'));
        $this->assertSame($expected, $this->reportsAround($date, $reverseOn), $this->stressContext('the reports are those of the two posted by hand'));

        $snapshot = $this->ledgerSnapshot();
        $this->assertSame($entry->id, $drafts->post($draft->id)->id, $this->stressContext('the pair posted again gives the first'));
        $this->assertNothingWritten($snapshot, $this->stressContext('a pair posted again'));
        $this->stressReversals[$entry->id] = ['date' => $reverseOn, 'memo' => (string) $reversal->memo];

        return 'posted pair';
    }

    /** Neither entry, when either may not post; and the draft stays as it is. */
    private function stressPairInvalid(): string
    {
        $through = app(Lock::class)->closedThrough();
        $date = $this->openDate();
        $reverseOn = Dates::addDays($date, $this->stressRandom->getInt(1, 40));
        $lines = $this->randomLines($this->stressRandom->getInt(2, 4));
        $kind = $this->oneOf(['second_fails', 'not_after', 'unbalanced', ...($through === null ? [] : ['first_in_closed_books', 'both_in_closed_books'])]);

        switch ($kind) {
            case 'second_fails':
                break;
            case 'not_after':
                $reverseOn = Dates::addDays($date, -$this->stressRandom->getInt(0, 5));
                $reason = Reasons::REVERSE_ON_NOT_AFTER_ENTRY;
                break;
            case 'unbalanced':
                // Every account of the subtype may be retired by now: then the first line's own account.
                $expense = $this->accountOfSubtype('expense');
                $lines[] = $expense !== 0 ? new LineInput($expense, $this->nonZero(1, 9999)) : new LineInput($lines[0]->account, $this->nonZero(1, 9999), $lines[0]->contactId);
                $reason = Reasons::UNBALANCED;
                break;
            case 'first_in_closed_books':
                [$date, $reverseOn] = [(string) $through, Dates::addDays((string) $through, $this->stressRandom->getInt(1, 40))];
                $reason = Reasons::DATE_IN_CLOSED_BOOKS;
                break;
            default:
                [$date, $reverseOn] = [Dates::addDays((string) $through, -1), (string) $through];
                $reason = Reasons::DATE_IN_CLOSED_BOOKS;
        }

        $draft = $this->draftToReverse($date, 'A pair that must not post', $lines, $reverseOn);
        $post = static fn () => app(JournalDrafts::class)->post($draft);
        $snapshot = $this->ledgerSnapshot();

        if ($kind === 'second_fails') {
            // The first entry is written, and then the disk is full: the first is taken back.
            $full = true;
            LedgerEntry::creating(static function (LedgerEntry $entry) use (&$full): void {
                throw_if($full && $entry->reverses_entry_id !== null, new RuntimeException('The disk is full.'));
            });

            try {
                $post();
                $this->fail($this->stressContext('the second entry was to fail'));
            } catch (RuntimeException $error) {
                $this->assertSame('The disk is full.', $error->getMessage());
            }

            $full = false;
            $this->assertNothingWritten($snapshot, $this->stressContext('a pair whose second entry fails'));
        } else {
            $this->expectRefused($post, $reason, "a pair with {$kind}", $snapshot);
        }

        $this->assertNull(JournalDraft::query()->findOrFail($draft->id)->posted_entry_id, $this->stressContext('the draft is still one'));
        app(JournalDrafts::class)->discard($draft);

        return "refused pair {$kind}";
    }

    /** @param list<LineInput> $lines */
    private function draftToReverse(string $date, string $memo, array $lines, string $reverseOn): JournalDraft
    {
        return app(JournalDrafts::class)->create($date, $memo, array_map(static fn (LineInput $line): array => ['account_id' => (int) $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId, 'memo' => null], $lines), null, $reverseOn);
    }

    /** @return array<string, string> the reports on the days the two entries change them, and the day before each */
    private function reportsAround(string $date, string $reverseOn): array
    {
        $reports = [];

        foreach ([Dates::addDays($date, -1), $date, Dates::addDays($reverseOn, -1), $reverseOn] as $on) {
            $reports[$on] = serialize([
                app(TrialBalance::class)->on($on),
                app(BalanceSheet::class)->on($on),
                app(IncomeStatement::class)->between((string) app(Lock::class)->booksStart(), max($on, (string) app(Lock::class)->booksStart())),
            ]);
        }

        return $reports;
    }

    private function stressClose(): string
    {
        $lock = app(Lock::class);
        $fiscalYear = app(FiscalYear::class);
        $before = $lock->closedThrough();
        $from = $before !== null ? Dates::addDays($before, 1) : (string) $lock->booksStart();
        // A month end from the books' start to a few months after today, and now and then a day that is not one.
        $through = Dates::monthEnd(Dates::addDays($from, $this->stressRandom->getInt(-40, max(0, $this->daysBetween($from, $this->stressToday)) + 70)));

        if ($this->chance(10)) {
            $through = Dates::addDays($through, -$this->stressRandom->getInt(1, 20));
        }

        $open = $lock->openYear($before);
        $allowed = Dates::isMonthEnd($through)
            && ($before === null || $through > $before)
            && $through <= $this->stressToday
            && ! $fiscalYear->isYearEnd($through)
            && ($open === null || $through <= $fiscalYear->end($open));
        $snapshot = $this->ledgerSnapshot();

        try {
            $lock->close($through);
        } catch (Refused $refused) {
            $this->assertFalse($allowed, $this->stressContext("closing through {$through} (closed through ".($before ?? 'nothing').') is allowed, but was refused: '.$refused->getMessage()));
            $this->assertNothingWritten($snapshot, $this->stressContext("a refused close through {$through}"));

            return 'refused close';
        }

        $this->assertTrue($allowed, $this->stressContext("closing through {$through} (closed through ".($before ?? 'nothing').') must be refused'));
        $this->assertSame($through, $lock->closedThrough(), $this->stressContext('the lock date is the close\'s'));

        return 'closed';
    }

    private function stressYearClose(): string
    {
        $lock = app(Lock::class);
        $fiscalYear = app(FiscalYear::class);
        $before = $lock->closedThrough();
        $open = (int) $lock->openYear($before);
        // Usually the open year; now and then the year after it, which must wait for the open one.
        $year = $this->chance(80) ? $open : $open + 1;
        $end = $fiscalYear->end($year);
        $drafts = JournalDraft::query()->whereNull('posted_entry_id')->whereBetween('entry_date', [$fiscalYear->start($year), $end])->get();

        // Usually the drafts that would block it are posted or discarded first.
        if ($drafts->isNotEmpty() && $this->chance(60)) {
            foreach ($drafts as $draft) {
                app(JournalDrafts::class)->discard($draft);
            }

            $drafts = collect();
        }

        $allowed = $year === $open && $end <= $this->stressToday && $drafts->isEmpty();
        $snapshot = $this->ledgerSnapshot();

        try {
            app(YearClose::class)->close($year);
        } catch (Refused $refused) {
            $this->assertFalse($allowed, $this->stressContext("closing fiscal year {$year} is allowed, but was refused: ".$refused->getMessage()));
            $this->assertNothingWritten($snapshot, $this->stressContext("a refused year close of {$year}"));

            return 'refused year close';
        }

        $this->assertTrue($allowed, $this->stressContext("closing fiscal year {$year} (open year {$open}, ".$drafts->count().' drafts, today '.$this->stressToday.') must be refused'));
        $this->assertSame($end, $lock->closedThrough(), $this->stressContext('the year close locks the year\'s last day'));

        return 'year closed';
    }

    private function stressReopen(): string
    {
        $lock = app(Lock::class);
        $before = $lock->closedThrough();
        $through = null;

        if ($before !== null && $this->chance(85)) {
            $through = Dates::monthEnd(Dates::addDays($before, -$this->stressRandom->getInt(1, 120)));
        }

        if ($this->chance(10) && $through !== null) {
            $through = Dates::addDays($through, -1);
        }

        $reason = $this->chance(15) ? ' ' : 'A late bill, generated';
        $allowed = $before !== null && trim($reason) !== '' && ($through === null || (Dates::isMonthEnd($through) && $through < $before));
        $snapshot = $this->ledgerSnapshot();

        try {
            $lock->reopen($through, $reason);
        } catch (Refused $refused) {
            $this->assertFalse($allowed, $this->stressContext('reopening to '.($through ?? 'nothing').' is allowed, but was refused: '.$refused->getMessage()));
            $this->assertNothingWritten($snapshot, $this->stressContext('a refused reopen'));

            return 'refused reopen';
        }

        $this->assertTrue($allowed, $this->stressContext('reopening to '.($through ?? 'nothing').' must be refused'));
        $this->assertSame($through, $lock->closedThrough(), $this->stressContext('the lock date is the reopen\'s'));

        return 'reopened';
    }

    private function stressDraft(): string
    {
        $drafts = app(JournalDrafts::class);
        $open = JournalDraft::query()->whereNull('posted_entry_id')->orderBy('id')->get();
        $lines = array_map(static fn (LineInput $line): array => ['account_id' => (int) $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId], $this->randomLines(2));

        if ($open->isEmpty() || $this->chance(40)) {
            $drafts->create($this->chance(80) ? $this->openDate() : null, 'A generated draft', $this->chance(70) ? $lines : array_slice($lines, 0, 1));

            return 'draft made';
        }

        $draft = $open[$this->stressRandom->getInt(0, $open->count() - 1)];

        if ($this->chance(50)) {
            $drafts->discard($draft);

            return 'draft discarded';
        }

        if ($this->chance(25)) {
            // A change made in another tab: the stale version is refused and nothing changes.
            $before = $this->ledgerSnapshot();
            $this->expectRefused(static fn () => $drafts->update($draft, $draft->version + 1, '2020-01-01', 'Stale', []), Reasons::DRAFT_CHANGED_ELSEWHERE, 'a draft changed elsewhere', $before);

            return 'refused draft changed elsewhere';
        }

        $drafts->update($draft, $draft->version, $this->openDate(), 'A changed draft', $lines);

        return 'draft changed';
    }

    private function stressChart(): string
    {
        if ($this->chance(25)) {
            $taken = (string) $this->oneOf(LedgerAccount::query()->orderBy('id')->pluck('code')->all());
            [$code, $reason] = $this->chance(50) ? [$taken, Reasons::CODE_USED] : ['12A4', Reasons::CODE_INVALID];
            $this->expectRefused(static fn () => app(ChartOfAccounts::class)->create(['code' => $code, 'name' => 'Refused', 'type' => 'expense', 'subtype' => 'expense']), $reason, "an account coded {$code}", $this->ledgerSnapshot());

            return 'refused account';
        }

        $this->addRandomAccount();

        return 'account added';
    }

    private function stressContact(): string
    {
        if ($this->chance(25)) {
            $this->expectRefused(static fn () => app(Contacts::class)->create(['name' => ' ', 'is_customer' => true, 'is_vendor' => false]), Reasons::NAME_REQUIRED, 'a contact with no name', $this->ledgerSnapshot());

            return 'refused contact';
        }

        $this->addRandomContact();

        return 'contact added';
    }

    private function stressRetireOrRestore(): string
    {
        $chart = app(ChartOfAccounts::class);
        $retired = LedgerAccount::query()->whereNotNull('retired_at')->orderBy('id')->get();

        if ($retired->isNotEmpty() && $this->chance(40)) {
            $chart->restore($retired[$this->stressRandom->getInt(0, $retired->count() - 1)]);

            return 'account restored';
        }

        $candidates = LedgerAccount::query()->whereNull('retired_at')->orderBy('id')->get();
        $account = $candidates[$this->stressRandom->getInt(0, $candidates->count() - 1)];
        $snapshot = $this->ledgerSnapshot();

        try {
            $chart->retire($account);
        } catch (Refused $refused) {
            $this->assertNotEmpty(array_intersect($refused->reasons(), [Reasons::RETIRE_WITH_BALANCE, Reasons::RETIRE_ROLE_HELD]), $this->stressContext('retiring is refused only for a balance or a role'));
            $this->assertNothingWritten($snapshot, $this->stressContext("a refused retirement of {$account->code}"));

            return 'refused retirement';
        }

        $this->assertNull($account->role, $this->stressContext('an account with a role is never retired'));

        return 'account retired';
    }

    private function stressMoveRole(): string
    {
        $role = $this->chance(50) ? 'receivables' : 'payables';
        [$type, $subtype] = $role === 'receivables' ? ['asset', 'receivable'] : ['liability', 'payable'];
        $old = (int) LedgerAccount::query()->where('role', $role)->value('id');
        $new = app(ChartOfAccounts::class)->create(['code' => $this->freeCode(), 'name' => ucfirst($role).' (moved)', 'type' => $type, 'subtype' => $subtype, 'role' => $role]);

        $this->assertNull(LedgerAccount::query()->findOrFail($old)->role, $this->stressContext('the role left its old account'));
        $this->assertSame($role, $new->role);

        return 'role moved';
    }

    private function stressCorrectOpening(): string
    {
        $lock = app(Lock::class);
        $current = app(OpeningEntry::class)->current();
        $through = $lock->closedThrough();

        if ($current === null || ($through !== null && Dates::plain($current->entry_date) <= $through)) {
            return $this->stressPostInvalid();
        }

        $lines = $this->randomLines($this->stressRandom->getInt(2, 4), ['asset', 'liability', 'equity'], false);
        $lines[] = new LineInput('3900', -array_sum(array_map(static fn (LineInput $line): int => $line->amountMinor, $lines)));
        $lines = array_values(array_filter($lines, static fn (LineInput $line): bool => $line->amountMinor !== 0));
        $snapshot = $this->ledgerSnapshot();

        try {
            app(OpeningEntry::class)->correct(Dates::plain($current->entry_date), $lines);
        } catch (Refused $refused) {
            $this->assertNothingWritten($snapshot, $this->stressContext('a refused correction of the opening entry'));

            return 'refused opening correction';
        }

        $this->assertNotSame($current->id, app(OpeningEntry::class)->current()?->id, $this->stressContext('a new opening entry stands'));

        return 'opening corrected';
    }

    // ---- Helpers ----------------------------------------------------------------------------

    /** @param \Closure(): LedgerEntry $post */
    private function expectPosted(\Closure $post, string $what): LedgerEntry
    {
        try {
            $entry = $post();
        } catch (Refused $refused) {
            $this->fail($this->stressContext("{$what} must post, but was refused: ".$refused->getMessage()));
        }

        $this->assertTrue($entry->wasRecentlyCreated, $this->stressContext("{$what} posted a new entry"));

        return $entry;
    }

    /** The attempt is refused, for this reason among others, and writes nothing at all. */
    private function expectRefused(\Closure $attempt, string $reason, string $what, array $before): void
    {
        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertContains($reason, $refused->reasons(), $this->stressContext("{$what} is refused as {$reason}, not only as ".implode(', ', $refused->reasons())));
            $this->assertNothingWritten($before, $this->stressContext("{$what}, refused"));

            return;
        }

        $this->fail($this->stressContext("{$what} must be refused as {$reason}, but it was accepted"));
    }

    /** The entry holds exactly the lines asked for, on its date, with the next number of its sequence. */
    private function assertPostedAsAsked(LedgerEntry $entry, string $date, array $lines, array $before): void
    {
        $asked = [];

        foreach ($lines as $index => $line) {
            $asked[] = [$index + 1, (int) $line->account, $line->amountMinor, $line->contactId];
        }

        $stored = DB::table('ledger_lines')->where('entry_id', $entry->id)->orderBy('line_no')->get()
            ->map(static fn (object $line): array => [(int) $line->line_no, (int) $line->account_id, (int) $line->amount_minor, $line->contact_id === null ? null : (int) $line->contact_id])->all();

        $this->assertSame($asked, $stored, $this->stressContext("{$entry->number} holds the lines asked for"));
        $this->assertSame($date, Dates::plain($entry->entry_date), $this->stressContext("{$entry->number} is on its date"));
        $this->assertSame(sprintf('J-%04d', $before['journal']), $entry->number, $this->stressContext('the next journal number, none skipped'));
        $this->assertSame([$before['entries'] + 1, $before['lines'] + count($lines)], [$this->counts()['entries'], $this->counts()['lines']], $this->stressContext('one entry and its lines added'));
    }

    /** @return array{entries: int, lines: int, journal: int} */
    private function counts(): array
    {
        return [
            'entries' => DB::table('ledger_entries')->count(),
            'lines' => DB::table('ledger_lines')->count(),
            'journal' => (int) (DB::table('sequences')->where('key', 'journal')->where('year', 0)->value('next_number') ?? 1),
        ];
    }

    /**
     * Random balanced lines on accounts that are not retired: a contact on every
     * receivables and payables line, and now and then on others.
     *
     * @param  list<string>|null  $types
     * @return list<LineInput>
     */
    private function randomLines(int $count, ?array $types = null, bool $balanced = true): array
    {
        $accounts = LedgerAccount::query()->whereNull('retired_at')->when($types !== null, static fn ($query) => $query->whereIn('type', $types))->orderBy('id')->get();
        $contacts = DB::table('contacts')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $lines = [];
        $sum = 0;

        for ($i = 0; $i < $count; $i++) {
            $account = $accounts[$this->stressRandom->getInt(0, $accounts->count() - 1)];
            $amount = $this->nonZero(1, $this->chance(10) ? 99_999_999 : 500_000);

            if ($balanced && $i === $count - 1) {
                $amount = -$sum;

                if ($amount === 0) {
                    // The others cancelled out: move the first line by a cent so the last is not zero.
                    $lines[0] = new LineInput($lines[0]->account, $lines[0]->amountMinor + 1, $lines[0]->contactId);
                    $amount = -1;
                }
            }

            $needsContact = in_array($account->role, ['receivables', 'payables'], true);
            $contact = $contacts !== [] && ($needsContact || $this->chance(20)) ? $contacts[$this->stressRandom->getInt(0, count($contacts) - 1)] : null;
            $lines[] = new LineInput($account->id, $amount, $contact);
            $sum += $amount;
        }

        return $lines;
    }

    private function addRandomAccount(?string $subtype = null): void
    {
        $subtypes = array_keys(Chart::SUBTYPES);
        $subtype ??= $subtypes[$this->stressRandom->getInt(0, count($subtypes) - 1)];

        app(ChartOfAccounts::class)->create([
            'code' => $this->freeCode(),
            'name' => 'Generated '.str_replace('_', ' ', $subtype).' '.$this->stressRandom->getInt(1, 999),
            'type' => Chart::SUBTYPES[$subtype],
            'subtype' => $subtype,
        ]);
    }

    private function addRandomContact(): void
    {
        $customer = $this->chance(60);
        app(Contacts::class)->create(['name' => 'Generated contact '.$this->stressRandom->getInt(1, 99999), 'is_customer' => $customer, 'is_vendor' => ! $customer || $this->chance(30)]);
    }

    private function freeCode(): string
    {
        do {
            $code = (string) $this->stressRandom->getInt(1000, 9899);
        } while (LedgerAccount::query()->where('code', $code)->exists());

        return $code;
    }

    private function accountOfSubtype(string $subtype): int
    {
        return (int) LedgerAccount::query()->where('subtype', $subtype)->whereNull('retired_at')->value('id');
    }

    private function anyAccount(): int
    {
        return (int) $this->oneOf(LedgerAccount::query()->whereNull('retired_at')->orderBy('id')->pluck('id')->all());
    }

    /** An entry that is not reversed yet (and not the opening entry, when asked), or null. */
    private function unreversedEntry(bool $notOpening = false): ?LedgerEntry
    {
        $ids = LedgerEntry::query()->whereDoesntHave('reversedBy')->when($notOpening, static fn ($query) => $query->where('kind', '!=', 'opening'))->orderBy('id')->pluck('id')->all();

        return $ids === [] ? null : LedgerEntry::query()->findOrFail($ids[$this->stressRandom->getInt(0, count($ids) - 1)]);
    }

    /** A date an entry may carry: from the first open date to a little after today. */
    private function openDate(): string
    {
        $first = (string) app(Lock::class)->firstOpenDate();
        $latest = max($first, $this->stressToday);

        return Dates::addDays($first, $this->stressRandom->getInt(0, $this->daysBetween($first, $latest) + 15));
    }

    /** Whole days from one date to a later one (0 when it is not later). */
    private function daysBetween(string $from, string $to): int
    {
        return max(0, (int) Dates::parse($from)->diffInDays(Dates::parse($to), false));
    }

    /**
     * One of a list, chosen by the seed (never by the database: SQLite's RANDOM() takes no seed).
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return T|null
     */
    private function oneOf(array $items): mixed
    {
        return $items === [] ? null : $items[$this->stressRandom->getInt(0, count($items) - 1)];
    }

    /**
     * An entry's lines as [account, amount, contact], in line order; turned around when asked.
     *
     * @return list<array{0: int, 1: int, 2: int|null}>
     */
    private function linesOf(int $entryId, bool $turned = false): array
    {
        return DB::table('ledger_lines')->where('entry_id', $entryId)->orderBy('line_no')->get()
            ->map(static fn (object $line): array => [(int) $line->account_id, ($turned ? -1 : 1) * (int) $line->amount_minor, $line->contact_id === null ? null : (int) $line->contact_id])->all();
    }

    private function nonZero(int $min, int $max): int
    {
        return $this->stressRandom->getInt($min, $max) * ($this->chance(50) ? 1 : -1);
    }

    private function chance(int $percent): bool
    {
        return $this->stressRandom->getInt(1, 100) <= $percent;
    }

    /** Move the day on now and then, and the clock a second every step. */
    private function advance(): void
    {
        if ($this->chance(45)) {
            $this->stressToday = Dates::addDays($this->stressToday, $this->stressRandom->getInt(1, $this->chance(10) ? 60 : 6));
            $this->stressSecond = 0;
        }

        $this->tick();
    }

    private function tick(): void
    {
        $this->travelTo(CarbonImmutable::parse($this->stressToday.' 08:00:00', 'UTC')->addSeconds($this->stressSecond++));
    }

    protected function stressContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_STRESS_SEEDS=%d; the last steps:\n  %s)", $what, $this->stressSeed, $this->stressSeed, implode("\n  ", $this->stressLog));
    }
}
