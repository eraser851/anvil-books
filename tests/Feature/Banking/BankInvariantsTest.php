<?php

namespace Tests\Feature\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\DateFormat;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\BankStartReading;
use App\Banking\BankStarts;
use App\Banking\Deposits;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Banking\ReadStatement;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Banking\StatementReading;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankStart;
use App\Models\Concerns\InsertOnlyException;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;
use Tests\Unit\Statements\DamagesStatementFiles;

/**
 * What the bank import plan's "Done when" says of the whole, where one
 * service's own tests do not: one posting path, reconciled means protected
 * whoever asks, a returned payment restores the books, and bad files are safe
 * as far as the rows. The random books are BankBooksStressTest's.
 */
class BankInvariantsTest extends TestCase
{
    use DamagesStatementFiles;
    use MakesBankRules, RecordsFromBankLines {
        RecordsFromBankLines::kinds insteadof MakesBankRules;
    }
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    // ---- One posting path --------------------------------------------------------------------------------------

    /** Typed on the kind's own form, as a person does who never saw the bank's line. @param array<string, mixed> $fields */
    private function typed(RecordAs $kind, array $fields): Expense|Transfer|CustomerPayment|CustomerRefund|Deposit
    {
        $key = md5('typed by hand');

        return match ($kind) {
            RecordAs::Expense => app(Expenses::class)->record($fields, $key),
            RecordAs::VendorRefund => app(VendorRefunds::class)->record($fields, $key),
            RecordAs::Transfer => app(Transfers::class)->record($fields, $key),
            RecordAs::SalesTaxPayment => app(SalesTaxPayments::class)->record($fields, $key),
            RecordAs::CustomerPayment => app(CustomerPayments::class)->record($fields, $key),
            RecordAs::CustomerRefund => app(CustomerRefunds::class)->pay($fields['contact_id'], $fields, $key),
            RecordAs::Deposit => app(Deposits::class)->record($fields, $key),
        };
    }

    /**
     * A document, its lines, its entry and the entry's lines, whole but for ids and keys. A deposit and its entry name
     * the document in words too, by its number, which is an id.
     *
     * @return array<string, mixed>
     */
    private function whatWasPosted(Expense|Transfer|CustomerPayment|CustomerRefund|Deposit $document): array
    {
        $plain = static function (object $row) use ($document): array {
            $row = array_diff_key((array) $row, array_flip(['id', 'entry_id', 'request_key', 'number', 'source_id', 'fingerprint', 'expense_id', 'deposit_id', 'from_id', 'refund_id', 'customer_refund_id', 'created_at', 'updated_at', 'posted_at', 'recorded_at']));

            return array_map(static fn (mixed $value): mixed => is_string($value) ? preg_replace("/\\b{$document->id}\\b(?!-)/", '#', $value) : $value, $row);
        };
        $rows = static fn (string $table, string $column, int $id): array => DB::table($table)->where($column, $id)->orderBy('id')->get()->map($plain)->all();
        $table = $document->getTable();

        return [
            'document' => $rows($table, 'id', $document->id),
            'lines' => match ($table) {
                'expenses' => $rows('expense_lines', 'expense_id', $document->id),
                'deposits' => $rows('deposit_lines', 'deposit_id', $document->id),
                'customer_payments' => DB::table('applications')->where('from_type', 'payment')->where('from_id', $document->id)->orderBy('id')->get()->map($plain)->all(),
                default => [],
            },
            'entry' => $rows('ledger_entries', 'id', $document->entry_id),
            'posted' => $rows('ledger_lines', 'entry_id', $document->entry_id),
        ];
    }

