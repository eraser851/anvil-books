<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsCheck;
use App\Bills\BillSettlements;
use App\Bills\CarriedInCheck;
use App\Bills\PayablesSettings;
use App\Contacts\Contacts;
use App\Ledger\Balances;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditRefund;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurBills;
use Tests\TestCase;

/**
 * The bills fixture (tests/Support/LarkspurBills) replayed
 * (ReplaysLarkspurBills) and compared with expected.json, as far as the bills
 * plan's order step 5 goes.
 *
 * Replayed through the services: every event, and the attempts in REPLAYED.
 * The payment run of October 8 is recorded as its two payments, one by one,
 * and the payment of November 22 on its own form, not from the bank's line:
 * the run is step 6's, and recording from the line step 7's, as are the
 * attempts in LATER_ATTEMPTS.
 *
 * Compared: the start date and the terms; the carried-in check, vendor by
 * vendor; every bill, vendor credit, payment, application, refund, draw and
 * void, whole; all 24 entries, line by line; what is owed on each bill and
 * held with each vendor after every event, and on every day the fixture gives;
 * payables by vendor and the trial balances at each month end, and payables on
 * every day. After each event the bills' check finds nothing. NOT compared,
 * for later steps: what you owe with its ages and days late, the suggested
 * check numbers, the notices of open bills, paid to vendors, money out, Home,
 * and the bank.
 */
class BillsFixtureReplayTest extends TestCase
{
    use ReplaysLarkspurBills;
    use RunsOnEngines;

    /** The attempts this step's services answer. */
    private const REPLAYED = [
        'journal-on-payables', 'expense-on-payables', 'vendor-refund-on-payables', 'second-start-date', 'bill-form-twice', 'same-number-again', 'bill-line-on-payables', 'bill-line-on-checking',
        'bill-a-cent-short', 'void-bill-while-paid', 'bill-in-closed-books', 'void-form-twice', 'void-before-its-bill',
        'credit-form-twice', 'credit-above-its-bill', 'payment-of-anothers-bill', 'payment-over-without-tick', 'payment-form-twice', 'use-form-twice', 'credit-used-twice', 'refund-form-twice',
        'void-payment-the-bank-has', 'retire-brightwater',
    ];

    /** The payment run's form (the bills plan's order step 6) and "Record as" (step 7), each sent twice. */
    private const LATER_ATTEMPTS = ['run-form-twice', 'record-form-twice'];

    /** @var list<string> */
    private array $attempted = [];

    public function test_the_bills_of_the_fixture_replay_through_the_services(): void
    {
        $expected = self::billsFixture('expected');
        $attempts = self::billsFixture()['not_posted'];
        $this->assertEqualsCanonicalizing(array_column($attempts, 'key'), [...self::REPLAYED, ...self::LATER_ATTEMPTS]);

        $states = array_column($expected['after_each_event'], null, 'event');
        $this->assertSame(array_column(self::billsFixture()['events'], 'key'), array_keys($states));

        $this->replayLarkspurBills(function (string $after) use ($attempts, $expected, $states): void {
            // The close is no event of the fixture's.
            if (isset($states[$after])) {
                $this->assertWhatStands($states[$after], $after);
            }

            $this->assertSame([[], []], [app(BillsCheck::class)->run(), $after === 'start-payables' ? [] : app(BillsCheck::class)->notes()], "the bills' check after {$after}");

            if ($after === 'bill-1') {
                $this->assertTheCarriedInCheck($expected['carried_in_check']);
            }

            foreach ($attempts as $attempt) {
                if ($attempt['after'] === $after && in_array($attempt['key'], self::REPLAYED, true)) {
                    $this->attempt($attempt, array_column($expected['not_posted'], null, 'key')[$attempt['key']]);
                }
            }
        });

        $this->assertEqualsCanonicalizing(self::REPLAYED, $this->attempted);
        $this->assertSame($expected['payables_settings']['start_date'], app(PayablesSettings::class)->startDate());
        $terms = Contact::query()->whereNotNull('vendor_terms_days')->pluck('vendor_terms_days', 'name')->all();
        $this->assertEquals($expected['vendor_terms_days'], $terms);
        $this->assertTheCarriedInCheck($expected['carried_in_check']);
        $this->assertTheBills($expected['vendor_bills']);
        $this->assertThePayments($expected['bill_payments']);
        $this->assertTheCredits($expected['vendor_credits']);
        $this->assertTheApplications($expected['bill_applications']);
        $this->assertTheRefunds($expected['vendor_credit_refunds'], $expected['vendor_credit_draws']);
        $this->assertCount(2, $expected['voids']);
        array_map($this->assertTheVoid(...), $expected['voids']);
        $this->assertWhatIsOwedByDay($expected['owed_by_day']);
        $this->assertTheEntries($expected);
        $this->assertTheBalances($expected);

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
        }

