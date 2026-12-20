<?php

namespace Tests\Feature\Invoicing;

use App\History\Action;
use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Ledger\Lock;
use App\Ledger\Refused;
use App\Models\CreditApplication;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerEntry;
use App\Models\RefundDraw;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Payments, applying credit, refunds and their voids (the invoicing plan's
 * order step 9; sections D, G and I), through CustomerPayments,
 * CreditApplications, CustomerRefunds and DocumentVoids, on the invoicing
 * fixture's start (the carried-in invoices and credit). The fixture replay
 * covers the fixture's own events and attempts; these cover the rest: the
 * proposal, each refusal, each form sent twice, the releases of a payment's
 * void and the credit a refund's void gives back.
 */
class CustomerSettlementsTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
    }

    private function day(string $date): void
    {
        $this->travelTo("{$date} 12:00:00");
    }

    /** INV-1045's shape for Tamsin Okafor: one hour of repair, 86.67, no tax. */
    private function invoice(string $contact = 'okafor', string $date = '2027-02-12', string $quantity = '1'): Invoice
    {
        $this->day($date);

        return app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds[$contact],
            'lines' => [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => $quantity]],
        ]));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $applications  [invoice id, amount]
     * @param  array<string, mixed>  $more
     */
    private function pay(string $contact, string $date, int $amount, array $applications, bool $keep = false, string $key = 'payment', array $more = []): CustomerPayment
    {
        $this->day($date);

        return app(CustomerPayments::class)->record($more + [
            'contact_id' => $this->customerIds[$contact],
            'payment_date' => $date,
            'amount_minor' => $amount,
            'method' => 'check',
            'reference' => '2231',
            'account_id' => $this->accountId('1010'),
            'applications' => array_map(static fn (array $row): array => ['invoice_id' => $row[0], 'amount_minor' => $row[1]], $applications),
            'keep_credit' => $keep,
        ], md5($key));
    }

    private function refund(string $contact, string $date, int $amount, string $key = 'refund'): CustomerRefund
    {
        $this->day($date);

        return app(CustomerRefunds::class)->pay($this->customerIds[$contact], [
            'refund_date' => $date, 'amount_minor' => $amount, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '1302',
        ], md5($key));
    }

    /** @param list<array{0: int, 1: int}> $applications */
    private function applyCredit(string $contact, string $date, array $applications, string $key = 'apply'): CreditApplication
    {
        $this->day($date);

        return app(CreditApplications::class)->apply($this->customerIds[$contact], [
            'applied_date' => $date,
            'applications' => array_map(static fn (array $row): array => ['invoice_id' => $row[0], 'amount_minor' => $row[1]], $applications),
        ], md5($key));
    }

    /** @return array<string, mixed> every count and number these services could change */
    private function footprint(): array
    {
        $tables = ['customer_payments', 'customer_refunds', 'credit_applications', 'refund_draws', 'applications', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history'];
        $print = array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
        $print['sequences'] = DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->map(static fn (mixed $next): int => (int) $next)->all();

        return $print;
    }

    /** @return list<string> the reasons, after checking the refusal wrote nothing */
    private function refusedBy(Closure $attempt, ?string &$message = null): array
    {
        $before = $this->footprint();

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, $this->footprint(), 'a refusal writes nothing and takes no number');
            $message = $refused->getMessage();

            return $refused->reasons();
        }

        $this->fail('It was not refused.');
    }

    /** @return list<array{0: string, 1: int, 2: string|null}> an entry's lines: account code, amount, contact name */
    private function linesOf(int $entryId): array
    {
        return DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('entry_id', $entryId)->orderBy('line_no')
            ->get(['code', 'amount_minor', 'contacts.name as contact'])
            ->map(static fn (object $line): array => [(string) $line->code, (int) $line->amount_minor, $line->contact === null ? null : (string) $line->contact])
            ->all();
    }

    public function test_a_payment_posts_applies_in_the_order_given_and_records_one_history_line(): void
    {
        $invoice = $this->invoice();
        $carried = $this->carriedInIds['ci-1043'];
        $payment = $this->pay('okafor', '2027-02-16', 30000, [[$invoice->id, 8667], [$carried, 16500]], keep: true);

        $entry = LedgerEntry::query()->findOrFail($payment->entry_id);
        $this->assertSame(['customer_payment', $payment->id, 'received', 'customer_payment', '2027-02-16', 'Payment from Tamsin Okafor, check 2231'], [
            $entry->source_type, $entry->source_id, $entry->source_event, $entry->kind, substr((string) $entry->entry_date, 0, 10), $entry->memo,
        ]);
        $this->assertSame([['1010', 30000, null], ['1200', -30000, 'Tamsin Okafor']], $this->linesOf($entry->id));

        $this->assertSame([[$invoice->id, 8667], [$carried, 16500]], InvoiceApplication::query()->where('from_type', 'payment')->where('from_id', $payment->id)->orderBy('id')->get()
            ->map(static fn (InvoiceApplication $row): array => [$row->invoice_id, $row->amount_minor])->all());
        $this->assertSame(30000 - 8667 - 16500, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-02-16'));

        $history = HistoryEntry::query()->where('action', Action::PAYMENT_RECORDED)->sole();
        $this->assertSame($payment->id, (int) $history->subject_id);
    }

    public function test_the_same_payment_form_sent_twice_gives_one_payment(): void
    {
        $invoice = $this->invoice();
        $first = $this->pay('okafor', '2027-02-16', 8667, [[$invoice->id, 8667]]);
        $before = $this->footprint();
        $again = $this->pay('okafor', '2027-02-16', 8667, [[$invoice->id, 8667]]);

        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame($before, $this->footprint());
    }

    public function test_the_proposal_fills_the_oldest_due_first(): void
    {
        $this->day('2027-02-16');
        $proposal = app(CustomerPayments::class)->proposeFill($this->customerIds['pinecrest'], '2027-02-16', 50000);

        // 1038 (due December 2026) before 1044 (due January 2027): the carried-in invoices in due-date order.
        $this->assertSame([['1038', 33000, 33000], ['1044', 49500, 17000]], array_map(static fn (array $row): array => [$row['number'], $row['open'], $row['amount_minor']], $proposal['rows']));
        $this->assertSame(0, $proposal['left_over']);
        $this->assertSame(500, app(CustomerPayments::class)->proposeFill($this->customerIds['pinecrest'], '2027-02-16', 83000)['left_over']);
    }

    public function test_a_payment_names_every_refusal_at_once(): void
    {
        $invoice = $this->invoice();
        $westbrook = $this->invoice('westbrook', '2027-02-12');

        $this->assertSame(['amount_not_above_zero', 'account_not_bank', 'method_invalid', 'invoice_other_customer'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 0, [[$westbrook->id, 100]], more: [
            'account_id' => $this->accountId('4010'), 'method' => 'barter',
        ])));

        $this->assertSame(['applications_over_payment'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 5000, [[$invoice->id, 8667]])));
        $this->assertSame(['application_over_open_balance'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 9000, [[$invoice->id, 9000]])));
        $this->assertSame(['application_over_open_balance'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 9000, [[$invoice->id, 5000], [$invoice->id, 4000]])), 'rows on one invoice add up');
        $this->assertSame(['amount_not_above_zero'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 9000, [[$invoice->id, -100]], keep: true)));
        $this->assertSame(['application_before_document_date'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-11', 8667, [[$invoice->id, 8667]])));

        $this->assertSame(['leftover_not_kept_as_credit'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-16', 10000, [[$invoice->id, 8667]]), $message));
        $this->assertStringContainsString('The payment is $13.33 more than the invoices it applies to. Tick "Keep $13.33 as credit", or change the amounts.', (string) $message);

        // A row of $0.00 applies nothing and is left out.
        $payment = $this->pay('okafor', '2027-02-16', 8667, [[$invoice->id, 8667], [$this->carriedInIds['ci-1043'], 0]]);
        $this->assertSame(1, InvoiceApplication::query()->where('from_id', $payment->id)->count());
    }

    public function test_a_payment_cannot_be_dated_in_closed_books_nor_pay_a_void_invoice(): void
    {
        $invoice = $this->invoice();
        $this->day('2027-03-02');
        app(Lock::class)->close('2027-02-28');
        $this->assertSame(['date_in_closed_books'], $this->refusedBy(fn () => $this->pay('okafor', '2027-02-27', 8667, [[$invoice->id, 8667]]), $message));
        $this->assertStringContainsString("The books are closed through February 28, 2027, so a payment can't be dated February 27, 2027.", (string) $message);

        app(DocumentVoids::class)->voidInvoice($invoice, '2027-03-02', 'Wrong customer', md5('void'));
        $this->assertSame(['invoice_void'], $this->refusedBy(fn () => $this->pay('okafor', '2027-03-03', 8667, [[$invoice->id, 8667]])));
    }

    public function test_applying_credit_draws_oldest_first_one_row_per_credit(): void
    {
        $invoice = $this->invoice('pinecrest', '2027-02-18', '6');
        $payment = $this->pay('pinecrest', '2027-02-20', 100000, [[$this->carriedInIds['ci-1038'], 33000], [$this->carriedInIds['ci-1044'], 49500]], keep: true);

        $entries = LedgerEntry::query()->count();
        $form = $this->applyCredit('pinecrest', '2027-02-21', [[$invoice->id, 40000]]);
        $rows = app(CreditApplications::class)->applicationsOf($form);

        // CI-0001 (December 22) first, all of its 330.00, then 70.00 of the payment's 175.00.
        $this->assertSame([['credit_note', $this->carriedInCreditIds['ci-credit-pinecrest'], 33000], ['payment', $payment->id, 7000]], array_map(static fn (InvoiceApplication $row): array => [$row->from_type, $row->from_id, $row->amount_minor], $rows));
        $this->assertSame($entries, LedgerEntry::query()->count(), 'nothing posts');
        $this->assertSame(10500, app(Settlements::class)->creditOn($this->customerIds['pinecrest'], '2027-02-21'));

        $before = $this->footprint();
        $again = $this->applyCredit('pinecrest', '2027-02-21', [[$invoice->id, 40000]]);
        $this->assertSame([$form->id, false], [$again->id, $again->wasRecentlyCreated], 'the same form sent twice applies once');
        $this->assertSame($before, $this->footprint());

        $this->assertSame(['application_over_credit'], $this->refusedBy(fn () => $this->applyCredit('pinecrest', '2027-02-21', [[$invoice->id, 10600]], 'more'), $message));
        $this->assertStringContainsString("Pinecrest Senior Living's credit on February 21, 2027 is \$105.00. The amounts applied add up to \$106.00, \$1.00 more than that.", (string) $message);
        $this->assertSame(['nothing_applied'], $this->refusedBy(fn () => $this->applyCredit('pinecrest', '2027-02-21', [], 'none')));
    }

    public function test_credit_applied_on_a_date_is_refused_when_a_later_date_has_less(): void
    {
        $invoice = $this->invoice('westbrook', '2027-02-12', '10');
        $other = $this->invoice('westbrook', '2027-02-12');
        $this->pay('westbrook', '2027-02-14', 20000, [], keep: true, key: 'ahead');
        // On February 20 the 200.00 goes to the other invoice: from then 113.33 is left.
        $this->applyCredit('westbrook', '2027-02-20', [[$other->id, 8667]], 'later');

        // On February 15 alone 200.00 is there; from February 20 only 113.33.
        $this->assertSame(['application_over_credit'], $this->refusedBy(fn () => $this->applyCredit('westbrook', '2027-02-15', [[$invoice->id, 20000]], 'earlier'), $message));
        $this->assertStringContainsString("Westbrook Community Choir's credit on February 15, 2027 is \$200.00, and only \$113.33 can be applied on that date: the rest is taken by something dated later (credit applied, a refund or a void). The amounts applied add up to \$200.00, \$86.67 more than that.", (string) $message);
        $this->applyCredit('westbrook', '2027-02-15', [[$invoice->id, 11333]], 'fits');
        $this->assertSame(0, app(Settlements::class)->lowestCreditFrom($this->customerIds['westbrook'], '2027-02-15'));
    }

    public function test_a_refund_pays_back_credit_and_records_what_it_drew_from(): void
    {
        $first = $this->pay('westbrook', '2027-03-18', 20000, [], keep: true, key: 'first');
        $second = $this->pay('westbrook', '2027-03-19', 60000, [], keep: true, key: 'second');
        $refund = $this->refund('westbrook', '2027-03-24', 50000);

        $entry = LedgerEntry::query()->findOrFail($refund->entry_id);
        $this->assertSame(['customer_refund', $refund->id, 'paid', 'customer_refund', 'Refund to Westbrook Community Choir, check 1302'], [$entry->source_type, $entry->source_id, $entry->source_event, $entry->kind, $entry->memo]);
        $this->assertSame([['1200', 50000, 'Westbrook Community Choir'], ['1010', -50000, null]], $this->linesOf($entry->id));
        $this->assertSame([['payment', $first->id, 20000], ['payment', $second->id, 30000]], RefundDraw::query()->orderBy('id')->get()
            ->map(static fn (RefundDraw $draw): array => [$draw->from_type, $draw->from_id, $draw->amount_minor])->all());
        $this->assertSame(30000, app(Settlements::class)->creditOn($this->customerIds['westbrook'], '2027-03-24'));

        $this->assertSame(['refund_over_credit'], $this->refusedBy(fn () => $this->refund('westbrook', '2027-03-25', 30001, 'more'), $message));
        $this->assertStringContainsString("Westbrook Community Choir's credit on March 25, 2027 is \$300.00. A refund can be at most the credit.", (string) $message);

        // A refund dated before a later application is measured against that later date too.
        $invoice = $this->invoice('westbrook', '2027-03-26');
        $this->applyCredit('westbrook', '2027-03-26', [[$invoice->id, 8667]]);
        $this->assertSame(['refund_over_credit'], $this->refusedBy(fn () => $this->refund('westbrook', '2027-03-25', 30000, 'before'), $message));
        $this->assertStringContainsString("Westbrook Community Choir's credit on March 25, 2027 is \$300.00, and only \$213.33 can be refunded on that date: the rest is taken by something dated later (credit applied, a refund or a void). A refund can be at most \$213.33.", (string) $message);

        // No credit, or credit on the day that something later takes all of: said plainly, with no amount nobody asked for.
        $this->assertSame('Westbrook Community Choir has no credit on March 25, 2027.', Settlements::creditWords('Westbrook Community Choir', '2027-03-25', 0, 0, 'refunded'));
        $this->assertSame("Westbrook Community Choir's credit on March 25, 2027 is \$300.00, and none of it can be applied on that date: it is taken by something dated later (credit applied, a refund or a void).", Settlements::creditWords('Westbrook Community Choir', '2027-03-25', 30000, 0, 'applied'));
    }

    public function test_a_payment_void_releases_what_it_paid_on_the_void_date(): void
    {
        $invoice = $this->invoice();
        $payment = $this->pay('okafor', '2027-02-16', 25167, [[$invoice->id, 8667], [$this->carriedInIds['ci-1043'], 16500]]);
        $this->day('2027-02-20');
        $void = app(DocumentVoids::class)->voidPayment($payment, '2027-02-20', 'The check bounced.', md5('void'));

        $this->assertSame('customer_payment', $void->document_type);
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame('Void of payment '.$payment->id.' from Tamsin Okafor: The check bounced.', $reversal->memo);
        $this->assertSame([['1010', -25167, null], ['1200', 25167, 'Tamsin Okafor']], $this->linesOf($reversal->id));

        $releases = InvoiceApplication::query()->where('request_key', md5('void'))->orderBy('id')->get();
        $this->assertSame([[-8667, 'payment voided', '2027-02-20'], [-16500, 'payment voided', '2027-02-20']], $releases->map(static fn (InvoiceApplication $row): array => [$row->amount_minor, $row->reason, substr((string) $row->applied_date, 0, 10)])->all());
        $this->assertSame(8667, app(Settlements::class)->openBalance($invoice, '2027-02-20'));
        $this->assertSame(0, app(Settlements::class)->openBalance($invoice, '2027-02-19'));
        $this->assertSame(0, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-02-20'));

        $again = app(DocumentVoids::class)->voidPayment($payment, '2027-02-20', 'The check bounced.', md5('void again'));
        $this->assertSame([$void->id, false], [$again->id, $again->wasRecentlyCreated], 'the same void asked for again');
        $this->assertSame(['already_void'], $this->refusedBy(fn () => app(DocumentVoids::class)->voidPayment($payment, '2027-02-21', 'Another reason', md5('another'))));
    }

    public function test_a_payment_void_is_refused_before_its_date_or_an_application_from_it_or_when_credit_would_go_below_zero(): void
    {
        $invoice = $this->invoice('westbrook', '2027-02-12');
        $payment = $this->pay('westbrook', '2027-02-14', 20000, [], keep: true, key: 'ahead');
        $this->applyCredit('westbrook', '2027-02-18', [[$invoice->id, 8667]]);
        $voids = app(DocumentVoids::class);

        $this->day('2027-02-20');
        $this->assertContains('void_before_document_date', $this->refusedBy(fn () => $voids->voidPayment($payment, '2027-02-13', 'Wrong', md5('a'))));
        $this->assertContains('void_before_application', $this->refusedBy(fn () => $voids->voidPayment($payment, '2027-02-17', 'Wrong', md5('b'))));

        // After the application, voiding takes the 200.00 back but only 113.33 of it is still credit: refused.
        $refund = $this->refund('westbrook', '2027-02-19', 11333);
        $this->assertSame(['credit_below_zero'], $this->refusedBy(fn () => $voids->voidPayment($payment, '2027-02-20', 'Wrong', md5('c')), $message));
        $this->assertStringContainsString('Void the refund first.', (string) $message);

        // The refund voided first gives its draw back; the payment's void still meets the application, made from it, on February 18.
        $voids->voidRefund($refund, '2027-02-20', 'Paid by mistake', md5('refund void'));
        $this->assertSame(11333, app(Settlements::class)->creditOn($this->customerIds['westbrook'], '2027-02-20'));
        $this->assertSame([], RefundDraw::query()->where('amount_minor', '<', 0)->pluck('id')->all(), 'a refund void writes no draw');
        $void = $voids->voidPayment($payment, '2027-02-20', 'Wrong', md5('d'));
        $this->assertTrue($void->wasRecentlyCreated);
        $this->assertSame(8667, app(Settlements::class)->openBalance($invoice, '2027-02-20'), 'what the payment applied is released');
    }

    public function test_a_refund_void_reverses_its_entry_and_gives_the_credit_back(): void
    {
        $this->pay('westbrook', '2027-03-19', 60000, [], keep: true);
        $refund = $this->refund('westbrook', '2027-03-24', 60000);
        $this->day('2027-03-25');
        $this->assertSame(['void_before_document_date'], $this->refusedBy(fn () => app(DocumentVoids::class)->voidRefund($refund, '2027-03-23', 'Never cashed', md5('early'))));
        $void = app(DocumentVoids::class)->voidRefund($refund, '2027-03-25', 'The check was never cashed.', md5('void'));

        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame('Void of refund '.$refund->id.' to Westbrook Community Choir: The check was never cashed.', $reversal->memo);
        $this->assertSame([['1200', -60000, 'Westbrook Community Choir'], ['1010', 60000, null]], $this->linesOf($reversal->id));
        $this->assertSame([0, 60000], [app(Settlements::class)->creditOn($this->customerIds['westbrook'], '2027-03-24'), app(Settlements::class)->creditOn($this->customerIds['westbrook'], '2027-03-25')]);
        $this->assertSame(0, InvoiceApplication::query()->where('request_key', md5('void'))->count());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::REFUND_VOIDED)->count());
    }

    public function test_a_payment_void_is_refused_while_a_write_off_stands_on_an_invoice_it_paid(): void
    {
        $invoice = $this->invoice();
        $payment = $this->pay('okafor', '2027-02-16', 5000, [[$invoice->id, 5000]]);
        $this->assertSame(3667, app(WriteOffs::class)->record($invoice->id, ['write_off_date' => '2027-02-18', 'reason' => 'Written off'], md5('write-off '.$invoice->id))->amount_minor);

        $this->day('2027-02-20');
        $this->assertSame(['write_off_stands'], $this->refusedBy(fn () => app(DocumentVoids::class)->voidPayment($payment, '2027-02-20', 'Bounced', md5('void'))));
    }

    public function test_a_credit_note_void_cannot_take_back_credit_already_refunded(): void
    {
        $invoice = $this->invoice();
        $this->pay('okafor', '2027-02-16', 8667, [[$invoice->id, 8667]]);
        $this->day('2027-02-20');
        $note = app(CreditNotes::class)->issue($invoice, ['credit_date' => '2027-02-20', 'reason' => 'Goodwill', 'lines' => [
            ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1', 'unit_price_minor' => 2000],
        ]], md5('cn'));
        $this->assertSame(2000, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-02-20'), 'the invoice was paid, so the credit note is credit');

        $refund = $this->refund('okafor', '2027-02-21', 2000);
        $this->assertSame([['credit_note', $note->id, 2000]], RefundDraw::query()->get()->map(static fn (RefundDraw $draw): array => [$draw->from_type, $draw->from_id, $draw->amount_minor])->all());
        $this->assertSame(['credit_below_zero'], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($note, '2027-02-22', 'Issued by mistake', md5('void'))));
        $this->assertNotNull($refund->id);
    }
}