    #[DataProvider('kinds')]
    public function test_recorded_from_the_bank_or_typed_by_hand_it_posts_the_same(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount]]);
        $fields = $this->fieldsOf($kind, $amount);
        $banks = $fields + ['amount_minor' => abs($amount), $kind->dateField() => '2027-05-06',
            $kind !== RecordAs::Transfer ? 'account_id' : ($amount < 0 ? 'from_account_id' : 'to_account_id') => $this->accountId('1010')];
        $typed = null;

        // The one typed by hand is taken back, so that the other finds the same books.
        try {
            DB::transaction(function () use ($kind, $banks, &$typed): void {
                $typed = $this->whatWasPosted($this->typed($kind, $banks));

                throw new RuntimeException('Taken back.');
            });
        } catch (RuntimeException $back) {
            $this->assertSame('Taken back.', $back->getMessage());
        }

        $recorded = $this->whatWasPosted($this->documentOf($this->recordFrom($line, $kind, $fields)));
        $this->assertNotSame([], $typed['posted']);
        $this->assertSame($typed, $recorded);
        $this->assertTheBooksHold();
    }

    // ---- A returned payment ----------------------------------------------------------------------------------------

    /**
     * What the books say on every day from one on: each account's balance, but for the receivables and the bank by
     * customer and account as they are; and what each customer's invoices are paid with.
     *
     * @return array<string, mixed>
     */
    private function booksFrom(string $day): array
    {
        $books = [];

        foreach (['2027-05-09', '2027-05-10', '2099-12-31'] as $through) {
            $books[max($day, $through)] = DB::table('ledger_lines')->where('entry_date', '<=', max($day, $through))->groupBy('account_id', 'contact_id')->havingRaw('SUM(amount_minor) <> 0')
                ->orderBy('account_id')->orderBy('contact_id')->selectRaw('account_id, contact_id, SUM(amount_minor) AS balance')->get()->map(static fn (object $row): array => array_map(intval(...), (array) $row))->all();
        }

        $books['paid'] = DB::table('applications')->groupBy('invoice_id')->orderBy('invoice_id')->selectRaw('invoice_id, SUM(amount_minor) AS paid')->get()->map(static fn (object $row): array => array_map(intval(...), (array) $row))->all();

        return $books;
    }

    /** @return array<string, array{bool, string}> whether it waited in undeposited funds and was paid in, and the day it came back */
    public static function returns(): array
    {
        return ['straight into the bank' => [false, '2027-05-07'], 'out of a deposit' => [true, '2027-05-07'], 'on the deposit\'s own day' => [true, '2027-05-05']];
    }

    #[DataProvider('returns')]
    public function test_a_returned_payment_leaves_the_books_as_a_void_that_day_would(bool $waited, string $day): void
    {
        $invoice = $this->owed(4200);
        $other = $this->payment(2500);
        $payment = app(CustomerPayments::class)->record($this->paymentForm(['amount_minor' => 4200, 'account_id' => $this->accountId($waited ? '1050' : '1010'), 'applications' => [['invoice_id' => $invoice->id, 'amount_minor' => 4200]], 'keep_credit' => false]), md5('returned'));
        $void = [];

        // The same payment voided by hand that day, never paid in, and the other one paid in without it.
        try {
            DB::transaction(function () use ($payment, $other, $day, &$void): void {
                $this->voidPayment($payment, $day);
                $this->deposit($this->depositForm([$other]));
                $void = $this->booksFrom($day);

                throw new RuntimeException('Taken back.');
            });
        } catch (RuntimeException $back) {
            $this->assertSame('Taken back.', $back->getMessage());
        }

        $this->deposit($this->depositForm($waited ? [$other, $payment] : [$other]));
        $funds = $this->booksOn('1050', '2099-12-31');
        $this->returned($payment, $day);
        $this->assertSame($void, $this->booksFrom($day));
        $this->assertSame([$funds, 0], [$this->booksOn('1050', '2099-12-31'), $funds], 'undeposited funds are as they were');
        $this->assertTheBooksHold();
    }

    // ---- Reconciled means protected ------------------------------------------------------------------------------------

    /**
     * Everything a finished statement says and stands on, as rows: the statement, its bank lines and their import, its
     * matches, the entries behind them and what they post, that nothing was taken off, undone or reversed, and its
     * report to the letter.
     *
     * @return array<string, mixed>
     */
    private function behind(Reconciliation $statement): array
    {
        $lines = DB::table('bank_lines')->where('account_id', $statement->account_id)->where('line_date', '<=', $statement->end_date)->pluck('id')->all();
        $matches = DB::table('bank_match_lines')->whereIn('bank_line_id', $lines)->distinct()->orderBy('bank_match_id')->pluck('bank_match_id')->all();
        $entries = DB::table('ledger_lines')->whereIn('id', DB::table('bank_match_lines')->whereIn('bank_match_id', $matches)->whereNotNull('ledger_line_id')->select('ledger_line_id'))->orderBy('entry_id')->pluck('entry_id')->all();
        $rows = static fn (string $table, string $column, array $ids): array => DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

        return [
            'statement' => $rows('reconciliations', 'id', [$statement->id]), 'undone' => $rows('reconciliation_undos', 'reconciliation_id', [$statement->id]),
            'lines' => $rows('bank_lines', 'id', $lines), 'imports off' => $rows('bank_import_removals', 'bank_import_id', DB::table('bank_lines')->whereIn('id', $lines)->pluck('bank_import_id')->all()),
            'matches' => $rows('bank_matches', 'id', $matches), 'matched' => $rows('bank_match_lines', 'bank_match_id', $matches), 'taken off' => $rows('bank_match_removals', 'bank_match_id', $matches),
            'entries' => $rows('ledger_entries', 'id', $entries), 'posted' => $rows('ledger_lines', 'entry_id', $entries), 'reversed' => $rows('ledger_entries', 'reverses_entry_id', $entries),
            'start' => $rows('bank_starts', 'account_id', [$statement->account_id]), 'start off' => $rows('bank_start_removals', 'bank_start_id', DB::table('bank_starts')->where('account_id', $statement->account_id)->pluck('id')->all()),
            'report' => app(StatementReading::class)->report($statement->refresh())?->csv(),
        ];
    }

    /**
     * A finished statement of May 6, with each kind recorded from one of its lines, a payment that went straight in, one
     * in a deposit, and a journal entry matched by hand.
     *
     * @return array{0: Reconciliation, 1: array<string, BankMatch>}
     */
    private function finishedWithEveryKind(): array
    {
        $matches = [];
        $kinds = self::kinds();
        $lines = $this->bankLines(array_map(static fn (array $kind): array => ['2027-05-06', $kind[1]], array_values($kinds)));

        foreach (array_keys($kinds) as $index => $name) {
            $matches[$name] = $this->recordFrom($lines[$index], $kinds[$name][0]);
        }

        [$line] = $this->bankLines([['2027-05-06', -300]]);
        $matches['a journal entry'] = $this->makeMatch($this->matchForm([$line], [$this->moneyLine('2027-05-06', -300)]));

        return [$this->finishStatement('1010', '2027-05-06'), $matches];
    }

    private function startOf(string $code): BankStart
    {
        return app(BankStartReading::class)->standing($this->accountId($code)) ?? throw new RuntimeException("{$code} has no bank start.");
    }

    private function entryBehind(BankMatch $match): int
    {
        return LedgerLine::query()->findOrFail($match->lines()->whereNotNull('ledger_line_id')->sole()->ledger_line_id)->entry_id;
    }

    public function test_no_service_method_changes_what_is_behind_a_finished_statement(): void
    {
        [$statement, $matches] = $this->finishedWithEveryKind();
        [$open, $back, $returned] = $this->bankLines([['2027-05-08', -750, 'QUARRY PARKING 9'], ['2027-05-08', -4200, 'RETURNED CHECK'], ['2027-05-08', -4200, 'RETURNED CHECK 2']]);
        $behind = $this->behind($statement);
        $line = BankLine::query()->findOrFail($matches['an expense']->lines()->whereNotNull('bank_line_id')->sole()->bank_line_id);
        $account = $this->accountId('1010');
        $start = $this->startOf('1010');
        $payment = CustomerPayment::query()->findOrFail($matches['a customer\'s payment']->document_id);
        $deposited = CustomerPayment::query()->findOrFail(DB::table('deposit_lines')->where('deposit_id', $matches['a deposit']->document_id)->value('customer_payment_id'));
        $key = md5('against a finished statement');
        $day = '2027-05-10';
        $called = [];
        $answers = [];

        // Each call, honest or not; whatever it answers, what is behind the statement is as it was.
        $call = function (string $class, string $method, Closure $do) use (&$called, &$answers, $statement, $behind): void {
            $called[$class][] = $method;

            try {
                $do(app($class));
                $answers[$method][] = 'done';
            } catch (Refused $refused) {
                $answers[$method][] = implode(' ', $refused->reasons());
            }

            $this->assertSame($behind, $this->behind($statement), "{$class}::{$method}");
        };

        foreach ($matches as $match) {
            $entry = $this->entryBehind($match);
            $call(BankMatches::class, 'takeOff', static fn (BankMatches $service) => $service->takeOff($match, 'Wrong'));
            $call(Reversal::class, 'reverse', static fn (Reversal $service) => $service->reverse($entry, $day, 'Wrong'));

            if ($match->document_id === null) {
                continue;
            }

            $document = $this->documentOf($match);
            [$class, $method] = match (true) {
                $document instanceof Expense => [ExpenseVoids::class, 'voidExpense'],
                $document instanceof Transfer => [ExpenseVoids::class, 'voidTransfer'],
                $document instanceof CustomerPayment => [DocumentVoids::class, 'voidPayment'],
                $document instanceof CustomerRefund => [DocumentVoids::class, 'voidRefund'],
                default => [Deposits::class, 'void'],
            };
            $call($class, $method, static fn (object $service) => $service->{$method}($document, $day, 'Wrong', $key));

            if ($document instanceof Expense && $match->is($matches['an expense'])) {
                $call(ExpenseVoids::class, 'voidAndCopy', static fn (ExpenseVoids $service) => $service->voidAndCopy($document, $day, 'Wrong', $key));
            }
        }

        $refused = ['takeOff' => ['match_reconciled'], 'voidExpense' => ['entry_reconciled'], 'voidTransfer' => ['entry_reconciled'], 'voidAndCopy' => ['entry_reconciled'], 'voidPayment' => ['entry_reconciled'], 'voidRefund' => ['entry_reconciled'], 'void' => ['entry_reconciled']];

        foreach ($refused as $method => $reasons) {
            $this->assertSame($reasons, array_values(array_unique($answers[$method])), $method);
        }

        $this->assertEqualsCanonicalizing(['entry_from_document entry_reconciled', 'entry_reconciled'], array_values(array_unique($answers['reverse'])));

        $form = $this->matchForm([$line], [$this->moneyLine('2027-05-06', -4200)]);
        $file = $this->csvFile([['2027-05-06', -999, 'LATE'], ['2027-05-08', -1100, 'NEW']]);
        $choices = new ImportChoices(columns: $this->columns());
        $waiting = static fn (): string => app(BankImports::class)->offer($account, 'x.csv', $file)->id;
        $typedLine = [['date' => '2027-05-04', 'description' => 'LATE', 'amount_minor' => -100]];

        $call(BankMatches::class, 'make', static fn (BankMatches $service) => $service->make($form, $key));
        $call(BankMatches::class, 'confirm', static fn (BankMatches $service) => $service->confirm([['fields' => $form, 'request_key' => $key]]));
        $call(BankMatches::class, 'ofWhatWasMade', static fn (BankMatches $service) => DB::transaction(static fn () => $service->ofWhatWasMade($line, 0, LedgerLine::query()->findOrFail($form['ledger_lines'][0]), $key, ['made' => 'recorded'])));
        $call(BankMatches::class, 'refusalsFrom', static fn (BankMatches $service) => $service->refusalsFrom($line, 0));
        $call(BankMatches::class, 'whyItStays', static fn (BankMatches $service) => $service->whyItStays($matches['an expense']));
        $call(BankMatches::class, 'byRequestKey', static fn (BankMatches $service) => $service->byRequestKey($key));

        $parking = ['contact_id' => null, 'method' => 'other', 'lines' => [['account_id' => $this->accountId('6030'), 'amount_minor' => 4200]]];
        $call(BankRecordings::class, 'record', static fn (BankRecordings $service) => $service->record($line, RecordAs::Expense, $parking, 1));
        $call(BankRecordings::class, 'preview', static fn (BankRecordings $service) => $service->preview($line, RecordAs::Expense, $parking, 1));
        $call(BankRecordings::class, 'recordEach', static fn (BankRecordings $service) => $service->recordEach([['bank_line' => $line->id, 'kind' => 'expense', 'fields' => $parking, 'attempt' => 1]]));
        // Dated inside the statement, from a line after it: posted since, so the statement does not know it.
        $call(BankRecordings::class, 'record', static fn (BankRecordings $service) => $service->record($open, RecordAs::Expense, ['expense_date' => '2027-05-05', 'lines' => [['account_id' => $parking['lines'][0]['account_id'], 'amount_minor' => 750]]] + $parking, 0));
        $call(BankRecordings::class, 'startingDate', static fn (BankRecordings $service) => $service->startingDate($line));
        $call(BankRecordings::class, 'startingForm', static fn (BankRecordings $service) => $service->startingForm($line, RecordAs::Expense));
        $call(BankRecordings::class, 'startingForms', static fn (BankRecordings $service) => $service->startingForms($account));

        $call(BankImports::class, 'offer', $waiting);
        $call(BankImports::class, 'preview', static fn (BankImports $service) => $service->preview($waiting(), $choices));
        $call(BankImports::class, 'confirmAccount', static fn (BankImports $service) => $service->confirmAccount($waiting(), $choices));
        $call(BankImports::class, 'forgetFileAccount', static fn (BankImports $service) => $service->forgetFileAccount($account));
        $call(BankImports::class, 'import', static fn (BankImports $service) => $service->import($waiting(), $choices, new ImportTicks(ticked: [1, 2]), $key));
        $call(BankImports::class, 'cancel', static fn (BankImports $service) => $service->cancel($waiting()));
        $call(BankImports::class, 'previewTyped', static fn (BankImports $service) => $service->previewTyped($account, $typedLine));
        $call(BankImports::class, 'type', static fn (BankImports $service) => $service->type($account, $typedLine, new ImportTicks, $key));
        $call(BankImports::class, 'takeOff', static fn (BankImports $service) => $service->takeOff($line->bank_import_id, 'Wrong'));
        $call(BankImports::class, 'whyItStays', static fn (BankImports $service) => $service->whyItStays(BankImport::query()->findOrFail($line->bank_import_id)));
        $call(BankImports::class, 'byRequestKey', static fn (BankImports $service) => $service->byRequestKey($key));

        $call(BankStarts::class, 'give', fn (BankStarts $service) => $service->give($this->startForm(), $key));
        $call(BankStarts::class, 'preview', fn (BankStarts $service) => $service->preview($this->startForm()));
        $call(BankStarts::class, 'takeOff', static fn (BankStarts $service) => $service->takeOff($start, 'Wrong'));
        $call(BankStarts::class, 'whyItStays', static fn (BankStarts $service) => $service->whyItStays($start));
        $call(BankStarts::class, 'byRequestKey', static fn (BankStarts $service) => $service->byRequestKey($key));

        $rules = [];
        $call(BankRules::class, 'make', function (BankRules $service) use (&$rules): void {
            $rules = [$service->make($this->ruleForm())->id, $service->make($this->ruleForm(['text' => 'QUARRY TOOLS']))->id];
        });
        $call(BankRules::class, 'has', fn (BankRules $service) => $service->has($this->ruleForm()));
        $call(BankRules::class, 'inOrder', static fn (BankRules $service) => $service->inOrder());
        $call(BankRules::class, 'change', fn (BankRules $service) => $service->change($rules[0], $this->ruleForm(['text' => 'LINE'])));
        $call(BankRules::class, 'reorder', static fn (BankRules $service) => $service->reorder(array_reverse($rules), $rules));
        $call(BankRules::class, 'remove', static fn (BankRules $service) => $service->remove($rules[0]));

        $again = $this->depositForm([$deposited]);
        $call(Deposits::class, 'record', static fn (Deposits $service) => $service->record($again, $key));
        $call(Deposits::class, 'preview', static fn (Deposits $service) => $service->preview($again));
        $call(Deposits::class, 'voidRefusalsOn', static fn (Deposits $service) => $service->voidRefusalsOn(Deposit::query()->findOrFail($matches['a deposit']->document_id), $day));
        $call(Deposits::class, 'byRequestKey', static fn (Deposits $service) => $service->byRequestKey($key));

        $call(Reconciliations::class, 'finish', fn (Reconciliations $service) => $service->finish($this->statementForm('2027-05-06'), $key));
        $call(Reconciliations::class, 'preview', fn (Reconciliations $service) => $service->preview($this->statementForm('2027-05-06')));
        $call(Reconciliations::class, 'undo', static fn (Reconciliations $service) => $service->undo($statement, ''));
        $call(Reconciliations::class, 'undoRefusalsOn', static fn (Reconciliations $service) => $service->undoRefusalsOn($statement));
        $call(Reconciliations::class, 'byRequestKey', static fn (Reconciliations $service) => $service->byRequestKey($key));

        // The one door through: the payments come back, on lines after the statement, and its figures stay.
        $reversals = DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->count();
        $called[ReturnedPayments::class][] = 'preview';
        $this->assertSame([], app(ReturnedPayments::class)->preview($back, $payment, 0)['refusals'] ?? null);
        $this->assertSame($behind, $this->behind($statement), 'asking about a return');
        $called[ReturnedPayments::class][] = 'record';
        app(ReturnedPayments::class)->record($back, $payment, 0);
        app(ReturnedPayments::class)->record($returned, $deposited, 0);
        $this->assertGreaterThan($reversals, DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->count());
        $now = $this->behind($statement);
        $this->assertCount(1, $now['reversed'], 'only the payment that went straight in has its entry reversed');
        $this->assertSame(array_diff_key($behind, ['reversed' => true]), array_diff_key($now, ['reversed' => true]), 'a returned payment leaves the statement\'s figures');

        // Every public method of every writer of the bank's side was called.
        foreach ([BankImports::class, BankMatches::class, BankRecordings::class, BankRules::class, BankStarts::class, Deposits::class, Reconciliations::class, ReturnedPayments::class] as $class) {
            $public = array_values(array_map(static fn (ReflectionMethod $method): string => $method->getName(), array_filter(
                (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn (ReflectionMethod $method): bool => ! $method->isConstructor() && ! $method->isStatic(),
            )));
            $this->assertEqualsCanonicalizing($public, array_values(array_unique($called[$class])), "every public method of {$class} is called here");
        }

        $this->assertTheBooksHold();
    }

    public function test_no_route_changes_what_is_behind_a_finished_statement(): void
    {
        [$statement, $matches] = $this->finishedWithEveryKind();
        $behind = $this->behind($statement);
        $form = ['key' => md5('by a route'), 'date' => '2027-05-10', 'reason' => 'Wrong', 'step' => 'confirm'];
        $document = static fn (string $name): int => (int) $matches[$name]->document_id;
        $import = (int) BankLine::query()->findOrFail($matches['an expense']->lines()->whereNotNull('bank_line_id')->sole()->bank_line_id)->bank_import_id;

        $sent = [
            'expenses.void.store' => array_map($document, ['an expense', 'a vendor\'s refund', 'a sales tax payment']),
            'expenses.transfers.void.store' => array_map($document, ['a transfer out', 'a transfer in']),
            'sales.payment.void.store' => [$document('a customer\'s payment'), (int) DB::table('deposit_lines')->where('deposit_id', $document('a deposit'))->value('customer_payment_id')],
            'sales.refund.void.store' => [$document('a refund to a customer')],
            'bank.deposits.void.store' => [$document('a deposit')],
            'journal.reverse.store' => array_map($this->entryBehind(...), array_values($matches)),
            'bank.matches.take-off.store' => array_map(static fn (BankMatch $match): int => $match->id, array_values($matches)),
            'bank.imports.take-off.store' => [$import],
            'bank.starts.take-off.store' => [$this->startOf('1010')->id],
        ];

        foreach ($sent as $name => $ids) {
            foreach ($ids as $id) {
                foreach ([$form, ['copy' => '1'] + $form] as $fields) {
                    $this->assertLessThan(500, $this->post(route($name, $id), $fields)->getStatusCode(), "{$name} {$id}");
                    $this->assertSame($behind, $this->behind($statement), "{$name} {$id}");
                }
            }
        }

        // Every other route that takes something back is none of a money account's; and "undo" is the statement's own, which unlocks it and is asked for by name.
        // What bills settle at the bank is asked for the same in Tests\Feature\Banking\BillsAtTheBankPagesTest.
        $others = ['expenses.bills.void.store', 'expenses.bills.credits.void.store', 'expenses.bills.take-off.store', 'expenses.bills.payments.void.store', 'expenses.bills.refunds.void.store', 'sales.invoice.void.store', 'sales.credit-note.void.store', 'sales.write-off.undo.store', 'bank.statements.undo.store'];
        $all = array_values(array_filter(array_map(static fn ($route): string => (string) $route->getName(), Route::getRoutes()->getRoutes()), static fn (string $name): bool => preg_match('/\.(void|undo|reverse|take-off)\.store$/', $name) === 1));
        $this->assertEqualsCanonicalizing($all, [...array_keys($sent), ...$others]);
        $this->assertTheBooksHold();
    }

    public function test_no_model_changes_what_is_behind_a_finished_statement(): void
    {
        [$statement, $matches] = $this->finishedWithEveryKind();
        $behind = $this->behind($statement);
        $match = $matches['an expense'];
        $line = $match->lines()->whereNotNull('bank_line_id')->sole();
        $rows = [$statement, $match, $line, BankLine::query()->findOrFail($line->bank_line_id), $this->startOf('1010'), LedgerEntry::query()->findOrFail($this->entryBehind($match)), LedgerEntry::query()->findOrFail($this->entryBehind($match))->lines()->firstOrFail()];

        foreach ($rows as $row) {
            $column = array_key_last(array_diff_key($row->getAttributes(), ['id' => true]));

            foreach ([
                'delete' => static fn () => $row->delete(),
                'deleteQuietly' => static fn () => $row->deleteQuietly(),
                'forceFill and save' => static fn () => $row->newQuery()->findOrFail($row->getKey())->forceFill([$column => 7])->save(),
                'saveQuietly' => static fn () => $row->newQuery()->findOrFail($row->getKey())->forceFill([$column => 7])->saveQuietly(),
                'a query\'s update' => static fn () => $row->newQuery()->whereKey($row->getKey())->update([$column => 7]),
                'a query\'s delete' => static fn () => $row->newQuery()->whereKey($row->getKey())->delete(),
            ] as $how => $change) {
                try {
                    $change();
                    $this->fail($row::class." was changed by {$how}");
                } catch (InsertOnlyException) {
                    $this->assertSame($behind, $this->behind($statement), $row::class.": {$how}");
                }
            }
        }
    }

    // ---- Bad files ----------------------------------------------------------------------------------------------------

    /** Give a file as a person does who answers what is asked, as far as its lines. @return 'read'|'refused'|'asked' */
    private function giveAndLook(string $code, string $bytes): string
    {
        $service = app(BankImports::class);

        try {
            $id = $service->offer($this->accountId($code), 'statement.txt', $bytes)->id;
            $preview = $service->preview($id);

            // The columns as they are guessed, month first where the file leaves that open.
            if ($preview->read->csv?->columns?->date !== null && in_array(ReadStatement::COLUMNS, $preview->read->asks, true)) {
                $given = $preview->read->csv->columns->toArray();
                $given['date_format'] ??= DateFormat::MonthDayYear->value;
                $given['decimal_mark'] ??= '.';
                $preview = $service->preview($id, new ImportChoices(columns: CsvAnswers::fromArray($given), signsTurned: false));
            }
        } catch (Refused $refused) {
            $this->assertNotSame('', $refused->getMessage());
            $this->assertSame([], $this->filesWaiting(), 'a refused file does not wait: '.$refused->getMessage());

            return 'refused';
        }

        foreach ($preview->lines as $line) {
            $this->assertTrue(Dates::isDate($line->line->date));
        }

        $service->cancel($id);
        $this->assertSame([], $this->filesWaiting());

        return $preview->read->asks === [] ? 'read' : 'asked';
    }

    /**
     * The readers' own 2,000 are DamagedStatementFilesTest's. These go through the service, with a database, a waiting
     * folder and the sorting behind it: refused, asked about or read, never an exception; and no row, whichever.
     */
    public function test_damaged_files_leave_no_row_and_no_waiting_file(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'start of the card');
        $seed = (int) (getenv('ANVIL_STATEMENTS_SEED') ?: 20271224);
        $random = new Randomizer(new Mt19937($seed));
        $samples = self::samples();
        $names = array_keys($samples);
        $before = $this->digestOfTheBank();
        $outcomes = ['read' => 0, 'refused' => 0, 'asked' => 0];

        foreach ($names as $name) {
            foreach (['1010', '2010'] as $code) {
                $outcomes[$this->giveAndLook($code, $samples[$name])]++;
                $this->assertSame($before, $this->digestOfTheBank(), "{$name}, not damaged, on {$code}");
            }
        }

        for ($try = 0; $try < ($this->onMysqlFamily() ? 60 : 600); $try++) {
            $name = $names[$try % count($names)];
            $kind = self::DAMAGE[$random->getInt(0, count(self::DAMAGE) - 1)];
            $where = "seed {$seed}, try {$try}, {$name}, {$kind} (ANVIL_STATEMENTS_SEED={$seed} runs it again)";

            try {
                $outcomes[$this->giveAndLook($random->getInt(0, 3) === 0 ? '2010' : '1010', self::damage($samples[$name], $kind, $random))]++;
            } catch (\Exception $error) {
                $this->fail("{$where}: ".$error::class.': '.$error->getMessage());
            }

            if ($try % 20 === 19) {
                $this->assertSame($before, $this->digestOfTheBank(), $where);
            }
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertGreaterThan(20, min($outcomes['refused'], $outcomes['read'] + $outcomes['asked']), (string) json_encode($outcomes));
    }
}
