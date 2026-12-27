<?php

namespace Tests\Support;

use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Bills\BillPaymentRuns;
use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Bills\PayablesSettings;
use App\Bills\RunPayment;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Contacts\Contacts;
use App\Expenses\Vendors;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\BankMatch;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A seeded, deterministic generator of books with vendor bills, on top of
 * MakesRandomBankBooks: its invoices, expenses and bank, then vendors of its
 * own that are owed something in the ledger, a payables start date, the bills
 * and the credits that amount is, carried in, and random steps through the
 * services only:
 *
 *  - bills of one line or several, on expense and asset accounts, due by the
 *    vendor's terms or a date of their own, now and then dated ahead;
 *  - payments whole, in part, over several bills, with the rest kept, and paid
 *    in advance; payment runs, now and then with a bill whose amount is old;
 *  - credits for a bill and for none, what is held used on bills and taken off
 *    again, and refunds of it out of one credit or several;
 *  - voids of all four, and void and copy of three, the copy recorded as its
 *    form came or changed;
 *  - payments and refunds recorded from the bank's lines, and a payment the
 *    bank sent back; the books closed over all of it;
 *  - vendors retired and restored, terms changed, and every form sent again;
 *  - and what must be refused, which writes nothing: among it a journal
 *    entry, an expense and a vendor's refund that name payables.
 *
 * As the traits below it do, it works out what each step must do before it
 * asks the service, from its own model ($billDocuments, $billApplications);
 * ChecksBillBooks then compares the whole of the books with it.
 *
 * It sits on the bank's books and does not change them: their seeds make the
 * same steps as before. The vendors of bills are its own, so that the steps
 * below, which know nothing of bills, never meet one that is retired.
 *
 * The same seed gives the same steps on every engine and every run.
 */
trait MakesRandomBillBooks
{
    use ChecksBillBooks;
    use MakesRandomBankBooks {
        assertRecorded as private assertRecordedWithNoBills;
        attemptsToRefuse as private expensesToRefuse;
        bankHappens as private bankHappensWithNoBills;
        expenseFields as private expenseFieldsWithPayables;
        explain as private explainWithNoBills;
        fieldsToRecord as private fieldsToRecordWithNoBills;
        moneyMovedByOtherDocuments as private moneyMovedWithNoBills;
    }

    /** The payables start date. */
    private string $billsStart = '';

    /** @var list<int> */
    private array $billVendors = [];

    /** @var list<array{form: array<string, mixed>, key: string, rows: list<int>}> what was used of credits, form by form */
    private array $billUses = [];

    /** @var list<array{form: array<string, mixed>, key: string, payments: list<int|null>}> each run's form and what it made */
    private array $billRuns = [];

    /** @var array<string, int> how many times each refusal of bills was tried */
    protected array $billRefusals = [];

    private int $billNumbers = 0;

    /** Set up the books for a seed. */
    protected function startRandomBillBooks(int $seed): void
    {
        $this->billDocuments = $this->billApplications = $this->billsKept = $this->billVendors = $this->billUses = $this->billRuns = $this->billRefusals = [];
        $this->billNumbers = 0;
        $this->billsStart = '';
        $this->startRandomBankBooks($seed);

        for ($n = $this->genRandom->getInt(3, 5); $n > 0; $n--) {
            $this->billVendors[] = $vendor = app(Contacts::class)->create(['name' => $this->oneOfThese(['Quill', 'ash', 'Marsh', 'Énide']).' Supply '.count($this->billVendors), 'is_customer' => $this->chanceOf(20), 'is_vendor' => true])->id;

            if ($this->chanceOf(60)) {
                app(Vendors::class)->setTerms($vendor, $this->oneOfThese([0, 10, 30, 45]));
            }
        }

        $this->startPayables();
    }

    /** What is owed before the start is in the ledger by journal entry, for some of the vendors; then the date is set, and the same is carried in, bill by bill. */
    private function startPayables(): void
    {
        $this->billsStart = Dates::addDays($this->genToday, $this->genRandom->getInt(1, 6));
        $items = [];

        foreach ($this->billVendors as $vendor) {
            $net = 0;

            foreach ([VendorBill::DOCUMENT_TYPE => $this->genRandom->getInt(0, 3), VendorCredit::DOCUMENT_TYPE => $this->chanceOf(40) ? 1 : 0] as $type => $count) {
                for (; $count > 0; $count--) {
                    $amount = $this->genRandom->getInt(100, 60000);
                    $net += $type === VendorBill::DOCUMENT_TYPE ? $amount : -$amount;
                    $items[] = [$type, ['contact_id' => $vendor, 'number' => 'OLD-'.++$this->billNumbers, self::BILL_KINDS[$type][1] => Dates::addDays($this->billsStart, -$this->genRandom->getInt(1, 120)), 'total_minor' => $amount, 'memo' => null]];
                }
            }

            if ($net !== 0) {
                app(Posting::class)->post(new EntryInput(new Source('generated', ++$this->genKey, 'posted'), $this->genToday, 'Owed before bills', 'journal', [new LineInput($this->genAccounts['payables'], -$net, $vendor), new LineInput($this->genAccounts['expense'], $net)]));
            }
        }

        $start = fn (string $date): Closure => static fn () => app(PayablesSettings::class)->setStartDate($date);
        $this->refusedExactly($this->sendBill(...), [Reasons::NO_PAYABLES_START_DATE], 'a bill before there is a start date', VendorBill::DOCUMENT_TYPE, $this->billFields($this->billVendors[0], $this->genToday), $this->nextKey());

        if (DB::table('ledger_lines')->where('account_id', $this->genAccounts['payables'])->exists()) {
            $this->refusedExactly($start($this->genToday), [Reasons::START_DATE_BEFORE_PAYABLES], 'a start date before what payables hold');
        }

        $this->expectWritten($start($this->billsStart), 'the payables start date');
        $this->genToday = $this->billsStart;
        $this->tickTheClock();

        foreach ($items as [$type, $form]) {
            $key = $this->nextKey();
            $row = $this->expectWritten(fn (): Model => $this->sendBill($type, $form, $key, true), 'carrying in');
            $this->nowABill($type, $form, $row, $key, true);
        }
    }

    /** One random step; returns what it did. No transaction in it may insert a row and be rolled back (R30). */
    protected function randomBillStep(): string
    {
        // The steps of the traits below move the clock and keep the tally themselves, and look for rows rolled back.
        if ($this->chanceOf(38)) {
            return $this->randomBankStep();
        }

        $did = '';
        $back = $this->insertsRolledBackIn(function () use (&$did): void {
            $this->moveTheClock();
            $steps = ['bill' => 18, 'payment' => 13, 'run' => 6, 'credit' => 9, 'use' => 8, 'takeOff' => 5, 'refund' => 6, 'void' => 10, 'voidAndCopy' => 9, 'again' => 6, 'vendor' => 6, 'close' => 2, 'refused' => 18];
            $pick = $this->genRandom->getInt(1, array_sum($steps));

            foreach ($steps as $step => $weight) {
                $pick -= $weight;

                if ($pick <= 0) {
                    $did = $step === 'close' ? $this->genClose() : 'bills: '.$this->{'bills'.ucfirst($step)}();
                    $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
                    $this->genLog[] = "{$this->genToday}: {$did}";
                    $this->genLog = array_slice($this->genLog, -14);

                    return;
                }
            }
        });
        $this->assertSame([], $back, $this->invoicingContext("{$did}: no row was inserted and then rolled back"));

        return $did;
    }

