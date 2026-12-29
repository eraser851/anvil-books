<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Settlements;
use App\Models\CreditApplication;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\LedgerAccount;
use App\Models\WriteOff;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The pages that settle and correct a document (the invoicing plan's section
 * M; mockups/books-0.7), read and sent on the invoicing fixture replayed
 * through its services, on April 30, 2027 (the books closed through March 31):
 * recording a payment and a payment's page, applying and refunding credit, a
 * credit note, a write-off and its undo, the void of each document, and the
 * actions an issued invoice offers. Each form: its page, its success, its
 * refusals (every reason at once, nothing written, what was typed kept), its
 * empty states, the one question before something final, and the same form
 * sent twice recording once.
 */
class SettlingScreensTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function replayed(): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 12:00:00', 'UTC'));
    }

    private function invoice(string $number): Invoice
    {
        return Invoice::query()->where('number', $number)->firstOrFail();
    }

    private function bank(): int
    {
        return (int) LedgerAccount::query()->where('subtype', 'bank')->orderBy('code')->value('id');
    }

    /** @return list<string> the local links of a page */
    private function links(string $html): array
    {
        preg_match_all('~href="(http://[^"/]+)?(/[^"#]*)~', $html, $matches);

        return array_values(array_unique($matches[2]));
    }

    public function test_every_settling_page_draws_with_strict_markup_and_every_link_on_it_resolves(): void
    {
        $this->replayed();
        $okafor = $this->customerIds['okafor'];
        $hollis = $this->customerIds['hollis'];
        $urls = [
            route('sales.payments.create'),
            route('sales.payments.create', ['customer' => $hollis]),
            route('sales.payments.create', ['invoice' => $this->invoice('INV-1054')->id]),
            route('sales.credit.apply'),
            route('sales.credit.apply', ['customer' => $hollis]),
            route('sales.credit.apply', ['customer' => $okafor]),
            route('sales.refunds.create', ['customer' => $hollis]),
            route('sales.refunds.create', ['customer' => $okafor]),
            route('sales.credit-notes.create', $this->invoice('INV-1054')),
            route('sales.credit-notes.create', $this->invoice('INV-1053')),
            route('sales.write-offs.create', $this->invoice('INV-1054')),
            route('sales.write-offs.create', $this->invoice('INV-1053')),
            route('sales.invoice.void', $this->invoice('INV-1054')),
            route('sales.invoice.void', ['invoice' => $this->invoice('INV-1054')->id, 'copy' => 1]),
            route('sales.write-off.undo', WriteOff::query()->firstOrFail()),
        ];

        foreach (CustomerPayment::query()->orderBy('id')->pluck('id') as $id) {
            $urls[] = route('sales.payment', $id);
        }

        foreach (CreditNote::query()->orderBy('id')->pluck('id') as $id) {
            $urls[] = route('sales.credit-note', $id);
        }

        foreach (CustomerRefund::query()->orderBy('id')->pluck('id') as $id) {
            $urls[] = route('sales.refund', $id);
        }

        foreach (Invoice::query()->orderBy('id')->pluck('id') as $id) {
            $urls[] = route('sales.invoice', $id);
        }

        $seen = [];

        foreach ($urls as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStrictMarkup($html, $url);

            foreach ($this->links($html) as $link) {
                if (isset($seen[$link]) || ! str_starts_with($link, '/sales') || str_contains($link, '/pdf') || str_contains($link, '/receipt')) {
                    continue;
                }

                $seen[$link] = true;
                $status = $this->get($link)->getStatusCode();
                $this->assertContains($status, [200, 302], "{$url} links to {$link}, which answers {$status}");
            }
        }

        // The documents made when asked or stored: a receipt, a credit note's PDF.
        $this->get(route('sales.payment.receipt', CustomerPayment::query()->orderBy('id')->value('id')))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('sales.payment.receipt', ['payment' => CustomerPayment::query()->orderBy('id')->value('id'), 'download' => 1]))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="receipt-payment-1.pdf"');
        $note = CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->orderBy('id')->firstOrFail();
        $this->get(route('sales.credit-note.pdf', $note))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('sales.credit-note.pdf', CreditNote::query()->where('kind', CreditNote::KIND_CARRIED_IN)->orderBy('id')->firstOrFail()))->assertNotFound();
    }

    public function test_recording_a_payment_fills_the_oldest_due_first_refuses_with_every_reason_and_records_once(): void
    {
        $this->replayed();
        $hollis = $this->customerIds['hollis'];
        $okafor = $this->customerIds['okafor'];
        $before = CustomerPayment::query()->count();

        // The form from an invoice: its customer, its open balance, applied to it.
        $html = (string) $this->get(route('sales.payments.create', ['invoice' => $this->invoice('INV-1054')->id]))->assertOk()->getContent();
        $this->assertPageSays($html, 'Open invoices, the oldest due first', 'INV-1054 May 2, 2027 198.56 Apply to INV-1054');
        $this->assertStringContainsString('value="198.56"', $html);

        // Update totals fills the oldest due first: the carried-in 1042, then INV-1046.
        $html = (string) $this->post(route('sales.payments.store'), [
            'action' => 'update', 'customer' => (string) $hollis, 'date' => '2027-04-30', 'amount' => '500.00', 'method' => 'check', 'account' => (string) $this->bank(), 'key' => self::KEY,
        ])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~>1042</a> <span class="chip">Carried in</span>.*>INV-1046</a>~s', $html, 'the carried-in 1042 is due first');
        $this->assertMatchesRegularExpression('~name="apply\[\d+\]"[^>]*value="299.80"~', $html);
        $this->assertMatchesRegularExpression('~name="apply\[\d+\]"[^>]*value="200.20"~', $html);
        $this->assertSame($before, CustomerPayment::query()->count(), 'Update totals records nothing');

        // Nothing chosen: every reason at once, nothing written.
        $html = (string) $this->post(route('sales.payments.store'), ['action' => 'record', 'key' => self::KEY, 'method' => 'check'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The payment wasn\'t recorded.', 'Choose the customer', 'The amount');
        $this->assertStringContainsString('href="#p-customer"', $html);
        $this->assertStringContainsString('href="#p-account"', $html);

        // Over an invoice's open balance: the row says by how much.
        $one046 = $this->invoice('INV-1046')->id;
        $html = (string) $this->post(route('sales.payments.store'), [
            'action' => 'record', 'customer' => (string) $hollis, 'date' => '2027-04-30', 'amount' => '500.00', 'method' => 'check', 'account' => (string) $this->bank(), 'key' => self::KEY,
            'apply' => [$one046 => '500.00'], 'shown_customer' => (string) $hollis, 'shown_date' => '2027-04-30', 'shown_amount' => '500.00',
        ])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'INV-1046\'s open balance is $415.00 on April 30, 2027 or later. $500.00 is $85.00 more.', 'More than the open balance, $415.00, by $85.00.');
        $this->assertStringContainsString('id="a-'.$one046.'-error"', $html);
        $this->assertStringContainsString('value="500.00"', $html, 'what was typed is kept');

        // The over-balance sentence names the credit note that lowered it.
        $one047 = $this->invoice('INV-1047')->id;
        $html = (string) $this->post(route('sales.payments.store'), [
            'action' => 'record', 'customer' => (string) $okafor, 'date' => '2027-04-30', 'amount' => '10.00', 'method' => 'check', 'account' => (string) $this->bank(), 'key' => self::KEY,
            'apply' => [$one047 => '10.00'],
        ])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'INV-1047\'s open balance is $0.00 on April 30, 2027 or later: credit note CN-0001 lowered it on March 5, 2027. $10.00 is $10.00 more.');

        // A payment dated in closed books.
        $html = (string) $this->post(route('sales.payments.store'), [
            'action' => 'record', 'customer' => (string) $okafor, 'date' => '2027-03-30', 'amount' => '10.00', 'method' => 'check', 'account' => (string) $this->bank(), 'key' => self::KEY, 'keep' => '1', 'shown_left' => '1000',
        ])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The books are closed through March 31, 2027, so a payment can\'t be dated March 30, 2027.');
        $this->assertStringContainsString('href="#p-date"', $html);

        // Left over and not kept: the tick, unticked, with its own error.
        $one054 = $this->invoice('INV-1054')->id;
        $sent = [
            'action' => 'record', 'customer' => (string) $okafor, 'date' => '2027-04-30', 'amount' => '250.00', 'method' => 'check', 'reference' => '7781', 'account' => (string) $this->bank(), 'key' => self::KEY,
            'apply' => [$one054 => '198.56'], 'shown_customer' => (string) $okafor, 'shown_date' => '2027-04-30', 'shown_amount' => '250.00', 'shown_left' => '5144',
        ];
        $html = (string) $this->post(route('sales.payments.store'), $sent)->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The payment is $51.44 more than the invoices it applies to. Tick "Keep $51.44 as credit", or change the amounts.', 'Keep $51.44 as Tamsin Okafor\'s credit');
        $this->assertStringContainsString('id="p-keep-error"', $html);
        $this->assertSame($before, CustomerPayment::query()->count());

        // Ticked for an amount that has since changed: not kept, asked again.
        $this->post(route('sales.payments.store'), [...$sent, 'keep' => '1', 'shown_left' => '1000'])->assertStatus(422);

        // Ticked: recorded, the rest kept as credit; sent again, recorded once.
        $response = $this->post(route('sales.payments.store'), [...$sent, 'keep' => '1']);
        $payment = CustomerPayment::query()->where('request_key', self::KEY)->firstOrFail();
        $response->assertRedirect(route('sales.payment', $payment));
        $html = (string) $this->get(route('sales.payment', $payment))->assertOk()->getContent();
        $this->assertPageSays($html, "Payment {$payment->id} was recorded, as", 'Applied when received', '198.56', 'Left as credit', '51.44', 'check 7781');
        $this->post(route('sales.payments.store'), [...$sent, 'keep' => '1'])->assertRedirect(route('sales.payment', $payment));
        $this->assertPageSays((string) $this->get(route('sales.payment', $payment))->getContent(), 'This form was sent already.', 'nothing new was recorded');
        $this->assertSame($before + 1, CustomerPayment::query()->count());
        $this->assertSame(0, app(Settlements::class)->openBalance($this->invoice('INV-1054'), '2027-04-30'));

        // No open invoices: kept as credit.
        $html = (string) $this->post(route('sales.payments.store'), ['action' => 'update', 'customer' => (string) $okafor, 'date' => '2027-04-30', 'amount' => '20.00', 'method' => 'cash', 'key' => '12121212121212121212121212121212'])->assertOk()->getContent();
        $this->assertPageSays($html, 'No open invoices: the payment will be kept as credit.', 'Keep $20.00 as Tamsin Okafor\'s credit');
    }

    public function test_a_payments_page_shows_what_it_paid_its_releases_and_why_its_void_is_refused(): void
    {
        $this->replayed();

        // Pinecrest's February payment: applied when received, and its credit applied later.
        $pinecrest = $this->replayedPayments['pay-pinecrest-feb'];
        $html = (string) $this->get(route('sales.payment', $pinecrest))->assertOk()->getContent();
        $this->assertPageSays($html, 'Payment from Pinecrest Senior Living', 'Applied when received', 'Credit applied later', 'Download receipt', 'Print receipt');
        $this->assertStringContainsString('href="'.route('sales.invoice', $this->invoice('INV-1052')).'"', $html);

        // The carried-in credit that paid INV-1048: released by its void.
        $this->assertPageSays((string) $this->get(route('sales.credit-note', CreditNote::query()->where('number', 'CI-0001')->value('id')))->assertOk()->getContent(), 'Released: invoice voided', 'INV-1048');

        // The duplicate refunded: its void would leave the credit below zero.
        $duplicate = $this->replayedPayments['pay-westbrook-duplicate'];
        $html = (string) $this->get(route('sales.payment', $duplicate))->assertOk()->getContent();
        $this->assertPageSays($html, 'Void is not available:', 'Refunded');
        $this->assertStringNotContainsString(route('sales.payment.void', $duplicate).'"', $html);

        // The void payment: its notice and its void's entry.
        $mistake = $this->replayedPayments['pay-mistake-westbrook'];
        $html = (string) $this->get(route('sales.payment', $mistake))->assertOk()->getContent();
        $this->assertPageSays($html, 'Void', 'Voided on April 10, 2027', 'Credit after the void', 'It paid no invoice: the whole amount was kept as credit.');
        $this->get(route('sales.payment.void', $mistake))->assertRedirect(route('sales.payment', $mistake));
    }

    public function test_voiding_an_invoice_checks_asks_once_and_records_once_and_void_and_copy_lands_on_the_new_draft(): void
    {
        $this->replayed();
        $invoice = $this->invoice('INV-1054');
        $voids = DocumentVoid::query()->count();

        $html = (string) $this->get(route('sales.invoice.void', $invoice))->assertOk()->getContent();
        $this->assertPageSays($html, 'Void INV-1054', 'Tamsin Okafor', 'Void date', 'Reason', 'credit after the void (nothing paid on it is released)');

        // Every reason at once: a date in closed books and no reason.
        $html = (string) $this->post(route('sales.invoice.void.store', $invoice), ['date' => '2027-03-15', 'reason' => '', 'key' => self::KEY])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'INV-1054 wasn\'t voided.', 'Give the reason for the void.');
        $this->assertStringContainsString('href="#v-date"', $html);
        $this->assertStringContainsString('href="#v-reason"', $html);

        // Checked: the one question, nothing written yet.
        $html = (string) $this->post(route('sales.invoice.void.store', $invoice), ['date' => '2027-04-30', 'reason' => 'Billed to the wrong customer', 'key' => self::KEY])->assertOk()->getContent();
        $this->assertPageSays($html, 'Void INV-1054?', 'It posts a reversal of', 'can\'t be undone', 'The reversal of');
        $this->assertSame($voids, DocumentVoid::query()->count());

        // Back to the form keeps what was typed.
        $html = (string) $this->post(route('sales.invoice.void.store', $invoice), ['date' => '2027-04-30', 'reason' => 'Billed to the wrong customer', 'key' => self::KEY, 'step' => 'edit'])->assertOk()->getContent();
        $this->assertStringContainsString('Billed to the wrong customer</textarea>', $html);

        // The answer: voided once, even sent twice.
        $confirm = ['date' => '2027-04-30', 'reason' => 'Billed to the wrong customer', 'key' => self::KEY, 'step' => 'confirm', 'copy' => '0'];
        $this->post(route('sales.invoice.void.store', $invoice), $confirm)->assertRedirect(route('sales.invoice', $invoice));
        $this->assertPageSays((string) $this->get(route('sales.invoice', $invoice))->getContent(), 'INV-1054 was voided, as', 'Voided on April 30, 2027');
        $this->post(route('sales.invoice.void.store', $invoice), $confirm)->assertRedirect(route('sales.invoice', $invoice));
        $this->assertPageSays((string) $this->get(route('sales.invoice', $invoice))->getContent(), 'This form was sent already.');
        $this->assertSame($voids + 1, DocumentVoid::query()->count());
        $this->get(route('sales.invoice.void', $invoice))->assertRedirect(route('sales.invoice', $invoice));

        // Refused: a credit note names INV-1047; a write-off of INV-1053 stands.
        $html = (string) $this->post(route('sales.invoice.void.store', $this->invoice('INV-1047')), ['date' => '2027-04-30', 'reason' => 'Wrong', 'key' => self::KEY])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Credit note CN-0001 names INV-1047. Void the credit note first, then void the invoice.');
        $html = (string) $this->post(route('sales.invoice.void.store', $this->invoice('INV-1053')), ['date' => '2027-04-30', 'reason' => 'Wrong', 'key' => self::KEY])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Undo the write-off first');

        // Void and copy: lands on the new draft, with the same lines.
        $drafts = InvoiceDraft::query()->count();
        $one046 = $this->invoice('INV-1046');
        $response = $this->post(route('sales.invoice.void.store', $one046), ['date' => '2027-04-30', 'reason' => 'Wrong lines', 'key' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'copy' => '1']);
        $this->assertPageSays((string) $response->assertOk()->getContent(), 'Void INV-1046 and copy it?', 'Then a new draft is made');
        $response = $this->post(route('sales.invoice.void.store', $one046), ['date' => '2027-04-30', 'reason' => 'Wrong lines', 'key' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'copy' => '1', 'step' => 'confirm']);
        $draft = InvoiceDraft::query()->orderByDesc('id')->firstOrFail();
        $response->assertRedirect(route('sales.drafts.edit', $draft));
        $this->assertSame($drafts + 1, InvoiceDraft::query()->count());
        $this->assertSame($one046->id, $draft->copied_from_invoice_id);
    }

    public function test_void_and_copy_sent_for_an_invoice_that_is_void_already_is_refused_on_the_form(): void
    {
        $this->replayed();
        $send = fn (Invoice $invoice, string $key, string $copy) => $this->post(route('sales.invoice.void.store', $invoice), ['date' => '2027-04-30', 'reason' => 'Wrong lines', 'key' => $key, 'copy' => $copy, 'step' => 'confirm']);
        $refused = function (Invoice $invoice, string $key) use ($send): void {
            $before = [InvoiceDraft::query()->count(), DocumentVoid::query()->count()];
            $html = (string) $send($invoice, $key, '1')->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html);
            $this->assertPageSays($html, "{$invoice->number} was voided already, on April 30, 2027 by ", 'so no copy of it was made. Make a new invoice instead, or, if it came from an estimate, copy the estimate\'s lines again.');
            $this->assertSame($before, [InvoiceDraft::query()->count(), DocumentVoid::query()->count()]);
        };

        // A plain void, then an older window with its own key, and the same key sent again as a copy.
        $plain = $this->invoice('INV-1054');
        $send($plain, md5('plain'), '0')->assertRedirect(route('sales.invoice', $plain));
        $refused($plain, md5('older window'));
        $refused($plain, md5('plain'));

        // "Void and copy": sent twice it opens the one draft, also once that is issued; not once it is discarded.
        $copied = $this->invoice('INV-1046');
        $send($copied, self::KEY, '1')->assertRedirect();
        $draft = InvoiceDraft::query()->where('copied_from_invoice_id', $copied->id)->sole();
        $send($copied, self::KEY, '1')->assertRedirect(route('sales.drafts.edit', $draft));
        app(Invoices::class)->issue($draft->id);
        $send($copied, self::KEY, '1')->assertRedirect(route('sales.drafts.edit', $draft));
        $corrected = Invoice::query()->findOrFail($draft->refresh()->issued_invoice_id);
        $send($corrected, md5('corrected'), '1')->assertRedirect();
        app(InvoiceDrafts::class)->discard(InvoiceDraft::query()->where('copied_from_invoice_id', $corrected->id)->sole());
        $refused($corrected, md5('corrected'));
    }

    public function test_a_credit_note_is_worked_out_by_the_server_refused_when_larger_than_the_invoice_and_issued_after_one_question(): void
    {
        $this->replayed();
        $invoice = $this->invoice('INV-1054');
        $account = (string) LedgerAccount::query()->where('type', 'income')->orderBy('code')->value('id');
        $notes = CreditNote::query()->count();
        $line = ['description' => 'Returned part', 'quantity' => '1', 'unit_price' => '10.00', 'account' => $account];

        $this->assertPageSays((string) $this->get(route('sales.credit-notes.create', $invoice))->assertOk()->getContent(), 'Credit note on INV-1054', 'Invoice total', 'Printed on the credit note.');

        // Update totals: the server's figures.
        $html = (string) $this->post(route('sales.credit-notes.store', $invoice), ['action' => 'totals', 'date' => '2027-04-30', 'reason' => 'Part returned', 'key' => self::KEY, 'lines' => [1 => $line]])->assertOk()->getContent();
        $this->assertPageSays($html, 'Subtotal', '10.00', 'Total credit', 'the open balance goes from $198.56 to');

        // Larger than the invoice: refused on the line, nothing issued.
        $html = (string) $this->post(route('sales.credit-notes.store', $invoice), ['action' => 'issue', 'date' => '2027-04-30', 'reason' => 'Part returned', 'key' => self::KEY, 'lines' => [1 => [...$line, 'quantity' => '30']]])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The credit note wasn\'t issued.', 'is more than INV-1054\'s total', 'This line takes the credit past the invoice\'s total.');
        $this->assertStringContainsString('href="#d1-qty"', $html);

        // No reason, a date in closed books: every reason at once.
        $html = (string) $this->post(route('sales.credit-notes.store', $invoice), ['action' => 'issue', 'date' => '2027-03-30', 'reason' => '', 'key' => self::KEY, 'lines' => [1 => $line]])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Give the reason for the credit note.', 'The books are closed through March 31, 2027.');
        $this->assertSame($notes, CreditNote::query()->count());

        // Issue: the one question, then issued once.
        $html = (string) $this->post(route('sales.credit-notes.store', $invoice), ['action' => 'issue', 'date' => '2027-04-30', 'reason' => 'Part returned', 'key' => self::KEY, 'lines' => [1 => $line]])->assertOk()->getContent();
        $this->assertPageSays($html, 'Issue credit note CN-0002?', 'It is applied to INV-1054 at once');
        $this->assertSame($notes, CreditNote::query()->count());
        $confirm = ['step' => 'confirm', 'date' => '2027-04-30', 'reason' => 'Part returned', 'key' => self::KEY, 'lines' => [1 => $line]];
        $response = $this->post(route('sales.credit-notes.store', $invoice), $confirm);
        $note = CreditNote::query()->where('number', 'CN-0002')->firstOrFail();
        $response->assertRedirect(route('sales.credit-note', $note));
        $this->post(route('sales.credit-notes.store', $invoice), $confirm)->assertRedirect(route('sales.credit-note', $note));
        $this->assertSame($notes + 1, CreditNote::query()->count());
        $html = (string) $this->get(route('sales.credit-note', $note))->assertOk()->getContent();
        $this->assertPageSays($html, 'CN-0002', 'Returned part', 'Where the credit went', 'Applied when issued', 'Download PDF', 'Void CN-0002');

        // Its void: the form, the question, the void.
        $this->post(route('sales.credit-note.void.store', $note), ['date' => '2027-04-30', 'reason' => 'Issued by mistake', 'key' => 'cccccccccccccccccccccccccccccccc'])->assertOk()->assertSee('Void CN-0002?');
        $this->post(route('sales.credit-note.void.store', $note), ['date' => '2027-04-30', 'reason' => 'Issued by mistake', 'key' => 'cccccccccccccccccccccccccccccccc', 'step' => 'confirm'])->assertRedirect(route('sales.credit-note', $note));
        $this->assertNotNull(app(Settlements::class)->voidOf(DocumentVoids::CREDIT_NOTE, $note->id));

        // A carried-in invoice, a void one, a written-off one take no credit note.
        $this->assertPageSays((string) $this->get(route('sales.credit-notes.create', $this->invoice('1042')))->getContent(), 'takes no credit note', 'carried-in invoice');
        $this->assertPageSays((string) $this->get(route('sales.credit-notes.create', $this->invoice('INV-1053')))->getContent(), 'Undo the write-off first');

        // A carried-in credit's page: no lines, no PDF, its void refused.
        $carried = CreditNote::query()->where('kind', CreditNote::KIND_CARRIED_IN)->orderBy('id')->firstOrFail();
        $html = (string) $this->get(route('sales.credit-note', $carried))->assertOk()->getContent();
        $this->assertPageSays($html, 'Carried-in credit', 'from the old books', 'Void is not available:');
    }

    public function test_applying_and_refunding_credit_with_their_empty_and_refused_states(): void
    {
        $this->replayed();
        $hollis = $this->customerIds['hollis'];
        $okafor = $this->customerIds['okafor'];

        // No credit: the empty states.
        $this->assertPageSays((string) $this->get(route('sales.credit.apply', ['customer' => $okafor]))->assertOk()->getContent(), 'No credit to apply', 'Tamsin Okafor has no credit on April 30, 2027.');
        $this->assertPageSays((string) $this->get(route('sales.refunds.create', ['customer' => $okafor]))->assertOk()->getContent(), 'No credit to refund');

        // Hollis's $150.00 credit, filled into the oldest due first.
        $html = (string) $this->get(route('sales.credit.apply', ['customer' => $hollis]))->assertOk()->getContent();
        $this->assertPageSays($html, 'Credit on April 30, 2027', '150.00');
        $this->assertSame(['1042 Carried in', 'INV-1046'], array_column($this->tableRows($html, 'Open invoices and the credit applied to each'), 0));
        $one042 = $this->invoice('1042')->id;

        // Refused: a date in closed books, and more than the credit.
        $html = (string) $this->post(route('sales.credit.apply.store'), ['action' => 'apply', 'customer' => (string) $hollis, 'date' => '2027-03-30', 'key' => self::KEY, 'apply' => [$one042 => '200.00']])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The credit wasn\'t applied.', 'The books are closed through March 31, 2027');
        $this->assertSame(0, CreditApplication::query()->where('request_key', self::KEY)->count());

        // Applied once, even sent twice.
        $sent = ['action' => 'apply', 'customer' => (string) $hollis, 'date' => '2027-04-30', 'key' => self::KEY, 'apply' => [$one042 => '150.00']];
        $this->post(route('sales.credit.apply.store'), $sent)->assertRedirect(route('sales.customer', $hollis));
        $this->assertPageSays((string) $this->get(route('sales.customer', $hollis))->getContent(), 'Credit of $150.00 was applied to 1042.');
        $this->post(route('sales.credit.apply.store'), $sent)->assertRedirect(route('sales.customer', $hollis));
        $this->assertSame(1, CreditApplication::query()->where('request_key', self::KEY)->count());

        // Westbrook: refund the credit. More than it: refused on the amount.
        $westbrook = $this->customerIds['westbrook'];
        $credit = app(Settlements::class)->creditOn($westbrook, '2027-04-30');
        $pay = ['customer' => (string) $westbrook, 'date' => '2027-04-30', 'amount' => '9999.00', 'method' => 'check', 'reference' => '1310', 'account' => (string) $this->bank(), 'memo' => '', 'key' => 'dddddddddddddddddddddddddddddddd'];
        $html = (string) $this->post(route('sales.refunds.store'), [...$pay, 'step' => 'check'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The refund wasn\'t recorded.', $credit <= 0 ? 'Westbrook Community Choir has no credit on April 30, 2027.' : 'A refund can be at most the credit.');
        $this->assertStringNotContainsString('or later.', $html, 'no "credit is $0.00 on ... or later"');
        $this->assertStringContainsString('href="#r-amount"', $html);

        if ($credit <= 0) {
            // Westbrook has no credit left: give it some, as a payment kept as credit.
            $this->post(route('sales.payments.store'), ['action' => 'record', 'customer' => (string) $westbrook, 'date' => '2027-04-30', 'amount' => '40.00', 'method' => 'cash', 'account' => (string) $this->bank(), 'key' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'keep' => '1', 'shown_left' => '4000'])->assertRedirect();
            $credit = 4000;
        }

        $pay['amount'] = number_format($credit / 100, 2, '.', '');
        $refunds = CustomerRefund::query()->count();
        $this->assertPageSays((string) $this->post(route('sales.refunds.store'), [...$pay, 'step' => 'check'])->assertOk()->getContent(), 'Refund $', 'to Westbrook Community Choir?', 'The refund\'s entry');
        $this->assertSame($refunds, CustomerRefund::query()->count());
        $response = $this->post(route('sales.refunds.store'), [...$pay, 'step' => 'confirm']);
        $refund = CustomerRefund::query()->where('request_key', $pay['key'])->firstOrFail();
        $response->assertRedirect(route('sales.refund', $refund));
        $this->post(route('sales.refunds.store'), [...$pay, 'step' => 'confirm'])->assertRedirect(route('sales.refund', $refund));
        $this->assertSame($refunds + 1, CustomerRefund::query()->count());
        $this->assertPageSays((string) $this->get(route('sales.refund', $refund))->getContent(), "Refund {$refund->id} was recorded", 'Drawn from', "Void refund {$refund->id}");

        // Its void: asked, then recorded; the credit is theirs again.
        $this->post(route('sales.refund.void.store', $refund), ['date' => '2027-04-30', 'reason' => 'Check never sent', 'key' => 'ffffffffffffffffffffffffffffffff', 'step' => 'confirm'])->assertRedirect(route('sales.refund', $refund));
        $this->assertSame($credit, app(Settlements::class)->creditOn($westbrook, '2027-04-30'));
    }

    public function test_writing_off_an_invoice_and_undoing_it(): void
    {
        $this->replayed();
        $invoice = $this->invoice('INV-1054');
        $badDebts = (string) LedgerAccount::query()->where('code', '6090')->value('id');

        $html = (string) $this->get(route('sales.write-offs.create', $invoice))->assertOk()->getContent();
        $this->assertPageSays($html, 'Write off INV-1054', 'Amount: the whole open balance', '$198.56', 'is the default');

        // Every reason at once: closed books, no account, no reason.
        $html = (string) $this->post(route('sales.write-offs.store', $invoice), ['date' => '2027-03-30', 'account' => '', 'reason' => '', 'key' => self::KEY])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'INV-1054 wasn\'t written off.', 'Give the reason for the write-off.');
        foreach (['wo-date', 'wo-account', 'wo-reason'] as $field) {
            $this->assertStringContainsString('href="#'.$field.'"', $html);
        }

        $sent = ['date' => '2027-04-30', 'account' => $badDebts, 'reason' => 'Customer moved away', 'key' => self::KEY];
        $html = (string) $this->post(route('sales.write-offs.store', $invoice), $sent)->assertOk()->getContent();
        $this->assertPageSays($html, 'Write off INV-1054?', 'stays as charged', 'The write-off\'s entry');
        $this->assertSame(1, WriteOff::query()->count());
        $this->post(route('sales.write-offs.store', $invoice), [...$sent, 'step' => 'confirm'])->assertRedirect(route('sales.invoice', $invoice));
        $this->post(route('sales.write-offs.store', $invoice), [...$sent, 'step' => 'confirm'])->assertRedirect(route('sales.invoice', $invoice));
        $this->assertSame(2, WriteOff::query()->count());
        $writeOff = WriteOff::query()->where('invoice_id', $invoice->id)->firstOrFail();
        $html = (string) $this->get(route('sales.invoice', $invoice))->getContent();
        $this->assertPageSays($html, 'This form was sent already.', 'Written off on April 30, 2027', 'Undo the write-off');
        $this->get(route('sales.write-off', $writeOff))->assertRedirect(route('sales.invoice', $invoice).'#written-off');

        // Undo: asked, then recorded; owed again.
        $this->assertPageSays((string) $this->get(route('sales.write-off.undo', $writeOff))->assertOk()->getContent(), 'Undo the write-off of INV-1054', 'Owed again on the invoice after the undo');
        $this->post(route('sales.write-off.undo.store', $writeOff), ['date' => '2027-04-30', 'reason' => 'They paid after all', 'key' => 'abababababababababababababababab'])->assertOk()->assertSee('Undo the write-off of INV-1054?');
        $this->post(route('sales.write-off.undo.store', $writeOff), ['date' => '2027-04-30', 'reason' => 'They paid after all', 'key' => 'abababababababababababababababab', 'step' => 'confirm'])->assertRedirect(route('sales.invoice', $invoice));
        $this->assertSame(19856, app(Settlements::class)->openBalance($invoice, '2027-04-30'));

        // A written-off invoice has nothing to write off.
        $this->assertPageSays((string) $this->get(route('sales.write-offs.create', $this->invoice('INV-1053')))->getContent(), 'Nothing to write off');
    }

    public function test_issued_pages_say_the_exemption_note_the_closed_books_and_what_a_void_in_open_books_does(): void
    {
        $this->replayed();

        // A tax-exempt customer's invoice shows the note its PDF prints (mockups/books-0.7, invoice-overdue).
        $this->assertPageSays((string) $this->get(route('sales.invoice', $this->invoice('INV-1046')))->assertOk()->getContent(), 'Tax-exempt. Exemption certificate on file, January 2027. Printed on the invoice.');
        $this->assertStringNotContainsString('Tax-exempt.', (string) $this->get(route('sales.invoice', $this->invoice('INV-1054')))->getContent());

        // A void of an invoice dated in closed books (mockups/books-0.7, invoice-void).
        $this->assertPageSays((string) $this->get(route('sales.invoice', $this->invoice('INV-1048')))->assertOk()->getContent(), 'Its date is in closed books, so the void is dated in open books: the closed months keep their figures, and the void lowers income in the month it is dated.');

        // A credit note in closed books, final (mockups/books-0.7, credit-note); a carried-in credit has its own final line.
        $html = (string) $this->get(route('sales.credit-note', CreditNote::query()->where('number', 'CN-0001')->value('id')))->assertOk()->getContent();
        $this->assertPageSays($html, 'In closed books', 'Issued credit notes are final. A mistake is corrected by voiding it.');
        $html = (string) $this->get(route('sales.credit-note', CreditNote::query()->where('number', 'CI-0001')->value('id')))->assertOk()->getContent();
        $this->assertStringNotContainsString('In closed books', $html);
        $this->assertStringNotContainsString('Issued credit notes are final.', $html);
    }

    public function test_an_issued_invoice_offers_each_action_or_says_why_not_and_links_what_paid_it(): void
    {
        $this->replayed();

        $html = (string) $this->get(route('sales.invoice', $this->invoice('INV-1054')))->getContent();
        $this->assertPageSays($html, 'Paying, crediting, correcting', 'Record a payment', 'Credit note', 'Void and copy to a new draft', 'Write off', 'Apply credit is not available: Tamsin Okafor has no credit on April 30, 2027.');
        $this->assertStringNotContainsString('$0.01 is', $html);

        $html = (string) $this->get(route('sales.invoice', $this->invoice('INV-1047')))->getContent();
        $this->assertPageSays($html, 'Record a payment is not available: INV-1047 has nothing open on April 30, 2027: it is paid.', 'Void is not available: Credit note CN-0001 names INV-1047.');
        $this->assertStringContainsString('href="'.route('sales.payment', $this->replayedPayments['pay-okafor-mar']).'"', $html);
        $this->assertStringContainsString('href="'.route('sales.credit-note', CreditNote::query()->where('number', 'CN-0001')->value('id')).'"', $html);

        $html = (string) $this->get(route('sales.invoice', $this->invoice('INV-1053')))->getContent();
        $this->assertPageSays($html, 'Undo the write-off', 'A write-off stands: INV-1053 takes no payment, credit or void until it is undone.');

        $this->assertStringNotContainsString('Paying, crediting, correcting', (string) $this->get(route('sales.invoice', $this->invoice('INV-1048')))->getContent());
    }

    public function test_a_completely_empty_new_invoice_is_never_saved(): void
    {
        $this->replayed();
        $drafts = InvoiceDraft::query()->count();
        $empty = ['customer' => '', 'issue_date' => '2027-04-30', 'lines' => [1 => ['item' => '', 'description' => '', 'quantity' => '', 'unit_price' => '', 'account' => '']]];

        foreach (['issue', 'save', 'preview'] as $action) {
            $html = (string) $this->post(route('sales.drafts.store'), [...$empty, 'action' => $action])->assertStatus(422)->getContent();
            $this->assertPageSays($html, 'Choose the customer.', 'The invoice has no lines. Add at least one.');
        }

        $this->post(route('sales.drafts.store'), [...$empty, 'action' => 'add'])->assertOk()->assertSee('Line 2');
        $this->post(route('sales.drafts.store'), [...$empty, 'action' => 'totals'])->assertOk();
        $this->assertSame($drafts, InvoiceDraft::query()->count());
    }
}