        $this->assertStringNotContainsString('NOTE', $output);
    }

    /**
     * @param  array<string, mixed>  $attempt
     * @param  array<string, mixed>  $expected
     */
    private function attempt(array $attempt, array $expected): void
    {
        $this->travelTo("{$attempt['attempted_on']} 12:00:00");
        $this->attempted[] = $attempt['key'];
        $rows = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), [
            'vendor_bills', 'vendor_bill_lines', 'bill_payments', 'vendor_credits', 'vendor_credit_lines', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws',
            'voids', 'expenses', 'ledger_entries', 'ledger_lines', 'activity_history',
        ]);

        if ($attempt['action'] === 'journal') {
            // Its draft is taken back with it, so the entries after it keep the fixture/x27s draft ids.
            $this->assertRefused($attempt, $expected, function () use ($attempt): void {
                DB::transaction(fn () => $this->journalFromTheBillsFixture($attempt['journal']));
            }, $rows());

            return;
        }

        $events = array_column(self::billsFixture()['events'], null, 'key');
        $of = $events[$attempt['of'] ?? ''] ?? null;
        $before = $rows();
        $try = fn (): mixed => match ($attempt['action']) {
            'expense', 'vendor_refund' => $this->recordFromTheFixture($attempt['action'], $attempt[$attempt['action']], $attempt['key']),
            'payables_start' => app(PayablesSettings::class)->setStartDate($attempt['payables_start']['start_date']),
            'bill' => $this->billFromTheFixture($attempt['bill'], $attempt['key']),
            'void' => $this->billVoidFromTheFixture($attempt['void'], $attempt['key']),
            'bill_payment' => $this->billPaymentFromTheFixture($attempt['bill_payment'], $attempt['key']),
            'vendor_credit' => $this->vendorCreditFromTheFixture($attempt['vendor_credit'], $attempt['key']),
            'use_credit' => $this->useFromTheFixture($attempt['use_credit'], $attempt['key']),
            'retire_vendor' => app(Contacts::class)->retire($this->customerIds[$attempt['retire_vendor']['vendor']]),
            'repeat' => match ($of['type']) {
                'void' => $this->billVoidFromTheFixture($of, $of['key']),
                'bill' => $this->billFromTheFixture($of, $of['key']),
                'bill_payment' => $this->billPaymentFromTheFixture($of, $of['key']),
                'vendor_credit' => $this->vendorCreditFromTheFixture($of, $of['key']),
                'use_credit' => $this->useFromTheFixture($of, $of['key'])[0],
                'vendor_credit_refund' => $this->creditRefundFromTheFixture($of, $of['key']),
            },
        };

        if ($attempt['outcome'] === 'refused') {
            $this->assertRefused($attempt, $expected, $try, $before);
        } else {
            /** @var Model $again */
            $again = $try();
            $this->assertFalse($again->wasRecentlyCreated, $attempt['key']);
            $number = LedgerEntry::query()->find($again->getAttribute('entry_id') ?? $again->getAttribute('reversal_entry_id'))?->number;
            $this->assertSame($expected['returns'], match (true) {
                $again instanceof BillApplication => "application {$again->id}",
                $again instanceof DocumentVoid => "void {$again->id} ({$number})",
                default => "{$again->label()} ({$number})",
            }, $attempt['key']);
        }

        $this->assertSame($before, $rows(), "{$attempt['key']} wrote nothing");
    }

    /**
     * @param  array<string, mixed>  $attempt
     * @param  array<string, mixed>  $expected
     * @param  \Closure(): mixed  $try
     * @param  list<int>  $before
     */
    private function assertRefused(array $attempt, array $expected, \Closure $try, array $before): void
    {
        try {
            $try();
        } catch (Refused $refused) {
            $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);

            // What stands in the way is named to the person.
            foreach ($expected['names'] as $name) {
                $this->assertStringContainsString($name, $refused->getMessage(), $attempt['key']);
            }

            return;
        }

        $this->fail("{$attempt['key']} was not refused");
    }

    /** @param array<string, mixed> $expected */
    private function assertTheCarriedInCheck(array $expected): void
    {
        $check = app(CarriedInCheck::class);
        $got = [];

        foreach ($check->byVendor() as $row) {
            $got[$row['name']] = array_intersect_key($row, ['carried_in_bills' => 0, 'carried_in_credits' => 0, 'payables' => 0, 'difference' => 0]);
        }

        $this->assertSame([$expected['on'], $expected['agrees']], [$check->on(), $check->matches()]);
        $this->assertSame($expected['by_vendor'], $got);
        $this->assertSame([$expected['total_carried_in'], $expected['total_payables']], [array_sum(array_column($check->byVendor(), 'net')), array_sum(array_column($got, 'payables'))]);
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheBills(array $expected): void
    {
        $this->assertSame(array_column($expected, 'id'), VendorBill::query()->orderBy('id')->pluck('id')->all());
        $day = static fn (?string $date): ?string => $date === null ? null : substr($date, 0, 10);

        foreach ($expected as $want) {
            $bill = VendorBill::query()->with(['lines.account', 'contact', 'entry', 'copiedFrom'])->findOrFail($this->replayedBills[$want['key']]);
            $void = DocumentVoid::query()->with('reversal')->where('document_type', 'vendor_bill')->where('document_id', $bill->id)->first();
            $this->assertSame(
                array_diff_key($want, ['key' => 0, 'owed_from' => 0, 'request_key' => 0]) + ['request_key' => md5($want['request_key'])],
                [
                    'id' => $bill->id, 'label' => $bill->label(), 'kind' => $bill->kind, 'vendor' => $bill->contact->name, 'number' => $bill->number, 'bill_date' => $day($bill->bill_date), 'due_date' => $day($bill->due_date),
                    'total' => $bill->total_minor, 'memo' => $bill->memo, 'copied_from' => $bill->copiedFrom?->label(), 'entry' => $bill->entry?->number, 'recorded_on' => $bill->recorded_at->toDateString(),
                    'lines' => $bill->lines->map(static fn ($line): array => ['id' => $line->id, 'line_no' => $line->line_no, 'account' => $line->account->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
                    'void' => $void === null ? null : ['id' => $void->id, 'date' => $day($void->void_date), 'entry' => $void->reversal?->number],
                    'request_key' => $bill->request_key,
                ],
                $want['key'],
            );
        }
    }

    /** What is owed on each bill, and held with each vendor, on a day. @return array{0: array<string, int>, 1: array<string, int>} bill => owed; vendor => held */
    private function stands(string $day): array
    {
        $settlements = app(BillSettlements::class);
        [$owed, $held] = [[], []];

        foreach (VendorBill::query()->orderBy('id')->get() as $bill) {
            $owed[$bill->label()] = $settlements->owedOn($bill, $day);
        }

        foreach ([...VendorCredit::query()->with('contact')->get(), ...BillPayment::query()->with('contact')->get()] as $source) {
            $held[$source->contact->name] = ($held[$source->contact->name] ?? 0) + $settlements->leftOn($source, $day);
        }

        return [array_filter($owed), array_filter($held)];
    }

    /** @param array<string, mixed> $want one of after_each_event */
    private function assertWhatStands(array $want, string $after): void
    {
        $this->assertEquals([$want['bills_owed'], $want['credits_held']], $this->stands($want['on']), "what is owed and held after {$after}");
        $this->assertSame($want['payables'], -(int) DB::table('ledger_lines')->where('account_id', $this->accountId('2100'))->where('entry_date', '<=', $want['on'])->sum('amount_minor'), "payables after {$after}");
    }

    /** @param array<string, array<string, mixed>> $expected day => what it says */
    private function assertWhatIsOwedByDay(array $expected): void
    {
        $vendors = VendorBill::query()->with('contact')->get()->mapWithKeys(static fn (VendorBill $bill): array => [$bill->label() => $bill->contact->name])->all();

        foreach ($expected as $day => $want) {
            [$bills, $held] = $this->stands($day);

            $this->assertEquals($want['bills'], $bills, "each bill on {$day}");
            $got = [];

            foreach ($bills as $label => $owed) {
                $got[$vendors[$label]]['owed'] = ($got[$vendors[$label]]['owed'] ?? 0) + $owed;
            }

            foreach ($held as $vendor => $credit) {
                $got[$vendor]['credit'] = $credit;
            }

            $got = array_map(static fn (array $of): array => ['owed' => $of['owed'] ?? 0, 'credit' => $of['credit'] ?? 0, 'balance' => ($of['owed'] ?? 0) - ($of['credit'] ?? 0)], $got);
            $this->assertEquals($want['vendors'], $got, "each vendor on {$day}");
            $this->assertSame($want['payables'], array_sum(array_column($got, 'balance')), "payables on {$day}");
        }
    }

    /** What every document of money has. @return array<string, mixed> */
    private function row(BillPayment|VendorCredit|VendorCreditRefund $document, string $date): array
    {
        $void = DocumentVoid::query()->with('reversal')->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->first();

        return [
            'id' => $document->id, 'label' => $document->label(), 'vendor' => $document->contact->name, $date => substr((string) $document->getAttribute($date), 0, 10), 'memo' => $document->memo,
            'entry' => $document->entry?->number, 'recorded_on' => $document->recorded_at->toDateString(), 'request_key' => $document->request_key,
            'void' => $void === null ? null : ['id' => $void->id, 'date' => substr((string) $void->void_date, 0, 10), 'entry' => $void->reversal?->number],
        ];
    }

    /** The fixture's key as a form sends it: the one from a bank line is written out already. */
    private static function key(string $key): string
    {
        return preg_match('/^[0-9a-f]{32}$/', $key) === 1 ? $key : md5($key);
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertThePayments(array $expected): void
    {
        $this->assertCount(8, $expected);
        $this->assertSame(array_column($expected, 'id'), BillPayment::query()->orderBy('id')->pluck('id')->all());

        foreach ($expected as $want) {
            $payment = BillPayment::query()->with(['contact', 'account', 'entry', 'copiedFrom'])->findOrFail($this->replayedBillPayments[$want['key']]);
            $itsOwn = (int) BillApplication::query()->where('request_key', $payment->request_key)->sum('amount_minor');
            $this->assertEquals(['request_key' => self::key($want['request_key'])] + array_diff_key($want, ['key' => 0]), $this->row($payment, 'payment_date') + [
                'account' => $payment->account->code, 'amount' => $payment->amount_minor, 'method' => $payment->method, 'reference' => $payment->reference, 'copied_from' => $payment->copiedFrom?->label(),
                'kept_as_credit' => $payment->amount_minor - $itsOwn, 'left_at_the_end' => app(BillSettlements::class)->leftOn($payment, '2027-11-30'),
            ], $want['key']);
        }
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheCredits(array $expected): void
    {
        $this->assertSame(array_column($expected, 'id'), VendorCredit::query()->orderBy('id')->pluck('id')->all());

        foreach ($expected as $want) {
            $credit = VendorCredit::query()->with(['contact', 'entry', 'bill', 'lines.account'])->findOrFail($this->replayedVendorCredits[$want['key']]);
            $this->assertEquals(['request_key' => md5($want['request_key'])] + array_diff_key($want, ['key' => 0]), $this->row($credit, 'credit_date') + [
                'kind' => $credit->kind, 'number' => $credit->number, 'bill' => $credit->bill?->label(), 'total' => $credit->total_minor, 'left_at_the_end' => app(BillSettlements::class)->leftOn($credit, '2027-11-30'),
                'lines' => $credit->lines->map(static fn ($line): array => ['id' => $line->id, 'line_no' => $line->line_no, 'account' => $line->account->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
            ], $want['key']);
        }
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheApplications(array $expected): void
    {
        $names = [BillApplication::FROM_PAYMENT => 'Bill payment', BillApplication::FROM_CREDIT => 'Vendor credit'];
        $places = [];
        $want = array_map(static function (array $row) use (&$places): array {
            $places[$row['request_key']] = ($places[$row['request_key']] ?? 0) + 1;

            return ['request_key' => self::key($row['request_key']), 'line_no' => $places[$row['request_key']]] + $row;
        }, $expected);

        $this->assertCount(12, $want);
        $this->assertEquals($want, BillApplication::query()->orderBy('id')->get()->map(static fn (BillApplication $row): array => [
            'id' => $row->id, 'bill' => "Bill {$row->vendor_bill_id}", 'from' => $row->from_type, 'from_document' => "{$names[$row->from_type]} {$row->from_id}", 'amount' => $row->amount_minor,
            'date' => substr((string) $row->applied_date, 0, 10), 'reason' => $row->reason, 'releases' => $row->releases_application_id, 'request_key' => $row->request_key, 'line_no' => $row->line_no,
        ])->all());
    }

    /**
     * @param  list<array<string, mixed>>  $expected
     * @param  list<array<string, mixed>>  $draws
     */
    private function assertTheRefunds(array $expected, array $draws): void
    {
        $this->assertSame(array_column($expected, 'id'), VendorCreditRefund::query()->orderBy('id')->pluck('id')->all());

        foreach ($expected as $want) {
            $refund = VendorCreditRefund::query()->with(['contact', 'account', 'entry'])->findOrFail($this->replayedCreditRefunds[$want['key']]);
            $this->assertEquals(['request_key' => md5($want['request_key'])] + array_diff_key($want, ['key' => 0]), $this->row($refund, 'refund_date') + [
                'account' => $refund->account->code, 'amount' => $refund->amount_minor, 'method' => $refund->method, 'reference' => $refund->reference,
            ], $want['key']);
        }

        $this->assertEquals($draws, VendorCreditDraw::query()->orderBy('id')->get()->map(static fn (VendorCreditDraw $draw): array => [
            'id' => $draw->id, 'refund' => "Credit refund {$draw->refund_id}", 'from' => $draw->from_type, 'from_document' => ($draw->from_type === BillApplication::FROM_CREDIT ? 'Vendor credit' : 'Bill payment')." {$draw->from_id}", 'amount' => $draw->amount_minor,
        ])->all());
    }

    /** @param array<string, mixed> $want */
    private function assertTheVoid(array $want): void
    {
        $void = DocumentVoid::query()->with('reversal')->findOrFail($this->replayedVoids[$want['key']]);
        $this->assertSame(
            [$want['id'], $want['document_type'], (int) preg_replace('/\D/', '', $want['document']), $want['date'], $want['reason'], $want['reversal_entry'], $want['reverses'], md5($want['key'])],
            [$void->id, $void->document_type, $void->document_id, substr((string) $void->void_date, 0, 10), $void->reason, $void->reversal?->number, LedgerEntry::query()->find($void->reversal?->reverses_entry_id)?->number, $void->request_key],
        );
    }

    /** @param array<string, mixed> $expected */
    private function assertTheEntries(array $expected): void
    {
        $entries = LedgerEntry::query()->where('id', '>', $expected['counts']['entries_before'])->orderBy('id')->get();
        $this->assertCount(24, $expected['entries']);
        $this->assertCount(24, $entries);
        $contacts = Contact::query()->pluck('name', 'id')->all();
        $numbers = LedgerEntry::query()->pluck('number', 'id')->all();

        foreach ($expected['entries'] as $index => $want) {
            $entry = $entries[$index];
            $this->assertSame([
                $want['id'], $want['number'], $want['kind'], $want['date'], $want['posted_on'], $want['source'], $want['memo'], $want['reverses'], $want['reversed_by'],
                array_map(static fn (array $line): array => [$line['line_no'], $line['account'], $line['debit'] - $line['credit'], $line['contact'], $line['memo']], $want['lines']),
            ], [
                $entry->id, $entry->number, $entry->kind, substr((string) $entry->entry_date, 0, 10), $entry->posted_at->toDateString(), ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event], $entry->memo,
                $entry->reverses_entry_id === null ? null : $numbers[$entry->reverses_entry_id], $entry->reversedBy()->value('number'),
                DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')->where('entry_id', $entry->id)->orderBy('line_no')->get(['line_no', 'code', 'amount_minor', 'contact_id', 'memo'])
                    ->map(static fn (object $line): array => [(int) $line->line_no, (string) $line->code, (int) $line->amount_minor, $line->contact_id === null ? null : $contacts[$line->contact_id], $line->memo])->all(),
            ], $want['key']);
        }
    }

    /** Payables by vendor and the trial balance at each month end, and payables on every day. @param array<string, mixed> $expected */
    private function assertTheBalances(array $expected): void
    {
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();

        foreach ($expected['trial_balances'] as $date => $trialBalance) {
            [$want, $got] = [[], []];

            foreach ($trialBalance['rows'] as $row) {
                $want[$row['code']] = $row['debit'] - $row['credit'];
            }

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$codes[$id]] = $balance->minor();
            }

            $this->assertEquals(array_filter($want), array_filter($got), "the trial balance on {$date}");
            $payables = app(ByContact::class)->on($date)->payables;
            $this->assertEquals($expected['payables'][$date]['by_contact'], collect($payables['rows'])->mapWithKeys(static fn (array $row): array => [$row['contact'] => $row['amount']->minor()])->all(), $date);
            $this->assertSame($expected['payables'][$date]['total'], $payables['total']->minor(), $date);
        }

        $column = array_search('payables', $expected['balances_by_day']['columns'], true);
        $account = $this->accountId('2100');

        foreach ($expected['balances_by_day']['days'] as $day => $balances) {
            $this->assertSame($balances[$column], -(int) DB::table('ledger_lines')->where('account_id', $account)->where('entry_date', '<=', $day)->sum('amount_minor'), "payables on {$day}");
        }
    }
}
