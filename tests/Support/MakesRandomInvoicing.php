<?php

namespace Tests\Support;

use Anvil\Platform\Branding;
use Anvil\Platform\SettingsStore;
use App\Contacts\Contacts;
use App\Invoicing\CarriedIn;
use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\Customers;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\WriteOffs;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\FiscalYear;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\InvoiceDraft;
use App\Models\User;
use App\Opening\OpeningEntry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A seeded, deterministic generator of invoicing books (the invoicing plan's
 * order step 13, "a generated set of random documents"), in the manner of
 * MakesRandomLedgers: from one seed it makes a chart with the roles invoicing
 * needs, customers (one a vendor only), items, a sales tax rate, an opening
 * entry whose receivables are matched exactly by carried-in invoices and
 * credits, the invoicing start date and the document numbers; then random
 * steps through the services only: invoices drafted, changed, discarded and
 * issued, the same draft issued again and the same new-invoice form sent
 * again; payments exact, part, over, across several invoices and kept whole
 * as credit; credit applied; refunds; credit notes; write-offs and their
 * undo; voids of invoices, credit notes, payments and refunds, and void and
 * copy; a customer retired and restored; new tax rates and items; journal
 * entries that keep off receivables; closes of the books and of fiscal
 * years; mixed with attempts that must be refused, and repeats.
 *
 * Every step works out its outcome first, from the stored rows read with
 * plain queries and the arithmetic of ChecksInvoicingInvariants (never by
 * asking the service it calls), and then checks it: what must be written is
 * written exactly as asked (the document's totals, its number, its
 * applications, the amount written off, the credit note's tax and the amount
 * it applies); what must be refused is refused for that reason and writes
 * nothing at all (invoicingSnapshot(): no row in any table, no number, no
 * file); a repeat returns the first and writes nothing.
 *
 * PDFs: the renderer is replaced by one that counts and returns a small,
 * deterministic stand-in made from the document's own page, so each stored
 * file and its kept SHA-256 are still real and still checked; a sample of the
 * documents ($realEvery) is rendered for real and checked to be a PDF with
 * its language.
 *
 * The same seed gives the same steps on every engine and every run: every
 * choice comes from the seeded generator, and every list it picks from is
 * read in id order. The clock moves forward a second each step, and days at
 * a time between steps.
 */
trait MakesRandomInvoicing
{
    use ChecksInvoicingInvariants;

    private Randomizer $genRandom;

    private int $genSeed = 0;

    private string $genToday = '';

    private int $genSecond = 0;

    private int $genKey = 0;

    private int $genRealEvery = 0;

    private int $genDocuments = 0;

    /** @var array<string, int> account role or name => id */
    private array $genAccounts = [];

    /** @var list<int> income accounts */
    private array $genIncome = [];

    /** @var list<int> bank accounts */
    private array $genBanks = [];

    /** @var list<int> */
    private array $genCustomers = [];

    private int $genVendor = 0;

    /** @var array<int, array{account: int, price: int, taxable: bool}> */
    private array $genItems = [];

    /** @var array<string, int> starts_on => rate in millionths */
    private array $genRates = [];

    /** @var list<array{key: string, contact: int, amount: int, date: string, method: string, account: int}> payments made, for a repeat */
    private array $genPaymentForms = [];

    /** @var list<array{0: string, 1: int, 2: string, 3: string, 4: string}> voids made: type, id, date, reason, key */
    private array $genVoidForms = [];

    /** @var list<array{old: string, contact: int, date: string, due: string, amount: int}> */
    private array $genCarriedIn = [];

    /** @var list<string> */
    private array $genFormKeys = [];

    /** @var array<string, int> what each step did, by outcome */
    protected array $genTally = [];

    /** @var list<string> */
    protected array $genLog = [];

    /** The renderer every step's documents go through; $renders counts every call, $real the calls rendered for real. */
    protected InvoicePdfs $genPdfs;

    /** Set up the books for a seed. $realEvery: every how many documents is rendered for real (0: none). */
    protected function startRandomInvoicing(int $seed, int $realEvery = 0): void
    {
        $this->genSeed = $seed;
        $this->genRandom = new Randomizer(new Mt19937($seed));
        $this->genRealEvery = $realEvery;
        $this->genSecond = 0;
        $this->genKey = 0;
        $this->genDocuments = 0;
        $this->genTally = [];
        $this->genLog = [];
        $this->genPaymentForms = [];
        $this->genVoidForms = [];
        $this->genFormKeys = [];

        $this->genPdfs = new class(app(Branding::class)) extends InvoicePdfs
        {
            public bool $realNext = false;

            public int $real = 0;

            public float $realSeconds = 0.0;

            public float $fakeSeconds = 0.0;

            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                $started = hrtime(true);

                if ($this->realNext) {
                    $this->real++;
                    $pdf = parent::render($html, $css, $at);
                    $this->realSeconds += (hrtime(true) - $started) / 1e9;

                    return $pdf;
                }

                $this->renders++;
                $pdf = "%PDF-1.4\n% A stand-in for a test: ".hash('sha256', $html.$css)."\n1 0 obj << /Type /Page >> endobj\n%%EOF\n";
                $this->fakeSeconds += (hrtime(true) - $started) / 1e9;

                return $pdf;
            }
        };
        $this->app->instance(InvoicePdfs::class, $this->genPdfs);

        $month = $this->genRandom->getInt(1, 12);
        $this->app->bind(FiscalYear::class, static fn (): FiscalYear => new FiscalYear($month));
        $fiscalYear = new FiscalYear($month);
        $booksStart = Dates::addDays($fiscalYear->start($this->genRandom->getInt(2024, 2026)), $this->chanceOf(40) ? $this->genRandom->getInt(1, 200) : 0);
        $invoicingStart = Dates::addDays($booksStart, $this->chanceOf(50) ? 0 : $this->genRandom->getInt(1, 20));
        $this->genToday = $booksStart;
        $this->tickTheClock();

