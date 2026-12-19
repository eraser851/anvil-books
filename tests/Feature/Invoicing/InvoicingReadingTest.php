<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CarriedIn;
use App\Invoicing\CopyMessage;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPage;
use App\Invoicing\DocumentVoids;
use App\Invoicing\PaymentReceipts;
use App\Invoicing\Receivables;
use App\Invoicing\SalesHome;
use App\Invoicing\SalesTaxSummary;
use App\Invoicing\Settlements;
use App\Invoicing\Statements;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The reading side of invoicing (the invoicing plan's sections I and L),
 * after the whole invoicing fixture is replayed through its services, read
 * on the fixture's dates and compared with expected.json: the aging on each
 * month end (every customer's buckets, credit and total, every open invoice's
 * days and bucket) and its total against the ledger's receivables on every
 * day from January 31 to April 30, 2027; every invoice's status at each
 * month end; each customer's credit; the five statements; the four sales tax
 * summaries and their account checks; every payment's receipt. Home's and
 * the customer page's figures have no expectation in expected.json, so they
 * are worked out here from expected.json's aging and credit on the month
 * ends and compared. Settlements' grouped reads equal its one-at-a-time
 * reads on every day.
 */
class InvoicingReadingTest extends TestCase
{
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    public function test_the_reading_side_matches_expected_json_on_every_date_the_fixture_gives(): void
    {
        $this->replayLarkspurInvoicing();
        $expected = self::invoicingExpected();
        $names = Contact::query()->pluck('name', 'id')->all();
        $receivables = app(Receivables::class);
        $settlements = app(Settlements::class);

        // The aging on each month end, customer by customer and invoice by invoice.
        foreach ($expected['aging'] as $date => $want) {
            $aging = $receivables->agingOn($date);
            $this->assertSame($want['buckets'], array_column($aging->buckets, 'key'), "the buckets on {$date}");
            $byCustomer = [];

            foreach ($aging->customers as $row) {
                $byCustomer[$row['customer']] = $row['buckets'] + ['credit' => $row['credit_minor'], 'total' => $row['total_minor']];
            }

            $this->assertSame(array_keys($want['by_customer']), array_keys($byCustomer), "the customers aged on {$date}, in order");

            foreach ($want['by_customer'] as $customer => $figures) {
                $this->assertSame($figures, $byCustomer[$customer], "{$customer} aged on {$date}");
            }

            $this->assertSame($want['totals'], $aging->totals['buckets'] + ['credit' => $aging->totals['credit_minor'], 'total' => $aging->totals['total_minor']], "the totals on {$date}");
            $this->assertSame($want['invoices'], array_map(static fn (array $invoice): array => [
                'number' => $invoice['number'],
                'kind' => $invoice['kind'],
                'customer' => $names[$invoice['contact_id']],
                'due_date' => $invoice['due_date'],
                'days_past_due' => $invoice['days_past_due'],
                'bucket' => $invoice['bucket'],
                'open' => $invoice['open_minor'],
            ], $aging->invoices), "the open invoices on {$date}");
            $this->assertTrue($aging->matchesTheLedger(), "the aging equals receivables on {$date}");
        }

        // On every day: the aging's total is the ledger's receivables, customer by customer, and the grouped reads equal the single ones.
        foreach ($expected['receivables_by_day'] as $date => $want) {
            $aging = $receivables->agingOn($date);
            $this->assertSame($want['total'], $aging->receivablesMinor, "receivables on {$date}");
            $this->assertSame(0, $aging->differenceMinor, "the aging against receivables on {$date}");
            $this->assertSame($want['total'], $aging->totals['total_minor'], "the aging's total on {$date}");
            $got = [];

            foreach ($aging->customers as $row) {
                if ($row['total_minor'] !== 0) {
                    $got[$row['customer']] = $row['total_minor'];
                }
            }

            $wantByCustomer = array_filter($want['by_customer']);
            ksort($got);
            ksort($wantByCustomer);
            $this->assertSame($wantByCustomer, $got, "the aging by customer on {$date}");

            $invoices = Invoice::query()->where('issue_date', '<=', $date)->orderBy('id')->get();
            $single = [];

            foreach ($invoices as $invoice) {
                $single[$invoice->id] = $settlements->openBalance($invoice, $date);
            }

            $this->assertSame($single, $settlements->openBalances($invoices, $date), "open balances on {$date}");
            $credits = [];

            foreach ($this->customerIds as $id) {
                $credit = $settlements->creditOn($id, $date);

                if ($credit !== 0) {
                    $credits[$id] = $credit;
                }
            }

            ksort($credits);
            $this->assertSame($credits, $settlements->creditsOn($date), "credit on {$date}");
        }

        // Each invoice's status and open balance at each month end.
        foreach ($expected['invoice_status'] as $date => $statuses) {
            $got = [];

            foreach ($receivables->invoicesOn($date) as $invoice) {
                $got[$invoice['number']] = ['status' => $invoice['status'], 'open' => $invoice['open_minor']];
            }

            $want = [];

            foreach ($statuses as $number => $status) {
                $want[(string) $number] = ['status' => str_replace(' ', '_', $status['status']), 'open' => $status['open']];
            }

            ksort($got);
            ksort($want);
            $this->assertSame($want, $got, "the invoices' status on {$date}");
        }

        // Each customer's credit on the dates expected.json gives.
        foreach ($expected['customer_credit'] as $date => $want) {
            $got = [];

            foreach ($settlements->creditsOn($date) as $id => $credit) {
                $got[$names[$id]] = $credit;
            }

            ksort($got);
            ksort($want);
            $this->assertSame($want, $got, "credit on {$date}");
        }

        // The statements.
        $period = self::invoicingFixture()['report_dates']['statements'];

        foreach ($expected['statements'] as $customer => $want) {
            $statement = app(Statements::class)->for((int) array_search($customer, $names, true), $period['from'], $period['to']);
            $this->assertSame($want['balance_before'], $statement['balance_before_minor'], "{$customer}'s balance before");
            $this->assertSame($want['lines'], array_map(static fn (array $line): array => [
                'date' => $line['date'],
                'what' => $line['what'],
                'document' => $line['document'],
                'entry' => $line['entry'],
                'charges' => $line['charges_minor'],
                'credits' => $line['credits_minor'],
                'balance' => $line['balance_minor'],
            ], $statement['lines']), "{$customer}'s statement lines");
            $this->assertSame($want['balance_after'], $statement['balance_after_minor'], "{$customer}'s balance after");
            $this->assertSame(0, $statement['difference_minor'], "{$customer}'s statement against receivables");
            $customerOf = array_column($expected['invoices'], 'customer', 'number');
            $this->assertSame(
                array_values(array_map(static fn (array $row): array => [$row['date'], $row['invoice'], $row['amount'], $row['reason']], array_filter($expected['applications'], static fn (array $row): bool => $customerOf[$row['invoice']] === $customer && $row['date'] >= $period['from'] && $row['date'] <= $period['to']))),
                array_map(static fn (array $row): array => [$row['date'], $row['invoice'], $row['amount_minor'], $row['reason']], $statement['applications']),
                "{$customer}'s applications and releases in the period, which move no balance",
            );
            $this->assertSame(max(0, $want['balance_after']), $statement['amount_due_minor']);
            $this->assertSame($expected['customer_credit'][$period['to']][$customer] ?? 0, $statement['credit_minor'], "{$customer}'s credit at the end");
            $this->assertSame(
                array_values(array_filter($expected['aging'][$period['to']]['invoices'], static fn (array $invoice): bool => $invoice['customer'] === $customer)),
                array_map(static fn (array $invoice): array => [
                    'number' => $invoice['number'], 'kind' => $invoice['kind'], 'customer' => $customer, 'due_date' => $invoice['due_date'],
                    'days_past_due' => $invoice['days_past_due'], 'bucket' => $invoice['bucket'], 'open' => $invoice['open_minor'],
                ], $statement['open_invoices']),
                "{$customer}'s open invoices at the end",
            );
        }

        // The sales tax summaries and their account checks.
        foreach ($expected['sales_tax'] as $label => $want) {
            $summary = app(SalesTaxSummary::class)->between($want['from'], $want['to']);
            $this->assertSame($want['by_rate'], array_map(static fn (array $row): array => array_diff_key($row, ['rate' => true]), $summary['by_rate']), "the sales tax of {$label}, by rate");
            $this->assertSame($want['net'], $summary['net'], "the net sales tax of {$label}");

            foreach (['account_moved_by_documents', 'account_moved_by_other_entries', 'other_entries', 'account_moved'] as $field) {
                $this->assertSame($want[$field], $summary[$field], "{$field} in {$label}");
            }

            $this->assertSame(0, $summary['difference'], "the summary of {$label} ties to the account");
            $this->assertTrue($summary['agrees']);
            $this->assertSame($want['net']['tax'] < 0, $summary['below_zero'], "below zero in {$label}");
        }

        $march = app(SalesTaxSummary::class)->between('2027-03-01', '2027-03-31');
        $this->assertSame('Net tax is below zero for these dates: (0.31).', $march['below_zero_sentence']);
        $this->assertSame(-31, $march['net']['tax'], 'a month below zero is carried as a number below zero');
        $months = app(SalesTaxSummary::class)->byMonth('2027-02-01', '2027-04-30');
        $this->assertSame(['2027-02', '2027-03', '2027-04'], array_column($months, 'month'));
        $this->assertSame([$expected['sales_tax']['2027-02']['net'], $expected['sales_tax']['2027-03']['net'], $expected['sales_tax']['2027-04']['net']], array_column($months, 'net'));

        // Every payment's receipt.
        foreach ($expected['payments'] as $want) {
            $receipt = app(PaymentReceipts::class)->for($want['id']);
            $this->assertSame("Payment {$want['id']}", $receipt['label']);
            $this->assertSame([$want['customer'], $want['date'], $want['amount'], $want['method'], $want['reference']], [$receipt['customer']['name'], $receipt['date'], $receipt['amount_minor'], $receipt['method'], $receipt['reference']], "payment {$want['id']}");
            $this->assertSame($want['kept_as_credit'], $receipt['kept_as_credit_minor'] > 0, "payment {$want['id']} kept as credit");
            $this->assertSame($receipt['amount_minor'], $receipt['applied_minor'] + $receipt['kept_as_credit_minor']);
            $this->assertSame($want['void'] === null ? null : [$want['void']['date'], $want['void']['entry']], $receipt['void'] === null ? null : [$receipt['void']['date'], $receipt['void']['entry']], "payment {$want['id']}'s void");
        }

        $first = app(PaymentReceipts::class)->for(1);
        $this->assertSame('check 2231', $first['method_and_reference']);
        $this->assertSame([['Invoice 1041', 66000], ['INV-1045', 37034]], array_map(static fn (array $row): array => [$row['label'], $row['amount_minor']], $first['applied']));
        $this->assertSame(0, $first['kept_as_credit_minor']);

        // Home and the customer page on each month end, worked out from expected.json's aging and credit.
        foreach ($expected['aging'] as $date => $want) {
            $overdue = array_values(array_filter($want['invoices'], static fn (array $invoice): bool => $invoice['days_past_due'] > 0));
            $home = app(SalesHome::class)->on($date);
            $this->assertSame($want['totals']['total'], $home['owed_minor'], "owed to you on {$date}");
            $this->assertSame(array_sum(array_column($overdue, 'open')), $home['overdue_minor'], "overdue on {$date}");
            $this->assertSame(count($overdue), $home['overdue_count']);
            $this->assertSame(-$want['totals']['credit'], $home['credits_minor'], "credits on {$date}");
            usort($overdue, static fn (array $a, array $b): int => $b['days_past_due'] <=> $a['days_past_due']);
            $this->assertSame(array_column(array_slice($overdue, 0, 5), 'number'), array_column($home['most_overdue'], 'number'), "the most overdue on {$date}");

            foreach ($this->customerIds as $id) {
                $mine = array_values(array_filter($want['invoices'], static fn (array $invoice): bool => $invoice['customer'] === $names[$id]));
                $late = array_filter($mine, static fn (array $invoice): bool => $invoice['days_past_due'] > 0);
                $page = app(CustomerPage::class)->on($id, $date);
                $dues = array_column($mine, 'due_date');
                sort($dues);
                $this->assertSame(
                    [array_sum(array_column($mine, 'open')), array_sum(array_column($late, 'open')), count($late), $expected['customer_credit'][$date][$names[$id]] ?? 0, $dues[0] ?? null],
                    [$page['owed_minor'], $page['overdue_minor'], $page['overdue_count'], $page['credit_minor'], $page['oldest_due']],
                    "{$names[$id]}'s page on {$date}",
                );
                $this->assertSame(array_column($mine, 'number'), array_column($page['open_invoices'], 'number'));
            }
        }

        $this->assertSame('2027-03-31', app(SalesHome::class)->on('2027-04-30')['closed_through']);

        // The actions a page offers carry the very refusals the services give when asked to do them.
        $hollis = $this->customerIds['hollis'] ?? (int) array_search('Hollis Academy of Music', $names, true);
        $westbrook = (int) array_search('Westbrook Community Choir', $names, true);
        $page = app(CustomerPage::class)->on($westbrook, '2027-04-30');
        $this->assertFalse($page['actions']['apply_credit']['allowed']);
        $this->assertSame([CustomerPage::NO_OPEN_INVOICE], array_map(static fn (Refusal $refusal): string => $refusal->reason, $page['actions']['apply_credit']['refusals']));
        $this->assertTrue($page['actions']['new_invoice']['allowed']);
        $payment9 = collect($page['payments'])->firstWhere('payment_id', 9);
        $this->assertSame('2027-04-10', $payment9['void_date']);
        $this->assertSame([Reasons::ALREADY_VOID], array_map(static fn (Refusal $refusal): string => $refusal->reason, $payment9['actions']['void']['refusals']));
        $this->assertSame($this->refusedBy(fn () => app(DocumentVoids::class)->voidPayment(9, '2027-04-30', 'Again', md5('again'))), $this->sentences($payment9['actions']['void']['refusals']));

        $inv1053 = Invoice::query()->where('number', 'INV-1053')->firstOrFail();
        $page = app(CustomerPage::class)->on($inv1053->contact_id, '2027-04-30');
        $row = collect($page['invoices'])->firstWhere('number', 'INV-1053');
        $this->assertSame('written_off', $row['status']);
        $this->assertFalse($row['actions']['void']['allowed']);
        $this->assertSame($this->refusedBy(fn () => app(DocumentVoids::class)->voidInvoice($inv1053->id, '2027-04-30', 'A test of the refusal', md5('void-1053'))), $this->sentences($row['actions']['void']['refusals']));
        $this->assertFalse($row['actions']['credit_note']['allowed']);
        $issued = $this->refusedBy(fn () => app(CreditNotes::class)->issue($inv1053->id, ['credit_date' => '2027-04-30', 'reason' => 'A test', 'lines' => [['item_id' => null, 'description' => 'Back', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => (int) DB::table('invoice_lines')->where('invoice_id', $inv1053->id)->value('account_id'), 'taxable' => false]]], md5('cn-1053')));
        $this->assertSame($this->sentences($row['actions']['credit_note']['refusals']), array_slice($issued, 0, count($row['actions']['credit_note']['refusals'])));
        $this->assertFalse($row['actions']['write_off']['allowed']);

        $carried = collect(app(CustomerPage::class)->on($hollis, '2027-04-30')['invoices'])->firstWhere('number', '1042');
        $this->assertSame('Invoice 1042', $carried['label']);
        $this->assertSame([Reasons::CARRIED_IN_ITEM], array_map(static fn (Refusal $refusal): string => $refusal->reason, $carried['actions']['void']['refusals']));
        $this->assertTrue($carried['actions']['write_off']['allowed'], 'a carried-in invoice can be written off');

        // The Copy message of INV-1045, as drawn.
        $note = self::invoicingFixture()['setup']['invoice_note'];
        $message = app(CopyMessage::class)->forInvoice(Invoice::query()->where('number', 'INV-1045')->firstOrFail());
        $this->assertSame('Invoice INV-1045 from Larkspur Piano Service', $message['subject']);
        $this->assertSame("Hello,\n\nHere is invoice INV-1045 for \$370.34, due March 5, 2027. The PDF is attached.\n\n{$note}\n\n".User::query()->findOrFail(1)->name."\nLarkspur Piano Service", $message['body']);
        $this->assertSame("{$message['subject']}\n\n{$message['body']}", $message['text']);
    }

    /**
     * The sentences of what a service refuses, the write rolled back.
     *
     * @return list<string>
     */
    private function refusedBy(\Closure $write): array
    {
        $before = [DB::table('voids')->count(), DB::table('credit_notes')->count(), DB::table('ledger_entries')->count()];

        try {
            $write();
        } catch (Refused $refused) {
            $this->assertSame($before, [DB::table('voids')->count(), DB::table('credit_notes')->count(), DB::table('ledger_entries')->count()], 'a refusal writes nothing');

            return $this->sentences($refused->refusals());
        }

        $this->fail('The service did not refuse.');
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return list<string>
     */
    private function sentences(array $refusals): array
    {
        return array_map(static fn (Refusal $refusal): string => "{$refusal->reason}: {$refusal->sentence}", $refusals);
    }

    public function test_days_past_due_are_never_below_zero_and_the_buckets_meet_at_their_edges(): void
    {
        $this->assertSame(0, Receivables::daysPastDue('2027-05-02', '2027-04-30'), 'not yet due');
        $this->assertSame(0, Receivables::daysPastDue('2027-04-30', '2027-04-30'), 'due today');
        $this->assertSame(1, Receivables::daysPastDue('2027-04-29', '2027-04-30'));
        $this->assertSame(59, Receivables::daysPastDue('2027-01-01', '2027-03-01'), 'across February');
        $this->assertSame(366, Receivables::daysPastDue('2027-11-01', '2028-11-01'), 'across a leap day');

        foreach ([0 => 'current', 1 => '1-30', 30 => '1-30', 31 => '31-60', 60 => '31-60', 61 => '61-90', 90 => '61-90', 91 => 'over-90', 4000 => 'over-90'] as $days => $bucket) {
            $this->assertSame($bucket, Receivables::bucket($days), "{$days} days");
        }

        $this->assertSame('8%', SalesTaxSummary::percent(80000));
        $this->assertSame('8.25%', SalesTaxSummary::percent(82500));
        $this->assertSame('(0.31)', SalesTaxSummary::bracketed(-31));
        $this->assertSame('1,433.34', SalesTaxSummary::bracketed(143334));
    }

    public function test_the_aging_reads_a_fixed_number_of_queries_whatever_the_number_of_invoices(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $tamsin = (int) Contact::query()->where('name', 'Tamsin Okafor')->value('id');
        $few = $this->queriesToRead($tamsin);
        $open = count(app(Receivables::class)->agingOn('2027-02-28')->invoices);

        for ($i = 1; $i <= 60; $i++) {
            app(CarriedIn::class)->invoice(['contact_id' => $tamsin, 'old_number' => "OLD-{$i}", 'issue_date' => '2026-10-15', 'due_date' => Dates::addDays('2026-11-01', $i), 'amount_minor' => 1000 + $i]);
        }

        $this->assertSame($few, $this->queriesToRead($tamsin), 'sixty more invoices, the same number of queries');
        $aging = app(Receivables::class)->agingOn('2027-02-28');
        $this->assertCount($open + 60, $aging->invoices);
        $this->assertSame($aging->totals['total_minor'] - $aging->receivablesMinor, $aging->differenceMinor, 'the difference is the aging less receivables, and carried-in rows with no opening balance behind them show in it');
        $this->assertNotSame(0, $aging->differenceMinor);
        $this->assertFalse($aging->matchesTheLedger());
    }

    /** How many queries the aging, a statement and a customer's page take. */
    private function queriesToRead(int $contactId): array
    {
        $counts = [];

        foreach ([
            'aging' => static fn () => app(Receivables::class)->agingOn('2027-02-28'),
            'statement' => static fn () => app(Statements::class)->for($contactId, '2027-02-01', '2027-02-28'),
            'home' => static fn () => app(SalesHome::class)->on('2027-02-28'),
        ] as $what => $read) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read();
            $counts[$what] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $counts;
    }
}