    protected function invoicingContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_BILLS_SEEDS=%d; the last steps:\n  %s)", $what, $this->genSeed, $this->genSeed, implode("\n  ", $this->genLog));
    }

    // ---- What the traits below ask ------------------------------------------------------------------------

    /** What payments of bills and refunds of credits move, and their voids. */
    private function moneyMovedByOtherDocuments(): array
    {
        $moves = $this->moneyMovedWithNoBills();

        foreach ($this->paidByOtherDocuments() as $d) {
            $amount = $d['kind'] === BillPayment::DOCUMENT_TYPE ? -$d['amount'] : $d['amount'];
            $moves[] = [$d['account'], $d['date'], $amount];

            if ($d['void'] !== null) {
                $moves[] = [$d['account'], $d['void'], -$amount];
            }
        }

        return $moves;
    }

    /** @return array<string, array<string, mixed>> */
    private function paidByOtherDocuments(): array
    {
        return array_map(static fn (array $d): array => ['kind' => $d['type'], 'lines' => []] + $d, $this->billsOf(BillPayment::DOCUMENT_TYPE, true) + $this->billsOf(VendorCreditRefund::DOCUMENT_TYPE, true));
    }

    /** @return array<string, array<string, mixed>> */
    private function otherDocumentsWithReceipts(): array
    {
        return $this->billDocuments;
    }

    /** An expense that goes through: from the start date none names payables. */
    private function expenseFields(): array
    {
        $form = $this->expenseFieldsWithPayables();

        foreach ($form['lines'] as $index => $line) {
            if ($line['account_id'] === $this->genAccounts['payables']) {
                $form['lines'][$index]['account_id'] = $this->genAccounts['expense'];
            }
        }

        return $form;
    }

    /** @return array<string, array{0: string, 1: Closure}> */
    private function attemptsToRefuse(): array
    {
        $attempts = $this->expensesToRefuse();
        // Payables take no expense at all now, with a vendor or without: billsToRefuse() tries that.
        unset($attempts['payables with no vendor']);

        return $attempts;
    }

    // ---- Forms --------------------------------------------------------------------------------------------------

    private function firstDayForBills(): string
    {
        return max($this->billsStart, $this->firstOpenDate());
    }

    /** Mostly today, sometimes some days back, and now and then ahead; never into closed books or before the start or the day given. */
    private function billDay(string $from = ''): string
    {
        $day = $this->chanceOf(6) ? Dates::addDays($this->genToday, $this->genRandom->getInt(1, 25)) : $this->documentDate();

        return max($day, $this->firstDayForBills(), $from);
    }

    private function activeBillVendor(): ?int
    {
        return $this->oneOfThese(DB::table('contacts')->whereIn('id', $this->billVendors)->whereNull('retired_at')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /** @return list<array{account_id: int, amount_minor: int, memo: string|null}> one line or several, one of them now and then below zero */
    private function billLines(int $most = 90000): array
    {
        $lines = [];

        for ($n = $this->chanceOf(50) ? 1 : $this->genRandom->getInt(2, 4); $n > 0; $n--) {
            $lines[] = ['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => $this->genRandom->getInt(1, $most), 'memo' => $this->chanceOf(40) ? 'Line '.$this->genRandom->getInt(1, 99) : null];
        }

        if ($this->chanceOf(15)) {
            $lines[] = ['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => -$this->genRandom->getInt(1, $lines[0]['amount_minor']), 'memo' => 'Discount'];
            $lines[0]['amount_minor']++;
        }

        return $lines;
    }

    /** @return array<string, mixed> a bill that goes through */
    private function billFields(int $vendor, string $date): array
    {
        $lines = $this->billLines();

        return [
            'contact_id' => $vendor, 'number' => $this->chanceOf(70) ? 'N-'.++$this->billNumbers : null, 'bill_date' => $date,
            'due_date' => $this->chanceOf(50) ? null : Dates::addDays($date, $this->genRandom->getInt(0, 40)),
            'total_minor' => array_sum(array_column($lines, 'amount_minor')), 'memo' => $this->chanceOf(30) ? 'As ordered' : null, 'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> a payment that goes through, over these bills: vendor_bill id => amount */
    private function billPaymentFields(int $vendor, string $date, array $bills, int $rest): array
    {
        return [
            'contact_id' => $vendor, 'payment_date' => $date, 'account_id' => $this->oneOfThese([...$this->genBanks, ...$this->genBanks, ...$this->expCards]), 'amount_minor' => array_sum($bills) + $rest,
            'method' => $this->oneOfThese(Expense::METHODS), 'reference' => $this->chanceOf(40) ? (string) $this->genRandom->getInt(1000, 9999) : null, 'memo' => null,
            'applications' => array_map(static fn (int $bill, int $amount): array => ['vendor_bill_id' => $bill, 'amount_minor' => $amount], array_keys($bills), $bills),
            'keep_credit' => $rest > 0,
        ];
    }

    /** @return array<string, mixed> a credit that goes through, for a bill or for none, up to an amount */
    private function creditFields(int $vendor, string $date, ?int $bill, int $most): array
    {
        $amount = $this->chanceOf(30) ? $most : $this->genRandom->getInt(1, $most);

        return ['contact_id' => $vendor, 'number' => $this->chanceOf(50) ? 'C-'.$this->genRandom->getInt(1, 999) : null, 'credit_date' => $date, 'vendor_bill_id' => $bill, 'total_minor' => $amount, 'memo' => null, 'lines' => $this->splitOf($amount)];
    }

    /** @param list<array{0: array<string, mixed>, 1: int}> $draws @return array<string, mixed> */
    private function creditRefundFields(int $vendor, string $date, array $draws): array
    {
        return [
            'contact_id' => $vendor, 'refund_date' => $date, 'account_id' => $this->oneOfThese([...$this->genBanks, ...$this->genBanks, ...$this->expCards]), 'amount_minor' => array_sum(array_column($draws, 1)),
            'method' => $this->oneOfThese(Expense::METHODS), 'reference' => null, 'memo' => null, 'draws' => array_map(self::drawOf(...), $draws),
        ];
    }

    /** @param array{0: array<string, mixed>, 1: int} $draw @return array{from_type: string, from_id: int, amount_minor: int} */
    private static function drawOf(array $draw): array
    {
        return ['from_type' => self::BILL_SOURCES[$draw[0]['type']], 'from_id' => $draw[0]['id'], 'amount_minor' => $draw[1]];
    }

    /** @return array<int, int> a vendor's bills owed something on a day and every later one, oldest due first: id => the least owed */
    private function openBillsWorkedHere(int $vendor, string $day): array
    {
        $open = array_filter($this->billsOf(VendorBill::DOCUMENT_TYPE), fn (array $d): bool => $d['contact'] === $vendor && $d['date'] <= $day && $this->lowestFrom($d, $day) > 0);
        uasort($open, static fn (array $a, array $z): int => [$a['due'], $a['date'], $a['id']] <=> [$z['due'], $z['date'], $z['id']]);

        return array_combine(array_column($open, 'id'), array_map(fn (array $d): int => $this->lowestFrom($d, $day), array_values($open)));
    }

    /** @return list<array{0: array<string, mixed>, 1: int}> what a vendor holds on a day and every later one: the payment or the credit, and the least left of it */
    private function heldWorkedHere(int $vendor, string $day): array
    {
        $held = array_filter($this->billSources(), fn (array $d): bool => $d['contact'] === $vendor && $d['date'] <= $day && $this->lowestFrom($d, $day) > 0);

        return array_map(fn (array $d): array => [$d, $this->lowestFrom($d, $day)], array_values($held));
    }

    /** How much more may be credited for a bill: its total, less the credits for it that are not void. */
    private function creditableOn(array $bill): int
    {
        return $bill['amount'] - array_sum(array_column(array_filter($this->billsOf(VendorCredit::DOCUMENT_TYPE), static fn (array $d): bool => ($d['form']['vendor_bill_id'] ?? null) === $bill['id']), 'amount'));
    }

    // ---- Recording ----------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $form */
    private function sendBill(string $type, array $form, string $key, bool $carriedIn = false): VendorBill|VendorCredit|BillPayment|VendorCreditRefund
    {
        return match ($type) {
            VendorBill::DOCUMENT_TYPE => $carriedIn ? app(CarriedIn::class)->bill($form, $key) : app(Bills::class)->record($form, $key),
            VendorCredit::DOCUMENT_TYPE => $carriedIn ? app(CarriedIn::class)->credit($form, $key) : app(VendorCredits::class)->record($form, $key),
            BillPayment::DOCUMENT_TYPE => app(BillPayments::class)->record($form, $key),
            VendorCreditRefund::DOCUMENT_TYPE => app(VendorCreditRefunds::class)->record($form, $key),
        };
    }

    /** Record a form that must go through, check it and put it in the model; a bill's and a credit's has a file with it now and then. @param array<string, mixed> $form @return array<string, mixed> */
    private function recordBillNow(string $type, array $form): array
    {
        $files = in_array($type, [VendorBill::DOCUMENT_TYPE, VendorCredit::DOCUMENT_TYPE], true) && $this->chanceOf(12) ? [$this->randomFile()] : [];
        $key = $this->nextKey();
        $row = $this->expectWritten(fn (): Model => $this->sendBill($type, ['receipts' => $files] + $form, $key), "recording a {$type}");

        return $this->nowABill($type, $form, $row, $key, false, $files);
    }

    /**
     * Check a document just recorded against its form, what it put on bills too, and put it in the model.
     *
     * @param  array<string, mixed>  $form
     * @param  list<array{name: string, bytes: string}>  $files
     * @return array<string, mixed> the model's document
     */
    private function nowABill(string $type, array $form, Model $row, string $key, bool $carriedIn = false, array $files = []): array
    {
        [, $date, $amount] = self::BILL_KINDS[$type];
        $name = "{$type} {$row->id}";
        $this->assertTrue($row->wasRecentlyCreated && ! isset($this->billDocuments[$name]), $this->invoicingContext('a new form makes a new document'));
        $terms = DB::table('contacts')->where('id', $form['contact_id'])->value('vendor_terms_days');
        $on = $this->appliedByTheForm($type, $form);
        $sources = array_flip(self::BILL_SOURCES);
        $document = [
            'type' => $type, 'id' => (int) $row->id, 'form' => $form, 'key' => $key, 'carried' => $carriedIn, 'entry' => $row->entry_id === null ? null : (int) $row->entry_id,
            'contact' => $form['contact_id'], 'date' => $form[$date], 'due' => $type === VendorBill::DOCUMENT_TYPE ? $form['due_date'] ?? Dates::addDays($form[$date], (int) $terms) : null,
            'account' => $form['account_id'] ?? null, 'amount' => $form[$amount], 'void' => null, 'void_key' => null, 'receipts' => [],
            'lines' => array_map(static fn (array $line): array => [$line['account_id'], $line['amount_minor'], $line['memo']], $form['lines'] ?? []),
            'draws' => array_map(static fn (array $draw): array => ["{$sources[$draw['from_type']]} {$draw['from_id']}", $draw['amount_minor']], $form['draws'] ?? []),
        ];
        $this->billDocuments[$name] = $document;
        $this->noteApplications($on, $name, $form[$date], $key);

        // What the tables check does not read: a bill's due date and number, the lines, how money was paid, and the document copied.
        $stored = (array) DB::table(self::BILL_KINDS[$type][0])->where('id', $row->id)->first();
        $copied = 'copied_from_'.$type.'_id';
        $wanted = ['memo' => $form['memo'] ?? null] + match ($type) {
            VendorBill::DOCUMENT_TYPE => ['number' => $form['number'], 'kind' => $carriedIn ? 'carried_in' : 'bill', $copied => $form[$copied] ?? null],
            VendorCredit::DOCUMENT_TYPE => ['number' => $form['number'], 'kind' => $carriedIn ? 'carried_in' : 'vendor_credit', 'vendor_bill_id' => $form['vendor_bill_id'] ?? null, $copied => $form[$copied] ?? null],
            BillPayment::DOCUMENT_TYPE => ['method' => $form['method'], 'reference' => $form['reference'], $copied => $form[$copied] ?? null],
            default => ['method' => $form['method'], 'reference' => $form['reference']],
        };
        $this->assertEquals($wanted, array_intersect_key($stored, $wanted), $this->invoicingContext("{$name} says what its form did"));

        if ($document['due'] !== null) {
            $this->assertSame($document['due'], Dates::plain((string) $stored['due_date']), $this->invoicingContext("{$name} is due as typed, or by the vendor's terms"));
        }

        if ($document['account'] === null) {
            $table = $type === VendorBill::DOCUMENT_TYPE ? 'vendor_bill_lines' : 'vendor_credit_lines';
            $this->assertSame($document['lines'], DB::table($table)->where("{$type}_id", $row->id)->orderBy('line_no')->get()->map(static fn (object $line): array => [(int) $line->account_id, (int) $line->amount_minor, $line->memo])->all(), $this->invoicingContext("{$name}, line by line"));
        }

        foreach (DB::table('receipts')->where('document_type', $type)->where('document_id', $row->id)->orderBy('id')->pluck('id') as $index => $receipt) {
            $this->billDocuments[$name]['receipts'][(int) $receipt] = ['file' => $files[$index], 'standing' => true];
        }

        $this->assertCount(count($files), $this->billDocuments[$name]['receipts'], $this->invoicingContext("the files given are with {$name}"));

        if ($this->chanceOf(12)) {
            $this->sendBillAgain($this->billDocuments[$name]);
        }

        return $this->billDocuments[$name];
    }

    /** What a form puts on bills at once: a payment what it says, a credit for a bill as much as the bill is owed that day and every later one. @return list<array{0: int, 1: int}> */
    private function appliedByTheForm(string $type, array $form): array
    {
        if ($type === BillPayment::DOCUMENT_TYPE) {
            return array_map(static fn (array $row): array => [$row['vendor_bill_id'], $row['amount_minor']], $form['applications']);
        }

        $bill = $type === VendorCredit::DOCUMENT_TYPE ? $form['vendor_bill_id'] ?? null : null;
        $amount = $bill === null ? 0 : min($form['total_minor'], $this->lowestFrom($this->billDocuments["vendor_bill {$bill}"], $form['credit_date']));

        return $amount > 0 ? [[$bill, $amount]] : [];
    }

    /** Check the rows a form wrote, and put them in the model. @param list<array{0: int, 1: int}> $on bill, amount @return list<int> */
    private function noteApplications(array $on, string $from, string $date, string $key, bool $all = true): array
    {
        $rows = DB::table('bill_applications')->where('request_key', $key)->whereNotIn('id', array_keys($this->billApplications) ?: [0])->orderBy('line_no')->limit($all ? 1000 : count($on))->get();
        $this->assertSame($on, $rows->map(static fn (object $row): array => [(int) $row->vendor_bill_id, (int) $row->amount_minor])->all(), $this->invoicingContext("what {$from} put on bills"));

        foreach ($rows as $row) {
            $this->billApplications[(int) $row->id] = ['bill' => (int) $row->vendor_bill_id, 'from' => $from, 'amount' => (int) $row->amount_minor, 'date' => $date, 'key' => $key, 'off' => null];
        }

        return $rows->map(static fn (object $row): int => (int) $row->id)->all();
    }

    private function billsBill(): string
    {
        $vendor = $this->activeBillVendor();

        if ($vendor === null) {
            return $this->billsVendor();
        }

        $form = $this->billFields($vendor, $this->billDay());

        // Another bill with a number the vendor used already, ticked as one.
        $used = $this->oneOfThese(array_filter(array_map(static fn (array $d): ?string => $d['contact'] === $vendor ? $d['form']['number'] : null, $this->billsOf(VendorBill::DOCUMENT_TYPE))));
        $another = $used !== null && $this->chanceOf(6);
        $this->recordBillNow(VendorBill::DOCUMENT_TYPE, $another ? ['number' => $used, 'another_bill' => true] + $form : $form);

        return $another ? 'bill with a number used before' : 'bill'.(count($form['lines']) > 1 ? ' of several lines' : '').($form['due_date'] === null ? ' due by the terms' : '');
    }

    private function billsPayment(): string
    {
        $date = $this->billDay();
        $vendor = $this->oneOfThese(array_filter($this->billVendors, fn (int $id): bool => $this->openBillsWorkedHere($id, $date) !== []));

        if ($vendor === null || $this->chanceOf(10)) {
            $this->recordBillNow(BillPayment::DOCUMENT_TYPE, $this->billPaymentFields($this->oneOfThese($this->billVendors), $date, [], $this->genRandom->getInt(100, 40000)));

            return 'payment in advance';
        }

        $open = $this->openBillsWorkedHere($vendor, $date);
        $some = array_slice($open, 0, $this->genRandom->getInt(1, 3), true);
        $part = $this->chanceOf(35);
        $last = array_key_last($some);
        $some[$last] = $part ? $this->genRandom->getInt(1, $some[$last]) : $some[$last];
        $rest = $this->chanceOf(25) ? $this->genRandom->getInt(1, 20000) : 0;
        $this->recordBillNow(BillPayment::DOCUMENT_TYPE, $this->billPaymentFields($vendor, $date, $some, $rest));

        return 'payment'.($part ? ' in part' : ' in full').(count($some) > 1 ? ' of several bills' : '').($rest > 0 ? ', the rest kept' : '');
    }

    /** A run over the bills of one vendor or several; now and then one bill's amount is of a page that is old, and that vendor alone is refused. */
    private function billsRun(): string
    {
        $date = $this->billDay();
        $bills = [];

        foreach ($this->billVendors as $vendor) {
            foreach ($this->chanceOf(75) ? $this->openBillsWorkedHere($vendor, $date) : [] as $bill => $owed) {
                if ($this->chanceOf(70)) {
                    $bills[$bill] = $owed;
                }
            }
        }

        if ($bills === []) {
            return $this->billsPayment();
        }

        $old = $this->chanceOf(25) ? $this->oneOfThese(array_keys($bills)) : null;
        $off = $this->oneOfThese([1, -1]);
        $form = [
            'payment_date' => $date, 'account_id' => $this->oneOfThese([...$this->genBanks, ...$this->expCards]), 'method' => $this->oneOfThese(['check', 'bank_transfer']), 'memo' => $this->chanceOf(30) ? 'The run' : null,
            'bills' => array_map(static fn (int $bill, int $owed): array => ['vendor_bill_id' => $bill, 'owed_minor' => $owed + ($bill === $old ? $off : 0)], array_keys($bills), $bills),
            'references' => [],
        ];
        $byVendor = [];

        foreach ($bills as $bill => $owed) {
            $byVendor[$this->billDocuments["vendor_bill {$bill}"]['contact']][$bill] = $owed;
        }

        foreach (array_keys($byVendor) as $vendor) {
            $form['references'][$vendor] = $this->chanceOf(60) ? (string) $this->genRandom->getInt(1000, 9999) : null;
        }

        $key = $this->nextKey();
        $done = app(BillPaymentRuns::class)->record($form, $key);
        $this->assertEqualsCanonicalizing(array_keys($byVendor), array_map(static fn (RunPayment $of): int => $of->contactId, $done), $this->invoicingContext('the run answers for each vendor'));
        $refused = null;

        foreach ($done as $of) {
            $own = $byVendor[$of->contactId];

            if ($old !== null && isset($own[$old])) {
                // Of $0.01 that is a cent less, the bill is owed something and nothing would be paid.
                $why = $off > 0 ? Reasons::APPLICATION_OVER_OPEN_BALANCE : Reasons::RUN_PAYS_IN_FULL;
                $this->assertSame([null, [$why]], [$of->payment, array_values(array_unique($of->refused?->reasons() ?? []))], $this->invoicingContext('an amount that is old is refused, for its vendor'));
                $refused = $of->contactId;

                continue;
            }

            $this->assertNotNull($of->payment, $this->invoicingContext('the run pays a vendor whose bills are as shown: '.$of->refused?->getMessage()));
            $paid = $this->billPaymentFields($of->contactId, $date, $own, 0);
            $this->nowABill(BillPayment::DOCUMENT_TYPE, ['account_id' => $form['account_id'], 'method' => $form['method'], 'memo' => $form['memo'], 'reference' => $form['references'][$of->contactId]] + $paid, $of->payment, BillPaymentRuns::requestKey($key, $of->contactId));
        }

        $this->billRuns[] = ['form' => $form, 'key' => $key, 'refused' => $refused, 'payments' => array_map(static fn (RunPayment $of): ?int => $of->payment?->id, $done)];

        return 'run'.(count($done) > 1 ? ' over several vendors' : '').($refused === null ? '' : ', one refused');
    }

    private function billsCredit(): string
    {
        $date = $this->billDay();
        $bill = $this->chanceOf(65) ? $this->oneOfThese(array_filter($this->billsOf(VendorBill::DOCUMENT_TYPE), fn (array $d): bool => $this->creditableOn($d) > 0)) : null;

        if ($bill === null) {
            $this->recordBillNow(VendorCredit::DOCUMENT_TYPE, $this->creditFields($this->oneOfThese($this->billVendors), $date, null, 30000));

            return 'credit for no bill';
        }

        $form = $this->creditFields($bill['contact'], max($date, $bill['date']), $bill['id'], $this->creditableOn($bill));
        $credit = $this->recordBillNow(VendorCredit::DOCUMENT_TYPE, $form);
        $applied = array_sum(array_column($this->applicationsOf($credit), 'amount'));

        return 'credit for a bill'.match (true) {
            $applied === 0 => ' owed nothing', $applied < $credit['amount'] => ', the rest left', default => ''
        }.($bill['carried'] ? ' carried in' : '');
    }

    private function billsUse(): string
    {
        $date = $this->billDay();
        $vendor = $this->oneOfThese(array_filter($this->billVendors, fn (int $id): bool => $this->openBillsWorkedHere($id, $date) !== [] && $this->heldWorkedHere($id, $date) !== []));

        if ($vendor === null) {
            return $this->billsBill();
        }

        $open = $this->openBillsWorkedHere($vendor, $date);
        $uses = [];

        // One source over several bills, or several over one: as far as they go.
        foreach (array_slice($this->heldWorkedHere($vendor, $date), 0, $this->genRandom->getInt(1, 2)) as [$source, $left]) {
            foreach (array_slice($open, 0, $this->genRandom->getInt(1, 2), true) as $bill => $owed) {
                $amount = min($left, $owed);
                $amount = $amount > 1 && $this->chanceOf(30) ? $this->genRandom->getInt(1, $amount) : $amount;

                if ($amount > 0) {
                    $uses[] = [$source, $bill, $amount];
                    $left -= $amount;
                    $open[$bill] -= $amount;
                }
            }
        }

        $form = ['contact_id' => $vendor, 'applied_date' => $date, 'uses' => array_map(static fn (array $use): array => self::drawOf([$use[0], $use[2]]) + ['vendor_bill_id' => $use[1]], $uses)];
        $key = $this->nextKey();
        $made = $this->expectWritten(static fn (): array => app(CreditUses::class)->record($form, $key), 'using what a vendor holds');
        $this->assertCount(count($uses), $made, $this->invoicingContext('a row for each use'));

        foreach ($uses as $index => [$source, $bill, $amount]) {
            $row = $made[$index];
            $this->assertSame([$bill, self::BILL_SOURCES[$source['type']], $source['id'], $amount, $date], [$row->vendor_bill_id, $row->from_type, $row->from_id, $row->amount_minor, Dates::plain((string) $row->applied_date)], $this->invoicingContext('a use is as asked'));
            $this->billApplications[$row->id] = ['bill' => $bill, 'from' => self::nameOf($source), 'amount' => $amount, 'date' => $date, 'key' => $key, 'off' => null];
        }

        $this->billUses[] = ['form' => $form, 'key' => $key, 'rows' => array_map(static fn (BillApplication $row): int => $row->id, $made)];

        return 'use of '.($uses[0][0]['type'] === BillPayment::DOCUMENT_TYPE ? 'a payment\'s rest' : ($uses[0][0]['carried'] ? 'a credit carried in' : 'a credit')).(count($uses) > 1 ? ', several at once' : '');
    }

    private function billsTakeOff(): string
    {
        $id = $this->oneOfThese(array_keys(array_filter($this->billApplications, static fn (array $row): bool => $row['off'] === null)));

        if ($id === null) {
            return $this->billsPayment();
        }

        $row = $this->billApplications[$id];
        $date = $this->billDay($row['date']);
        $key = $this->nextKey();
        $off = static fn (string $reason, string $by): BillApplication => app(CreditUses::class)->takeOff($id, $date, $reason, $by);
        $made = $this->expectWritten(static fn () => $off('The wrong bill', $key), 'taking off a bill what was put on it');
        $this->assertSame([$id, -$row['amount'], $date], [$made->releases_application_id, $made->amount_minor, Dates::plain((string) $made->applied_date)], $this->invoicingContext('it is taken off as asked'));
        $this->billApplications[$id]['off'] = $date;

        if ($this->chanceOf(35)) {
            $this->givesTheFirst($made->id, fn (): int => $this->chanceOf(50) ? $off('Another reason', $key)->id : $off('The wrong bill', $this->nextKey())->id, 'what was taken off');
        }

        $own = $row['key'] === $this->billDocuments[$row['from']]['key'];

        return 'taken off: '.($own ? 'what a '.(str_starts_with($row['from'], BillPayment::DOCUMENT_TYPE) ? 'payment' : 'credit').' put on its bill' : 'a use');
    }

    private function billsRefund(): string
    {
        $date = $this->billDay();
        $vendor = $this->oneOfThese(array_filter($this->billVendors, fn (int $id): bool => $this->heldWorkedHere($id, $date) !== []));

        if ($vendor === null) {
            return $this->billsCredit();
        }

        $draws = array_slice($this->heldWorkedHere($vendor, $date), 0, $this->genRandom->getInt(1, 3));
        $draws[count($draws) - 1][1] = $this->chanceOf(50) ? end($draws)[1] : $this->genRandom->getInt(1, end($draws)[1]);
        $this->recordBillNow(VendorCreditRefund::DOCUMENT_TYPE, $this->creditRefundFields($vendor, $date, $draws));

        return 'refund of '.(count($draws) > 1 ? 'several credits' : ($draws[0][0]['type'] === BillPayment::DOCUMENT_TYPE ? 'a payment\'s rest' : ($draws[0][0]['carried'] ? 'a credit carried in' : 'a credit')));
    }

    // ---- Voids --------------------------------------------------------------------------------------------------

    /** @return list<string> every reason a void of a document on a day is refused, worked from the model and the bank's rows */
    private function billVoidRefusals(array $d, string $date, bool $withTheBank = true): array
    {
        if ($d['void'] !== null) {
            return [Reasons::ALREADY_VOID];
        }

        $through = app(Lock::class)->closedThrough();
        $reasons = [
            $d['carried'] ? Reasons::CARRIED_IN_ITEM : null,
            $through !== null && $date <= $through ? Reasons::DATE_IN_CLOSED_BOOKS : null,
            $date < $d['date'] ? Reasons::VOID_BEFORE_DOCUMENT_DATE : null,
        ];
        $rows = $this->applicationsOf($d);
        $last = $rows === [] ? '' : max(array_map(static fn (array $row): string => max($row['date'], (string) $row['off']), $rows));
        $standing = array_filter($rows, static fn (array $row): bool => $row['off'] === null);

        if ($d['type'] === VendorBill::DOCUMENT_TYPE) {
            $reasons[] = $standing !== [] ? Reasons::BILL_HAS_APPLICATIONS : ($date < $last ? Reasons::VOID_BEFORE_APPLICATION : null);
        } elseif ($d['type'] !== VendorCreditRefund::DOCUMENT_TYPE) {
            $refunds = array_column($this->drawsOf($d), 'refund');
            $reasons[] = $date >= $d['date'] && $date < $last ? Reasons::VOID_BEFORE_APPLICATION : null;
            $reasons[] = match (true) {
                in_array(null, array_column($refunds, 'void'), true) => Reasons::CREDIT_WAS_REFUNDED,
                $refunds !== [] && $date < max(array_column($refunds, 'void')) => Reasons::VOID_BEFORE_REFUND_VOID,
                default => null,
            };
        }

        return array_values(array_unique([...array_filter($reasons), ...($withTheBank && $d['entry'] !== null ? $this->bankHolds($this->bankRows(), $d['entry']) : [])]));
    }

    private function sendBillVoid(array $d, string $date, string $reason, string $key): DocumentVoid
    {
        $voids = app(BillVoids::class);

        return match ($d['type']) {
            VendorBill::DOCUMENT_TYPE => $voids->voidBill($d['id'], $date, $reason, $key),
            BillPayment::DOCUMENT_TYPE => $voids->voidPayment($d['id'], $date, $reason, $key),
            VendorCredit::DOCUMENT_TYPE => $voids->voidCredit($d['id'], $date, $reason, $key),
            default => $voids->voidRefund($d['id'], $date, $reason, $key),
        };
    }

    /** A day on which a document can be voided if it can at all: after everything of it. */
    private function voidDay(array $d): string
    {
        return $this->billDay(max([$d['date'], ...($d['type'] === VendorCreditRefund::DOCUMENT_TYPE ? [] : $this->daysOf($d))]));
    }

    private function billsVoid(): string
    {
        $type = $this->oneOfThese(array_keys(self::BILL_KINDS));
        $d = $this->oneOfThese(array_filter($this->billsOf($type), fn (array $d): bool => $this->billVoidRefusals($d, $this->voidDayAtLeast($d)) === []));

        if ($d === null) {
            return $this->billsBill();
        }

        $this->voidBillNow($d, fn (string $date, string $key): DocumentVoid => $this->sendBillVoid($d, $date, 'Entered by mistake', $key));

        return "voided {$type}".($type !== VendorBill::DOCUMENT_TYPE && $type !== VendorCreditRefund::DOCUMENT_TYPE && $this->applicationsOf($d) !== [] ? ', taken off its bills' : '');
    }

    private function voidDayAtLeast(array $d): string
    {
        return max($this->firstDayForBills(), $this->genToday, $d['date'], ...($d['type'] === VendorCreditRefund::DOCUMENT_TYPE ? [] : $this->daysOf($d)));
    }

    /**
     * Void a document that may be voided, and put it in the model: what it had on bills is taken off them that day.
     *
     * @param  Closure(string, string): mixed  $void  the call, given the date and the key: a void, or a void and its copy
     */
    private function voidBillNow(array $d, Closure $void): mixed
    {
        $date = $this->voidDay($d);
        $key = $this->nextKey();
        $made = $this->expectWritten(static fn () => $void($date, $key), 'voiding '.self::nameOf($d));
        $row = $made instanceof DocumentVoid ? $made : $made->void;
        $this->assertSame([$d['type'], $d['id'], $date], [$row->document_type, $row->document_id, Dates::plain((string) $row->void_date)], $this->invoicingContext('the void is recorded as asked'));
        $this->nowVoid($d, $date, $key);

        if ($this->chanceOf(30)) {
            $this->givesTheFirst($row->id, fn (): int => $this->chanceOf(50) ? $this->sendBillVoid($d, $date, 'Whatever it says', $key)->id : $this->sendBillVoid($d, $date, 'Entered by mistake', $this->nextKey())->id, 'a void');
        }

        return $made;
    }

    private function nowVoid(array $d, string $date, string $key): void
    {
        $this->billDocuments[self::nameOf($d)]['void'] = $date;
        $this->billDocuments[self::nameOf($d)]['void_key'] = $key;

        foreach ($d['type'] === VendorBill::DOCUMENT_TYPE ? [] : $this->applicationsOf($d) as $id => $row) {
            $this->billApplications[$id]['off'] ??= $date;
        }
    }

    private function billsVoidAndCopy(): string
    {
        $type = $this->oneOfThese([VendorBill::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE, VendorCredit::DOCUMENT_TYPE]);
        $d = $this->oneOfThese(array_filter($this->billsOf($type), fn (array $d): bool => $this->billVoidRefusals($d, $this->voidDayAtLeast($d)) === []));

        if ($d === null) {
            return $this->billsPayment();
        }

        // What its own form put on bills and still stands is what the void takes off them, and what the copy pays again.
        $own = array_values(array_filter($this->applicationsOf($d), static fn (array $row): bool => $row['off'] === null && $row['key'] === $d['key']));
        $made = $this->voidBillNow($d, static fn (string $date, string $key) => app(BillVoids::class)->voidAndCopy(match ($type) {
            VendorBill::DOCUMENT_TYPE => VendorBill::query()->findOrFail($d['id']),
            BillPayment::DOCUMENT_TYPE => BillPayment::query()->findOrFail($d['id']),
            default => VendorCredit::query()->findOrFail($d['id']),
        }, $date, 'Entered by mistake', $key));
        $form = $made->form;
        $dated = self::BILL_KINDS[$type][1];
        $void = Dates::plain((string) $made->void->void_date);
        $through = (string) app(Lock::class)->closedThrough();
        $kept = $type !== VendorBill::DOCUMENT_TYPE && $own !== [] ? max($d['date'], $void) : $d['date'];
        $kept = $kept > $through ? $kept : $this->genToday;
        $want = [$dated => $kept, "copied_from_{$type}_id" => $d['id']] + match ($type) {
            VendorBill::DOCUMENT_TYPE => ['due_date' => max($kept, $d['due'])],
            BillPayment::DOCUMENT_TYPE => ['applications' => array_map(static fn (array $row): array => ['vendor_bill_id' => $row['bill'], 'amount_minor' => $row['amount']], $own), 'keep_credit' => array_sum(array_column($own, 'amount')) < $d['amount']],
            default => [],
        } + array_diff_key($d['form'], ['another_bill' => true]);
        ksort($want);
        ksort($form);
        $this->assertSame($want, $form, $this->invoicingContext('the copy starts as the voided document was, on a day its bills have room for it'));

        $retired = $type === VendorBill::DOCUMENT_TYPE && DB::table('contacts')->where('id', $d['contact'])->value('retired_at') !== null;
        $twice = $type === VendorBill::DOCUMENT_TYPE && $this->hasTheNumber($d['contact'], $form['number']);

        // The form may be left. Recorded as it came, it goes through: nothing was put right but the void itself.
        if ($retired || $twice || $form[$dated] <= $through || $this->chanceOf(15)) {
            return "voided {$type}, the copy left";
        }

        $changed = $this->chanceOf(40);

        if ($changed && $type === BillPayment::DOCUMENT_TYPE) {
            $form['account_id'] = $this->oneOfThese(array_diff([...$this->genBanks, ...$this->expCards], [$form['account_id']]));
        } elseif ($changed) {
            $form['lines'][0]['account_id'] = $this->oneOfThese($this->expLineAccounts);
        }

        $copy = $this->recordBillNow($type, $form);

        if ($type === VendorCredit::DOCUMENT_TYPE) {
            $this->assertGreaterThanOrEqual(array_sum(array_column($own, 'amount')), array_sum(array_column($this->applicationsOf($copy), 'amount')), $this->invoicingContext('a credit\'s copy is on its bill for what the voided one was'));
        }

        return "voided and copied {$type}".($changed ? ', changed' : ', as it came');
    }

    private function hasTheNumber(int $vendor, ?string $number): bool
    {
        return $number !== null && array_filter($this->billsOf(VendorBill::DOCUMENT_TYPE), static fn (array $d): bool => $d['contact'] === $vendor && $d['form']['number'] === $number) !== [];
    }

    // ---- The same form again --------------------------------------------------------------------------------------

    /** Sent again, whatever else it now says, a form gives what it made, and nothing is written. @param Closure(): mixed $again */
    private function givesTheFirst(mixed $first, Closure $again, string $what): void
    {
        $before = $this->invoicingSnapshot();
        $this->assertSame($first, $this->expectWritten($again, "{$what}, again"), $this->invoicingContext("{$what} asked for again gives the first"));
        $this->assertNothingAtAllWritten($before, $this->invoicingContext("{$what} asked for again writes nothing"));
    }

    private function sendBillAgain(array $d): void
    {
        $form = $this->chanceOf(50) ? $d['form'] : [self::BILL_KINDS[$d['type']][2] => 1, 'memo' => 'Changed', 'applications' => [], 'draws' => [], 'lines' => []] + $d['form'];
        $this->givesTheFirst($d['id'], fn (): int => $this->sendBill($d['type'], $form, $d['key'], $d['carried'])->id, 'a '.$d['type']);
    }

    private function billsAgain(): string
    {
        $what = $this->oneOfThese(['document', 'document', 'use', 'run', 'void']);

        if ($what === 'use' && $this->billUses !== []) {
            $use = $this->oneOfThese($this->billUses);
            $this->givesTheFirst($use['rows'], static fn (): array => array_map(static fn (BillApplication $row): int => $row->id, app(CreditUses::class)->record($use['form'], $use['key'])), 'a use');

            return 'use sent again';
        }

        // One with a vendor that was refused could go through now.
        $runs = array_filter($this->billRuns, static fn (array $run): bool => $run['refused'] === null);

        if ($what === 'run' && $runs !== []) {
            $run = $this->oneOfThese($runs);
            $this->givesTheFirst($run['payments'], static fn (): array => array_map(static fn (RunPayment $of): ?int => $of->payment?->id, app(BillPaymentRuns::class)->record($run['form'], $run['key'])), 'a run');

            return 'run sent again';
        }

        $void = $what !== 'void' ? null : $this->oneOfThese(array_filter($this->billDocuments, static fn (array $d): bool => $d['void_key'] !== null));

        if ($void !== null) {
            $first = (int) DB::table('voids')->where('document_type', $void['type'])->where('document_id', $void['id'])->value('id');
            $this->givesTheFirst($first, fn (): int => $this->sendBillVoid($void, $this->genToday, 'Whatever it says', $void['void_key'])->id, 'a void');

            return 'void sent again';
        }

        $d = $this->oneOfThese($this->billDocuments);

        if ($d === null) {
            return $this->billsBill();
        }

        $this->sendBillAgain($d);

        return "{$d['type']} sent again".($d['carried'] ? ', carried in' : '');
    }

    // ---- Vendors --------------------------------------------------------------------------------------------------

    /** A vendor retired, which goes only while it is owed nothing and holds nothing; one brought back; or its terms changed. */
    private function billsVendor(): string
    {
        $retired = DB::table('contacts')->whereIn('id', $this->billVendors)->whereNotNull('retired_at')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        if ($retired !== [] && $this->chanceOf(60)) {
            app(Contacts::class)->restore($this->oneOfThese($retired));

            return 'vendor restored';
        }

        $vendor = $this->oneOfThese($this->billVendors);

        if ($this->chanceOf(25)) {
            app(Vendors::class)->setTerms($vendor, $this->oneOfThese([null, 0, 14, 30, 60]));

            return 'terms changed';
        }

        // One that can go is looked for half the time: most are owed something.
        $free = array_values(array_filter($this->billVendors, fn (int $id): bool => ! $this->hasBalance($id) && ! in_array($id, $retired, true)));
        $vendor = $free !== [] && $this->chanceOf(50) ? $this->oneOfThese($free) : $vendor;

        if (in_array($vendor, $retired, true)) {
            return 'vendor retired already';
        }

        $retire = static fn () => app(Contacts::class)->retire($vendor);

        if ($this->hasBalance($vendor)) {
            $this->refusedExactly($retire, [Reasons::VENDOR_HAS_BALANCE], 'retiring a vendor that is owed or holds something');

            return 'refused a vendor retired';
        }

        $this->expectWritten($retire, 'retiring a vendor');

        return 'vendor retired';
    }

    private function hasBalance(int $vendor): bool
    {
        return isset($this->vendorsOn($this->genToday)[$vendor]) || isset($this->vendorsOn(max($this->genToday, (string) $this->lastDayOf($vendor)))[$vendor]);
    }

    // ---- The bank -------------------------------------------------------------------------------------------------

    /** Days at the bank, and now and then money for a vendor that is not in the books yet: a bill paid, a credit sent back, a payment returned. */
    private function bankHappens(): string
    {
        $did = $this->bankHappensWithNoBills();
        $b = $this->bankRows();

        foreach ($b['starts'] as $account => $start) {
            $ends = array_column($b['statements'][$account] ?? [], 'end');
            $after = Dates::addDays($ends === [] ? $start['date'] : max($ends), 1);

            if ($after > $this->genToday || $this->billsStart === '') {
                continue;
            }

            $day = fn (string $from = ''): string => min($this->genToday, max($from, $after, Dates::addDays($this->genToday, -$this->genRandom->getInt(0, 4))));
            $vendor = $this->oneOfThese($this->billVendors);
            $open = $this->openBillsWorkedHere($vendor, $this->genToday);
            $held = $this->heldWorkedHere($vendor, $this->genToday);

            if ($open !== [] && $this->chanceOf(35)) {
                $this->atTheBank($account, $day(), -$this->oneOfThese($open), 'VENDOR PAID');
            }

            if ($held !== [] && $this->chanceOf(45)) {
                $this->atTheBank($account, $day(), $this->oneOfThese(array_column($held, 1)), 'VENDOR SENT BACK');
            }

            $paid = $this->oneOfThese(array_filter($this->billsOf(BillPayment::DOCUMENT_TYPE), fn (array $d): bool => $d['account'] === $account && $d['date'] <= $this->genToday && ! isset($this->bankKnows[self::nameOf($d)])));

            if ($paid !== null && $this->chanceOf(35)) {
                $this->bankKnows[self::nameOf($paid)] = true;
                $this->atTheBank($account, $day($paid['date']), $paid['amount'], 'PAYMENT RETURNED');
                $this->bankTruth[$account][$this->bankCount]['bill_payment'] = $paid['id'];
            }
        }

        return $did;
    }

    private function explain(int $id): string
    {
        $b = $this->bankRows();
        $payment = $this->bankTruth[$b['lines'][$id]['account']][$this->bankLineIs[$id]]['bill_payment'] ?? null;

        return ($payment === null ? null : $this->takeBackBillPayment($id, $payment)) ?? $this->explainWithNoBills($id);
    }

    /** The bank sent a payment of bills back: through its own door, or, when it may not be voided that day, refused for exactly that. */
    private function takeBackBillPayment(int $id, int $payment): ?string
    {
        $date = $this->bankRows()['lines'][$id]['date'];
        $d = $this->billDocuments[BillPayment::DOCUMENT_TYPE." {$payment}"];

        // Voided by hand meanwhile: then the line is something else.
        if ($d['void'] !== null) {
            return null;
        }

        $attempt = $this->attemptOf($id);
        $record = static fn (): BankMatch => app(ReturnedPayments::class)->record($id, BillPayment::query()->findOrFail($payment), $attempt);
        $reasons = $this->billVoidRefusals($d, $date, false);

        if ($reasons !== []) {
            $this->refusedExactly($record, $reasons, "bill payment {$payment} sent back");
            $this->genTally['refused return of a bill payment'] = ($this->genTally['refused return of a bill payment'] ?? 0) + 1;

            return null;
        }

        $match = $this->expectWritten($record, "bill payment {$payment} sent back");
        $this->assertSame([[$id], 'returned', 'void'], [$this->bankRows()['matches'][$match->id]['bank'], $match->made, $match->document_type], $this->invoicingContext('the return is matched to its line'));
        $void = DocumentVoid::query()->findOrFail($match->document_id);
        $this->assertSame([$d['type'], $payment, $date, ReturnedPayments::REASON], [$void->document_type, $void->document_id, Dates::plain((string) $void->void_date), $void->reason], $this->invoicingContext('a payment sent back is void on the bank\'s day'));
        $this->nowVoid($d, $date, $void->request_key);
        $this->sentAgain(static fn (): int => $record()->id, $match->id, 'a returned payment of bills');

        return 'bill payment returned';
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>|null
     */
    private function fieldsToRecord(RecordAs $kind, array $line, string $date): ?array
    {
        if ($kind !== RecordAs::BillPayment && $kind !== RecordAs::VendorCreditRefund) {
            return $this->fieldsToRecordWithNoBills($kind, $line, $date);
        }

        if ($date < $this->billsStart) {
            return null;
        }

        $cents = abs($line['amount']);
        $bank = ['account_id' => $line['account'], 'amount_minor' => $cents, 'reference' => null, 'memo' => 'From the bank', 'method' => 'other'];

        if ($kind === RecordAs::BillPayment) {
            // The vendor owed exactly that much, if there is one; what is over is kept with it.
            $exact = array_filter($this->billVendors, fn (int $id): bool => in_array($cents, $this->openBillsWorkedHere($id, $date), true));
            $vendor = $this->oneOfThese($exact ?: $this->billVendors);
            $left = $cents;
            $bills = [];

            foreach ($this->openBillsWorkedHere($vendor, $date) as $bill => $owed) {
                if ($left > 0) {
                    $bills[$bill] = min($left, $owed);
                    $left -= $bills[$bill];
                }
            }

            return $bank + $this->billPaymentFields($vendor, $date, $bills, $left);
        }

        $vendor = $this->oneOfThese(array_filter($this->billVendors, fn (int $id): bool => array_sum(array_column($this->heldWorkedHere($id, $date), 1)) >= $cents));

        if ($vendor === null) {
            return null;
        }

        $left = $cents;
        $draws = [];

        foreach ($this->heldWorkedHere($vendor, $date) as [$source, $has]) {
            if ($left > 0) {
                $draws[] = [$source, min($left, $has)];
                $left -= min($left, $has);
            }
        }

        return $bank + $this->creditRefundFields($vendor, $date, $draws);
    }

    /** @param array<string, mixed> $form */
    private function assertRecorded(BankMatch $match, int $line, RecordAs $kind, array $form, int $attempt, ?int $rule = null): void
    {
        if ($kind !== RecordAs::BillPayment && $kind !== RecordAs::VendorCreditRefund) {
            $this->assertRecordedWithNoBills($match, $line, $kind, $form, $attempt, $rule);

            return;
        }

        $b = $this->bankRows();
        $of = $b['matches'][$match->id];
        $this->assertSame([[$line], 'recorded', $b['lines'][$line]['amount'], $kind->value], [$of['bank'], $match->made, array_sum(array_map(static fn (int $money): int => $b['money'][$money]['amount'], $of['ledger'])), $match->document_type], $this->invoicingContext('what was recorded is matched to its line'));
        $row = $kind === RecordAs::BillPayment ? BillPayment::query()->findOrFail($match->document_id) : VendorCreditRefund::query()->findOrFail($match->document_id);
        $row->wasRecentlyCreated = true;
        $this->nowABill($kind->value, $form, $row, $match->request_key);
    }

    // ---- What must be refused ----------------------------------------------------------------------------------------

    /**
     * Refused for exactly these reasons, with nothing written.
     *
     * @param  list<string>  $reasons
     */
    private function refusedExactly(Closure $attempt, array $reasons, string $what, mixed ...$with): void
    {
        $before = $this->invoicingSnapshot();

        try {
            $attempt(...$with);
        } catch (Refused $refused) {
            $this->assertEqualsCanonicalizing($reasons, array_values(array_unique($refused->reasons())), $this->invoicingContext("{$what} is refused for exactly that"));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext("{$what}, refused"));

            return;
        }

        $this->fail($this->invoicingContext("{$what} must be refused as ".implode(', ', $reasons).', but it went through'));
    }

    /** One attempt that must be refused, the one tried least so far of those the books have something for. */
    private function billsRefused(): string
    {
        $attempts = $this->billsToRefuse();
        $tried = array_map(fn (string $name): int => $this->billRefusals[$name] ?? 0, array_combine(array_keys($attempts), array_keys($attempts)));
        $name = $this->oneOfThese(array_keys($tried, min($tried), true));
        [$reasons, $attempt] = $attempts[$name];
        $this->genLog[] = "{$this->genToday}: trying {$name}";
        $this->refusedExactly($attempt, $reasons, $name);
        $this->billRefusals[$name] = $tried[$name] + 1;

        return "refused {$name}";
    }

    /** @return array<string, array{0: list<string>, 1: Closure}> what is tried => every reason it must be refused for, and the attempt */
    private function billsToRefuse(): array
    {
        $key = $this->nextKey();
        $first = $this->firstDayForBills();
        $through = app(Lock::class)->closedThrough();
        $day = max($first, $this->genToday);
        $vendor = $this->activeBillVendor() ?? $this->billVendors[0];
        $retired = DB::table('contacts')->whereIn('id', $this->billVendors)->whereNotNull('retired_at')->orderBy('id')->value('id');
        $active = DB::table('contacts')->where('id', $vendor)->value('retired_at') === null;
        $form = ['number' => null] + $this->billFields($vendor, $day);
        $bill = fn (array $changes): Closure => fn () => $this->sendBill(VendorBill::DOCUMENT_TYPE, $changes + $form, $key);
        $pay = fn (array $form, array $changes = []): Closure => fn () => $this->sendBill(BillPayment::DOCUMENT_TYPE, $changes + $form, $key);
        $advance = $this->billPaymentFields($vendor, $day, [], 500);
        $payables = $this->genAccounts['payables'];
        $amount = $this->genRandom->getInt(1, 9000);
        $expense = ['expense_date' => $day] + $this->expenseFields();
        $onPayables = ['amount_minor' => $amount, 'contact_id' => $vendor, 'lines' => [['account_id' => $payables, 'amount_minor' => $amount, 'memo' => null]]];
        $journal = fn (int $sign): Closure => fn () => app(Posting::class)->post(new EntryInput(new Source('generated', ++$this->genKey, 'posted'), $day, 'To payables', 'journal', [new LineInput($payables, $sign * $amount, $vendor), new LineInput($this->genAccounts['expense'], -$sign * $amount)]));

        $attempts = [
            'a journal entry that raises payables' => [[Reasons::PAYABLES_ONLY_THROUGH_BILLS], $journal(-1)],
            'a journal entry that lowers payables' => [[Reasons::PAYABLES_ONLY_THROUGH_BILLS], $journal(1)],
            'a vendor\'s refund on payables' => [[Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->send(Expense::KIND_VENDOR_REFUND, $onPayables + ['refunds_expense_id' => null] + $expense, $key)],
            'a payment with a rest and no tick' => [[Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT], $pay($advance, ['keep_credit' => false])],
            'a payment from no bank or card' => [[Reasons::ACCOUNT_NOT_MONEY], $pay($advance, ['account_id' => $this->genAccounts['other_asset']])],
            'a payment of nothing' => [[Reasons::AMOUNT_NOT_ABOVE_ZERO], $pay($advance, ['amount_minor' => 0])],
            'a run with no bill' => [[Reasons::RUN_NEEDS_A_BILL], fn () => app(BillPaymentRuns::class)->record(['payment_date' => $day, 'account_id' => $this->genBanks[0], 'method' => 'check', 'memo' => null, 'bills' => [], 'references' => []], $key)],
            'a carried-in bill from after the start' => [[Reasons::CARRIED_IN_NOT_BEFORE_START], fn () => app(CarriedIn::class)->bill(['contact_id' => $vendor, 'number' => null, 'bill_date' => $day, 'due_date' => null, 'total_minor' => 100, 'memo' => null], $key)],
        ];

        if ($this->billDocuments !== []) {
            $attempts['a second start date'] = [[Reasons::START_DATE_FIXED], fn () => app(PayablesSettings::class)->setStartDate(Dates::addDays($this->billsStart, 1))];
        }

        if ($active) {
            $attempts += [
                'an expense on payables' => [[Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->send(Expense::KIND_EXPENSE, $onPayables + $expense, $key)],
                'a bill a cent out' => [[Reasons::LINES_NOT_EQUAL_AMOUNT], $bill(['total_minor' => $form['total_minor'] + 1])],
                'a bill on payables' => [[Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL], $bill(['lines' => [['account_id' => $payables, 'amount_minor' => $form['total_minor'], 'memo' => null]]])],
                'a bill on a bank' => [[Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL], $bill(['lines' => [['account_id' => $this->genBanks[0], 'amount_minor' => $form['total_minor'], 'memo' => null]]])],
                'a bill due before its date' => [[Reasons::DUE_BEFORE_ISSUE], $bill(['due_date' => Dates::addDays($day, -1)])],
                'a bill from before the start' => [[Reasons::BEFORE_PAYABLES_START, ...($through !== null && $through >= Dates::addDays($this->billsStart, -1) ? [Reasons::DATE_IN_CLOSED_BOOKS] : [])], $bill(['bill_date' => Dates::addDays($this->billsStart, -1), 'due_date' => null])],
            ];

            if ($through !== null && $through >= $this->billsStart) {
                $attempts['a bill in closed books'] = [[Reasons::DATE_IN_CLOSED_BOOKS], $bill(['bill_date' => $through, 'due_date' => null])];
            }
        }

        if ($through !== null && $through >= $this->billsStart) {
            $attempts['a payment in closed books'] = [[Reasons::DATE_IN_CLOSED_BOOKS], $pay(['payment_date' => $through] + $advance)];
        }

        if ($retired !== null) {
            $attempts['a bill of a retired vendor'] = [[Reasons::VENDOR_RETIRED], $bill(['contact_id' => (int) $retired])];
        }

        $draw = function (string $name, array $from, Closure $of) use (&$attempts): void {
            $d = $this->oneOfThese($from);

            if ($d !== null) {
                $attempts[$name] = $of($d);
            }
        };
        $bills = $this->billsOf(VendorBill::DOCUMENT_TYPE);
        $open = array_filter($bills, fn (array $d): bool => $d['date'] <= $day && $this->lowestFrom($d, $day) > 0);
        $held = array_filter($this->billSources(), fn (array $d): bool => $d['void'] === null && $d['date'] <= $day && $this->lowestFrom($d, $day) > 0);
        $over = fn (array $d): array => $this->billPaymentFields($d['contact'], $day, [$d['id'] => $this->lowestFrom($d, $day) + 1], 0);
        $use = fn (array $source, int $bill, int $cents, ?int $of = null): Closure => fn () => app(CreditUses::class)->record(['contact_id' => $of ?? $source['contact'], 'applied_date' => $day, 'uses' => [self::drawOf([$source, $cents]) + ['vendor_bill_id' => $bill]]], $key);
        $refund = fn (array $source, int $cents, array $changes = []): Closure => fn () => $this->sendBill(VendorCreditRefund::DOCUMENT_TYPE, $changes + $this->creditRefundFields($source['contact'], $day, [[$source, $cents]]), $key);

        $draw('a payment over what a bill is owed', array_filter($bills, static fn (array $d): bool => $d['date'] <= $day), static fn (array $d): array => [[Reasons::APPLICATION_OVER_OPEN_BALANCE], $pay($over($d))]);
        $draw('a payment of bills over its amount', $open, fn (array $d): array => [[Reasons::APPLICATIONS_OVER_PAYMENT, ...($this->lowestFrom($d, $day) === 1 ? [Reasons::AMOUNT_NOT_ABOVE_ZERO] : [])], $pay($this->billPaymentFields($d['contact'], $day, [$d['id'] => $this->lowestFrom($d, $day)], -1), ['keep_credit' => true])]);
        $draw('a payment of another vendor\'s bill', $open, fn (array $d): array => [[Reasons::BILL_OTHER_VENDOR], $pay($this->billPaymentFields($this->oneOfThese(array_diff($this->billVendors, [$d['contact']])), $day, [$d['id'] => 1], 0))]);
        $draw('a payment of a void bill', array_filter($this->billsOf(VendorBill::DOCUMENT_TYPE, true), static fn (array $d): bool => $d['void'] !== null && $d['date'] <= $day), fn (array $d): array => [[Reasons::BILL_VOID], $pay($this->billPaymentFields($d['contact'], $day, [$d['id'] => 1], 0))]);
        $draw('a payment before its bill', array_filter($bills, fn (array $d): bool => $d['date'] > $first && $this->lowestFrom($d, $first) > 0), fn (array $d): array => [[Reasons::APPLICATION_BEFORE_DOCUMENT_DATE], $pay($this->billPaymentFields($d['contact'], $first, [$d['id'] => 1], 0))]);
        $draw('a run at an old amount', $open, fn (array $d): array => [[Reasons::RUN_PAYS_IN_FULL], function () use ($d, $day, $key): void {
            $done = app(BillPaymentRuns::class)->record(['payment_date' => $day, 'account_id' => $this->genBanks[0], 'method' => 'check', 'memo' => null, 'bills' => [['vendor_bill_id' => $d['id'], 'owed_minor' => $this->lowestFrom($d, $day) - 1]], 'references' => []], $key);

            throw $done[0]->refused ?? new \LogicException('The run went through.');
        }]);
        $draw('a number the vendor used', array_filter($bills, static fn (array $d): bool => $d['form']['number'] !== null && DB::table('contacts')->where('id', $d['contact'])->value('retired_at') === null), static fn (array $d): array => [[Reasons::DUPLICATE_BILL_NUMBER], $bill(['contact_id' => $d['contact'], 'number' => mb_strtolower($d['form']['number'])])]);
        $draw('credits over their bill', array_filter($bills, static fn (array $d): bool => $d['date'] <= $day), fn (array $d): array => [[Reasons::CREDIT_OVER_BILL], fn () => $this->sendBill(VendorCredit::DOCUMENT_TYPE, ['total_minor' => $this->creditableOn($d) + 1, 'lines' => $this->splitOf($this->creditableOn($d) + 1)] + $this->creditFields($d['contact'], $day, $d['id'], 1), $key)]);
        $draw('a credit for another vendor\'s bill', $open, fn (array $d): array => [[Reasons::BILL_OTHER_VENDOR], fn () => $this->sendBill(VendorCredit::DOCUMENT_TYPE, $this->creditFields($this->oneOfThese(array_diff($this->billVendors, [$d['contact']])), $day, $d['id'], 1), $key)]);

        $big = array_filter($held, fn (array $d): bool => array_filter($this->openBillsWorkedHere($d['contact'], $day), fn (int $owed): bool => $owed > $this->lowestFrom($d, $day)) !== []);
        $draw('a use over what is left', $big, fn (array $d): array => [[Reasons::APPLICATION_OVER_CREDIT], $use($d, (int) array_key_first(array_filter($this->openBillsWorkedHere($d['contact'], $day), fn (int $owed): bool => $owed > $this->lowestFrom($d, $day))), $this->lowestFrom($d, $day) + 1)]);
        $draw('a use of another vendor\'s credit', $held, function (array $d) use ($open, $use): array {
            $other = $this->oneOfThese(array_filter($open, static fn (array $bill): bool => $bill['contact'] !== $d['contact']));

            return $other === null ? [[Reasons::NOTHING_APPLIED], fn () => app(CreditUses::class)->record(['contact_id' => $d['contact'], 'applied_date' => max($this->firstDayForBills(), $this->genToday), 'uses' => []], $this->nextKey())] : [[Reasons::CREDIT_OTHER_VENDOR], $use($d, $other['id'], 1, $other['contact'])];
        });
        $draw('a refund over what is left', $held, fn (array $d): array => [[Reasons::REFUND_OVER_CREDIT], $refund($d, $this->lowestFrom($d, $day) + 1)]);
        $draw('a refund its draws do not come to', $held, static fn (array $d): array => [[Reasons::DRAWS_NOT_EQUAL_REFUND], $refund($d, 1, ['amount_minor' => 2])]);

        $rows = array_filter($this->billApplications, static fn (array $row): bool => $row['off'] === null && $row['date'] > $first);
        $row = $this->oneOfThese(array_keys($rows));

        if ($row !== null) {
            $attempts['something taken off before it was put on'] = [[Reasons::RELEASE_BEFORE_APPLICATION], fn () => app(CreditUses::class)->takeOff($row, Dates::addDays($rows[$row]['date'], -1), 'The wrong bill', $key)];
        }

        $gone = $this->oneOfThese(array_keys(array_filter($this->billApplications, static fn (array $row): bool => $row['off'] !== null)));

        if ($gone !== null) {
            $attempts['something taken off twice'] = [[Reasons::APPLICATION_ALREADY_RELEASED], static fn () => app(CreditUses::class)->takeOff($gone, $day, 'Off again, for another reason', $key)];
        }

        // Every document's void today and on the day before its own last one, by why it is refused.
        foreach ($this->billDocuments as $d) {
            foreach ([$day, Dates::addDays(max([$d['date'], ...($d['type'] === VendorCreditRefund::DOCUMENT_TYPE ? [] : $this->daysOf($d))]), -1), ...($through === null ? [] : [$through])] as $on) {
                $why = $this->refusalsWithoutTheBank($d, $on);

                foreach ($why as $reason) {
                    $attempts["a void of a {$d['type']}: {$reason}"] ??= [null, fn () => $this->sendBillVoid($d, $on, 'For another reason', $key), $d, $on];
                }
            }
        }

        $b = $this->bankRows();

        foreach ([...$this->billsOf(BillPayment::DOCUMENT_TYPE), ...$this->billsOf(VendorCreditRefund::DOCUMENT_TYPE)] as $d) {
            foreach ($this->bankHolds($b, $d['entry']) as $reason) {
                $attempts["a void of a {$d['type']}: {$reason}"] ??= [null, fn () => $this->sendBillVoid($d, $day, 'For another reason', $key), $d, $day];
            }
        }

        // The whole of why is worked out for those alone, since it reads the bank's rows.
        $attempts = array_map(fn (array $of): array => $of[0] === null ? [$this->billVoidRefusals($of[2], $of[3]), $of[1]] : $of, $attempts);
        $standing = array_filter($this->billDocuments, static fn (array $d): bool => $d['void'] === null && ! $d['carried']);
        $draw('a reversal that is no void', $standing, fn (array $d): array => [[Reasons::ENTRY_FROM_DOCUMENT, ...$this->bankHolds($b, $d['entry'])], static fn () => app(Reversal::class)->reverse($d['entry'], max($day, $d['date']))]);
        $draw('a copy of a payment that stands', $this->billsOf(BillPayment::DOCUMENT_TYPE), static fn (array $d): array => [[Reasons::COPY_LINK_NOT_ALLOWED], $pay($advance, ['copied_from_bill_payment_id' => $d['id']])]);

        // A bank line of money in, said to be a payment of bills that it is not.
        $in = $this->oneOfThese(array_filter($this->openAtTheBank($b), static fn (int $id): bool => $b['lines'][$id]['amount'] > 0));

        if ($in !== null) {
            $line = $b['lines'][$in];
            $returned = fn (array $d): Closure => fn () => app(ReturnedPayments::class)->record($in, BillPayment::query()->findOrFail($d['id']), $this->attemptOf($in));
            $draw('a payment returned that is of another amount', array_filter($this->billsOf(BillPayment::DOCUMENT_TYPE), static fn (array $d): bool => $d['amount'] !== $line['amount']), static fn (array $d): array => [[Reasons::RETURN_AMOUNT_DIFFERS], $returned($d)]);
        }

        return $attempts;
    }

    /** @return list<string> */
    private function refusalsWithoutTheBank(array $d, string $on): array
    {
        return $this->billVoidRefusals($d, $on, false);
    }
}
