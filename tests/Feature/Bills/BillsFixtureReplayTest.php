<?php

namespace Tests\Feature\Bills;

use App\Banking\BankCheck;
use App\Bills\BillPaymentRuns;
use App\Bills\BillsCheck;
use App\Bills\BillSettlements;
use App\Bills\CarriedInCheck;
use App\Bills\PayablesSettings;
use App\Bills\RunPayment;
use App\Contacts\Contacts;
use App\Ledger\Balances;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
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
 * plan's order step 7 goes.
 *
 * Replayed through the services: every event and every attempt.
 *
 * Compared: the start date and the terms; the carried-in check, vendor by
 * vendor; every bill, vendor credit, payment, application, refund, draw and
 * void, whole; all 24 entries, line by line; what is owed on each bill and
 * held with each vendor after every event, and on every day the fixture gives;
 * payables by vendor and the trial balances at each month end, and payables on
 * every day; what the run's question said, and the check numbers proposed; the
 * notices of open bills; and the bank's import, line and match.
 * After each event the bills' check and the bank's find nothing. NOT compared,
 * for a later step: what you owe with its ages and days late, paid to vendors,
 * money out and Home.
 */
class BillsFixtureReplayTest extends TestCase
{
    use ReplaysLarkspurBills;
    use RunsOnEngines;

    /** Every attempt of the fixture. */
    private const REPLAYED = [
        'journal-on-payables', 'expense-on-payables', 'vendor-refund-on-payables', 'second-start-date', 'bill-form-twice', 'same-number-again', 'bill-line-on-payables', 'bill-line-on-checking',
        'bill-a-cent-short', 'void-bill-while-paid', 'bill-in-closed-books', 'void-form-twice', 'void-before-its-bill',
        'credit-form-twice', 'credit-above-its-bill', 'payment-of-anothers-bill', 'payment-over-without-tick', 'payment-form-twice', 'use-form-twice', 'credit-used-twice', 'refund-form-twice',
        'void-payment-the-bank-has', 'retire-brightwater', 'run-form-twice', 'record-form-twice',
    ];

    /** @var list<string> */
    private array $attempted = [];

