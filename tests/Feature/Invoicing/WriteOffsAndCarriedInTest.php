<?php

namespace Tests\Feature\Invoicing;

use App\History\Action;
use App\Invoicing\CarriedIn;
use App\Invoicing\CarriedInCheck;
use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\CreditNote;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Write-offs and their undo, the carried-in invoices and credits, the check
 * of the carried-in items against receivables, and the rule that from the
 * invoicing start date a journal entry does not post to receivables (the
 * invoicing plan's order step 10; sections D, G, I and J), on the invoicing
 * fixture's start. The fixture replay covers the fixture's own write-off,
 * carried-in items and attempts; these cover the rest: each refusal, each
 * form sent twice, the undo, and what the receivables rule lets through.
 */
class WriteOffsAndCarriedInTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private function day(string $date): void
    {
        $this->travelTo("{$date} 12:00:00");
    }

    /** INV-1045's shape for Tamsin Okafor: one hour of repair, 86.67, no tax. */
    private function invoice(string $date = '2027-02-12'): Invoice
    {
        $this->day($date);

        return app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['okafor'],
            'lines' => [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1']],
        ]));
    }

    /** @param  array<string, mixed>  $more */
    private function writeOff(Invoice|int $invoice, string $date, string $key = 'write-off', array $more = []): WriteOff
    {
        $this->day($date);

        return app(WriteOffs::class)->record($invoice, $more + ['write_off_date' => $date, 'reason' => 'The customer moved away.'], md5($key));
    }

    /** @param  list<array{0: int, 1: int}>  $applications */
    private function pay(string $date, int $amount, array $applications, string $key = 'payment', bool $keep = false): void
    {
        $this->day($date);
        app(CustomerPayments::class)->record([
            'contact_id' => $this->customerIds['okafor'], 'payment_date' => $date, 'amount_minor' => $amount, 'method' => 'check', 'reference' => null,
            'account_id' => $this->accountId('1010'),
            'applications' => array_map(static fn (array $row): array => ['invoice_id' => $row[0], 'amount_minor' => $row[1]], $applications),
            'keep_credit' => $keep,
        ], md5($key));
    }

    /** @return array<string, mixed> every count and number these services could change */
    private function footprint(): array
    {
        $tables = ['invoices', 'credit_notes', 'write_offs', 'customer_payments', 'applications', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history', 'journal_drafts'];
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

    // Write-offs --------------------------------------------------------------------------------------------

    public function test_a_write_off_posts_closes_the_invoice_and_records_one_history_line(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $invoice = $this->invoice();
        $this->pay('2027-02-16', 5000, [[$invoice->id, 5000]]);
        $writeOff = $this->writeOff($invoice, '2027-02-18');

        $this->assertSame([$invoice->id, '2027-02-18', 3667, $this->accountId('6090'), 'The customer moved away.', md5('write-off')], [
            $writeOff->invoice_id, substr((string) $writeOff->write_off_date, 0, 10), $writeOff->amount_minor, $writeOff->account_id, $writeOff->reason, $writeOff->request_key,
        ]);
        $entry = LedgerEntry::query()->findOrFail($writeOff->entry_id);
        $this->assertSame(['write_off', $writeOff->id, 'written_off', 'write_off', '2027-02-18', 'Write-off of INV-1045, Tamsin Okafor'], [
            $entry->source_type, $entry->source_id, $entry->source_event, $entry->kind, substr((string) $entry->entry_date, 0, 10), $entry->memo,
        ]);
        $this->assertSame([['6090', 3667, null], ['1200', -3667, 'Tamsin Okafor']], $this->linesOf($entry->id));

        $application = InvoiceApplication::query()->where('from_type', 'write_off')->sole();
        $this->assertSame([$invoice->id, $writeOff->id, 3667, '2027-02-18', md5('write-off')], [$application->invoice_id, $application->from_id, $application->amount_minor, substr((string) $application->applied_date, 0, 10), $application->request_key]);
        $this->assertSame([3667, 0], [app(Settlements::class)->openBalance($invoice, '2027-02-17'), app(Settlements::class)->openBalance($invoice, '2027-02-18')]);

        $history = HistoryEntry::query()->where('action', Action::WRITE_OFF_RECORDED)->sole();
        $this->assertSame([Action::SUBJECT_WRITE_OFF, $writeOff->id], [$history->subject_type, (int) $history->subject_id]);
        $this->assertSame([Action::ENTRY_POSTED, Action::WRITE_OFF_RECORDED], HistoryEntry::query()->where('batch', $history->batch)->orderBy('id')->pluck('action')->all());
    }

    public function test_a_carried_in_invoice_can_be_written_off_to_any_expense_account(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $writeOff = $this->writeOff($this->carriedInIds['ci-1043'], '2027-02-20', more: ['account_id' => $this->accountId('6090')]);

        $this->assertSame(16500, $writeOff->amount_minor);
        $this->assertSame([['6090', 16500, null], ['1200', -16500, 'Tamsin Okafor']], $this->linesOf((int) $writeOff->entry_id));
        $this->assertSame('Write-off of 1043, Tamsin Okafor', LedgerEntry::query()->findOrFail($writeOff->entry_id)->memo);
    }

    public function test_the_same_write_off_form_sent_twice_writes_off_once(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $invoice = $this->invoice();
        $first = $this->writeOff($invoice, '2027-02-18');
        $before = $this->footprint();
        $again = $this->writeOff($invoice->id, '2027-02-18');

        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame($before, $this->footprint());

        // The same key for another invoice is a mistake in the caller, not a second write-off.
        $this->expectException(InvalidArgumentException::class);
        $this->writeOff($this->carriedInIds['ci-1043'], '2027-02-18');
    }

    public function test_each_write_off_refusal_writes_nothing(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $invoice = $this->invoice('2027-02-12');
        $writeOff = fn (string $date, array $more = [], Invoice|int|null $which = null) => fn () => $this->writeOff($which ?? $invoice, $date, 'refused', $more);

        $this->assertSame([Reasons::WRITE_OFF_DATE_TOO_EARLY], $this->refusedBy($writeOff('2027-02-11'), $message));
        $this->assertStringContainsString('INV-1045 is dated February 12, 2027. Date the write-off on or after it.', (string) $message);
        $this->assertSame([Reasons::BEFORE_INVOICING_START, Reasons::WRITE_OFF_DATE_TOO_EARLY], $this->refusedBy($writeOff('2027-01-31')));
        $this->assertSame([Reasons::ACCOUNT_NOT_EXPENSE], $this->refusedBy($writeOff('2027-02-18', ['account_id' => $this->accountId('4010')])));
        $this->assertSame([Reasons::ACCOUNT_NOT_EXPENSE], $this->refusedBy($writeOff('2027-02-18', ['account_id' => 999999])));
        $this->assertSame([Reasons::REASON_REQUIRED], $this->refusedBy($writeOff('2027-02-18', ['reason' => '  '])));
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy($writeOff('2027-02-18', ['reason' => str_repeat('a', 501)])));
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy(fn () => app(WriteOffs::class)->record($invoice, ['write_off_date' => 'soon', 'reason' => 'Gone'], md5('refused'))));

        // Not before the last thing applied to it.
        $this->pay('2027-02-20', 1000, [[$invoice->id, 1000]]);
        $this->assertSame([Reasons::WRITE_OFF_DATE_TOO_EARLY], $this->refusedBy($writeOff('2027-02-19'), $message));
        $this->assertStringContainsString('Something was applied to INV-1045 on February 20, 2027.', (string) $message);

        // Nothing left to write off, on the date or later.
        $this->pay('2027-02-22', 7667, [[$invoice->id, 7667]], 'rest');
        $this->assertSame([Reasons::NOTHING_TO_WRITE_OFF], $this->refusedBy($writeOff('2027-02-22')));

        // A void invoice.
        $other = $this->invoice('2027-02-23');
        app(DocumentVoids::class)->voidInvoice($other, '2027-02-23', 'Billed twice', md5('void'));
        $this->assertSame([Reasons::INVOICE_VOID], $this->refusedBy($writeOff('2027-02-24', [], $other)));

        // A write-off already stands.
        $third = $this->invoice('2027-02-24');
        $this->writeOff($third, '2027-02-25', 'first');
        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy($writeOff('2027-02-26', [], $third), $message));
        $this->assertStringContainsString('A write-off of INV-1047 stands (February 25, 2027, J-', (string) $message);

        // In closed books.
        $fourth = $this->invoice('2027-02-25');
        $this->day('2027-03-12');
        app(Lock::class)->close('2027-02-28');
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $this->refusedBy($writeOff('2027-02-27', [], $fourth)));
    }

    public function test_while_a_write_off_stands_the_invoice_takes_no_payment_credit_credit_note_or_void(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $invoice = $this->invoice();
        $this->pay('2027-02-14', 2000, [], 'ahead', keep: true);
        $this->writeOff($invoice, '2027-02-16');
        $this->day('2027-02-17');

        $this->assertContains(Reasons::WRITE_OFF_STANDS, $this->refusedBy(fn () => $this->pay('2027-02-17', 1000, [[$invoice->id, 1000]])));
        $this->assertContains(Reasons::WRITE_OFF_STANDS, $this->refusedBy(fn () => app(CreditApplications::class)->apply($this->customerIds['okafor'], [
            'applied_date' => '2027-02-17', 'applications' => [['invoice_id' => $invoice->id, 'amount_minor' => 1000]],
        ], md5('apply'))));
        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy(fn () => app(CreditNotes::class)->issue($invoice, ['credit_date' => '2027-02-17', 'reason' => 'Returned', 'lines' => [
            ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1', 'unit_price_minor' => 1000],
        ]], md5('cn'))));
        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy(fn () => app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-17', 'Wrong', md5('void'))));
    }

    // Undoing a write-off -----------------------------------------------------------------------------------

    public function test_undoing_a_write_off_reverses_it_and_opens_the_invoice_again(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $invoice = $this->invoice();
        $writeOff = $this->writeOff($invoice, '2027-02-18');
        $voids = app(DocumentVoids::class);

        $this->day('2027-03-02');
        $this->assertSame([Reasons::VOID_BEFORE_DOCUMENT_DATE], $this->refusedBy(fn () => $voids->voidWriteOff($writeOff, '2027-02-17', 'They paid', md5('undo'))));
        $this->assertSame([Reasons::REASON_REQUIRED], $this->refusedBy(fn () => $voids->voidWriteOff($writeOff, '2027-03-02', ' ', md5('undo'))));

        $void = $voids->voidWriteOff($writeOff, '2027-03-02', 'They wrote back and will pay.', md5('undo'));
        $this->assertSame(['write_off', $writeOff->id, '2027-03-02', 'They wrote back and will pay.'], [$void->document_type, $void->document_id, $void->void_date, $void->reason]);
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame(['reversal', 'ledger_entry', $writeOff->entry_id, 'Void of the write-off of INV-1045: They wrote back and will pay.'], [$reversal->kind, $reversal->source_type, $reversal->source_id, $reversal->memo]);
        $this->assertSame([['6090', -8667, null], ['1200', 8667, 'Tamsin Okafor']], $this->linesOf($reversal->id));

        $release = InvoiceApplication::query()->whereNotNull('releases_application_id')->sole();
        $this->assertSame([$invoice->id, 'write_off', $writeOff->id, -8667, '2027-03-02', DocumentVoids::RELEASED_WRITE_OFF_UNDONE, md5('undo')], [
            $release->invoice_id, $release->from_type, $release->from_id, $release->amount_minor, substr((string) $release->applied_date, 0, 10), $release->reason, $release->request_key,
        ]);
        $this->assertSame([0, 8667], [app(Settlements::class)->openBalance($invoice, '2027-03-01'), app(Settlements::class)->openBalance($invoice, '2027-03-02')]);
        $this->assertNull(app(Settlements::class)->standingWriteOff($invoice->id));
        $history = HistoryEntry::query()->where('action', Action::WRITE_OFF_UNDONE)->sole();
        $this->assertSame([Action::ENTRY_REVERSED, Action::WRITE_OFF_UNDONE], HistoryEntry::query()->where('batch', $history->batch)->orderBy('id')->pluck('action')->all());

        // Once only: the same undo again is the first; another date is refused.
        $footprint = $this->footprint();
        $this->assertSame([$void->id, false], [($again = $voids->voidWriteOff($writeOff->id, '2027-03-02', 'They wrote back and will pay.', md5('again')))->id, $again->wasRecentlyCreated]);
        $this->assertSame($footprint, $this->footprint());
        $this->assertSame([Reasons::ALREADY_VOID], $this->refusedBy(fn () => $voids->voidWriteOff($writeOff, '2027-03-03', 'Again', md5('third'))));

        // The invoice is open again: it takes a payment, and can be written off again later.
        $this->pay('2027-03-04', 8667, [[$invoice->id, 8667]]);
        $this->assertSame(0, app(Settlements::class)->openBalance($invoice, '2027-03-04'));
    }

    public function test_a_write_off_is_undone_in_open_books_only(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $writeOff = $this->writeOff($this->invoice(), '2027-02-18');
        $this->day('2027-03-12');
        app(Lock::class)->close('2027-02-28');

        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $this->refusedBy(fn () => app(DocumentVoids::class)->voidWriteOff($writeOff, '2027-02-20', 'Paid', md5('undo'))));
        $this->assertTrue(app(DocumentVoids::class)->voidWriteOff($writeOff, '2027-03-12', 'Paid', md5('undo'))->wasRecentlyCreated);
    }

    // Carried-in invoices and credits -----------------------------------------------------------------------

    public function test_a_carried_in_invoice_posts_nothing_and_keeps_its_copies(): void
    {
        $this->setUpLarkspurInvoicing();
        $entries = LedgerEntry::query()->count();
        $sequence = (int) DB::table('sequences')->where('key', 'invoice')->value('next_number');
        $invoice = app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => ' 1043 ', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 16500]);

        $this->assertSame(['carried_in', '1043', $this->customerIds['okafor'], '2026-12-31', '2027-01-30', 16500, 16500, 0, null, null, 'Tamsin Okafor'], [
            $invoice->kind, $invoice->number, $invoice->contact_id, substr((string) $invoice->issue_date, 0, 10), substr((string) $invoice->due_date, 0, 10),
            $invoice->subtotal_minor, $invoice->total_minor, $invoice->tax_minor, $invoice->entry_id, $invoice->pdf_sha256, $invoice->bill_to_name,
        ]);
        $this->assertSame([$entries, $sequence], [LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'invoice')->value('next_number')], 'nothing posted, no number taken');
        $this->assertSame(16500, app(Settlements::class)->openBalance($invoice, '2027-02-01'));
        $this->assertSame(Action::SUBJECT_INVOICE, HistoryEntry::query()->where('action', Action::CARRIED_IN_INVOICE_ADDED)->sole()->subject_type);

        // The same number with the same details is the first; with others it is refused.
        $again = app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => '1043', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 16500]);
        $this->assertSame([$invoice->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame([Reasons::OLD_NUMBER_USED], $this->refusedBy(fn () => app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => '1043', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 16000]), $message));
        $this->assertStringContainsString('Invoice 1043 was carried in already, for Tamsin Okafor, $165.00 owed', (string) $message);
    }

    public function test_each_carried_in_invoice_refusal_writes_nothing(): void
    {
        $this->setUpLarkspurInvoicing();
        $carry = fn (array $fields) => fn () => app(CarriedIn::class)->invoice($fields + ['contact_id' => $this->customerIds['okafor'], 'old_number' => '1043', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 16500]);

        $this->assertSame([Reasons::CARRIED_IN_NOT_BEFORE_START], $this->refusedBy($carry(['issue_date' => '2027-02-01', 'due_date' => '2027-03-01']), $message));
        $this->assertStringContainsString('Invoicing starts on February 1, 2027: a carried-in invoice is from before it, so date it January 31, 2027 or earlier.', (string) $message);
        $this->assertSame([Reasons::DUE_BEFORE_ISSUE], $this->refusedBy($carry(['due_date' => '2026-12-30'])));
        $this->assertSame([Reasons::DATE_REQUIRED, Reasons::DATE_INVALID], $this->refusedBy($carry(['issue_date' => '', 'due_date' => 'later'])));
        $this->assertSame([Reasons::OLD_NUMBER_REQUIRED], $this->refusedBy($carry(['old_number' => ' '])));
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy($carry(['old_number' => str_repeat('9', 25)])));
        $this->assertSame([Reasons::AMOUNT_NOT_ABOVE_ZERO], $this->refusedBy($carry(['amount_minor' => 0])));
        $this->assertNotSame([], $this->refusedBy($carry(['contact_id' => 999999])));

        // An old date in closed books, or before the books' start, is the point of carrying it in.
        $this->assertSame('2025-06-30', substr((string) app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => '0917', 'issue_date' => '2025-06-30', 'due_date' => '2025-07-30', 'amount_minor' => 100])->issue_date, 0, 10));
    }

    public function test_a_carried_in_invoice_takes_no_credit_note_and_no_void(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->day('2027-02-10');
        $carried = Invoice::query()->findOrFail($this->carriedInIds['ci-1043']);

        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy(fn () => app(DocumentVoids::class)->voidInvoice($carried, '2027-02-10', 'Paid before', md5('void'))));
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy(fn () => app(CreditNotes::class)->issue($carried, ['credit_date' => '2027-02-10', 'reason' => 'Returned', 'lines' => [
            ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1', 'unit_price_minor' => 1000],
        ]], md5('cn'))));
    }

    public function test_a_carried_in_credit_takes_its_number_from_its_own_sequence(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        app(DocumentNumbers::class)->setNext(DocumentNumbers::CARRIED_IN_CREDIT, 7);
        $entries = LedgerEntry::query()->count();
        $creditNotes = (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number');

        $credit = app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 2500], md5('credit'));
        $this->assertSame(['carried_in', 'CI-0007', $this->customerIds['okafor'], '2027-01-10', 2500, null, null, null, ''], [
            $credit->kind, $credit->number, $credit->contact_id, substr((string) $credit->credit_date, 0, 10), $credit->total_minor, $credit->invoice_id, $credit->entry_id, $credit->pdf_sha256, $credit->reason,
        ]);
        $this->assertSame([$entries, $creditNotes, 8], [
            LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'), (int) DB::table('sequences')->where('key', 'carried_in_credit')->value('next_number'),
        ], 'nothing posted; CN- untouched; CI- moved on');
        $this->assertSame(2500, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-02-01'));
        $this->assertSame([Action::SUBJECT_CREDIT_NOTE, $credit->id], [($history = HistoryEntry::query()->where('action', Action::CARRIED_IN_CREDIT_ADDED)->orderByDesc('id')->first())->subject_type, (int) $history->subject_id]);

        // The same form again is the first credit; refusals take no number.
        $before = $this->footprint();
        $again = app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 2500], md5('credit'));
        $this->assertSame([$credit->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame($before, $this->footprint());
        $this->assertSame([Reasons::CARRIED_IN_NOT_BEFORE_START], $this->refusedBy(fn () => app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-02-01', 'amount_minor' => 2500], md5('late'))));
        $this->assertSame([Reasons::AMOUNT_NOT_ABOVE_ZERO], $this->refusedBy(fn () => app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => -1], md5('negative'))));
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 1, 'note' => str_repeat('n', 501)], md5('long'))));

        // A carried-in credit is drawn like any credit, and is never voided.
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote(CreditNote::query()->findOrFail($credit->id), '2027-02-10', 'Wrong', md5('void'))));
    }

    public function test_a_carried_in_item_fixes_the_invoicing_start_date(): void
    {
        $this->setUpLarkspurInvoicing();
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-02']);
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);

        app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 2500], md5('credit'));
        $this->assertSame([Reasons::START_DATE_FIXED], $this->refusedBy(fn () => app(InvoicingSettings::class)->change(['start_date' => '2027-02-02'])));
    }

    public function test_without_a_start_date_no_invoicing_document_or_carried_in_item_is_made(): void
    {
        $this->setUpLarkspurInvoicing();
        app(InvoicingSettings::class)->change(['start_date' => null]);
        $this->day('2027-02-12');

        $this->assertSame([Reasons::NO_INVOICING_START_DATE], $this->refusedBy(fn () => app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => '1043', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 16500])));
        $this->assertSame([Reasons::NO_INVOICING_START_DATE], $this->refusedBy(fn () => app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 2500], md5('credit'))));
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['okafor'], 'lines' => [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1']]]);
        $this->assertContains(Reasons::NO_INVOICING_START_DATE, $this->refusedBy(fn () => app(Invoices::class)->issue($draft)));
        $this->assertContains(Reasons::NO_INVOICING_START_DATE, $this->refusedBy(fn () => $this->pay('2027-02-12', 1000, [], keep: true)));
    }

    // The check of the carried-in items against receivables ------------------------------------------------

    public function test_the_check_shows_each_customers_difference_until_every_item_is_carried_in(): void
    {
        $this->setUpLarkspurInvoicing();
        $check = app(CarriedInCheck::class);
        $this->assertSame('2027-01-31', $check->on());

        // Nothing carried in yet: each difference is what receivables hold for the customer.
        $rows = $check->byCustomer();
        $pinecrest = $rows[$this->customerIds['pinecrest']];
        $this->assertSame([0, 0, 0, 49500, 49500], [$pinecrest['carried_in_invoices'], $pinecrest['carried_in_credits'], $pinecrest['net'], $pinecrest['receivables'], $pinecrest['difference']]);
        $this->assertFalse($check->matches());

        // Everything but 1044: Pinecrest's two invoices less its credit is $0.00, its receivables $495.00.
        $fixture = self::invoicingFixture()['setup'];
        $this->writeCarriedInInvoices(array_values(array_filter($fixture['carried_in'], static fn (array $item): bool => $item['key'] !== 'ci-1044')));
        $this->writeCarriedInCredits($fixture['carried_in_credits']);
        $pinecrest = $check->byCustomer()[$this->customerIds['pinecrest']];
        $this->assertSame([33000, 33000, 0, 49500, 49500], [$pinecrest['carried_in_invoices'], $pinecrest['carried_in_credits'], $pinecrest['net'], $pinecrest['receivables'], $pinecrest['difference']]);
        $this->assertSame([], array_values(array_filter($check->byCustomer(), fn (array $row): bool => $row['difference'] !== 0 && $row['contact_id'] !== $this->customerIds['pinecrest'])));

        // 1044 carried in: every customer matches.
        $this->writeCarriedInInvoices(array_values(array_filter($fixture['carried_in'], static fn (array $item): bool => $item['key'] === 'ci-1044')));
        $this->assertSame(0, $check->byCustomer()[$this->customerIds['pinecrest']]['difference']);
        $this->assertTrue($check->matches());

        // A carried-in credit too many shows as receivables above what was carried in, net.
        app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-10', 'amount_minor' => 2500], md5('extra'));
        $this->assertSame(2500, $check->byCustomer()[$this->customerIds['okafor']]['difference']);
        $this->assertFalse($check->matches());
    }

    // Receivables move only through invoicing's documents --------------------------------------------------

    /** @return JournalDraft a journal entry moving $165.00 between receivables and sales for Westbrook */
    private function journalToReceivables(string $date): JournalDraft
    {
        return app(JournalDrafts::class)->create($date, 'Choir concert fee', [
            ['account_id' => $this->accountId('1200'), 'amount_minor' => 16500, 'contact_id' => $this->customerIds['westbrook']],
            ['account_id' => $this->accountId('4010'), 'amount_minor' => -16500],
        ]);
    }

    public function test_from_the_start_date_a_journal_entry_cannot_post_to_receivables(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->day('2027-03-01');
        $draft = $this->journalToReceivables('2027-03-01');

        $this->assertSame([Reasons::JOURNAL_TO_RECEIVABLES], $this->refusedBy(fn () => app(JournalDrafts::class)->post($draft), $message));
        $this->assertSame(
            'Receivables move only through invoices, credit notes, payments, refunds and write-offs. From February 1, 2027 a journal entry can\'t post to 1200 Accounts receivable: write an invoice for Westbrook Community Choir instead.',
            (string) $message,
        );

        // On the start date itself too; a journal entry that leaves receivables alone still posts.
        $onTheDay = $this->journalToReceivables('2027-02-01');
        $this->assertSame([Reasons::JOURNAL_TO_RECEIVABLES], $this->refusedBy(fn () => app(JournalDrafts::class)->post($onTheDay)));
        $plain = app(JournalDrafts::class)->create('2027-03-01', 'Moving cash', [
            ['account_id' => $this->accountId('1010'), 'amount_minor' => 500],
            ['account_id' => $this->accountId('4010'), 'amount_minor' => -500],
        ]);
        $this->assertSame('journal', app(JournalDrafts::class)->post($plain)->kind);
    }

    public function test_before_the_start_date_a_journal_entry_posts_to_receivables_and_its_reversal_posts_later(): void
    {
        $this->setUpLarkspurInvoicing();
        $this->day('2027-01-20');
        $entry = app(JournalDrafts::class)->post($this->journalToReceivables('2027-01-15'));
        $this->assertSame('2027-01-15', substr((string) $entry->entry_date, 0, 10));

        // Reversing it after the start date takes receivables back the way it came: allowed.
        $this->day('2027-02-10');
        $reversal = app(Reversal::class)->reverse($entry->id, '2027-02-10', 'Entered by mistake');
        $this->assertSame([['1200', -16500, 'Westbrook Community Choir'], ['4010', 16500, null]], $this->linesOf($reversal->id));
    }

    public function test_while_no_start_date_is_set_a_journal_entry_posts_to_receivables_as_before(): void
    {
        $this->setUpLarkspurInvoicing();
        app(InvoicingSettings::class)->change(['start_date' => null]);
        $this->day('2027-03-01');

        $this->assertSame('journal', app(JournalDrafts::class)->post($this->journalToReceivables('2027-03-01'))->kind);
    }
}
