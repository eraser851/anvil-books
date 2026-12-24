<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A seeded, deterministic generator of expenses books (the expenses plan's
 * order step 12, "a generated set of random expenses"), on top of
 * MakesRandomInvoicing: its chart, customers, tax rate, opening entry and
 * invoices, so there is tax to pay over and money coming in, then payables,
 * one or two cards, more expense accounts and some vendors; then random steps
 * through the services only: one of invoicing's own steps now and then, and
 * expenses (one line or several, with and without a vendor, a line below zero,
 * a line on payables), vendor refunds that name an expense or none, sales tax
 * payments, transfers, voids of all four, void and copy, receipts added and
 * taken off, closes of the books, forms sent again, and attempts that must be
 * refused.
 *
 * The generator keeps its own model of what it recorded ($expDocuments): what
 * each form said, its void's date and its receipts. Every step is worked out
 * from that model, never by asking the service it calls: what must be written
 * is written exactly as asked; what must be refused is refused for exactly
 * that reason and writes nothing in any table or store; a form sent again
 * gives the first document and writes nothing. ChecksExpensesInvariants then
 * compares the whole of the books with the model.
 *
 * The same seed gives the same steps on every engine and every run, as
 * MakesRandomInvoicing's do.
 */
trait MakesRandomExpenses
{
    use ChecksExpensesInvariants;
    use MakesImages;
    use MakesRandomInvoicing {
        invoicingSnapshot as private tablesAndDocuments;
    }
    use MakesReceiptFiles;

    /** @var list<int> card accounts */
    private array $expCards = [];

    /** @var list<int> accounts an expense's line may name, payables not among them */
    private array $expLineAccounts = [];

    /** @var list<int> */
    private array $expVendors = [];

    /** @var array<string, int> how many times each refusal was tried */
    protected array $expRefusals = [];

