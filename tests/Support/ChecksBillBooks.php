<?php

namespace Tests\Support;

use App\Bills\BillPaymentReading;
use App\Bills\BillReading;
use App\Bills\BillsCheck;
use App\Bills\BillSettlements;
use App\Bills\CreditRefundReading;
use App\Bills\Payables;
use App\Bills\PaymentsByVendor;
use App\Bills\VendorCreditReading;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;

/**
 * What the books MakesRandomBillBooks makes are held to (the "Done when" of
 * vendor bills), against its own model of what was recorded ($billDocuments,
 * $billApplications), with plain queries and arithmetic of its own. A service
 * is asked only where the check is that it agrees with these figures:
 *
 *  - every bill, payment, credit, refund, application, draw and void in the
 *    tables is one the model has, with what its form said, and there is no
 *    other; what was once written is never changed;
 *  - every document posts exactly its lines, the vendor on each; a void turns
 *    exactly those around on its date; a carried-in one posts nothing;
 *  - what is owed on a bill is, on every day anything of it changes, no less
 *    than nothing and no more than its total, and what is left of a payment or
 *    a credit no less than nothing and no more than its amount;
 *  - what you owe each vendor is what payables hold for it: today, on the
 *    last day anything is dated, on the day before payables start and on days
 *    drawn at random since, and the page that reads it says so;
 *  - money out, what was paid to each vendor in a year, and the payments by
 *    vendor are the sums of the documents themselves;
 *  - a bill, a payment, a credit and a refund drawn at random read as the
 *    model has them on a day drawn at random;
 *  - and the bills' check finds nothing and has nothing to note.
 */
trait ChecksBillBooks
{
    /** @var array<string, array<string, mixed>> what was recorded, by "vendor_bill 3", "bill_payment 1", "vendor_credit 2" or "vendor_credit_refund 1", in the order it was */
    private array $billDocuments = [];

    /** @var array<int, array{bill: int, from: string, amount: int, date: string, key: string, off: string|null}> what was put on bills, by its row's id; off is the day it was taken off */
    private array $billApplications = [];

    /** @var array<string, list<string>> each table's rows as they were last seen */
    private array $billsKept = [];

    /** Each kind: its table, its date's and its amount's column, its entry's event, and how it moves payables (plus lowers what is owed). */
    private const BILL_KINDS = [
        VendorBill::DOCUMENT_TYPE => ['vendor_bills', 'bill_date', 'total_minor', 'recorded', -1],
        VendorCredit::DOCUMENT_TYPE => ['vendor_credits', 'credit_date', 'total_minor', 'recorded', 1],
        BillPayment::DOCUMENT_TYPE => ['bill_payments', 'payment_date', 'amount_minor', 'paid', 1],
        VendorCreditRefund::DOCUMENT_TYPE => ['vendor_credit_refunds', 'refund_date', 'amount_minor', 'refunded', -1],
    ];

    /** What an application or a draw calls the document it is from. */
    private const BILL_SOURCES = [BillPayment::DOCUMENT_TYPE => 'payment', VendorCredit::DOCUMENT_TYPE => 'credit'];