        DB::table('users')->insertOrIgnore(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2024-01-01 12:00:00', 'updated_at' => '2024-01-01 12:00:00']);
        $this->actingAs(User::query()->findOrFail(1));
        (new SettingsStore)->updateBusiness('Generated Trading Co.', "1 Test Lane\nSampletown");

        $chart = app(ChartOfAccounts::class);
        $make = function (string $code, string $name, string $type, string $subtype, ?string $role = null) use ($chart): int {
            return $chart->create(['code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'role' => $role])->id;
        };
        $this->genAccounts = [
            'receivables' => $make('1200', 'Receivables', 'asset', 'receivable', 'receivables'),
            'other_asset' => $make('1500', 'Equipment', 'asset', 'fixed_asset'),
            'sales_tax_payable' => $make('2200', 'Sales tax payable', 'liability', 'other_current_liability', 'sales_tax_payable'),
            'retained_earnings' => $make('3800', 'Retained earnings', 'equity', 'retained_earnings', 'retained_earnings'),
            'opening_balance_equity' => $make('3900', 'Opening balance equity', 'equity', 'opening_balance_equity', 'opening_balance_equity'),
            'bad_debts' => $make('6800', 'Bad debts', 'expense', 'expense', 'bad_debts'),
            'expense' => $make('6100', 'Supplies', 'expense', 'expense'),
        ];
        $this->genBanks = [];
        $this->genIncome = [];

        for ($i = $this->genRandom->getInt(1, 2); $i > 0; $i--) {
            $this->genBanks[] = $make((string) (1000 + 10 * count($this->genBanks)), 'Bank '.(count($this->genBanks) + 1), 'asset', 'bank');
        }

        for ($i = $this->genRandom->getInt(2, 4); $i > 0; $i--) {
            $this->genIncome[] = $make((string) (4000 + 100 * count($this->genIncome)), 'Sales '.(count($this->genIncome) + 1), 'income', 'income');
        }

        $this->genCustomers = [];

        for ($i = $this->genRandom->getInt(3, 7); $i > 0; $i--) {
            $this->addRandomCustomer();
        }

        $this->genVendor = app(Contacts::class)->create(['name' => 'Supplier Only', 'is_customer' => false, 'is_vendor' => true])->id;
        $this->genItems = [];

        for ($i = $this->genRandom->getInt(1, 4); $i > 0; $i--) {
            $this->addRandomItem();
        }

        $this->genRates = [];
        $rate = $this->oneOfThese([60000, 70000, 80000, 82500, 88750, 95000]);
        app(SalesTaxRates::class)->add(['name' => 'State sales tax', 'rate_millionths' => $rate, 'starts_on' => Dates::addDays($invoicingStart, -400)]);
        $this->genRates[Dates::addDays($invoicingStart, -400)] = $rate;

        // Carried-in invoices and credits, before the start date; the opening entry holds exactly what they leave owed.
        $owed = [];
        $this->genCarriedIn = [];

        foreach ($this->genCustomers as $n => $contact) {
            for ($i = $this->genRandom->getInt(0, 2); $i > 0; $i--) {
                $date = Dates::addDays($invoicingStart, -$this->genRandom->getInt(1, 150));
                $item = ['old' => sprintf('%d-%03d', 900 + $n, count($this->genCarriedIn)), 'contact' => $contact, 'date' => $date, 'due' => Dates::addDays($date, $this->genRandom->getInt(0, 45)), 'amount' => $this->genRandom->getInt(500, 400000)];
                $this->genCarriedIn[] = $item;
                $owed[$contact] = ($owed[$contact] ?? 0) + $item['amount'];
            }
        }

        $credits = [];

        foreach ($this->genCustomers as $contact) {
            if ($this->chanceOf(25)) {
                $credits[] = ['contact' => $contact, 'date' => Dates::addDays($invoicingStart, -$this->genRandom->getInt(1, 60)), 'amount' => $this->genRandom->getInt(100, 50000)];
                $owed[$contact] = ($owed[$contact] ?? 0) - end($credits)['amount'];
            }
        }

        $lines = [new LineInput($this->genBanks[0], $this->genRandom->getInt(100000, 5000000))];
        ksort($owed);

        foreach ($owed as $contact => $amount) {
            if ($amount !== 0) {
                $lines[] = new LineInput($this->genAccounts['receivables'], $amount, $contact);
            }
        }

        $lines[] = new LineInput($this->genAccounts['opening_balance_equity'], -array_sum(array_map(static fn (LineInput $line): int => $line->amountMinor, $lines)));
        app(OpeningEntry::class)->enter($booksStart, $lines, 'Opening balances, generated');

        app(InvoicingSettings::class)->change(['terms_days' => $this->oneOfThese([0, 14, 30, 30, 45]), 'note' => 'Thank you.', 'start_date' => $invoicingStart]);
        app(DocumentNumbers::class)->setNext(DocumentNumbers::INVOICE, $this->genRandom->getInt(1, 5000));

        if ($this->chanceOf(50)) {
            app(DocumentNumbers::class)->setNext(DocumentNumbers::CREDIT_NOTE, $this->genRandom->getInt(1, 300));
        }

        foreach ($this->genCarriedIn as $item) {
            app(CarriedIn::class)->invoice(['contact_id' => $item['contact'], 'old_number' => $item['old'], 'issue_date' => $item['date'], 'due_date' => $item['due'], 'amount_minor' => $item['amount']]);
        }

        foreach ($credits as $credit) {
            app(CarriedIn::class)->credit(['contact_id' => $credit['contact'], 'credit_date' => $credit['date'], 'amount_minor' => $credit['amount'], 'note' => 'Credit carried in'], $this->nextKey());
        }

        $this->genToday = $invoicingStart;
        $this->tickTheClock();
        $this->genLog[] = "seed {$seed}: fiscal year from month {$month}, books start {$booksStart}, invoicing start {$invoicingStart}";
    }

    /** One random step; returns what it did. */
    protected function randomInvoicingStep(): string
    {
        $this->moveTheClock();

        $steps = [
            'invoice' => 20,
            'invoiceRefused' => 7,
            'invoiceAgain' => 3,
            'payment' => 14,
            'paymentRefused' => 6,
            'paymentAgain' => 2,
            'applyCredit' => 5,
            'refund' => 4,
            'creditNote' => 6,
            'writeOff' => 3,
            'void' => 9,
            'voidAgain' => 2,
            'close' => 2,
            'retire' => 2,
            'setup' => 3,
            'carriedIn' => 1,
            'journal' => 2,
        ];

        $pick = $this->genRandom->getInt(1, array_sum($steps));

        foreach ($steps as $step => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                $did = $this->{'gen'.ucfirst($step)}();
                $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
                $this->genLog[] = "{$this->genToday}: {$did}";
                $this->genLog = array_slice($this->genLog, -14);

                return $did;
            }
        }

        throw new \LogicException('No step was chosen.');
    }

    protected function invoicingContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_INVOICING_SEEDS=%d; the last steps:\n  %s)", $what, $this->genSeed, $this->genSeed, implode("\n  ", $this->genLog));
    }

    // ---- Invoices ------------------------------------------------------------------------------------

    private function genInvoice(): string
    {
        $contact = $this->activeCustomer();

        if ($contact === null) {
            $this->addRandomCustomer();

            return 'customer added';
        }

        $date = $this->documentDate();
        $lines = $this->randomInvoiceLines();
        $terms = $this->genRandom->getInt(0, 60);
        $fields = ['contact_id' => $contact, 'issue_date' => $date, 'due_date' => null, 'terms_days' => $terms, 'note' => null, 'memo' => 'Generated', 'lines' => $lines];
        $drafts = app(InvoiceDrafts::class);
        $formKey = $this->chanceOf(40) ? $this->formKey() : null;
        $draft = $drafts->create($fields, $formKey);

        if ($formKey !== null) {
            $this->genFormKeys[] = $formKey;
        }

        if ($this->chanceOf(25)) {
            // Changed before it is issued: every field replaced.
            $lines = $this->randomInvoiceLines();
            $fields = ['lines' => $lines, 'due_date' => $this->chanceOf(50) ? Dates::addDays($date, $this->genRandom->getInt(0, 30)) : null] + $fields;
            $draft = $drafts->update($draft, (int) $draft->version, $fields);
        }

        if ($this->chanceOf(8)) {
            $drafts->discard($draft);
            $this->assertNull(InvoiceDraft::query()->find($draft->id), $this->invoicingContext('a discarded draft is gone'));

            return 'draft discarded';
        }

        $expected = $this->figuresWorkedHere($fields['lines'], $date, $contact);
        $number = $this->nextNumber(DocumentNumbers::INVOICE);
        $real = $this->realThisTime();
        $invoice = $this->expectWritten(fn () => app(Invoices::class)->issue($draft->id, $this->chanceOf(50) ? (int) $draft->version : null), 'issuing a valid draft');
        $this->assertSame(
            [$number, $contact, $date, $fields['due_date'] ?? Dates::addDays($date, $terms), $expected['subtotal'], $expected['taxable'], $expected['exempt'], $expected['tax'], $expected['total']],
            [$invoice->number, (int) $invoice->contact_id, Dates::plain((string) $invoice->issue_date), Dates::plain((string) $invoice->due_date), (int) $invoice->subtotal_minor, (int) $invoice->taxable_minor, (int) $invoice->exempt_minor, (int) $invoice->tax_minor, (int) $invoice->total_minor],
            $this->invoicingContext('the invoice is issued as asked, with the next number and the totals worked here'),
        );
        $this->checkRealPdf($real, (string) $invoice->pdf_sha256);

        return 'issued';
    }

    private function genInvoiceRefused(): string
    {
        $drafts = app(InvoiceDrafts::class);
        $date = $this->documentDate();
        $fields = ['contact_id' => $this->activeCustomer() ?? $this->genCustomers[0], 'issue_date' => $date, 'due_date' => null, 'terms_days' => 30, 'note' => null, 'memo' => null, 'lines' => $this->randomInvoiceLines()];
        $income = $this->oneOfThese($this->genIncome);
        $through = app(Lock::class)->closedThrough();
        $start = (string) app(InvoicingSettings::class)->startDate();

        $faults = [
            'no_lines' => fn (array $f): array => ['lines' => []] + $f,
            'zero_line' => fn (array $f): array => ['lines' => [...$f['lines'], ['item_id' => null, 'description' => 'Nothing', 'quantity' => '1', 'unit_price_minor' => 0, 'account_id' => $income, 'taxable' => false]]] + $f,
            'account_not_income' => fn (array $f): array => ['lines' => [['item_id' => null, 'description' => 'Wrong account', 'quantity' => '1', 'unit_price_minor' => 1000, 'account_id' => $this->genAccounts['expense'], 'taxable' => false]]] + $f,
            'due_before_issue' => fn (array $f): array => ['due_date' => Dates::addDays($date, -1)] + $f,
            'total_not_above_zero' => fn (array $f): array => ['lines' => [['item_id' => null, 'description' => 'Fee', 'quantity' => '1', 'unit_price_minor' => 1000, 'account_id' => $income, 'taxable' => false], ['item_id' => null, 'description' => 'Discount', 'quantity' => '1', 'unit_price_minor' => -1000 - $this->genRandom->getInt(0, 500), 'account_id' => $income, 'taxable' => false]]] + $f,
            'taxable_below_zero' => fn (array $f): array => ['lines' => [['item_id' => null, 'description' => 'Fee', 'quantity' => '1', 'unit_price_minor' => 5000, 'account_id' => $income, 'taxable' => false], ['item_id' => null, 'description' => 'Discount', 'quantity' => '1', 'unit_price_minor' => -1000, 'account_id' => $income, 'taxable' => true]]] + $f,
            'not_a_customer' => fn (array $f): array => ['contact_id' => $this->genVendor] + $f,
            'customer_required' => fn (array $f): array => ['contact_id' => null] + $f,
            'before_invoicing_start' => fn (array $f): array => ['issue_date' => Dates::addDays($start, -$this->genRandom->getInt(1, 30))] + $f,
        ];

        if ($through !== null) {
            $faults['date_in_closed_books'] = fn (array $f): array => ['issue_date' => Dates::addDays($through, -$this->genRandom->getInt(0, 20))] + $f;
        }

        $retired = $this->retiredCustomer();

        if ($retired !== null) {
            $faults['customer_retired'] = fn (array $f): array => ['contact_id' => $retired] + $f;
        }

        $reason = $this->oneOfThese(array_keys($faults));
        $fields = $faults[$reason]($fields);

        if ($reason === 'taxable_below_zero' && $this->customerIsExempt((int) $fields['contact_id'])) {
            $fields['contact_id'] = $this->nonExemptCustomer() ?? $fields['contact_id'];

            if ($this->customerIsExempt((int) $fields['contact_id'])) {
                return 'skipped';
            }
        }

        // A draft may hold any of these faults (section C): it is saved, and issuing it is refused.
        $draft = $drafts->create($fields);
        $before = $this->invoicingSnapshot();
        $this->expectRefusedWithNothingWritten(fn () => app(Invoices::class)->issue($draft->id), $reason, "issuing a draft with {$reason}", $before);
        $drafts->discard($draft);

        // A draft that names an account that is not in the chart is not saved at all.
        if ($this->chanceOf(20)) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => $drafts->create(['lines' => [['item_id' => null, 'description' => 'X', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => 999999, 'taxable' => false]]] + $fields), Reasons::UNKNOWN_ACCOUNT, 'saving a draft that names no account', $before);
        }

        return "refused {$reason}";
    }

    private function genInvoiceAgain(): string
    {
        $issued = DB::table('invoice_drafts')->whereNotNull('issued_invoice_id')->orderBy('id')->pluck('id')->all();

        if ($this->chanceOf(50) && $this->genFormKeys !== []) {
            $key = $this->oneOfThese($this->genFormKeys);
            $first = DB::table('invoice_drafts')->where('form_key', $key)->value('id');

            if ($first !== null) {
                $before = $this->invoicingSnapshot();
                $again = app(InvoiceDrafts::class)->create(['contact_id' => $this->genCustomers[0], 'lines' => []], $key);
                $this->assertSame((int) $first, $again->id, $this->invoicingContext('the same new-invoice form sent again gives the draft it made'));
                $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same form again writes nothing'));

                return 'form sent again';
            }
        }

        if ($issued === []) {
            return $this->genInvoice();
        }

        $draftId = (int) $this->oneOfThese($issued);
        $invoiceId = (int) DB::table('invoice_drafts')->where('id', $draftId)->value('issued_invoice_id');
        $before = $this->invoicingSnapshot();
        $renders = $this->genPdfs->renders + $this->genPdfs->real;
        $again = app(Invoices::class)->issue($draftId);
        $this->assertSame($invoiceId, $again->id, $this->invoicingContext('a draft issued again returns its invoice'));
        $this->assertNothingAtAllWritten($before, $this->invoicingContext('a draft issued again writes nothing'));
        $this->assertSame($renders, $this->genPdfs->renders + $this->genPdfs->real, $this->invoicingContext('a draft issued again renders nothing'));

        // And a change to it is refused: an issued draft does not change.
        $before = $this->invoicingSnapshot();
        $this->expectRefusedWithNothingWritten(fn () => app(InvoiceDrafts::class)->update($draftId, (int) DB::table('invoice_drafts')->where('id', $draftId)->value('version'), ['lines' => []]), Reasons::DRAFT_ISSUED, 'changing an issued draft', $before);

        return 'issued again';
    }

    // ---- Payments, credit, refunds ---------------------------------------------------------------------

    private function genPayment(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $owing = array_values(array_filter($this->genCustomers, fn (int $contact): bool => $this->openInvoicesOn($books, $contact, $date) !== []));
        $contact = $this->oneOfThese($owing !== [] && $this->chanceOf(85) ? $owing : $this->genCustomers);
        $open = $this->openInvoicesOn($books, $contact, $date);
        $mode = $open === [] ? 'credit' : $this->oneOfThese(['exact', 'exact', 'part', 'over', 'several', 'several', 'credit']);
        $applications = [];

        switch ($mode) {
            case 'exact':
            case 'part':
            case 'over':
                $invoice = $this->oneOfThese(array_keys($open));
                $applied = $mode === 'part' ? $this->genRandom->getInt(1, $open[$invoice]) : $open[$invoice];
                $applications[] = ['invoice_id' => $invoice, 'amount_minor' => $applied];
                $amount = $mode === 'over' ? $applied + $this->genRandom->getInt(1, 20000) : $applied;
                break;
            case 'several':
                $amount = 0;

                foreach (array_keys($open) as $invoice) {
                    if ($this->chanceOf(70)) {
                        $applied = $this->chanceOf(70) ? $open[$invoice] : $this->genRandom->getInt(1, $open[$invoice]);
                        $applications[] = ['invoice_id' => $invoice, 'amount_minor' => $applied];
                        $amount += $applied;
                    }
                }

                $amount = max(1, $amount + ($this->chanceOf(20) ? $this->genRandom->getInt(1, 5000) : 0));
                break;
            default:
                $amount = $this->genRandom->getInt(100, 100000);
        }

        $key = $this->nextKey();
        $method = $this->oneOfThese(['cash', 'check', 'card', 'bank_transfer', 'other']);
        $bank = $this->oneOfThese($this->accountsPaymentsGoInto());
        $fields = ['contact_id' => $contact, 'payment_date' => $date, 'amount_minor' => $amount, 'method' => $method, 'reference' => null, 'account_id' => $bank, 'memo' => null, 'applications' => $applications, 'keep_credit' => true];
        $payment = $this->expectWritten(fn () => app(CustomerPayments::class)->record($fields, $key), "a payment ({$mode})");
        $this->genPaymentForms[] = ['key' => $key, 'contact' => $contact, 'amount' => $amount, 'date' => $date, 'method' => $method, 'account' => $bank];

        $rows = DB::table('applications')->where('from_type', 'payment')->where('from_id', $payment->id)->orderBy('id')->get()
            ->map(static fn (object $row): array => ['invoice_id' => (int) $row->invoice_id, 'amount_minor' => (int) $row->amount_minor, 'date' => Dates::plain((string) $row->applied_date)])->all();
        $this->assertSame(
            [$contact, $date, $amount, array_map(static fn (array $a): array => $a + ['date' => $date], $applications)],
            [(int) $payment->contact_id, Dates::plain((string) $payment->payment_date), (int) $payment->amount_minor, $rows],
            $this->invoicingContext("the payment ({$mode}) is recorded and applied exactly as asked"),
        );

        return "payment {$mode}";
    }

    /** @return list<int> what a payment may be received into; the books with a bank add undeposited funds */
    private function accountsPaymentsGoInto(): array
    {
        return $this->genBanks;
    }

    private function genPaymentRefused(): string
    {
        $books = $this->invoicingBooks();
        $contact = $this->oneOfThese($this->genCustomers);
        $date = $this->documentDate();
        $open = $this->openInvoicesOn($books, $contact, $date);
        $base = ['contact_id' => $contact, 'payment_date' => $date, 'amount_minor' => 5000, 'method' => 'check', 'reference' => null, 'account_id' => $this->genBanks[0], 'memo' => null, 'applications' => [], 'keep_credit' => true];
        $faults = [
            Reasons::AMOUNT_NOT_ABOVE_ZERO => ['amount_minor' => -$this->genRandom->getInt(0, 500)] + $base,
            Reasons::ACCOUNT_NOT_BANK => ['account_id' => $this->genAccounts['other_asset']] + $base,
            Reasons::METHOD_INVALID => ['method' => 'barter'] + $base,
            Reasons::NOT_A_CUSTOMER => ['contact_id' => $this->genVendor] + $base,
            Reasons::BEFORE_INVOICING_START => ['payment_date' => Dates::addDays((string) app(InvoicingSettings::class)->startDate(), -1)] + $base,
        ];

        if ($open !== []) {
            $invoice = $this->oneOfThese(array_keys($open));
            $faults[Reasons::APPLICATION_OVER_OPEN_BALANCE] = ['amount_minor' => $open[$invoice] + 1, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => $open[$invoice] + 1]]] + $base;
            $faults[Reasons::APPLICATIONS_OVER_PAYMENT] = ['amount_minor' => max(1, $open[$invoice] - 1), 'applications' => [['invoice_id' => $invoice, 'amount_minor' => $open[$invoice]]]] + $base;
            $faults[Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT] = ['amount_minor' => $open[$invoice] + 100, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => $open[$invoice]]], 'keep_credit' => $this->oneOfThese([false, 'yes', 1])] + $base;
            $invoiceDate = $books['invoices'][$invoice]['date'];

            if ($invoiceDate > $this->firstOpenDate()) {
                $faults[Reasons::APPLICATION_BEFORE_DOCUMENT_DATE] = ['payment_date' => Dates::addDays($invoiceDate, -1), 'amount_minor' => 1, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => 1]]] + $base;
            }

            $other = $this->oneOfThese(array_values(array_diff($this->genCustomers, [$contact])));

            if ($other !== null) {
                $faults[Reasons::INVOICE_OTHER_CUSTOMER] = ['contact_id' => $other, 'amount_minor' => 1, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => 1]]] + $base;
            }
        }

        foreach ($books['invoices'] as $id => $invoice) {
            if (isset($books['voids']['invoice'][$id]) && $invoice['contact'] === $contact && $invoice['date'] <= $date) {
                $faults[Reasons::INVOICE_VOID] = ['amount_minor' => 1, 'applications' => [['invoice_id' => $id, 'amount_minor' => 1]]] + $base;
            } elseif ($this->standingWriteOff($books, $id) !== null && $invoice['contact'] === $contact && $invoice['date'] <= $date) {
                $faults[Reasons::WRITE_OFF_STANDS] = ['amount_minor' => 1, 'applications' => [['invoice_id' => $id, 'amount_minor' => 1]]] + $base;
            }
        }

        if (($through = app(Lock::class)->closedThrough()) !== null && $through >= (string) app(InvoicingSettings::class)->startDate()) {
            $faults[Reasons::DATE_IN_CLOSED_BOOKS] = ['payment_date' => $through] + $base;
        }

        $reason = $this->oneOfThese(array_keys($faults));
        $before = $this->invoicingSnapshot();
        $this->expectRefusedWithNothingWritten(fn () => app(CustomerPayments::class)->record($faults[$reason], $this->nextKey()), $reason, "a payment with {$reason}", $before);

        return "refused payment {$reason}";
    }

    private function genPaymentAgain(): string
    {
        if ($this->genPaymentForms === []) {
            return $this->genPayment();
        }

        $form = $this->oneOfThese($this->genPaymentForms);
        $first = (int) DB::table('customer_payments')->where('request_key', $form['key'])->value('id');
        $before = $this->invoicingSnapshot();
        // The same form sent again, even with an amount changed since, returns the first payment.
        $again = app(CustomerPayments::class)->record(['contact_id' => $form['contact'], 'payment_date' => $form['date'], 'amount_minor' => $form['amount'] + $this->genRandom->getInt(0, 1), 'method' => $form['method'], 'account_id' => $form['account'], 'applications' => [], 'keep_credit' => true], $form['key']);
        $this->assertSame($first, $again->id, $this->invoicingContext('the same payment form sent again returns the first'));
        $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same payment form sent again writes nothing'));

        return 'payment again';
    }

    private function genApplyCredit(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $withCredit = array_values(array_filter($this->genCustomers, fn (int $contact): bool => $this->drawableCreditFrom($books, $contact, $date) > 0 && $this->openInvoicesOn($books, $contact, $date) !== []));

        if ($withCredit === []) {
            return $this->genPayment();
        }

        $contact = $this->oneOfThese($withCredit);
        $credit = $this->drawableCreditFrom($books, $contact, $date);
        $open = $this->openInvoicesOn($books, $contact, $date);
        $invoice = $this->oneOfThese(array_keys($open));
        $fits = min($credit, $open[$invoice]);

        if ($this->chanceOf(25)) {
            [$amount, $reason] = $credit < $open[$invoice] ? [$credit + 1, Reasons::APPLICATION_OVER_CREDIT] : [$open[$invoice] + 1, Reasons::APPLICATION_OVER_OPEN_BALANCE];
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(CreditApplications::class)->apply($contact, ['applied_date' => $date, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => $amount]]], $this->nextKey()), $reason, "applying more credit than {$reason} allows", $before);

            return "refused credit {$reason}";
        }

        $amount = $this->chanceOf(60) ? $fits : $this->genRandom->getInt(1, $fits);
        $beforeIds = (int) DB::table('applications')->max('id');
        $this->expectWritten(fn () => app(CreditApplications::class)->apply($contact, ['applied_date' => $date, 'applications' => [['invoice_id' => $invoice, 'amount_minor' => $amount]]], $this->nextKey()), 'applying credit');
        $rows = DB::table('applications')->where('id', '>', $beforeIds)->orderBy('id')->get();
        $this->assertSame([$amount, [$invoice], [$date]], [(int) $rows->sum('amount_minor'), $rows->pluck('invoice_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all(), $rows->pluck('applied_date')->map(static fn ($d): string => Dates::plain((string) $d))->unique()->values()->all()], $this->invoicingContext('the credit is applied exactly as asked, to the invoice, on the date'));
        $drawn = $rows->map(static fn (object $row): array => [(string) $row->from_type, (int) $row->from_id, (int) $row->amount_minor])->sort()->values()->all();
        $this->assertSame($this->drawsWorkedHere($books, $contact, $date, $amount), $drawn, $this->invoicingContext('applying credit draws the oldest credit first, each source what it has left'));

        return 'credit applied';
    }

    private function genRefund(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $contact = $this->oneOfThese($this->genCustomers);
        $credit = $this->drawableCreditFrom($books, $contact, $date);
        $fields = ['refund_date' => $date, 'account_id' => $this->oneOfThese($this->genBanks), 'method' => 'check', 'reference' => null, 'memo' => null];

        if ($credit <= 0 || $this->chanceOf(25)) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(CustomerRefunds::class)->pay($contact, ['amount_minor' => max(0, $credit) + $this->genRandom->getInt(1, 5000)] + $fields, $this->nextKey()), Reasons::REFUND_OVER_CREDIT, 'a refund of more than the credit', $before);

            return 'refused refund_over_credit';
        }

        $amount = $this->chanceOf(50) ? $credit : $this->genRandom->getInt(1, $credit);
        $refund = $this->expectWritten(fn () => app(CustomerRefunds::class)->pay($contact, ['amount_minor' => $amount] + $fields, $this->nextKey()), 'a refund');
        $this->assertSame([$contact, $amount, $date], [(int) $refund->contact_id, (int) $refund->amount_minor, Dates::plain((string) $refund->refund_date)], $this->invoicingContext('the refund is paid as asked'));

        // Drawn oldest credit first, each source giving what it has left, worked here.
        $draws = DB::table('refund_draws')->where('refund_id', $refund->id)->orderBy('id')->get()
            ->map(static fn (object $row): array => [(string) $row->from_type, (int) $row->from_id, (int) $row->amount_minor])->sort()->values()->all();
        $this->assertSame($this->drawsWorkedHere($books, $contact, $date, $amount), $draws, $this->invoicingContext('the refund draws the oldest credit first, each source what it has left'));

        return 'refunded';
    }

    // ---- Credit notes and write-offs --------------------------------------------------------------

    private function genCreditNote(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $candidates = [];

        foreach ($books['invoices'] as $id => $invoice) {
            if ($invoice['date'] <= $date) {
                $candidates[] = $id;
            }
        }

        if ($candidates === []) {
            return $this->genInvoice();
        }

        $invoiceId = $this->oneOfThese($candidates);
        $invoice = $books['invoices'][$invoiceId];
        $line = $this->oneOfThese($books['invoice_lines'][$invoiceId] ?? [['account' => $this->genIncome[0], 'taxable' => false, 'amount' => 1000]]);
        $price = $this->genRandom->getInt(1, max(1, $this->chanceOf(80) ? (int) ceil(max(1, $line['amount']) * 0.6) : $invoice['total'] + 1000));
        $fields = ['credit_date' => $date, 'reason' => 'Generated credit', 'lines' => [['item_id' => null, 'description' => 'Credit', 'quantity' => '1', 'unit_price_minor' => $price, 'account_id' => $line['account'], 'taxable' => $line['taxable']]]];

        // What it must do, worked here.
        $reasons = [];
        $live = $this->liveCreditNotesOn($books, $invoiceId);
        $taxable = $invoice['exempt'] || ! $line['taxable'] ? 0 : $price;
        $tax = $invoice['kind'] !== 'invoice' ? 0 : self::creditNoteTaxWorkedHere($taxable, $invoice['rate'], $invoice['taxable'] - array_sum(array_column($live, 'taxable')), $invoice['tax'] - array_sum(array_column($live, 'tax')));
        $total = $price + $tax;

        if ($invoice['kind'] !== 'invoice') {
            $reasons[] = Reasons::CARRIED_IN_ITEM;
        }

        if (isset($books['voids']['invoice'][$invoiceId])) {
            $reasons[] = Reasons::INVOICE_VOID;
        }

        if ($this->standingWriteOff($books, $invoiceId) !== null) {
            $reasons[] = Reasons::WRITE_OFF_STANDS;
        }

        if ($invoice['kind'] === 'invoice' && $this->creditNotesFrom($books, $invoiceId, $date) + $total > $invoice['total']) {
            $reasons[] = Reasons::CREDIT_NOTE_OVER_INVOICE;
        }

        $key = $this->nextKey();

        if ($reasons !== []) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(CreditNotes::class)->issue($invoiceId, $fields, $key), $reasons, 'a credit note that must be refused', $before);

            return 'refused credit note '.$reasons[0];
        }

        $applies = max(0, min($total, $this->lowestOpenFrom($books, $invoiceId, $date)));
        $number = $this->nextNumber(DocumentNumbers::CREDIT_NOTE);
        $real = $this->realThisTime();
        $note = $this->expectWritten(fn () => app(CreditNotes::class)->issue($invoiceId, $fields, $key), 'a credit note');
        $applied = (int) DB::table('applications')->where('from_type', 'credit_note')->where('from_id', $note->id)->sum('amount_minor');
        $this->assertSame([$number, $invoiceId, $price, $taxable, $tax, $total, $applies], [$note->number, (int) $note->invoice_id, (int) $note->subtotal_minor, (int) $note->taxable_minor, (int) $note->tax_minor, (int) $note->total_minor, $applied], $this->invoicingContext('the credit note has the next number, the totals and tax worked here, and applies what the invoice has open'));
        $this->checkRealPdf($real, (string) $note->pdf_sha256);

        return $applies < $total ? 'credit note, rest kept as credit' : 'credit note';
    }

    private function genWriteOff(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $invoiceId = $this->oneOfThese(array_keys(array_filter($books['invoices'], static fn (array $invoice): bool => $invoice['date'] <= $date)));

        if ($invoiceId === null) {
            return $this->genInvoice();
        }

        $reasons = [];

        if (isset($books['voids']['invoice'][$invoiceId])) {
            $reasons[] = Reasons::INVOICE_VOID;
        }

        if ($this->standingWriteOff($books, $invoiceId) !== null) {
            $reasons[] = Reasons::WRITE_OFF_STANDS;
        }

        if ($this->lastApplicationTo($books, $invoiceId) > $date) {
            $reasons[] = Reasons::WRITE_OFF_DATE_TOO_EARLY;
        }

        $amount = $this->lowestOpenFrom($books, $invoiceId, $date);

        if ($reasons === [] && $amount <= 0) {
            $reasons[] = Reasons::NOTHING_TO_WRITE_OFF;
        }

        $account = $this->chanceOf(10) ? $this->genIncome[0] : ($this->chanceOf(50) ? null : $this->genAccounts['expense']);

        if ($account === $this->genIncome[0]) {
            $reasons[] = Reasons::ACCOUNT_NOT_EXPENSE;
        }

        $fields = ['write_off_date' => $date, 'reason' => 'Cannot be collected'] + ($account === null ? [] : ['account_id' => $account]);

        if ($reasons !== []) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(WriteOffs::class)->record($invoiceId, $fields, $this->nextKey()), $reasons, 'a write-off that must be refused', $before);

            return 'refused write-off '.$reasons[0];
        }

        $writeOff = $this->expectWritten(fn () => app(WriteOffs::class)->record($invoiceId, $fields, $this->nextKey()), 'a write-off');
        $this->assertSame([$amount, $account ?? $this->genAccounts['bad_debts'], $date], [(int) $writeOff->amount_minor, (int) $writeOff->account_id, Dates::plain((string) $writeOff->write_off_date)], $this->invoicingContext('the write-off takes the lowest open balance from its date, to the account asked'));
        $applied = DB::table('applications')->where('from_type', 'write_off')->where('from_id', $writeOff->id)->get();
        $this->assertSame([[$invoiceId, $amount, $date]], $applied->map(static fn (object $row): array => [(int) $row->invoice_id, (int) $row->amount_minor, Dates::plain((string) $row->applied_date)])->all(), $this->invoicingContext('the write-off applies its amount to the invoice'));

        return 'written off';
    }

    // ---- Voids --------------------------------------------------------------------------------------------

    private function genVoid(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $types = ['invoice' => 'invoices', 'credit_note' => 'credit_notes', 'customer_payment' => 'payments', 'customer_refund' => 'refunds', 'write_off' => 'write_offs'];
        $type = $this->oneOfThese(['invoice', 'invoice', 'credit_note', 'customer_payment', 'customer_payment', 'customer_refund', 'write_off', 'write_off']);
        $ids = array_keys($books[$types[$type]]);

        // Mostly a document not yet void, so most voids go through.
        $notVoid = array_values(array_filter($ids, static fn (int $id): bool => ! isset($books['voids'][$type][$id])));
        $id = $this->oneOfThese($this->chanceOf(85) && $notVoid !== [] ? $notVoid : $ids);

        if ($id === null) {
            return $this->genPayment();
        }

        $reason = $this->chanceOf(5) ? '' : 'Entered by mistake';
        $expected = $this->voidRefusalsWorkedHere($books, $type, $id, $date, $reason);
        $key = $this->nextKey();
        $copy = $type === 'invoice' && $this->chanceOf(30) && ! isset($books['voids'][$type][$id]);
        $call = match ($type) {
            'invoice' => $copy
                ? fn () => app(DocumentVoids::class)->voidAndCopy($id, $date, $reason, $key)
                : fn () => app(DocumentVoids::class)->voidInvoice($id, $date, $reason, $key),
            'credit_note' => fn () => app(DocumentVoids::class)->voidCreditNote($id, $date, $reason, $key),
            'customer_payment' => fn () => app(DocumentVoids::class)->voidPayment($id, $date, $reason, $key),
            'customer_refund' => fn () => app(DocumentVoids::class)->voidRefund($id, $date, $reason, $key),
            'write_off' => fn () => app(DocumentVoids::class)->voidWriteOff($id, $date, $reason, $key),
        };

        if ($expected !== []) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten($call, $expected, "voiding {$type} {$id}", $before);

            return 'refused void '.$expected[0];
        }

        if (isset($books['voids'][$type][$id])) {
            // The same date and reason with a new form: the first void is the answer, and nothing is written.
            $before = $this->invoicingSnapshot();
            $result = $call();
            $this->assertSame((int) DB::table('voids')->where('document_type', $type)->where('document_id', $id)->value('id'), ($copy ? $result->void : $result)->id, $this->invoicingContext('the same void again returns the first'));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same void again writes nothing'));

            return 'void again';
        }

        $standing = $this->standingApplicationsOf($books, $type, $id);
        $result = $this->expectWritten($call, "voiding {$type} {$id}");
        $void = $copy ? $result->void : $result;
        $this->genVoidForms[] = [$type, $id, $date, $reason, $key];
        $released = DB::table('applications')->whereNotNull('releases_application_id')->where('applied_date', $date)->whereIn('releases_application_id', array_keys($standing) ?: [0])->orderBy('releases_application_id')->get()
            ->map(static fn (object $row): array => [(int) $row->releases_application_id, (int) $row->amount_minor])->all();
        $this->assertSame([$type, $id, $date], [(string) $void->document_type, (int) $void->document_id, Dates::plain((string) $void->void_date)], $this->invoicingContext("the void of {$type} {$id} is recorded as asked"));
        $this->assertSame(array_map(static fn (int $applicationId, int $amount): array => [$applicationId, -$amount], array_keys($standing), array_values($standing)), $released, $this->invoicingContext("the void of {$type} {$id} releases every application that stood, on its date"));

        if ($copy) {
            $draft = $result->draft;
            $this->assertSame([$id, null], [(int) $draft->copied_from_invoice_id, $draft->issued_invoice_id], $this->invoicingContext('void and copy gives a new draft copied from the invoice'));

            if ($this->chanceOf(50)) {
                app(InvoiceDrafts::class)->discard($draft);
            } else {
                $view = app(InvoiceDrafts::class)->view($draft);

                if ($view->canIssue()) {
                    $this->expectWritten(fn () => app(Invoices::class)->issue($draft->id), 'issuing a copy');
                } else {
                    app(InvoiceDrafts::class)->discard($draft);
                }
            }

            return 'voided and copied';
        }

        return "voided {$type}";
    }

    private function genVoidAgain(): string
    {
        if ($this->genVoidForms === []) {
            return $this->genVoid();
        }

        [$type, $id, $date, $reason, $key] = $this->oneOfThese($this->genVoidForms);
        $method = ['invoice' => 'voidInvoice', 'credit_note' => 'voidCreditNote', 'customer_payment' => 'voidPayment', 'customer_refund' => 'voidRefund', 'write_off' => 'voidWriteOff'][$type];
        $first = (int) DB::table('voids')->where('document_type', $type)->where('document_id', $id)->value('id');
        $before = $this->invoicingSnapshot();

        if ($this->chanceOf(60)) {
            // The same void again, by the same form or a new one with the same date and reason, returns the first.
            $again = app(DocumentVoids::class)->{$method}($id, $date, $reason, $this->chanceOf(50) ? $key : $this->nextKey());
            $this->assertSame($first, $again->id, $this->invoicingContext('the same void again returns the first'));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same void again writes nothing'));

            return 'void again';
        }

        $this->expectRefusedWithNothingWritten(fn () => app(DocumentVoids::class)->{$method}($id, $date, $reason.' again', $this->nextKey()), Reasons::ALREADY_VOID, 'a second, different void', $before);

        return 'refused already_void';
    }

    // ---- The books --------------------------------------------------------------------------------------

    private function genClose(): string
    {
        $lock = app(Lock::class);
        $fiscalYear = app(FiscalYear::class);
        $through = $lock->closedThrough();
        $last = Dates::monthEnd(Dates::addDays(substr($this->genToday, 0, 8).'01', -1));

        if (($through !== null && $last <= $through) || $last < (string) $lock->booksStart()) {
            return 'nothing to close';
        }

        // Unissued drafts would hold a year close back; the generator leaves none dated in the open books.
        $open = $lock->openYear($through);
        $changes = (int) DB::table('lock_changes')->count();

        if ($open !== null && $last >= $fiscalYear->end($open)) {
            $this->expectWritten(fn () => app(YearClose::class)->close($open), "closing fiscal year {$open}");
            $this->assertSame($fiscalYear->end($open), $lock->closedThrough(), $this->invoicingContext('the year close locks the books through its last day'));
            $did = 'year closed';
        } else {
            $this->expectWritten(fn () => $lock->close($last), "closing the books through {$last}");
            $this->assertSame($last, $lock->closedThrough(), $this->invoicingContext('the books are closed through the month end'));
            $did = 'closed';
        }

        $this->assertSame($changes + 1, (int) DB::table('lock_changes')->count(), $this->invoicingContext('one lock change'));

        // Something dated in the closed books is refused, and writes nothing.
        $closed = (string) $lock->closedThrough();
        $contact = $this->oneOfThese($this->genCustomers);

        if ($closed >= (string) app(InvoicingSettings::class)->startDate()) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(CustomerRefunds::class)->pay($contact, ['refund_date' => $closed, 'amount_minor' => 1, 'account_id' => $this->genBanks[0], 'method' => 'check'], $this->nextKey()), Reasons::DATE_IN_CLOSED_BOOKS, 'a refund dated in closed books', $before);
        }

        return $did;
    }

    private function genRetire(): string
    {
        $retired = $this->retiredCustomer();

        if ($retired !== null && $this->chanceOf(50)) {
            app(Contacts::class)->restore($retired);
            $this->assertNull(DB::table('contacts')->where('id', $retired)->value('retired_at'), $this->invoicingContext('the customer is restored'));

            return 'customer restored';
        }

        $books = $this->invoicingBooks();
        $contact = $this->oneOfThese($this->genCustomers);

        if (DB::table('contacts')->where('id', $contact)->value('retired_at') !== null) {
            return 'already retired';
        }

        $latest = max([$this->genToday, ...$this->customerDates($books, $contact)]);
        $balance = false;

        foreach (array_unique([$this->genToday, $latest]) as $on) {
            $owed = 0;

            foreach ($books['invoices'] as $id => $invoice) {
                $owed += $invoice['contact'] === $contact ? $this->openWorkedHere($books, $id, $on) : 0;
            }

            $balance = $balance || $owed !== 0 || $this->creditWorkedHere($books, $contact, $on) !== 0;
        }

        if ($balance) {
            $before = $this->invoicingSnapshot();
            $this->expectRefusedWithNothingWritten(fn () => app(Contacts::class)->retire($contact), Reasons::CUSTOMER_HAS_BALANCE, 'retiring a customer that owes or holds credit', $before);

            return 'refused customer_has_balance';
        }

        app(Contacts::class)->retire($contact);
        $this->assertNotNull(DB::table('contacts')->where('id', $contact)->value('retired_at'), $this->invoicingContext('the customer is retired'));

        return 'customer retired';
    }

    private function genSetup(): string
    {
        switch ($this->genRandom->getInt(1, 4)) {
            case 1:
                $this->addRandomCustomer();

                return 'customer added';
            case 2:
                $this->addRandomItem();

                return 'item added';
            case 3:
                $starts = Dates::addDays($this->genToday, $this->genRandom->getInt(1, 40));

                if (isset($this->genRates[$starts])) {
                    return 'rate date taken';
                }

                $rate = $this->oneOfThese([60000, 70000, 80000, 82500, 88750, 95000, 101250]);
                app(SalesTaxRates::class)->add(['name' => 'State sales tax from '.$starts, 'rate_millionths' => $rate, 'starts_on' => $starts]);
                $this->genRates[$starts] = $rate;

                return 'rate added';
            default:
                $contact = $this->oneOfThese($this->genCustomers);
                $exempt = $this->chanceOf(30);
                app(Customers::class)->change($contact, ['tax_exempt' => $exempt, 'tax_exempt_note' => $exempt ? 'Resale certificate on file' : null, 'terms_days' => $this->oneOfThese([null, 0, 15, 30])]);

                return 'customer changed';
        }
    }

    private function genCarriedIn(): string
    {
        $start = (string) app(InvoicingSettings::class)->startDate();
        $contact = $this->oneOfThese($this->genCustomers);

        if ($this->genCarriedIn !== [] && $this->chanceOf(50)) {
            $item = $this->oneOfThese($this->genCarriedIn);
            $fields = ['contact_id' => $item['contact'], 'old_number' => $item['old'], 'issue_date' => $item['date'], 'due_date' => $item['due'], 'amount_minor' => $item['amount']];
            $first = (int) DB::table('invoices')->where('kind', 'carried_in')->where('number', $item['old'])->value('id');
            $before = $this->invoicingSnapshot();

            if ($this->chanceOf(50)) {
                $this->assertSame($first, app(CarriedIn::class)->invoice($fields)->id, $this->invoicingContext('the same carried-in invoice again returns the first'));
                $this->assertNothingAtAllWritten($before, $this->invoicingContext('the same carried-in invoice again writes nothing'));

                return 'carried in again';
            }

            $this->expectRefusedWithNothingWritten(fn () => app(CarriedIn::class)->invoice(['amount_minor' => $item['amount'] + 1] + $fields), Reasons::OLD_NUMBER_USED, 'an old number carried in twice', $before);

            return 'refused old_number_used';
        }

        // Anything from the start date on is a document of Anvil's own, not a carried-in item.
        $before = $this->invoicingSnapshot();

        if ($this->chanceOf(50)) {
            $this->expectRefusedWithNothingWritten(fn () => app(CarriedIn::class)->invoice(['contact_id' => $contact, 'old_number' => 'LATE-'.$this->genKey, 'issue_date' => $start, 'due_date' => $start, 'amount_minor' => 100]), Reasons::CARRIED_IN_NOT_BEFORE_START, 'a carried-in invoice from the start date', $before);
        } else {
            $this->expectRefusedWithNothingWritten(fn () => app(CarriedIn::class)->credit(['contact_id' => $contact, 'credit_date' => Dates::addDays($start, $this->genRandom->getInt(0, 30)), 'amount_minor' => 100, 'note' => 'Late'], $this->nextKey()), Reasons::CARRIED_IN_NOT_BEFORE_START, 'a carried-in credit from the start date', $before);
        }

        return 'refused carried_in_not_before_start';
    }

    private function genJournal(): string
    {
        $date = $this->documentDate();
        $amount = $this->genRandom->getInt(100, 50000);
        $source = new Source('generated', ++$this->genKey, 'posted');

        if ($this->chanceOf(50)) {
            // From the invoicing start date receivables move only through documents.
            $before = $this->invoicingSnapshot();
            $contact = $this->oneOfThese($this->genCustomers);
            $this->expectRefusedWithNothingWritten(fn () => app(Posting::class)->post(new EntryInput($source, $date, 'A journal entry to receivables', 'journal', [new LineInput($this->genAccounts['receivables'], $amount, $contact), new LineInput($this->genIncome[0], -$amount)])), Reasons::JOURNAL_TO_RECEIVABLES, 'a journal entry to receivables', $before);

            // And a document's entry is corrected by its void, not by a reversal of its own.
            $entry = DB::table('ledger_entries')->whereIn('source_type', ['invoice', 'customer_payment'])->whereNull('reverses_entry_id')->orderBy('id')->value('id');

            if ($entry !== null && ! DB::table('ledger_entries')->where('reverses_entry_id', $entry)->exists()) {
                $this->expectRefusedWithNothingWritten(fn () => app(Reversal::class)->reverse((int) $entry, max($date, (string) DB::table('ledger_entries')->where('id', $entry)->value('entry_date')), 'Straight reversal'), Reasons::ENTRY_FROM_DOCUMENT, 'a straight reversal of a document entry', $before);
            }

            return 'refused journal_to_receivables';
        }

        $entry = $this->expectWritten(fn () => app(Posting::class)->post(new EntryInput($source, $date, 'Supplies paid', 'journal', [new LineInput($this->genAccounts['expense'], $amount), new LineInput($this->genBanks[0], -$amount)])), 'a journal entry that keeps off receivables');
        $this->assertSame($date, Dates::plain((string) $entry->entry_date), $this->invoicingContext('the journal entry posts on its date'));

        return 'journal posted';
    }

    // ---- What a step must do, worked here -----------------------------------------------------------------

    /**
     * An invoice's figures from the lines sent, by section E's arithmetic worked here.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{subtotal: int, taxable: int, exempt: int, tax: int, total: int}
     */
    private function figuresWorkedHere(array $lines, string $date, int $contact): array
    {
        $subtotal = 0;
        $taxableLines = 0;

        foreach ($lines as $line) {
            $amount = self::lineAmountWorkedHere((string) $line['quantity'], (int) $line['unit_price_minor']);
            $subtotal += $amount;
            $taxableLines += $line['taxable'] ? $amount : 0;
        }

        $exempt = $this->customerIsExempt($contact);
        $rate = null;
        $rates = $this->genRates;
        ksort($rates);

        foreach ($rates as $starts => $millionths) {
            if ($starts <= $date) {
                $rate = $millionths;
            }
        }

        $taxable = $exempt ? 0 : $taxableLines;
        $tax = $taxable > 0 && $rate !== null ? self::taxWorkedHere($taxable, $rate) : 0;

        return ['subtotal' => $subtotal, 'taxable' => $taxable, 'exempt' => $exempt ? $taxableLines : 0, 'tax' => $tax, 'total' => $subtotal + $tax];
    }

    private static function creditNoteTaxWorkedHere(int $taxable, ?int $rate, int $taxableLeft, int $taxLeft): int
    {
        if ($taxable <= 0 || $rate === null) {
            return 0;
        }

        return $taxable >= $taxableLeft ? max(0, $taxLeft) : min(self::taxWorkedHere($taxable, $rate), max(0, $taxLeft));
    }

    /** @return array<int, int> the customer's invoices open on the date and every later date: id => the lowest open balance from it, in id order */
    private function openInvoicesOn(array $books, int $contact, string $date): array
    {
        $open = [];

        foreach ($books['invoices'] as $id => $invoice) {
            if ($invoice['contact'] !== $contact || $invoice['date'] > $date || isset($books['voids']['invoice'][$id]) || $this->standingWriteOff($books, $id) !== null) {
                continue;
            }

            $lowest = $this->lowestOpenFrom($books, $id, $date);

            if ($lowest > 0) {
                $open[$id] = $lowest;
            }
        }

        return $open;
    }

    /** An invoice's total less what is applied to it, on the date and on every later date it changes: the lowest. */
    private function lowestOpenFrom(array $books, int $invoiceId, string $date): int
    {
        $dates = [$date];

        foreach ($books['by']['applied_to'][$invoiceId] ?? [] as $application) {
            if ($application['date'] > $date) {
                $dates[] = $application['date'];
            }
        }

        return min(array_map(fn (string $on): int => $books['invoices'][$invoiceId]['total'] - $this->appliedToWorkedHere($books, $invoiceId, $on), $dates));
    }

    /** The customer's credit on the date and every later date anything of it moves, with $delta($on) added: the lowest. */
    private function lowestCreditFrom(array $books, int $contact, string $date, ?\Closure $delta = null): int
    {
        $dates = [$date, ...array_filter($this->customerDates($books, $contact), static fn (string $on): bool => $on > $date)];

        return min(array_map(fn (string $on): int => $this->creditWorkedHere($books, $contact, $on) + ($delta === null ? 0 : $delta($on)), $dates));
    }

    /**
     * What credit can be drawn on a date (section D, "oldest first"): each
     * payment or credit note gives at most the least it has left on the date
     * and on every later date (nothing on a date before its own or from its
     * void's), and never more than the customer's lowest credit from the date.
     */
    private function drawableCreditFrom(array $books, int $contact, string $date): int
    {
        return min(array_sum(array_column($this->creditLeftFrom($books, $contact, $date), 'left')), $this->lowestCreditFrom($books, $contact, $date));
    }

    /**
     * The customer's payments and credit notes with something to give on a
     * date, oldest first (by date, then when each was recorded, a credit note
     * before a payment, then id), each with the least it has left on the date
     * and on every later date.
     *
     * @return list<array{from: array{0: string, 1: int}, left: int}>
     */
    private function creditLeftFrom(array $books, int $contact, string $date): array
    {
        $dates = [$date, ...array_filter($this->customerDates($books, $contact), static fn (string $on): bool => $on > $date)];
        $sources = [];

        foreach ([['payments', 'customer_payment', 'payment', 'amount', 'recorded_at', 1], ['credit_notes', 'credit_note', 'credit_note', 'total', 'issued_at', 0]] as [$table, $voidType, $fromType, $amount, $at, $rank]) {
            foreach ($books[$table] as $id => $source) {
                if ($source['contact'] !== $contact) {
                    continue;
                }

                $void = $books['voids'][$voidType][$id]['date'] ?? null;
                $left = PHP_INT_MAX;

                foreach ($dates as $on) {
                    if ($source['date'] > $on || ($void !== null && $void <= $on)) {
                        $left = 0;
                        break;
                    }

                    $used = $this->appliedFromWorkedHere($books, "{$fromType}:{$id}", $on);

                    foreach ($books['by']['drawn_from']["{$fromType}:{$id}"] ?? [] as $draw) {
                        $refund = $books['refunds'][$draw['refund']];
                        $voided = $books['voids']['customer_refund'][$draw['refund']]['date'] ?? null;
                        $used += $draw['from'] === [$fromType, $id] && $refund['date'] <= $on && ($voided === null || $voided > $on) ? $draw['amount'] : 0;
                    }

                    $left = min($left, $source[$amount] - $used);
                }

                if ($left > 0) {
                    $sources[] = ['order' => [$source['date'], $source[$at], $rank, $id], 'from' => [$fromType, $id], 'left' => $left];
                }
            }
        }

        usort($sources, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(static fn (array $source): array => ['from' => $source['from'], 'left' => $source['left']], $sources);
    }

    /**
     * What drawing an amount of credit on a date takes from each source, worked
     * here: the oldest first, each giving what it has left, until the amount is met.
     *
     * @return list<array{0: string, 1: int, 2: int}> type, id and amount, sorted
     */
    private function drawsWorkedHere(array $books, int $contact, string $date, int $amount): array
    {
        $draws = [];

        foreach ($this->creditLeftFrom($books, $contact, $date) as $source) {
            $take = min($source['left'], $amount);

            if ($take > 0) {
                $draws[] = [$source['from'][0], $source['from'][1], $take];
                $amount -= $take;
            }
        }

        sort($draws);

        return $draws;
    }

    private function standingWriteOff(array $books, int $invoiceId): ?int
    {
        foreach ($books['write_offs'] as $id => $writeOff) {
            if ($writeOff['invoice'] === $invoiceId && ! isset($books['voids']['write_off'][$id])) {
                return $id;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> the credit notes on an invoice not void now, in id order */
    private function liveCreditNotesOn(array $books, int $invoiceId): array
    {
        return array_values(array_filter($books['credit_notes'], static fn (array $note): bool => $note['invoice'] === $invoiceId && ! isset($books['voids']['credit_note'][$note['id']])));
    }

    /** The most the invoice's live credit notes add up to, on the date or any later date one of them is dated (section D). */
    private function creditNotesFrom(array $books, int $invoiceId, string $date): int
    {
        $notes = $this->liveCreditNotesOn($books, $invoiceId);
        $dates = [$date, ...array_filter(array_column($notes, 'date'), static fn (string $on): bool => $on > $date)];

        return max(array_map(static fn (string $on): int => array_sum(array_map(static fn (array $note): int => $note['date'] <= $on ? $note['total'] : 0, $notes)), $dates));
    }

    private function lastApplicationTo(array $books, int $invoiceId): string
    {
        $last = '0000-00-00';

        foreach ($books['by']['applied_to'][$invoiceId] ?? [] as $application) {
            $last = max($last, $application['date']);
        }

        return $last;
    }

    private function lastApplicationFrom(array $books, string $fromType, int $fromId): string
    {
        $last = '0000-00-00';

        foreach ($books['by']['applied_from']["{$fromType}:{$fromId}"] ?? [] as $application) {
            $last = max($last, $application['date']);
        }

        return $last;
    }

    /** @return array<int, int> the applications to (an invoice) or from (anything else) a document that stand: id => amount, in id order */
    private function standingApplicationsOf(array $books, string $type, int $id): array
    {
        $released = array_flip(array_filter(array_column($books['applications'], 'releases'), static fn (?int $releases): bool => $releases !== null));
        $from = ['credit_note' => 'credit_note', 'customer_payment' => 'payment', 'write_off' => 'write_off'][$type] ?? null;
        $standing = [];

        foreach ($books['applications'] as $applicationId => $application) {
            $ours = $type === 'invoice' ? $application['invoice'] === $id : ($from !== null && $application['from'] === [$from, $id]);

            if ($ours && $application['releases'] === null && ! isset($released[$applicationId])) {
                $standing[$applicationId] = $application['amount'];
            }
        }

        ksort($standing);

        return $standing;
    }

    /**
     * Every reason a void must be refused, worked here (section F).
     *
     * @return list<string>
     */
    private function voidRefusalsWorkedHere(array $books, string $type, int $id, string $date, string $reason): array
    {
        if (isset($books['voids'][$type][$id])) {
            $void = $books['voids'][$type][$id];

            return $void['date'] === $date && $reason === 'Entered by mistake' ? [] : [Reasons::ALREADY_VOID];
        }

        $table = ['invoice' => 'invoices', 'credit_note' => 'credit_notes', 'customer_payment' => 'payments', 'customer_refund' => 'refunds', 'write_off' => 'write_offs'][$type];
        $document = $books[$table][$id];
        $reasons = [];

        if (($document['kind'] ?? 'x') === 'carried_in') {
            $reasons[] = Reasons::CARRIED_IN_ITEM;
        }

        if ($reason === '') {
            $reasons[] = Reasons::REASON_REQUIRED;
        }

        $through = app(Lock::class)->closedThrough();

        if ($through !== null && $date <= $through) {
            $reasons[] = Reasons::DATE_IN_CLOSED_BOOKS;
        }

        $last = match ($type) {
            'invoice' => $this->lastApplicationTo($books, $id),
            'credit_note' => $this->lastApplicationFrom($books, 'credit_note', $id),
            'customer_payment' => $this->lastApplicationFrom($books, 'payment', $id),
            'write_off' => $this->lastApplicationFrom($books, 'write_off', $id),
            default => '0000-00-00',
        };

        if ($date < $document['date']) {
            $reasons[] = Reasons::VOID_BEFORE_DOCUMENT_DATE;
        } elseif ($date < $last) {
            $reasons[] = Reasons::VOID_BEFORE_APPLICATION;
        }

        if ($type === 'invoice') {
            if ($this->liveCreditNotesOn($books, $id) !== []) {
                $reasons[] = Reasons::CREDIT_NOTE_NAMES_INVOICE;
            }

            if ($this->standingWriteOff($books, $id) !== null) {
                $reasons[] = Reasons::WRITE_OFF_STANDS;
            }
        }

        if ($type === 'credit_note' && $document['invoice'] !== null && $this->standingWriteOff($books, $document['invoice']) !== null) {
            $reasons[] = Reasons::WRITE_OFF_STANDS;
        }

        if ($type === 'customer_payment') {
            foreach ($books['applications'] as $application) {
                if ($application['from'] === ['payment', $id] && $this->standingWriteOff($books, $application['invoice']) !== null) {
                    $reasons[] = Reasons::WRITE_OFF_STANDS;
                    break;
                }
            }
        }

        if (in_array($type, ['credit_note', 'customer_payment'], true) && ($document['kind'] ?? 'credit_note') !== 'carried_in') {
            $from = $type === 'credit_note' ? 'credit_note' : 'payment';
            $amount = $type === 'credit_note' ? $document['total'] : $document['amount'];
            $lowest = $this->lowestCreditFrom($books, $document['contact'], max($date, $document['date']), fn (string $on): int => $this->appliedFromWorkedHere($books, "{$from}:{$id}", $on) - $amount);

            if ($lowest < 0) {
                $reasons[] = Reasons::CREDIT_BELOW_ZERO;
            }
        }

        return $reasons;
    }

    // ---- Expectations -----------------------------------------------------------------------------------

    private function expectWritten(\Closure $write, string $what): mixed
    {
        try {
            return $write();
        } catch (Refused $refused) {
            $this->fail($this->invoicingContext("{$what} must go through, but it was refused: ".implode(', ', $refused->reasons()).' ('.implode(' ', array_map(static fn ($r): string => (string) $r->sentence, $refused->refusals())).')'));
        }
    }

    /** @param string|list<string> $reasons each must be among the refusal's reasons */
    private function expectRefusedWithNothingWritten(\Closure $attempt, string|array $reasons, string $what, array $before): void
    {
        $reasons = (array) $reasons;

        try {
            $attempt();
        } catch (Refused $refused) {
            foreach ($reasons as $reason) {
                $this->assertContains($reason, $refused->reasons(), $this->invoicingContext("{$what} is refused as {$reason}, not only as ".implode(', ', $refused->reasons())));
            }

            $this->assertNothingAtAllWritten($before, $this->invoicingContext("{$what}, refused"));

            return;
        }

        $this->fail($this->invoicingContext("{$what} must be refused as ".implode(', ', $reasons).', but it went through'));
    }

    // ---- Helpers -------------------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> one to four lines that issue: positive, sometimes an item's, sometimes with a discount that is not taxable */
    private function randomInvoiceLines(): array
    {
        $lines = [];

        for ($i = $this->genRandom->getInt(1, 4); $i > 0; $i--) {
            $quantity = $this->oneOfThese(['1', '1', '2', '3', '0.5', '1.25', '0.3333', '10', '2.75']);

            if ($this->genItems !== [] && $this->chanceOf(40)) {
                $itemId = $this->oneOfThese(array_keys($this->genItems));
                $item = $this->genItems[$itemId];
                $lines[] = ['item_id' => $itemId, 'description' => 'Item '.$itemId, 'quantity' => $quantity, 'unit_price_minor' => $item['price'], 'account_id' => $item['account'], 'taxable' => $item['taxable']];

                continue;
            }

            $lines[] = ['item_id' => null, 'description' => 'Work '.$this->genRandom->getInt(1, 999), 'quantity' => $quantity, 'unit_price_minor' => $this->genRandom->getInt(100, 250000), 'account_id' => $this->oneOfThese($this->genIncome), 'taxable' => $this->chanceOf(50)];
        }

        if ($this->chanceOf(15)) {
            $untaxed = array_sum(array_map(static fn (array $line): int => self::lineAmountWorkedHere($line['quantity'], $line['unit_price_minor']), $lines));
            $lines[] = ['item_id' => null, 'description' => 'Discount', 'quantity' => '1', 'unit_price_minor' => -$this->genRandom->getInt(1, max(1, intdiv($untaxed, 3))), 'account_id' => $this->oneOfThese($this->genIncome), 'taxable' => false];
        }

        // No line rounds to $0.00.
        return array_values(array_filter($lines, static fn (array $line): bool => self::lineAmountWorkedHere($line['quantity'], $line['unit_price_minor']) !== 0)) ?: [['item_id' => null, 'description' => 'Work', 'quantity' => '1', 'unit_price_minor' => 1000, 'account_id' => $this->genIncome[0], 'taxable' => false]];
    }

    private function addRandomCustomer(): void
    {
        $n = count($this->genCustomers) + 1;
        $contact = app(Contacts::class)->create(['name' => "Customer {$n}", 'is_customer' => true, 'is_vendor' => $this->chanceOf(10), 'email' => "customer{$n}@example.test", 'address' => "{$n} Main Street"]);

        if ($this->chanceOf(15)) {
            app(Customers::class)->change($contact->id, ['tax_exempt' => true, 'tax_exempt_note' => 'Resale certificate on file']);
        }

        $this->genCustomers[] = $contact->id;
    }

    private function addRandomItem(): void
    {
        $n = count($this->genItems) + 1;
        $item = app(Items::class)->create(['name' => "Item {$n}", 'description' => null, 'unit_price_minor' => $this->genRandom->getInt(100, 90000), 'account_id' => $this->oneOfThese($this->genIncome), 'taxable' => $this->chanceOf(50)]);
        $this->genItems[$item->id] = ['account' => (int) $item->account_id, 'price' => (int) $item->unit_price_minor, 'taxable' => (bool) $item->taxable];
    }

    private function customerIsExempt(int $contact): bool
    {
        return (bool) DB::table('contacts')->where('id', $contact)->value('tax_exempt');
    }

    private function nonExemptCustomer(): ?int
    {
        foreach ($this->genCustomers as $contact) {
            if (! $this->customerIsExempt($contact) && DB::table('contacts')->where('id', $contact)->value('retired_at') === null) {
                return $contact;
            }
        }

        return null;
    }

    private function activeCustomer(): ?int
    {
        $active = DB::table('contacts')->whereIn('id', $this->genCustomers)->whereNull('retired_at')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return $this->oneOfThese($active);
    }

    private function retiredCustomer(): ?int
    {
        $id = DB::table('contacts')->whereIn('id', $this->genCustomers)->whereNotNull('retired_at')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** The first date a document may carry: the day after the lock date, or the invoicing start date. */
    private function firstOpenDate(): string
    {
        $through = app(Lock::class)->closedThrough();
        $start = (string) app(InvoicingSettings::class)->startDate();

        return $through === null ? $start : max($start, Dates::addDays($through, 1));
    }

    /** Mostly today; sometimes a few days back, never into closed books or before the start date. */
    private function documentDate(): string
    {
        $first = $this->firstOpenDate();

        if ($first > $this->genToday) {
            return $first;
        }

        return $this->chanceOf(15) ? max($first, Dates::addDays($this->genToday, -$this->genRandom->getInt(1, 20))) : $this->genToday;
    }

    /** The number the next document of a sequence takes, worked from the rows: the sequence's next, prefixed and padded. */
    private function nextNumber(string $key): string
    {
        [$prefix, $padding] = DocumentNumbers::SEQUENCES[$key];
        $next = DB::table('sequences')->where('key', $key)->value('next_number');

        return $prefix.str_pad((string) ($next ?? 1), $padding, '0', STR_PAD_LEFT);
    }

    private function realThisTime(): bool
    {
        $this->genDocuments++;
        $this->genPdfs->realNext = $this->genRealEvery > 0 && $this->genDocuments % $this->genRealEvery === 1;

        return $this->genPdfs->realNext;
    }

    private function checkRealPdf(bool $real, string $hash): void
    {
        $this->genPdfs->realNext = false;

        if ($real) {
            $bytes = (string) file_get_contents(DocumentStore::store()->path($hash));
            $this->assertStringStartsWith('%PDF-', $bytes, $this->invoicingContext('a document rendered for real is a PDF'));
            $this->assertStringContainsString('/Lang (en-US)', $bytes, $this->invoicingContext('a document rendered for real names its language'));
        }
    }

    private function nextKey(): string
    {
        return md5("invoicing {$this->genSeed} ".++$this->genKey);
    }

    private function formKey(): string
    {
        $hex = md5("form {$this->genSeed} ".++$this->genKey);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    private function oneOfThese(array $items): mixed
    {
        $items = array_values($items);

        return $items === [] ? null : $items[$this->genRandom->getInt(0, count($items) - 1)];
    }

    private function chanceOf(int $percent): bool
    {
        return $this->genRandom->getInt(1, 100) <= $percent;
    }

    private function moveTheClock(): void
    {
        if ($this->chanceOf(40)) {
            $this->genToday = Dates::addDays($this->genToday, $this->genRandom->getInt(1, $this->chanceOf(10) ? 45 : 5));
            $this->genSecond = 0;
        }

        $this->tickTheClock();
    }

    private function tickTheClock(): void
    {
        $this->travelTo(CarbonImmutable::parse($this->genToday.' 08:00:00', 'UTC')->addSeconds($this->genSecond++));
    }
}
