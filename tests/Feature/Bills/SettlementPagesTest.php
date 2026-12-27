<?php

namespace Tests\Feature\Bills;

use App\Http\Bills\BillLinks;
use App\Models\BillPayment;
use App\Models\LedgerEntry;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * The pages about paying and crediting bills (mockups/books-0.11, BM285 to
 * BM302 and BM316), drawn at the moments the approved sheets show, on the
 * bills fixture replayed through its services. Each figure is the fixture's
 * own (expected.json). What the forms refuse is SettlementFormPagesTest's.
 */
class SettlementPagesTest extends TestCase
{
    use ReplaysLarkspurBills;
    use RunsOnEngines;
    use SendsBillForms;

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    private function keyline(): string
    {
        return (string) $this->customerIds['keyline'];
    }

    public function test_the_pages_show_what_each_sheet_shows_at_its_own_moment(): void
    {
        $seen = [];
        $moments = [
            'pay-hollis-oct' => $this->theRunsForm(...),
            'run-oct' => $this->theRunsPage(...),
            'credit-1' => $this->theFirstCredit(...),
            'bill-6' => $this->theFormsOfNovember(...),
            'pay-keyline-nov' => function (): void {
                // BM292, bill-payment.
                $page = $this->read(route('expenses.bills.payments.show', 4));
                $this->assertPageSays($page, 'Payment to Keyline Parts Supply', 'Credit left', 'Not matched', 'Date paid November 3, 2027', 'Method Check 1210', 'Paid from 1010 Checking', 'Posted as J-0209', 'Applied to bills 361.85', 'Left as credit 38.15', 'Using the credit, correcting', 'Keyline Parts Supply holds $38.15 of yours. It can pay a later bill, or be paid back to you.');
                $this->assertSame([['Nov 3, 2027', 'Bill 3', 'Paid', '265.60'], ['Nov 3, 2027', 'Bill 4', 'Paid', '96.25']], $this->tableRows($page, 'What Bill payment 4 paid'));
            },
            'bill-7' => function (): void {
                // BM300, use-credit.
                $page = $this->read(route('expenses.bills.credits.use', ['vendor' => $this->keyline()]));
                $this->assertPageSays($page, 'From Bill payment 4, Nov 3, 2027 38.15', 'Credit on November 8, 2027 38.15', '$50.00 of Bill 7 is still owed after it.', 'A credit is used after it.');
                $this->assertSame('38.15', $this->formFields($page)['apply'][7]);
            },
            'pay-corliss-nov' => function (): void {
                // BM293 and BM294: a payment void, and its copy.
                $void = $this->read(route('expenses.bills.payments.show', 6));
                $this->assertPageSays($void, 'Void', 'Reversed by J-0215', 'Voided on November 12, 2027 by Owner, with J-0215: Paid from checking, not savings. Bill payment 6 keeps its number; it counts nothing. It was copied to Bill payment 7.', 'Credit after the void 0.00');
                $this->assertSame([['Nov 12, 2027', 'Bill 5', 'Paid', '168.00'], ['Nov 12, 2027', 'Bill 5', 'Released by the void', '−168.00']], $this->tableRows($void, 'What Bill payment 6 paid'));
                $this->assertStringNotContainsString('id="act-', $void);
                $copy = $this->read(route('expenses.bills.payments.show', 7));
                $this->assertPageSays($copy, 'A copy. Made by "Void and copy" from Bill payment 6, which is void. It kept that payment\'s date, November 12, 2027.', 'Paid from 1010 Checking', 'Left as credit 0.00');
            },
            'credit-2' => function (): void {
                // BM301, credit-refund-form.
                $this->travelTo('2027-11-18 12:00:00');
                $page = $this->read(route('expenses.bills.refunds.create', ['vendor' => $this->keyline()]));
                $this->assertPageSays($page, 'From Vendor credit 2, Nov 15, 2027 30.00', 'Keyline Parts Supply\'s credit on November 18, 2027 30.00', 'Up to $30.00.');
                $this->assertSame(['30.00', 'bank_transfer'], [$this->formFields($page)['amount'], $this->formFields($page)['method']]);
            },
            'refund-keyline' => function (): void {
                // BM299, vendor-credit-refunded, and BM302, credit-refund.
                $credit = $this->read(route('expenses.bills.credits.show', 2));
                $this->assertPageSays($credit, 'Refunded', 'On bill None', 'Refunded 30.00', 'Left as credit 0.00', 'Void is not available:', 'Credit refund 1');
                $this->assertSame([['Nov 18, 2027', 'Credit refund 1', 'Paid back to you', '30.00']], $this->tableRows($credit, 'Where Vendor credit 2 was used'));
                $refund = $this->read(route('expenses.bills.refunds.show', 1));
                $this->assertPageSays($refund, 'Refund from Keyline Parts Supply', 'Received into 1010 Checking', 'Posted as J-0218');
                $this->assertSame([['Vendor credit 2, Rebate', '30.00']], $this->tableRows($refund, 'The credit it paid back'));
            },
            'pay-keyline-bank' => function (): void {
                // BM295, bill-payment-matched.
                $page = $this->read(route('expenses.bills.payments.show', 8));
                $this->assertPageSays($page, 'Matched', 'On the bank\'s statement', 'Void is not available:', 'Take the match off first.');
                $this->assertStringNotContainsString(route('expenses.bills.payments.void', 8), $page);
            },
        ];

        $this->replayLarkspurBills(function (string $key) use ($moments, &$seen): void {
            if (isset($moments[$key])) {
                $moments[$key]();
                $seen[] = $key;
            }
        });

        $this->assertSame(array_keys($moments), $seen, 'every moment was looked at');
        $this->everyDocument();
        $this->everyLink();
    }