    private const BILL_TABLES = ['vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_payments', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws', 'payables_settings'];

    protected function assertTheBillsInvariantsHold(string $context): void
    {
        $this->assertTheTablesHoldTheModel($context);
        $this->assertBillsPostTheirLines($context);
        $this->assertNothingIsOverdrawn($context);
        $this->assertWhatIsOwedIsPayables($context);
        $this->assertPaidIsTheSumOfTheDocuments($context);
        $this->assertOneOfEachReadsAsTheModel($context);
        $check = app(BillsCheck::class);
        $this->assertEquals([[], []], [$check->run(), $check->notes()], "invariant bills-check: it finds nothing {$context}");
    }

    // ---- The model ---------------------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> the documents of a kind, those that stand only unless said otherwise */
    private function billsOf(string $type, bool $voidToo = false): array
    {
        return array_filter($this->billDocuments, static fn (array $d): bool => $d['type'] === $type && ($voidToo || $d['void'] === null));
    }

    /** @return array<string, array<string, mixed>> the payments and the credits, void ones too */
    private function billSources(): array
    {
        return array_filter($this->billDocuments, static fn (array $d): bool => isset(self::BILL_SOURCES[$d['type']]));
    }

    private static function nameOf(array $document): string
    {
        return "{$document['type']} {$document['id']}";
    }

    /** @return array<int, array<string, mixed>> what was put on a bill, or from a payment or a credit, taken off since or not */
    private function applicationsOf(array $document): array
    {
        $name = self::nameOf($document);

        return array_filter($this->billApplications, static fn (array $row): bool => $document['type'] === VendorBill::DOCUMENT_TYPE ? $row['bill'] === $document['id'] : $row['from'] === $name);
    }

    /** @return list<array{refund: array<string, mixed>, amount: int}> what refunds drew from a payment or a credit, void ones too */
    private function drawsOf(array $source): array
    {
        $draws = [];

        foreach ($this->billsOf(VendorCreditRefund::DOCUMENT_TYPE, true) as $refund) {
            foreach ($refund['draws'] as [$from, $amount]) {
                if ($from === self::nameOf($source)) {
                    $draws[] = ['refund' => $refund, 'amount' => $amount];
                }
            }
        }

        return $draws;
    }

    /** Whether something with a date, and a day from which it is undone, counts on a day. */
    private static function countsOn(string $day, string $date, ?string $undone): bool
    {
        return $date <= $day && ($undone === null || $undone > $day);
    }

    private function owedWorkedHere(array $bill, string $day): int
    {
        if (! self::countsOn($day, $bill['date'], $bill['void'])) {
            return 0;
        }

        return $bill['amount'] - array_sum(array_map(static fn (array $row): int => self::countsOn($day, $row['date'], $row['off']) ? $row['amount'] : 0, $this->applicationsOf($bill)));
    }

    private function leftWorkedHere(array $source, string $day): int
    {
        if (! self::countsOn($day, $source['date'], $source['void'])) {
            return 0;
        }

        return $source['amount']
            - array_sum(array_map(static fn (array $row): int => self::countsOn($day, $row['date'], $row['off']) ? $row['amount'] : 0, $this->applicationsOf($source)))
            - array_sum(array_map(static fn (array $draw): int => self::countsOn($day, $draw['refund']['date'], $draw['refund']['void']) ? $draw['amount'] : 0, $this->drawsOf($source)));
    }

    /** @return list<string> every day on which what is owed on a bill, or left of a payment or a credit, may change */
    private function daysOf(array $document): array
    {
        $days = [$document['date'], $document['void']];

        foreach ($this->applicationsOf($document) as $row) {
            array_push($days, $row['date'], $row['off']);
        }

        foreach ($document['type'] === VendorBill::DOCUMENT_TYPE ? [] : $this->drawsOf($document) as $draw) {
            array_push($days, $draw['refund']['date'], $draw['refund']['void']);
        }

        return array_values(array_unique(array_filter($days)));
    }

    /** The least owed on a bill, or left of a payment or a credit, on a day and on any later one. */
    private function lowestFrom(array $document, string $day): int
    {
        $day = max($day, $document['date']);
        $days = [$day, ...array_filter($this->daysOf($document), static fn (string $on): bool => $on > $day)];

        return min(array_map(fn (string $on): int => $document['type'] === VendorBill::DOCUMENT_TYPE ? $this->owedWorkedHere($document, $on) : $this->leftWorkedHere($document, $on), $days));
    }

    /** The last day anything of the vendor's is dated, or null. */
    private function lastDayOf(?int $contact): ?string
    {
        $days = [];

        foreach ($this->billDocuments as $d) {
            if ($contact === null || $d['contact'] === $contact) {
                $days = [...$days, ...($d['type'] === VendorCreditRefund::DOCUMENT_TYPE ? array_filter([$d['date'], $d['void']]) : $this->daysOf($d))];
            }
        }

        return $days === [] ? null : max($days);
    }

    /** @return array<int, array{owed: int, held: int}> each vendor that is owed something, or holds something, on a day */
    private function vendorsOn(string $day): array
    {
        $vendors = [];

        foreach ($this->billDocuments as $d) {
            if ($d['type'] !== VendorCreditRefund::DOCUMENT_TYPE) {
                $isBill = $d['type'] === VendorBill::DOCUMENT_TYPE;
                $vendors[$d['contact']] ??= ['owed' => 0, 'held' => 0];
                $vendors[$d['contact']][$isBill ? 'owed' : 'held'] += $isBill ? $this->owedWorkedHere($d, $day) : $this->leftWorkedHere($d, $day);
            }
        }

        return array_filter($vendors, static fn (array $of): bool => $of['owed'] !== 0 || $of['held'] !== 0);
    }

    // ---- The invariants ------------------------------------------------------------------------------------

    private function assertTheTablesHoldTheModel(string $context): void
    {
        $int = static fn (mixed $id): ?int => $id === null ? null : (int) $id;
        $voids = [];

        foreach (DB::table('voids')->whereIn('document_type', array_keys(self::BILL_KINDS))->get(['document_type', 'document_id', 'void_date', 'reversal_entry_id']) as $row) {
            $voids["{$row->document_type} {$row->document_id}"] = [Dates::plain((string) $row->void_date), (int) $row->reversal_entry_id];
        }

        $rows = [];

        foreach (self::BILL_KINDS as $type => [$table, $date, $amount]) {
            foreach (DB::table($table)->orderBy('id')->get() as $row) {
                $rows["{$type} {$row->id}"] = [(int) $row->contact_id, Dates::plain((string) $row->{$date}), (int) $row->{$amount}, $int($row->entry_id), $row->request_key, $voids["{$type} {$row->id}"][0] ?? null, $int($row->account_id ?? null)];
            }
        }

        $model = array_map(static fn (array $d): array => [$d['contact'], $d['date'], $d['amount'], $d['entry'], $d['key'], $d['void'], $d['account']], $this->billDocuments);
        ksort($rows);
        ksort($model);
        $this->assertSame($model, $rows, "invariant bills-are-the-model: every document is as its form said, and there is no other {$context}");

        $put = $off = [];

        foreach (DB::table('bill_applications')->orderBy('id')->get() as $row) {
            if ($row->releases_application_id === null) {
                $put[(int) $row->id] = [(int) $row->vendor_bill_id, array_flip(self::BILL_SOURCES)[$row->from_type]." {$row->from_id}", (int) $row->amount_minor, Dates::plain((string) $row->applied_date), $row->request_key];
            } else {
                $of = $put[(int) $row->releases_application_id];
                $this->assertSame([$of[0], $of[1], -$of[2]], [(int) $row->vendor_bill_id, array_flip(self::BILL_SOURCES)[$row->from_type]." {$row->from_id}", (int) $row->amount_minor], "invariant bills-are-the-model: row {$row->id} turns the one it takes off around {$context}");
                $this->assertArrayNotHasKey((int) $row->releases_application_id, $off, "invariant bills-are-the-model: it is taken off once {$context}");
                $off[(int) $row->releases_application_id] = Dates::plain((string) $row->applied_date);
            }
        }

        $this->assertSame(array_map(static fn (array $row): array => [$row['bill'], $row['from'], $row['amount'], $row['date'], $row['key']], $this->billApplications), $put, "invariant bills-are-the-model: what is on bills {$context}");
        $this->assertEquals(array_filter(array_column(array_map(static fn (array $row, int $id): array => [$id, $row['off']], $this->billApplications, array_keys($this->billApplications)), 1, 0)), $off, "invariant bills-are-the-model: what was taken off {$context}");

        $draws = DB::table('vendor_credit_draws')->orderBy('id')->get()->map(static fn (object $row): array => [(int) $row->refund_id, array_flip(self::BILL_SOURCES)[$row->from_type]." {$row->from_id}", (int) $row->amount_minor])->all();
        $want = [];

        foreach ($this->billsOf(VendorCreditRefund::DOCUMENT_TYPE, true) as $refund) {
            $want = [...$want, ...array_map(static fn (array $draw): array => [$refund['id'], ...$draw], $refund['draws'])];
        }

        $this->assertSame($want, $draws, "invariant bills-are-the-model: what refunds drew {$context}");

        foreach (self::BILL_TABLES as $table) {
            $now = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): string => (string) json_encode($row))->all();
            $this->assertSame($this->billsKept[$table] ?? [], array_slice($now, 0, count($this->billsKept[$table] ?? [])), "invariant bills-stay-as-written: {$table} {$context}");
            $this->billsKept[$table] = $now;
        }
    }

    private function assertBillsPostTheirLines(string $context): void
    {
        $entries = DB::table('ledger_entries')->orderBy('id')->get(['id', 'entry_date', 'source_type', 'source_id', 'source_event', 'reverses_entry_id'])->keyBy('id');
        $lines = DB::table('ledger_lines')->orderBy('entry_id')->orderBy('line_no')->get(['entry_id', 'account_id', 'amount_minor', 'contact_id'])->groupBy('entry_id');
        $posted = static fn (int $entry): array => $lines[$entry]->map(static fn (object $line): array => [(int) $line->account_id, (int) $line->amount_minor, (int) $line->contact_id])->all();
        $reversals = $entries->whereNotNull('reverses_entry_id')->keyBy('reverses_entry_id');
        $count = 0;

        foreach ($this->billDocuments as $name => $d) {
            if ($d['entry'] === null) {
                $this->assertTrue($d['carried'], "invariant bills-post-their-lines: only what was carried in has no entry {$context}");

                continue;
            }

            $count++;
            $entry = $entries[$d['entry']];
            $want = $this->postingOfBills($d);
            $this->assertSame([$d['type'], $d['id'], self::BILL_KINDS[$d['type']][3], $d['date']], [$entry->source_type, (int) $entry->source_id, $entry->source_event, Dates::plain((string) $entry->entry_date)], "invariant bills-post-their-lines: {$name}'s entry names it {$context}");
            $this->assertEqualsCanonicalizing($want, $posted($d['entry']), "invariant bills-post-their-lines: {$name} posts exactly its lines {$context}");
            $reversal = $reversals[$d['entry']] ?? null;
            $this->assertSame($d['void'], $reversal === null ? null : Dates::plain((string) $reversal->entry_date), "invariant bills-post-their-lines: {$name} is reversed by its void, on the void's date, or not at all {$context}");

            if ($reversal !== null) {
                $this->assertEqualsCanonicalizing(array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2]], $want), $posted((int) $reversal->id), "invariant bills-post-their-lines: the void of {$name} turns its lines around {$context}");
            }
        }

        $this->assertSame($count, $entries->whereIn('source_type', array_keys(self::BILL_KINDS))->count(), "invariant bills-post-their-lines: no entry of these sources without its document {$context}");
    }

    /** @return list<array{0: int, 1: int, 2: int}> account, amount (plus a debit), vendor */
    private function postingOfBills(array $document): array
    {
        $moves = self::BILL_KINDS[$document['type']][4];
        $others = $document['account'] === null ? $document['lines'] : [[$document['account'], $document['amount']]];

        return [[$this->genAccounts['payables'], $moves * $document['amount'], $document['contact']], ...array_map(static fn (array $line): array => [$line[0], -$moves * $line[1], $document['contact']], $others)];
    }

    private function assertNothingIsOverdrawn(string $context): void
    {
        foreach ($this->billDocuments as $name => $d) {
            if ($d['type'] === VendorCreditRefund::DOCUMENT_TYPE) {
                continue;
            }

            foreach ($this->daysOf($d) as $day) {
                $is = $d['type'] === VendorBill::DOCUMENT_TYPE ? $this->owedWorkedHere($d, $day) : $this->leftWorkedHere($d, $day);
                $this->assertTrue($is >= 0 && $is <= $d['amount'], "invariant never-overdrawn: {$name} of {$d['amount']} has {$is} on {$day} {$context}");
            }
        }
    }

    private function assertWhatIsOwedIsPayables(string $context): void
    {
        $lines = DB::table('ledger_lines')->where('account_id', $this->genAccounts['payables'])->get(['contact_id', 'entry_date', 'amount_minor'])
            ->map(static fn (object $line): array => [(int) $line->contact_id, Dates::plain((string) $line->entry_date), (int) $line->amount_minor])->all();
        $first = Dates::addDays($this->billsStart, -1);
        $last = max($this->genToday, (string) $this->lastDayOf(null));
        $span = (int) (new \DateTimeImmutable($first))->diff(new \DateTimeImmutable($last))->days;
        $bills = VendorBill::query()->orderBy('id')->get()->all();

        foreach (array_unique([$this->genToday, $first, $last, Dates::addDays($first, $this->genRandom->getInt(0, $span)), Dates::addDays($first, $this->genRandom->getInt(0, $span))]) as $day) {
            $ledger = [];

            foreach ($lines as [$contact, $date, $amount]) {
                $ledger[$contact] = ($ledger[$contact] ?? 0) - ($date <= $day ? $amount : 0);
            }

            $vendors = $this->vendorsOn($day);
            $this->assertEquals(array_filter($ledger), array_filter(array_map(static fn (array $of): int => $of['owed'] - $of['held'], $vendors)), "invariant owed-is-payables: each vendor on {$day} {$context}");

            $report = app(Payables::class)->owedOn($day);
            $this->assertSame([true, 0, array_sum($ledger), array_sum(array_column($vendors, 'held'))], [$report->matchesTheLedger(), $report->differenceMinor, $report->owedMinor(), $report->creditsMinor()], "invariant owed-is-payables: what you owe on {$day} {$context}");
            $read = [];

            foreach ($report->vendors as $row) {
                $this->assertSame($row['total_minor'], $row['payables_minor'], "invariant owed-is-payables: {$row['vendor']} on {$day} {$context}");
                $read[$row['contact_id']] = ['owed' => array_sum($row['buckets']), 'held' => -$row['credit_minor']];
            }

            $this->assertEquals($vendors, $read, "invariant owed-is-payables: what you owe by vendor on {$day} {$context}");

            $settlements = app(BillSettlements::class);
            $each = array_filter(array_map(fn (array $d): int => $this->owedWorkedHere($d, $day), array_column($this->billsOf(VendorBill::DOCUMENT_TYPE, true), null, 'id')));
            $this->assertEquals($each, array_filter($settlements->owedOnEach($bills, $day)), "invariant owed-is-payables: each bill on {$day} {$context}");
            $left = array_filter(array_map(fn (array $d): int => $this->leftWorkedHere($d, $day), $this->billSources()));
            $got = array_column(array_map(static fn (array $row): array => [array_flip(self::BILL_SOURCES)[$row['type']]." {$row['id']}", $row['left']], $settlements->leftOfEach($day)), 1, 0);
            $this->assertEquals($left, $got, "invariant owed-is-payables: what is left of each payment and credit on {$day} {$context}");
        }
    }

    /** The money the documents of bills moved: a payment as it is, a refund of a credit as a minus, a void one not at all. */
    private function assertPaidIsTheSumOfTheDocuments(string $context): void
    {
        $counted = static fn (array $d): int => in_array($d['kind'], ['vendor_refund', VendorCreditRefund::DOCUMENT_TYPE], true) ? -$d['amount'] : $d['amount'];
        $ofBills = array_filter($this->paidByOtherDocuments(), static fn (array $d): bool => $d['void'] === null);
        $all = [...array_values(array_filter($this->expDocuments, static fn (array $d): bool => $d['type'] === 'expense' && $d['void'] === null)), ...array_values($ofBills)];
        $day = $all === [] ? $this->genToday : $this->oneOfThese([$this->genToday, $this->oneOfThese(array_column($all, 'date'))]);
        $in = static fn (array $documents, string $from, string $to): array => array_filter($documents, static fn (array $d): bool => $d['date'] >= $from && $d['date'] <= $to);
        $from = substr($day, 0, 8).'01';
        $this->assertSame(array_sum(array_map($counted, $in($all, $from, Dates::monthEnd($day)))), app(MoneyOut::class)->on($day)['this_month']['total']->minor(), "invariant paid-is-the-documents: money out in the month of {$day} {$context}");

        [$from, $to] = [substr($day, 0, 4).'-01-01', substr($day, 0, 4).'-12-31'];
        $want = [];

        foreach ($in($all, $from, $to) as $d) {
            $want[$d['contact'] ?? 0] ??= [0, 0];
            $want[$d['contact'] ?? 0][in_array($d['account'], $this->expCards, true) ? 1 : 0] += $counted($d);
        }

        $got = [];

        foreach (app(PaidToVendors::class)->in((int) substr($day, 0, 4))['rows'] as $row) {
            $got[$row['contact_id'] ?? 0] = [$row['by_bank']->minor(), $row['by_card']->minor()];
        }

        $this->assertEquals($want, $got, "invariant paid-is-the-documents: paid to each vendor in the year of {$day}, by bank and by card {$context}");

        $want = [];

        foreach ($in($ofBills, $from, $to) as $d) {
            $want[$d['contact']] ??= [0, 0];
            $want[$d['contact']][$d['kind'] === BillPayment::DOCUMENT_TYPE ? 0 : 1] += $d['amount'];
        }

        $got = [];

        foreach (app(PaymentsByVendor::class)->between($from, $to)['rows'] as $row) {
            $got[$row['contact_id']] = [$row['paid']->minor(), $row['refunded']->minor()];
        }

        $this->assertEquals($want, $got, "invariant paid-is-the-documents: payments by vendor in the year of {$day} {$context}");
    }

    /** One of each kind, on a day of its own or today, through the reading its page has. */
    private function assertOneOfEachReadsAsTheModel(string $context): void
    {
        foreach ([VendorBill::DOCUMENT_TYPE => BillReading::class, BillPayment::DOCUMENT_TYPE => BillPaymentReading::class, VendorCredit::DOCUMENT_TYPE => VendorCreditReading::class, VendorCreditRefund::DOCUMENT_TYPE => CreditRefundReading::class] as $type => $reading) {
            $d = $this->oneOfThese($this->billsOf($type, true));

            if ($d === null) {
                continue;
            }

            $isRefund = $type === VendorCreditRefund::DOCUMENT_TYPE;
            $day = max($d['date'], $this->oneOfThese([$this->genToday, ...($isRefund ? [$d['date']] : $this->daysOf($d))]));
            $say = 'invariant readings-are-the-model: '.self::nameOf($d)." on {$day} {$context}";
            $page = app($reading)->on($d['id'], $day);
            $this->assertSame([$d['id'], $day, $d['entry'], $d['void']], [$page['document']->id, $page['on'], $page['entry']?->id, $page['void']['date'] ?? null], $say);
            $why = $this->billVoidRefusals($d, $day);
            $this->assertEqualsCanonicalizing($why, array_values(array_unique(array_column($page['actions']['void']['refusals'], 'reason'))), "{$say}: whether it can be voided");

            if ($isRefund) {
                $this->assertSame($d['draws'], array_map(static fn (array $draw): array => [array_flip(self::BILL_SOURCES)[$draw['from_type']]." {$draw['from_id']}", $draw['amount']->minor()], $page['draws']), $say);

                continue;
            }

            $rows = array_filter($this->applicationsOf($d), static fn (array $row): bool => $row['date'] <= $day);
            $stands = array_keys(array_filter($rows, static fn (array $row): bool => $row['off'] === null || $row['off'] > $day));
            $this->assertEqualsCanonicalizing($stands, array_column(array_filter($page['settled'], static fn (array $row): bool => $row['stands']), 'application_id'), "{$say}: what stands");
            $this->assertCount(count($rows) + count(array_filter($rows, static fn (array $row): bool => $row['off'] !== null && $row['off'] <= $day)), $page['settled'], "{$say}: what was put on and taken off");

            if ($type === VendorBill::DOCUMENT_TYPE) {
                $this->assertSame($this->owedWorkedHere($d, $day), $page['figures']['owed_minor'], $say);
                // A void bill is owed nothing, and says so as void.
                $this->assertSame($d['void'] === null && $this->lowestFrom($d, $day) > 0 && $day >= $this->firstDayForBills(), $page['actions']['record_payment']['allowed'], "{$say}: whether it can be paid");

                continue;
            }

            $this->assertSame([$d['amount'], $this->leftWorkedHere($d, $day)], [$page['figures']['amount_minor'], $page['figures']['left_minor']], $say);
            $this->assertSame($d['void'] !== null && $d['void'] <= $day ? 0 : $d['amount'], $page['figures']['applied_minor'] + $page['figures']['refunded_minor'] + $page['figures']['left_minor'], "{$say}: applied, refunded and left are all of it");
            $can = $this->lowestFrom($d, $day) > 0 && $day >= $this->firstDayForBills();
            $open = array_filter($this->billsOf(VendorBill::DOCUMENT_TYPE), fn (array $bill): bool => $bill['contact'] === $d['contact'] && $bill['date'] <= $day && $this->lowestFrom($bill, $day) > 0);
            $this->assertSame([$can && $open !== [], $can], [$page['actions']['use_credit']['allowed'], $page['actions']['refund_credit']['allowed']], "{$say}: whether what is left can be used or paid back");
        }
    }
}