    /** Set up the books for a seed. */
    protected function startRandomExpenses(int $seed): void
    {
        $this->startRandomInvoicing($seed);
        $this->expDocuments = [];
        $this->expRefusals = [];
        $make = static fn (string $code, string $name, string $type, string $subtype, ?string $role = null): int => app(ChartOfAccounts::class)
            ->create(['code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'role' => $role])->id;

        $this->expCards = [$make('2010', 'Card 1', 'liability', 'credit_card')];

        if ($this->chanceOf(50)) {
            $this->expCards[] = $make('2020', 'Card 2', 'liability', 'credit_card');
        }

        $this->genAccounts['payables'] = $make('2100', 'Payables', 'liability', 'payable', 'payables');
        $this->expLineAccounts = [
            $this->genAccounts['expense'], $this->genAccounts['other_asset'],
            $make('5010', 'Parts', 'expense', 'cost_of_sales'), $make('6010', 'Rent', 'expense', 'expense'),
            $make('3020', "Owner's draws", 'equity', 'owners_draws'), $make('2700', 'Loan', 'liability', 'long_term_liability'),
        ];
        $this->expVendors = [$this->genVendor];

        for ($n = $this->genRandom->getInt(2, 4); $n > 0; $n--) {
            $this->expVendors[] = app(Contacts::class)->create(['name' => 'Vendor '.count($this->expVendors), 'is_customer' => false, 'is_vendor' => true])->id;
        }
    }

    /** One random step; returns what it did. */
    protected function randomExpensesStep(): string
    {
        // Invoicing's own steps move the clock and keep the tally themselves.
        if ($this->chanceOf(20)) {
            return $this->randomInvoicingStep();
        }

        $this->moveTheClock();
        $steps = ['expense' => 24, 'refund' => 10, 'taxPayment' => 8, 'transfer' => 8, 'void' => 12, 'voidAndCopy' => 4, 'addReceipt' => 7, 'takeOffReceipt' => 3, 'formAgain' => 4, 'close' => 3, 'refused' => 17];
        $pick = $this->genRandom->getInt(1, array_sum($steps));

        foreach ($steps as $step => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                $did = $step === 'close' ? $this->genClose() : $this->{'exp'.ucfirst($step)}();
                $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
                $this->genLog[] = "{$this->genToday}: {$did}";
                $this->genLog = array_slice($this->genLog, -14);

                return $did;
            }
        }

        throw new \LogicException('No step was chosen.');
    }

    /** Every row of every table, and what each store of files holds. */
    protected function invoicingSnapshot(): array
    {
        $files = ReceiptStore::store()->hashes();
        sort($files);

        return $this->tablesAndDocuments() + ['files in the receipts store' => $files];
    }

    protected function invoicingContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_EXPENSES_SEEDS=%d; the last steps:\n  %s)", $what, $this->genSeed, $this->genSeed, implode("\n  ", $this->genLog));
    }

    // ---- The four documents ------------------------------------------------------------------------------

    private function expExpense(): string
    {
        $form = $this->expenseFields();
        $document = $this->recordNow(Expense::KIND_EXPENSE, $form);

        return 'expense'.(count($form['lines']) > 1 ? ' split' : '').($document['contact'] === null ? ' with no vendor' : '');
    }

    private function expRefund(): string
    {
        $expense = $this->chanceOf(75) ? $this->oneOfThese(array_filter($this->standing(Expense::KIND_EXPENSE), fn (array $e): bool => $e['contact'] !== null && $this->leftOf($e) > 0)) : null;

        if ($expense === null) {
            $this->recordNow(Expense::KIND_VENDOR_REFUND, ['contact_id' => $this->oneOfThese($this->expVendors), 'refunds_expense_id' => null] + $this->expenseFields());

            return 'refund that names no expense';
        }

        $left = $this->leftOf($expense);
        $this->recordNow(Expense::KIND_VENDOR_REFUND, $this->refundFieldsOf($expense, $this->chanceOf(40) ? $left : $this->genRandom->getInt(1, $left)));

        return 'refund of an expense';
    }

    private function expTaxPayment(): string
    {
        $form = $this->taxFields();
        $this->recordNow(Expense::KIND_SALES_TAX_PAYMENT, $form);

        return 'tax payment'.($form['tax_paid_over_minor'] > 0 ? ' of tax collected' : '').($form['lines'] === [] ? '' : ' with other lines');
    }

    private function expTransfer(): string
    {
        $form = $this->transferFields();
        $this->recordNow(Transfer::DOCUMENT_TYPE, $form);

        return in_array($form['to_account_id'], $this->expCards, true) ? 'transfer to a card' : 'transfer';
    }

    /**
     * Record a form that must go through, check the document and its entry
     * against it, and put it in the model. Now and then files come with it,
     * and now and then it is sent twice.
     *
     * @param  array<string, mixed>  $form
     * @return array<string, mixed> the model's document
     */
    private function recordNow(string $kind, array $form): array
    {
        $files = [];

        for ($n = $this->chanceOf(15) ? $this->genRandom->getInt(1, 2) : 0; $n > 0; $n--) {
            $files[] = $this->randomFile();
        }

        $key = $this->nextKey();
        $row = $this->expectWritten(fn () => $this->send($kind, ['receipts' => $files] + $form, $key), "recording {$kind}");

        return $this->nowRecorded($kind, $form, $row, $key, $files);
    }

    /**
     * Check a document just recorded, and its entry, against its form, and put it in the model.
     *
     * @param  array<string, mixed>  $form
     * @param  list<array{name: string, bytes: string}>  $files
     * @return array<string, mixed> the model's document
     */
    private function nowRecorded(string $kind, array $form, Expense|Transfer $row, string $key, array $files = []): array
    {
        $type = $row::DOCUMENT_TYPE;
        $this->assertTrue($row->wasRecentlyCreated && ! isset($this->expDocuments["{$type} {$row->id}"]), $this->invoicingContext('a new form makes a new document'));

        $lines = array_map(static fn (array $line): array => [$line['account_id'], $line['amount_minor'], $line['memo']], $form['lines'] ?? []);

        if (($form['tax_paid_over_minor'] ?? 0) > 0) {
            array_unshift($lines, [$this->genAccounts['sales_tax_payable'], $form['tax_paid_over_minor'], null]);
        }

        $document = [
            'type' => $type, 'id' => $row->id, 'kind' => $kind, 'key' => $key, 'form' => $form, 'entry' => $row->entry_id,
            'date' => $form['transfer_date'] ?? $form['expense_date'],
            'contact' => $form['contact_id'] ?? null,
            'account' => $form['from_account_id'] ?? $form['account_id'],
            'amount' => $form['amount_minor'] ?? array_sum(array_column($lines, 1)),
            'lines' => $kind === Transfer::DOCUMENT_TYPE ? [[$form['to_account_id'], $form['amount_minor'], null]] : $lines,
            'refunds' => $form['refunds_expense_id'] ?? null, 'copied_from' => $form['copied_from_expense_id'] ?? null,
            'void' => null, 'receipts' => [],
        ];
        $this->expDocuments["{$type} {$row->id}"] = $document;
        $this->assertTheRowSaysWhatTheFormDid($document);
        $this->noteReceipts($type, $row->id, $files);

        if ($this->chanceOf(10)) {
            $this->sendAgain($this->expDocuments["{$type} {$row->id}"]);
        }

        return $this->expDocuments["{$type} {$row->id}"];
    }

    /**
     * Whether nothing at the bank holds a document, so that its void is judged by its own rules alone. Without bank rows,
     * as here, always; MakesRandomBankBooks says otherwise.
     */
    private function isFreeOfTheBank(array $document): bool
    {
        return true;
    }

    /** @param array<string, mixed> $form */
    private function send(string $kind, array $form, string $key): Expense|Transfer
    {
        return match ($kind) {
            Expense::KIND_VENDOR_REFUND => app(VendorRefunds::class)->record($form, $key),
            Expense::KIND_SALES_TAX_PAYMENT => app(SalesTaxPayments::class)->record($form, $key),
            Transfer::DOCUMENT_TYPE => app(Transfers::class)->record($form, $key),
            default => app(Expenses::class)->record($form, $key),
        };
    }

    private function expFormAgain(): string
    {
        $document = $this->oneOfThese($this->expDocuments);

        if ($document === null) {
            return $this->expExpense();
        }

        $this->sendAgain($document);

        return 'form sent again';
    }

    /** The same form sent again, whatever else it now says, gives the first document and writes nothing. */
    private function sendAgain(array $document): void
    {
        $form = $this->chanceOf(50) ? $document['form'] : ['amount_minor' => 1, 'memo' => 'Changed', 'receipts' => [$this->randomFile()]] + $document['form'];
        $before = $this->invoicingSnapshot();
        $again = $this->expectWritten(fn () => $this->send($document['kind'], $form, $document['key']), "the form of {$document['type']} {$document['id']} again");
        $this->assertSame([$document['id'], false], [$again->id, $again->wasRecentlyCreated], $this->invoicingContext('the same form sent again gives the document it made'));
        $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same form again writes nothing'));
    }

    // ---- Voids ---------------------------------------------------------------------------------------------

    private function expVoid(): string
    {
        $kind = $this->oneOfThese([Expense::KIND_EXPENSE, Expense::KIND_EXPENSE, Expense::KIND_VENDOR_REFUND, Expense::KIND_VENDOR_REFUND, Expense::KIND_SALES_TAX_PAYMENT, Transfer::DOCUMENT_TYPE]);
        $document = $this->oneOfThese(array_filter($this->standing($kind), fn (array $d): bool => $this->refundsOf($d) === [] && $this->isFreeOfTheBank($d)));

        if ($document === null) {
            return $this->expExpense();
        }

        $this->voidNow($document, fn (string $date, string $key): DocumentVoid => $this->sendVoid($document, $date, 'Entered by mistake', $key));

        return "voided {$kind}";
    }

    private function expVoidAndCopy(): string
    {
        $document = $this->oneOfThese(array_filter($this->standing(Expense::KIND_EXPENSE), fn (array $d): bool => $this->refundsOf($d) === [] && $this->isFreeOfTheBank($d)));

        if ($document === null) {
            return $this->expExpense();
        }

        $made = $this->voidNow($document, static fn (string $date, string $key) => app(ExpenseVoids::class)->voidAndCopy($document['id'], $date, 'Entered by mistake', $key));
        $through = app(Lock::class)->closedThrough();
        $expected = [
            'copied_from_expense_id' => $document['id'],
            'expense_date' => $through === null || $document['date'] > $through ? $document['date'] : $this->genToday,
        ] + array_diff_key($document['form'], ['copied_from_expense_id' => true]);
        $form = $made->form;
        ksort($expected);
        ksort($form);
        $this->assertSame($expected, $form, $this->invoicingContext('the copy starts as the voided expense was, dated in open books'));

        // The form may be left, or recorded with what was wrong put right. A retired contact takes no new expense.
        if ($this->chanceOf(25) || $form['expense_date'] <= ($through ?? '') || ! $this->takesAnExpense($form['contact_id'])) {
            return 'voided, the copy left';
        }

        if ($this->chanceOf(60)) {
            $form['amount_minor'] += 100;
            $form['lines'][] = ['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => 100, 'memo' => 'Left out before'];
        }

        $this->recordNow(Expense::KIND_EXPENSE, $form);

        return 'voided and copied';
    }

    /**
     * Void a document that may be voided, and check the void and what it does
     * to every account's balance on its date and after: it takes the document
     * out again, and nothing else.
     *
     * @param  Closure(string, string): mixed  $void  the call, given the date and the key: a void, or a void and its copy
     */
    private function voidNow(array $document, Closure $void): mixed
    {
        $date = max($this->documentDate(), $document['date'], $this->lastRefundVoidOf($document) ?? '');
        $days = array_values(array_unique([$date, Dates::monthEnd($date), '2099-12-31']));
        $before = array_map($this->ledgerBalances(...), $days);
        $key = $this->nextKey();
        $made = $this->expectWritten(static fn () => $void($date, $key), "voiding {$document['type']} {$document['id']}");
        $row = $made instanceof DocumentVoid ? $made : $made->void;
        $this->assertSame([$document['type'], $document['id'], $date], [$row->document_type, $row->document_id, Dates::plain((string) $row->void_date)], $this->invoicingContext('the void is recorded as asked'));
        $this->expDocuments["{$document['type']} {$document['id']}"]['void'] = $date;

        foreach ($days as $index => $day) {
            $without = $before[$index];

            foreach (self::postingOf($document) as [$account, $amount]) {
                $without[$account] = ($without[$account] ?? 0) - $amount;
            }

            $this->assertEquals(array_filter($without), array_filter($this->ledgerBalances($day)), $this->invoicingContext("invariant voids-restore: on {$day} every account is as it would be without {$document['type']} {$document['id']}"));
        }

        if ($this->chanceOf(25)) {
            $snapshot = $this->invoicingSnapshot();
            $again = $this->sendVoid($document, $date, $this->chanceOf(50) ? 'Entered by mistake' : 'Whatever it says', $key);
            $this->assertSame($row->id, $again->id, $this->invoicingContext('the same void again gives the first'));
            $this->assertNothingAtAllWritten($snapshot, $this->invoicingContext('the same void again writes nothing'));
        }

        return $made;
    }

    private function sendVoid(array $document, string $date, string $reason, string $key): DocumentVoid
    {
        return $document['type'] === Transfer::DOCUMENT_TYPE
            ? app(ExpenseVoids::class)->voidTransfer($document['id'], $date, $reason, $key)
            : app(ExpenseVoids::class)->voidExpense($document['id'], $date, $reason, $key);
    }

    // ---- Receipts --------------------------------------------------------------------------------------------

    private function expAddReceipt(): string
    {
        $document = $this->oneOfThese(array_filter($this->expDocuments, static fn (array $d): bool => count(self::receiptsStanding($d)) < Receipts::LIMIT));

        if ($document === null) {
            return $this->expExpense();
        }

        // Now and then a file the document has already.
        $has = array_column(self::receiptsStanding($document), 'file');
        $file = $has !== [] && $this->chanceOf(25) ? $this->oneOfThese($has) : $this->randomFile();
        $this->attachNow($document, $file);

        return in_array($file, $has, true) ? 'receipt it has already' : 'receipt added';
    }

    /** @param array{name: string, bytes: string} $file */
    private function attachNow(array $document, array $file): void
    {
        $same = array_filter(self::receiptsStanding($document), static fn (array $receipt): bool => $receipt['file']['bytes'] === $file['bytes']);
        $before = $this->invoicingSnapshot();
        $key = $this->nextKey();
        $receipt = $this->expectWritten(fn () => app(Receipts::class)->attach($this->rowOf($document), $file['name'], $file['bytes'], $key), 'adding a receipt');

        if ($same !== []) {
            $this->assertSame(array_key_first($same), $receipt->id, $this->invoicingContext('the same file again gives the receipt the document has'));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same file again writes nothing'));

            return;
        }

        $this->noteReceipts($document['type'], $document['id'], [$file]);

        if ($this->chanceOf(25)) {
            $before = $this->invoicingSnapshot();
            $this->assertSame($receipt->id, app(Receipts::class)->attach($this->rowOf($document), $file['name'], $this->randomFile()['bytes'], $key)->id, $this->invoicingContext('the same receipt form again gives the first'));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same receipt form again writes nothing'));
        }
    }

    private function expTakeOffReceipt(): string
    {
        $document = $this->oneOfThese(array_filter($this->expDocuments, static fn (array $d): bool => self::receiptsStanding($d) !== []));

        if ($document === null) {
            return $this->expAddReceipt();
        }

        $id = $this->oneOfThese(array_keys(self::receiptsStanding($document)));
        $reason = $this->chanceOf(50) ? 'Not this one' : null;
        $removal = $this->expectWritten(fn () => app(Receipts::class)->remove(Receipt::query()->findOrFail($id), $reason, $this->nextKey()), 'taking a receipt off');
        $this->expDocuments["{$document['type']} {$document['id']}"]['receipts'][$id]['standing'] = false;

        $before = $this->invoicingSnapshot();
        $this->assertSame($removal->id, app(Receipts::class)->remove(Receipt::query()->findOrFail($id), $reason, $this->nextKey())->id, $this->invoicingContext('a receipt is taken off once'));
        $this->assertNothingAtAllWritten($before, $this->invoicingContext('taking it off again writes nothing'));

        return 'receipt taken off';
    }

    /**
     * Put a document's new receipts in the model: the files given, each once.
     *
     * @param  list<array{name: string, bytes: string}>  $files
     */
    private function noteReceipts(string $type, int $id, array $files): void
    {
        $known = $this->expDocuments["{$type} {$id}"]['receipts'];
        $rows = DB::table('receipts')->where('document_type', $type)->where('document_id', $id)->whereNotIn('id', array_keys($known) ?: [0])->orderBy('id')->get(['id', 'name']);
        $once = array_values(array_combine(array_column($files, 'bytes'), $files));
        $this->assertSame(array_column($once, 'name'), $rows->pluck('name')->all(), $this->invoicingContext("each file given is kept once with {$type} {$id}"));

        foreach ($rows as $index => $row) {
            $this->expDocuments["{$type} {$id}"]['receipts'][(int) $row->id] = ['file' => $once[$index], 'standing' => true];
        }
    }

    /** @return array{name: string, bytes: string} a small file: mostly a PDF of its own; else a picture, with the place it was taken in it, of one of a few sizes */
    private function randomFile(): array
    {
        $n = $this->genRandom->getInt(1, 9);

        return match (true) {
            $this->chanceOf(75) => ['name' => 'Scan '.++$this->genKey.'.pdf', 'bytes' => $this->receiptPdf("Seed {$this->genSeed}, file {$this->genKey}")],
            $this->chanceOf(50) => ['name' => "Photo {$n}.jpg", 'bytes' => $this->withJpegSegment($this->withOrientation($this->quarteredJpeg(16 + 2 * $n, 16), 6), 0xFE, self::PLACE)],
            default => ['name' => "Picture {$n}.png", 'bytes' => $this->withPngTextChunk($this->pngImage(16 + 2 * $n, 16), 'Comment', self::PLACE)],
        };
    }

    // ---- What must be refused ----------------------------------------------------------------------------------

    /**
     * One attempt, refused for exactly its reason, with nothing written: drawn
     * from those the books have something for and that were tried least so
     * far, so the ones that seldom can be tried are not crowded out.
     */
    private function expRefused(): string
    {
        $attempts = $this->attemptsToRefuse();
        $tried = array_map(fn (string $name): int => $this->expRefusals[$name] ?? 0, array_combine(array_keys($attempts), array_keys($attempts)));
        $name = $this->oneOfThese(array_keys($tried, min($tried), true));
        [$reason, $attempt] = $attempts[$name];
        $this->genLog[] = "{$this->genToday}: trying {$name}";
        $before = $this->invoicingSnapshot();

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame([$reason], array_values(array_unique($refused->reasons())), $this->invoicingContext("{$name} is refused for that alone"));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext("{$name}, refused"));
            $this->expRefusals[$name] = ($this->expRefusals[$name] ?? 0) + 1;

            return "refused {$name}";
        }

        $this->fail($this->invoicingContext("{$name} must be refused as {$reason}, but it went through"));
    }

    /** @return array<string, array{0: string, 1: Closure}> what is tried => why it must be refused, and the attempt */
    private function attemptsToRefuse(): array
    {
        $key = $this->nextKey();
        $first = $this->firstOpenDate();
        $through = app(Lock::class)->closedThrough();
        $form = $this->expenseFields();
        $transfer = $this->transferFields();
        $tax = $this->taxFields();
        $held = max(0, $this->taxHeldOn($tax['expense_date']));
        $bank = $this->oneOfThese([...$this->genBanks, ...$this->expCards]);
        $expense = fn (array $changes): Closure => fn () => $this->send(Expense::KIND_EXPENSE, $changes + $form, $key);
        $withLast = static fn (array $change): array => ['lines' => [...array_slice($form['lines'], 0, -1), $change + $form['lines'][count($form['lines']) - 1]]];

        $attempts = [
            'more tax than is held' => [Reasons::TAX_PAYMENT_OVER_PAYABLE, fn () => $this->send(Expense::KIND_SALES_TAX_PAYMENT, ['tax_paid_over_minor' => $held + $this->genRandom->getInt(1, 500)] + $tax, $key)],
            'lines that do not add up' => [Reasons::LINES_NOT_EQUAL_AMOUNT, $expense(['amount_minor' => $form['amount_minor'] + $this->oneOfThese([1, 250, $form['amount_minor'] > 1 ? -1 : 1])])],
            'a line of zero' => [Reasons::ZERO_LINE, $expense(['lines' => [...$form['lines'], ['account_id' => $this->genAccounts['expense'], 'amount_minor' => 0, 'memo' => null]]])],
            'a bank or card on a line' => [Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, $expense($withLast(['account_id' => $bank]))],
            'receivables or tax on a line' => [Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, $expense($withLast(['account_id' => $this->genAccounts[$this->oneOfThese(['receivables', 'sales_tax_payable'])]]))],
            'payables with no vendor' => [Reasons::PAYABLES_NEEDS_VENDOR, $expense(['contact_id' => null] + $withLast(['account_id' => $this->genAccounts['payables']]))],
            'paid from no bank or card' => [Reasons::ACCOUNT_NOT_MONEY, $expense(['account_id' => $this->genAccounts['other_asset']])],
            'a transfer to the same account' => [Reasons::TRANSFER_SAME_ACCOUNT, fn () => $this->send(Transfer::DOCUMENT_TYPE, ['to_account_id' => $transfer['from_account_id']] + $transfer, $key)],
            'a text file with the form' => [Reasons::RECEIPT_KIND, $expense(['receipts' => [['name' => 'a.pdf', 'bytes' => 'Paid, thank you.']]])],
            'a refund with no vendor' => [Reasons::VENDOR_REQUIRED, fn () => $this->send(Expense::KIND_VENDOR_REFUND, ['contact_id' => null, 'lines' => [['account_id' => $this->genAccounts['expense'], 'amount_minor' => $form['amount_minor'], 'memo' => null]]] + $form, $key)],
        ];

        if ($through !== null) {
            $attempts['an expense in closed books'] = [Reasons::DATE_IN_CLOSED_BOOKS, $expense(['expense_date' => $through])];
            $attempts['a transfer in closed books'] = [Reasons::DATE_IN_CLOSED_BOOKS, fn () => $this->send(Transfer::DOCUMENT_TYPE, ['transfer_date' => $through] + $transfer, $key)];
        }

        $free = array_filter($this->standing(), fn (array $d): bool => $this->refundsOf($d) === [] && $this->lastRefundVoidOf($d) === null && $this->isFreeOfTheBank($d));
        $draw = function (string $name, string $reason, array $from, Closure $attempt) use (&$attempts): void {
            $document = $this->oneOfThese($from);

            if ($document !== null) {
                $attempts[$name] = [$reason, static fn () => $attempt($document)];
            }
        };
        $voidOn = fn (string $date): Closure => fn (array $d) => $this->sendVoid($d, $date, 'Entered by mistake', $key);

        $draw('a void in closed books', Reasons::DATE_IN_CLOSED_BOOKS, array_filter($free, static fn (array $d): bool => $through !== null && $d['date'] <= $through), $voidOn($through ?? ''));
        $draw('a void before its document', Reasons::VOID_BEFORE_DOCUMENT_DATE, array_filter($free, static fn (array $d): bool => $d['date'] > $first), fn (array $d) => $this->sendVoid($d, Dates::addDays($d['date'], -1), 'Entered by mistake', $key));
        $draw('a second, different void', Reasons::ALREADY_VOID, array_filter($this->expDocuments, static fn (array $d): bool => $d['void'] !== null), fn (array $d) => $this->sendVoid($d, $d['void'], 'Another reason', $key));
        $draw('a reversal that is no void', Reasons::ENTRY_FROM_DOCUMENT, $free, static fn (array $d) => app(Reversal::class)->reverse($d['entry'], max($first, $d['date'])));

        $expenses = array_filter($this->standing(Expense::KIND_EXPENSE), static fn (array $d): bool => $d['contact'] !== null);
        $refund = fn (array $d, int $amount, array $changes = []) => $this->send(Expense::KIND_VENDOR_REFUND, $changes + $this->refundFieldsOf($d, $amount), $key);
        $draw('a refund over what is left', Reasons::REFUND_OVER_EXPENSE, $expenses, fn (array $d) => $refund($d, $this->leftOf($d) + $this->oneOfThese([1, 1, 300])));
        $draw('a refund before its expense', Reasons::REFUND_BEFORE_EXPENSE, array_filter($expenses, fn (array $d): bool => $d['date'] > $first && $this->leftOf($d) > 0), static fn (array $d) => $refund($d, 1, ['expense_date' => Dates::addDays($d['date'], -1)]));
        $draw('a refund of a void expense', Reasons::REFUND_LINK_NOT_ALLOWED, array_filter($this->expDocuments, static fn (array $d): bool => $d['kind'] === Expense::KIND_EXPENSE && $d['void'] !== null && $d['contact'] !== null), static fn (array $d) => $refund($d, 1));
        $draw('a refund from another vendor', Reasons::REFUND_LINK_NOT_ALLOWED, $expenses, fn (array $d) => $refund($d, 1, ['contact_id' => $this->oneOfThese(array_diff($this->expVendors, [$d['contact']]))]));
        $draw('a void while a refund stands', Reasons::REFUND_NAMES_EXPENSE, array_filter($expenses, fn (array $d): bool => $this->refundsOf($d) !== [] && $this->isFreeOfTheBank($d)), fn (array $d) => $this->sendVoid($d, max($first, $d['date'], $this->lastRefundVoidOf($d) ?? ''), 'Entered by mistake', $key));
        $draw('a void before its refund\'s void', Reasons::VOID_BEFORE_REFUND_VOID, array_filter($expenses, fn (array $d): bool => $this->refundsOf($d) === [] && ($this->lastRefundVoidOf($d) ?? '') > max($first, $d['date']) && $this->isFreeOfTheBank($d)), fn (array $d) => $this->sendVoid($d, Dates::addDays((string) $this->lastRefundVoidOf($d), -1), 'Entered by mistake', $key));
        $draw('a copy of an expense that stands', Reasons::COPY_LINK_NOT_ALLOWED, $this->standing(Expense::KIND_EXPENSE), static fn (array $d) => $expense(['copied_from_expense_id' => $d['id']])());

        // Now and then a document is filled to ten receipts, and the eleventh is tried.
        if ($this->expDocuments !== [] && $this->chanceOf(15)) {
            $document = $this->oneOfThese($this->expDocuments);

            while (count(self::receiptsStanding($document)) < Receipts::LIMIT) {
                $this->attachNow($document, ['name' => 'Page '.++$this->genKey.'.pdf', 'bytes' => $this->receiptPdf("Seed {$this->genSeed}, page {$this->genKey}")]);
                $document = $this->expDocuments["{$document['type']} {$document['id']}"];
            }

            return ['an eleventh receipt' => [Reasons::RECEIPT_LIMIT, fn () => app(Receipts::class)->attach($this->rowOf($document), 'eleven.pdf', $this->receiptPdf('Eleven'), $key)]];
        }

        return $attempts;
    }

    // ---- Forms -----------------------------------------------------------------------------------------------

    /** @return array<string, mixed> an expense that goes through */
    private function expenseFields(): array
    {
        $contact = match (true) {
            $this->chanceOf(20) => null,
            // A customer paid for the first time becomes a vendor.
            $this->chanceOf(10) => $this->activeCustomer(),
            default => $this->oneOfThese($this->expVendors),
        };
        $lines = [];

        for ($n = $this->chanceOf(50) ? 1 : $this->genRandom->getInt(2, 5); $n > 0; $n--) {
            $lines[] = [
                'account_id' => $contact !== null && $this->chanceOf(12) ? $this->genAccounts['payables'] : $this->oneOfThese($this->expLineAccounts),
                'amount_minor' => $this->genRandom->getInt(1, 90000),
                'memo' => $this->chanceOf(40) ? 'Line '.$this->genRandom->getInt(1, 99) : null,
            ];
        }

        if ($this->chanceOf(20)) {
            $lines[] = ['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => -$this->genRandom->getInt(1, $lines[0]['amount_minor']), 'memo' => 'Discount'];

            // Never nothing in all.
            $lines[0]['amount_minor']++;
        }

        return [
            'expense_date' => $this->documentDate(),
            'contact_id' => $contact,
            'account_id' => $this->oneOfThese([...$this->genBanks, ...$this->expCards]),
            'amount_minor' => array_sum(array_column($lines, 'amount_minor')),
            'method' => $this->oneOfThese([null, ...Expense::METHODS]),
            'reference' => $this->chanceOf(30) ? (string) $this->genRandom->getInt(1000, 9999) : null,
            'memo' => null,
            'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> a refund of an expense, dated on or after it, on its first line's account */
    private function refundFieldsOf(array $expense, int $amount): array
    {
        return [
            'expense_date' => max($this->documentDate(), $expense['date']),
            'contact_id' => $expense['contact'],
            'account_id' => $this->chanceOf(70) ? $expense['account'] : $this->oneOfThese([...$this->genBanks, ...$this->expCards]),
            'amount_minor' => $amount, 'method' => null, 'reference' => null, 'memo' => null,
            'lines' => [['account_id' => $expense['lines'][0][0], 'amount_minor' => $amount, 'memo' => 'Given back']],
            'refunds_expense_id' => $expense['id'],
        ];
    }

    /** @return array<string, mixed> a sales tax payment that goes through: tax collected when some is held, other lines, or both */
    private function taxFields(): array
    {
        $date = $this->documentDate();
        $held = max(0, $this->taxHeldOn($date));
        $paidOver = $held === 0 ? 0 : ($this->chanceOf(40) ? $held : $this->genRandom->getInt(0, $held));
        $lines = $paidOver === 0 || $this->chanceOf(35) ? [['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => $this->genRandom->getInt(1, 5000), 'memo' => 'Tax not collected']] : [];

        return [
            'expense_date' => $date, 'contact_id' => $this->expVendors[0], 'account_id' => $this->oneOfThese([...$this->genBanks, ...$this->expCards]),
            'method' => 'bank_transfer', 'reference' => null, 'memo' => null,
            'tax_from' => Dates::addDays($date, -90), 'tax_to' => Dates::addDays($date, -1), 'tax_paid_over_minor' => $paidOver, 'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> */
    private function transferFields(): array
    {
        $accounts = [...$this->genBanks, ...$this->expCards];
        $from = $this->oneOfThese($this->chanceOf(75) ? $this->genBanks : $accounts);

        return [
            'transfer_date' => $this->documentDate(), 'from_account_id' => $from, 'to_account_id' => $this->oneOfThese(array_diff($accounts, [$from])),
            'amount_minor' => $this->genRandom->getInt(1, 200000), 'reference' => null, 'memo' => $this->chanceOf(30) ? 'Moved' : null,
        ];
    }

    private function takesAnExpense(?int $contactId): bool
    {
        return $contactId === null || DB::table('contacts')->where('id', $contactId)->value('retired_at') === null;
    }

    private function rowOf(array $document): Expense|Transfer
    {
        return $document['type'] === Transfer::DOCUMENT_TYPE ? Transfer::query()->findOrFail($document['id']) : Expense::query()->findOrFail($document['id']);
    }
}