    private function theRunsForm(): void
    {
        // BM285 and BM316, record-payments; BM286, record-payments-question.
        $url = route('expenses.bills.payments.run.store');
        $form = $this->openForm($url);
        $html = (string) $this->post($url, ['action' => 'update', 'pay' => [1 => '1', 2 => '1']] + $form)->assertOk()->getContent();
        $run = self::billsFixture('expected')['payment_runs']['run-oct'];
        [$before, $after] = [self::plainCents($run['account_balance_before']), self::plainCents($run['account_balance_after'])];
        $this->assertPageSays($html, 'Ticked: 2 bills, 2 vendors', "1010 Checking on October 8, 2027 {$before}", 'These payments −1,000.00', "Left after them {$after}");
        $this->assertSame([
            ['Bill 1 2027-114 Carried in', 'Ashgrove Accounting', 'Oct 1, 2027', 'Overdue', '150.00'], ['Bill 2 WR-2027-10', 'Cedar Lane Properties', 'Oct 10, 2027', 'Open', '850.00'], ['Bill 3 K-30418', 'Keyline Parts Supply', 'Nov 5, 2027', 'Open', '312.40'],
        ], array_map(static fn (array $row): array => array_slice($row, 1), $this->tableRows($html, 'Open bills on October 8, 2027, by vendor, then the oldest due first')));

        // Every label a phone needs beside its figure.
        foreach (['Vendor' => 3, 'Due' => 3, 'Status' => 3, 'Owed' => 4] as $label => $times) {
            $this->assertSame($times, substr_count($html, "data-label=\"{$label}\""), $label);
        }

        $question = $this->askThe($url, $this->formFields($html));
        $this->assertPageSays($question, 'Record these 2 payments?', '1,000.00', "Left after them {$after}", 'Nothing is sent and nobody is paid by Anvil Books');
        $this->assertSame([['1' => '1208'], ['2' => '1209']], array_map(static fn (string $number, int $place): array => [$place + 1 => $number], array_values($this->formFields($question)['check']), [0, 1]));
    }

    private function theRunsPage(): void
    {
        // BM287, record-payments-done: here from the books alone, for the run was no page's.
        $page = $this->read(route('expenses.bills.payments.runs.show', md5('run-oct')));
        $this->assertPageSays($page, 'Payments recorded', '2 payments were recorded, $1,000.00 in all.', '1010 Checking on October 8, 2027 '.self::plainCents(self::billsFixture('expected')['payment_runs']['run-oct']['account_balance_after']));
        $this->assertSame([['Ashgrove Accounting', 'Bill 1', '150.00', 'Bill payment 1, check 1208, J-0201'], ['Cedar Lane Properties', 'Bill 2', '850.00', 'Bill payment 2, check 1209, J-0202']], $this->tableRows($page, 'The payments, one for each vendor, by name'));
    }

