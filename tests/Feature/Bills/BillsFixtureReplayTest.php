<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsCheck;
use App\Bills\CarriedInCheck;
use App\Bills\PayablesSettings;
use App\Ledger\Balances;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurBills;
use Tests\TestCase;

/**
 * The bills fixture (tests/Support/LarkspurBills) replayed
 * (ReplaysLarkspurBills) and compared with expected.json, as far as the bills
 * plan's order step 4 goes.
 *
 * Replayed through the services: the journal entry on payables, the start date
 * and the terms, the bill carried in, Bills 2 to 9, the customer's payment,
 * the expense, the void of Bill 6, the close, and the attempts in REPLAYED.
 *
 * Written from the expected rows and not replayed, because no service does
 * them yet (WritesLaterBillEvents): run-oct, credit-1, pay-corliss-oct,
 * pay-keyline-nov, use-keyline-rest, pay-cedar-nov, pay-corliss-savings,
 * void-corliss-savings, pay-corliss-nov, credit-2, refund-keyline and
 * pay-keyline-bank. type-keyline-line, the bank's line, is left out. The
 * attempts in LATER_ATTEMPTS are left to the steps that build what they try.
 *
 * Compared: the start date and the terms; the carried-in check, vendor by
 * vendor; every bill, whole, with its lines, its entry and its void; all 24
 * entries, line by line (those of the events written above prove only that
 * the bills' entries took their places among them); payables by vendor and
 * the trial balances at each month end, and payables on every day. After each
 * event the bills' check finds nothing. NOT compared, for later steps: the
 * rows of payments, credits, applications and refunds, what each bill is still
 * owed by day, what you owe, the suggested check numbers, paid to vendors,
 * money out, Home, and the bank.
 */
class BillsFixtureReplayTest extends TestCase
{
    use ReplaysLarkspurBills;
    use RunsOnEngines;

    /** The attempts this step's services answer. */
    private const REPLAYED = [
        'journal-on-payables', 'expense-on-payables', 'vendor-refund-on-payables', 'second-start-date', 'bill-form-twice', 'same-number-again', 'bill-line-on-payables', 'bill-line-on-checking',
        'bill-a-cent-short', 'void-bill-while-paid', 'bill-in-closed-books', 'void-form-twice', 'void-before-its-bill',
    ];

    /** The attempts on payments, credits, refunds, the bank, and retiring a vendor that is owed. */
    private const LATER_ATTEMPTS = [
        'run-form-twice', 'credit-form-twice', 'credit-above-its-bill', 'payment-of-anothers-bill', 'payment-over-without-tick', 'payment-form-twice', 'use-form-twice', 'credit-used-twice',
        'refund-form-twice', 'record-form-twice', 'void-payment-the-bank-has', 'retire-brightwater',
    ];

    /** @var list<string> */
    private array $attempted = [];

    public function test_the_bills_of_the_fixture_replay_through_the_services(): void
    {
        $expected = self::billsFixture('expected');
        $attempts = self::billsFixture()['not_posted'];
        $this->assertEqualsCanonicalizing(array_column($attempts, 'key'), [...self::REPLAYED, ...self::LATER_ATTEMPTS]);

        $this->replayLarkspurBills(function (string $after) use ($attempts, $expected): void {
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
        $this->assertTheVoid($expected['voids'][0]);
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
        $rows = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), ['vendor_bills', 'vendor_bill_lines', 'voids', 'expenses', 'ledger_entries', 'ledger_lines', 'activity_history']);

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
            'repeat' => $of['type'] === 'void' ? $this->billVoidFromTheFixture($of, $of['key']) : $this->billFromTheFixture($of, $of['key']),
        };

        if ($attempt['outcome'] === 'refused') {
            $this->assertRefused($attempt, $expected, $try, $before);
        } else {
            /** @var Model $again */
            $again = $try();
            $first = $this->replayedBills[$attempt['of']] ?? $this->replayedVoids[$attempt['of']];
            $this->assertSame([$first, false], [$again->getKey(), $again->wasRecentlyCreated], $attempt['key']);
            $entry = LedgerEntry::query()->findOrFail($again->getAttribute('entry_id') ?? $again->getAttribute('reversal_entry_id'));
            $this->assertSame($expected['returns'], ($again instanceof VendorBill ? $again->label() : "void {$first}")." ({$entry->number})", $attempt['key']);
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

    /** @param array<string, mixed> $want */
    private function assertTheVoid(array $want): void
    {
        $void = DocumentVoid::query()->with('reversal')->findOrFail($this->replayedVoids[$want['key']]);
        $this->assertSame(
            [$want['id'], $want['document_type'], (int) substr($want['document'], 5), $want['date'], $want['reason'], $want['reversal_entry'], $want['reverses'], md5($want['key'])],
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