    public function test_the_bills_of_the_fixture_replay_through_the_services(): void
    {
        $expected = self::billsFixture('expected');
        $attempts = self::billsFixture()['not_posted'];
        $this->assertEqualsCanonicalizing(array_column($attempts, 'key'), self::REPLAYED);

        $states = array_column($expected['after_each_event'], null, 'event');
        $this->assertSame(array_column(self::billsFixture()['events'], 'key'), array_keys($states));

        $this->replayLarkspurBills(function (string $after) use ($attempts, $expected, $states): void {
            // The close is no event of the fixture's.
            if (isset($states[$after])) {
                $this->assertWhatStands($states[$after], $after);
            }

            $this->assertSame([[], []], [app(BillsCheck::class)->run(), $after === 'start-payables' ? [] : app(BillsCheck::class)->notes()], "the bills' check after {$after}");
            $this->assertSame([], app(BankCheck::class)->run(), "the bank's check after {$after}");

            if ($after === 'bill-1') {
                $this->assertTheCarriedInCheck($expected['carried_in_check']);
            }

            foreach ($attempts as $attempt) {
                if ($attempt['after'] === $after) {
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
        $this->assertTheRuns($expected['payment_runs']);
        $this->assertTheCheckNumbers($expected['check_numbers']);
        $this->assertTheOpenBillNotices($expected['open_bill_notices']);
        $this->assertTheBank($expected['bank']);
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
            'voids', 'expenses', 'ledger_entries', 'ledger_lines', 'activity_history', 'bank_imports', 'bank_lines', 'bank_matches', 'bank_match_lines',
        ]);

        if ($attempt['action'] === 'journal') {
            // Its draft is taken back with it, so the entries after it keep the fixture's draft ids.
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
                'bill_payment' => isset($of['from_line']) ? $this->paymentAndMatch($of) : $this->billPaymentFromTheFixture($of, $of['key']),
                'vendor_credit' => $this->vendorCreditFromTheFixture($of, $of['key']),
                'use_credit' => $this->useFromTheFixture($of, $of['key'])[0],
                'vendor_credit_refund' => $this->creditRefundFromTheFixture($of, $of['key']),
                'payment_run' => $this->runAgain($of['key']),
            },
        };

        if ($attempt['outcome'] === 'refused') {
            $this->assertRefused($attempt, $expected, $try, $before);
        } else {
            // A run answers with a payment for each vendor, and a bank line with the match and what it was made with.
            $again = $try();
            $rowsAgain = array_map(static fn (Model|RunPayment $of): ?Model => $of instanceof RunPayment ? $of->payment : $of, is_array($again) ? $again : [$again]);
            $this->assertSame($expected['returns'], implode(' and ', array_map(function (?Model $of) use ($attempt): string {
                $this->assertNotNull($of, $attempt['key']);
                $this->assertFalse($of->wasRecentlyCreated, $attempt['key']);
                $number = LedgerEntry::query()->find($of->getAttribute('entry_id') ?? $of->getAttribute('reversal_entry_id'))?->number;

                return match (true) {
                    $of instanceof BillApplication => "application {$of->id}",
                    $of instanceof BankMatch => "match {$of->id}",
                    $of instanceof DocumentVoid => "void {$of->id} ({$number})",
                    default => "{$of->label()} ({$number})",
                };
            }, $rowsAgain)), $attempt['key']);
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

    /** The fixture's key as a form sends it: a run's payment has its own from the run's and the vendor, and the one from a bank line is written out already. */
    private function key(string $key): string
    {
        [$run, $vendor] = explode('|', $key) + [1 => null];

        if ($vendor !== null) {
            return BillPaymentRuns::requestKey(md5($run), $this->customerIds[$vendor]);
        }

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
            $this->assertEquals(['request_key' => $this->key($want['request_key'])] + array_diff_key($want, ['key' => 0]), $this->row($payment, 'payment_date') + [
                'account' => $payment->account->code, 'amount' => $payment->amount_minor, 'method' => $payment->method, 'reference' => $payment->reference, 'copied_from' => $payment->copiedFrom?->label(),
                'kept_as_credit' => $payment->amount_minor - $itsOwn, 'left_at_the_end' => app(BillSettlements::class)->leftOn($payment, '2027-11-30'),
            ], $want['key']);
        }
    }

    /** What the question of each run said before it was recorded. @param array<string, array<string, mixed>> $expected */
    private function assertTheRuns(array $expected): void
    {
        $this->assertSame(array_keys($expected), array_keys($this->askedOfRuns));

        foreach ($expected as $key => $want) {
            $asked = $this->askedOfRuns[$key];
            $form = $this->replayedRuns[$key];
            $this->assertSame([[], array_fill(0, $want['payments'], []), array_fill(0, $want['payments'], [])], [$asked['refusals'], array_column($asked['payments'], 'refusals'), array_column($asked['payments'], 'notices')]);
            $this->assertSame($want, [
                'date' => $form['payment_date'], 'account' => LedgerAccount::query()->findOrFail($form['account_id'])->code, 'payments' => count($asked['payments']), 'total' => $asked['total_minor'],
                'account_balance_before' => $asked['balance_before_minor'], 'account_balance_after' => $asked['balance_after_minor'],
            ], $key);
        }
    }

    /** @param array<string, mixed> $payment @return array{BillPayment, BankMatch} */
    private function paymentAndMatch(array $payment): array
    {
        $match = $this->billPaymentFromTheBank($payment);

        return [BillPayment::query()->findOrFail($match->document_id), $match];
    }

    /** What was said of the vendor's open bills before each was recorded. @param array<string, array{vendor: string, open_bills: int, owed: int}> $expected */
    private function assertTheOpenBillNotices(array $expected): void
    {
        $this->assertSame(array_keys($expected), array_keys($this->openBillsSaid));

        foreach ($expected as $key => $want) {
            ['open' => $open, 'notices' => $notices] = $this->openBillsSaid[$key];
            $this->assertSame([$want['open_bills'], $want['owed'], $want['open_bills'] === 0 ? 0 : 1], [$open->count ?? 0, $open->owedMinor ?? 0, count($notices)], $key);

            if ($open !== null) {
                $this->assertSame($want['vendor'], $open->vendor);
                $this->assertSame([$open->atTheBank()], $notices);
            }
        }

        $this->assertSame(['Keyline Parts Supply has 1 open bill of $50.00. If this paid it, record it as a bill payment, so the cost is counted once.'], $this->openBillsSaid['pay-keyline-bank']['notices']);
    }

    /** The bank's import, its line and its match, whole. @param array<string, list<array<string, mixed>>> $expected */
    private function assertTheBank(array $expected): void
    {
        $code = static fn (int $id): string => (string) LedgerAccount::query()->findOrFail($id)->code;
        $imports = array_flip($this->typedBillLines);
        $matches = array_flip($this->replayedBillMatches);

        $this->assertSame($expected['imports'], BankImport::query()->with('lines')->where('id', '>=', $expected['imports'][0]['id'])->orderBy('id')->get()->map(static fn (BankImport $import): array => [
            'id' => $import->id, 'key' => $imports[$import->lines->first()?->id], 'account' => $code($import->account_id), 'format' => $import->format, 'lines' => $import->lines->count(), 'done_on' => $import->imported_at->toDateString(),
        ])->all());
        $this->assertSame($expected['bank_lines'], BankLine::query()->where('id', '>=', $expected['bank_lines'][0]['id'])->orderBy('id')->get()->map(static fn (BankLine $line): array => [
            'id' => $line->id, 'import' => $imports[$line->id], 'line' => BankLine::query()->where('bank_import_id', $line->bank_import_id)->where('id', '<=', $line->id)->count(), 'account' => $code($line->account_id), 'date' => substr((string) $line->line_date, 0, 10), 'description' => $line->description,
            'check_number' => $line->check_number, 'amount' => $line->amount_minor,
        ])->all());
        $this->assertSame($expected['matches'], BankMatch::query()->with('lines')->where('id', '>=', $expected['matches'][0]['id'])->orderBy('id')->get()->map(static fn (BankMatch $match): array => [
            'id' => $match->id, 'key' => $matches[$match->id], 'account' => $code($match->account_id), 'made' => $match->made, 'bank_lines' => $match->lines->pluck('bank_line_id')->filter()->values()->all(),
            'money_lines' => LedgerLine::query()->with('entry')->whereIn('id', $match->lines->pluck('ledger_line_id')->filter())->orderBy('id')->get()->map(static fn (LedgerLine $line): string => "{$line->entry->number} line {$line->line_no}")->all(),
            'request_key' => $match->request_key, 'done_on' => $match->matched_at->toDateString(),
        ])->all());
        $match = BankMatch::query()->findOrFail($this->replayedBillMatches['pay-keyline-bank']);
        $this->assertSame(['bill_payment', $this->replayedBillPayments['pay-keyline-bank']], [$match->document_type, $match->document_id]);
    }

    /** Each check's number, as proposed before it was recorded and as used. @param array<string, array<string, string>> $expected */
    private function assertTheCheckNumbers(array $expected): void
    {
        $got = [];

        foreach (BillPayment::query()->with('account')->where('method', 'check')->orderBy('id')->get() as $payment) {
            $key = (string) array_search($payment->id, $this->replayedBillPayments, true);
            $got[$key] = ['account' => $payment->account->code, 'suggested' => $this->suggestedChecks[$key], 'used' => $payment->reference];
        }

        $this->assertSame($expected, $got);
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
        $want = array_map(function (array $row) use (&$places): array {
            $places[$row['request_key']] = ($places[$row['request_key']] ?? 0) + 1;

            return ['request_key' => $this->key($row['request_key']), 'line_no' => $places[$row['request_key']]] + $row;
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