    private function theFirstCredit(): void
    {
        // BM298, vendor-credit.
        $page = $this->read(route('expenses.bills.credits.show', 1));
        $this->assertPageSays($page, 'Vendor credit', 'Applied', 'The vendor\'s number KC-0551', 'On bill Bill 3', 'Memo Strings sent back', 'Posted as J-0203', 'Applied to bills 46.80', 'Left as credit 0.00');
        $this->assertSame([['5010 Parts used', 'Strings sent back', '46.80']], $this->tableRows($page, 'The lines of Vendor credit 1'));
        $this->assertSame([['Oct 14, 2027', 'Bill 3', 'Applied', '46.80']], $this->tableRows($page, 'Where Vendor credit 1 was used'));

        // BM297, vendor-credit-over.
        $url = route('expenses.bills.credits.store');
        $over = (string) $this->post($url, ['action' => 'record', 'number' => 'KC-0560', 'amount' => '265.61', 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => '265.61', 'memo' => '']]] + $this->openForm("{$url}?bill=3"))->assertStatus(422)->getContent();
        $this->assertPageSays($over, 'Vendor credit 1 already took $46.80 off Bill 3. With this $265.61 its credits would come to $312.41, more than the bill\'s $312.40.', 'At most $265.60 more can be credited on Bill 3.');
    }

    private function theFormsOfNovember(): void
    {
        // BM289 to BM291: the payment's form, the rest that is not kept, and the question.
        $this->travelTo('2027-11-03 12:00:00');
        $url = route('expenses.bills.payments.store');
        $form = $this->updateForm($url, ['amount' => '400.00'] + $this->openForm("{$url}?vendor={$this->keyline()}"));
        $this->assertSame(['1210', '265.60', '96.25'], [$form['reference'], $form['apply'][3], $form['apply'][4]]);
        $refused = (string) $this->post($url, ['action' => 'record'] + $form)->assertStatus(422)->getContent();
        $this->assertPageSays($refused, 'The payment is $38.15 more than it applies. Tick to keep it as credit, or change the amounts.', 'Left over 38.15');
        $this->assertPageSays($this->askThe($url, ['keep' => '1'] + $form), 'It pays Bill 3, $265.60 and Bill 4, $96.25.', 'The rest, $38.15, is kept as a credit with Keyline Parts Supply.');
    }

    /** Every payment, credit and refund of the fixture on its own page, as expected.json has it. */
    private function everyDocument(): void
    {
        $expected = self::billsFixture('expected');

        foreach ($expected['bill_payments'] as $payment) {
            $html = $this->read(route('expenses.bills.payments.show', $payment['id']));
            $this->assertPageSays($html, $payment['label'], "Payment to {$payment['vendor']}", "Posted as {$payment['entry']}", 'Amount $'.self::plainCents($payment['amount']), self::plainCents($payment['left_at_the_end']));
            // Its entry names it, and leads back to it.
            $this->assertStringContainsString('href="'.route('expenses.bills.payments.show', $payment['id']).'">'.$payment['label'].'</a>', $this->read(route('journal.entry', LedgerEntry::query()->where('number', $payment['entry'])->sole())));
        }

        foreach ($expected['vendor_credits'] as $credit) {
            $html = $this->read(route('expenses.bills.credits.show', $credit['id']));
            $this->assertPageSays($html, $credit['label'], $credit['vendor'], $credit['number'], "Posted as {$credit['entry']}", 'Total credit '.self::plainCents($credit['total']), 'Left as credit '.self::plainCents($credit['left_at_the_end']));
            $this->assertStringContainsString('href="'.route('expenses.bills.credits.show', $credit['id']).'">', $this->read(route('journal.entry', LedgerEntry::query()->where('number', $credit['entry'])->sole())));
        }

        $refund = $expected['vendor_credit_refunds'][0];
        $this->assertStringContainsString('href="'.route('expenses.bills.refunds.show', 1).'">', $this->read(route('journal.entry', LedgerEntry::query()->where('number', $refund['entry'])->sole())));
        // The expenses list leads to each of them.
        $list = $this->read(route('expenses', ['from' => '2027-10-01', 'to' => '2027-11-30', 'void' => '1']));

        foreach ([...array_map(static fn (array $of): string => route('expenses.bills.payments.show', $of['id']), $expected['bill_payments']), route('expenses.bills.refunds.show', 1)] as $url) {
            $this->assertStringContainsString("href=\"{$url}\"", $list);
        }
    }

    private function everyLink(): void
    {
        $links = [];
        $urls = [
            route('expenses.bills'), route('expenses.bills.payments.create'), route('expenses.bills.payments.create', ['copy' => 6]), route('expenses.bills.payments.create', ['vendor' => $this->keyline()]), route('expenses.bills.payments.run'), route('expenses.bills.payments.runs.show', md5('run-oct')),
            route('expenses.bills.credits.create'), route('expenses.bills.credits.create', ['bill' => 9]), route('expenses.bills.credits.use'), route('expenses.bills.credits.use', ['vendor' => $this->keyline()]), route('expenses.bills.refunds.create'), route('expenses.bills.refunds.create', ['vendor' => $this->keyline()]),
            route('expenses.bills.payments.void', 7), route('expenses.bills.credits.void', 1), route('expenses.bills.refunds.void', 1), route('expenses.bills.take-off', 1),
            ...array_map(BillLinks::to(...), [...BillPayment::query()->get()->all(), ...VendorCredit::query()->get()->all(), ...VendorCreditRefund::query()->get()->all()]),
            ...array_map(static fn (int $id): string => route('expenses.bills.show', $id), range(1, 9)),
        ];

        foreach ($urls as $url) {
            preg_match_all('~<a [^>]*href="http://[^"/]+(/[^"#]*)~', $this->read($url), $found);

            foreach ($found[1] as $link) {
                $links[html_entity_decode($link)] = true;
            }
        }

        $this->assertGreaterThan(60, count($links));

        foreach (array_keys($links) as $link) {
            $this->assertContains($this->get($link)->getStatusCode(), [200, 302], "a page links to {$link}");
        }
    }
}
