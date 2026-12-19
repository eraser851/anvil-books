<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\Settlements;
use App\Journal\JournalDrafts;
use App\Ledger\EntrySources;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * An entry an invoicing document posted is corrected from its document, never
 * reversed on its own (App\Ledger\Checks\EntriesCorrectedFromTheirDocument):
 * every void and undo the fixture makes still posts, and so does each kind
 * made here; a reversal asked of the ledger straight (Reversal::reverse) of an
 * invoice's, a credit note's, a payment's, a refund's or a write-off's entry,
 * or of a void's reversal, is refused with entry_from_document and writes
 * nothing; a journal entry is reversed as before. The permit DocumentVoids
 * holds while it writes a void is for that entry only, and gone after.
 */
class DocumentEntriesTest extends TestCase
{
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    private function replayed(): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 12:00:00', 'UTC'));
    }

    /** @return array{0: int, 1: int} the entries and history lines written so far */
    private function counts(): array
    {
        return [LedgerEntry::query()->count(), HistoryEntry::query()->count()];
    }

    public function test_every_void_and_undo_still_posts_and_a_straight_reversal_of_a_document_entry_is_refused_writing_nothing(): void
    {
        $this->replayed();

        // The fixture's three voids posted their reversals.
        $this->assertSame(3, DocumentVoid::query()->count());
        foreach (DocumentVoid::query()->orderBy('id')->get() as $void) {
            $this->assertNotNull(LedgerEntry::query()->find($void->reversal_entry_id), "void {$void->id} posted its reversal");
        }

        $entries = [
            'invoice' => (int) Invoice::query()->where('number', 'INV-1054')->value('entry_id'),
            'credit note' => (int) CreditNote::query()->where('number', 'CN-0001')->value('entry_id'),
            'payment' => (int) CustomerPayment::query()->whereKey($this->replayedPayments['pay-okafor-mar'])->value('entry_id'),
            'refund' => (int) CustomerRefund::query()->orderBy('id')->value('entry_id'),
            'write-off' => (int) WriteOff::query()->orderBy('id')->value('entry_id'),
        ];
        $voidReversal = (int) DocumentVoid::query()->where('document_type', DocumentVoids::INVOICE)->orderBy('id')->value('reversal_entry_id');

        foreach ([...$entries, 'a void\'s reversal' => $voidReversal] as $kind => $entryId) {
            $before = $this->counts();

            try {
                app(Reversal::class)->reverse($entryId, '2027-04-30');
                $this->fail("A straight reversal of the {$kind}'s entry was posted.");
            } catch (Refused $refused) {
                $this->assertSame([Reasons::ENTRY_FROM_DOCUMENT], $refused->reasons(), $kind);
                $this->assertMatchesRegularExpression('/(corrected from the document: (void|undo) it there|a void stands and is not reversed)/', $refused->refusals()[0]->sentence, $kind);
            }

            $this->assertSame($before, $this->counts(), "the refused reversal of the {$kind}'s entry wrote nothing");
            $this->assertFalse(DocumentVoids::isVoiding($entryId));
        }

        $this->assertStringContainsString('so it is corrected from the document: undo it there.', $this->refusalOf($entries['write-off']));
        $this->assertStringContainsString('was posted by invoice INV-1054, so it is corrected from the document: void it there.', $this->refusalOf($entries['invoice']));

        // Each kind of void, and the undo of a write-off, still posts through DocumentVoids.
        $voids = app(DocumentVoids::class);
        $payment = app(CustomerPayments::class)->record([
            'contact_id' => $this->customerIds['okafor'], 'payment_date' => '2027-04-30', 'amount_minor' => 1000, 'method' => 'cash', 'reference' => null,
            'account_id' => (int) LedgerAccount::query()->where('subtype', 'bank')->orderBy('code')->value('id'), 'memo' => null, 'applications' => [], 'keep_credit' => true,
        ], str_repeat('1', 32));

        $made = [
            $voids->voidWriteOff((int) WriteOff::query()->orderBy('id')->value('id'), '2027-04-30', 'Paid after all', str_repeat('2', 32)),
            $voids->voidPayment($payment->id, '2027-04-30', 'Recorded twice', str_repeat('3', 32)),
            $voids->voidRefund((int) CustomerRefund::query()->orderBy('id')->value('id'), '2027-04-30', 'Check never sent', str_repeat('4', 32)),
            $voids->voidCreditNote((int) CreditNote::query()->where('number', 'CN-0001')->value('id'), '2027-04-30', 'Part not returned', str_repeat('5', 32)),
            $voids->voidInvoice((int) Invoice::query()->where('number', 'INV-1054')->value('id'), '2027-04-30', 'Wrong customer', str_repeat('6', 32)),
        ];

        foreach ($made as $void) {
            $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
            $this->assertNotNull($reversal->reverses_entry_id, "the void of {$void->document_type} {$void->document_id} posted a reversal");
            $this->assertFalse(DocumentVoids::isVoiding((int) $reversal->reverses_entry_id), 'the permit is gone once the void is written');
        }

        $this->assertNotNull(app(Settlements::class)->voidOf(DocumentVoids::INVOICE, (int) Invoice::query()->where('number', 'INV-1054')->value('id')));
    }

    public function test_a_journal_entry_is_still_reversed_and_no_unregistered_source_may_reverse_a_document_entry(): void
    {
        $this->replayed();

        $journal = LedgerEntry::query()->where('source_type', JournalDrafts::SOURCE_TYPE)->orderByDesc('id')->firstOrFail();
        $reversal = app(Reversal::class)->reverse($journal, '2027-04-30');
        $this->assertSame($journal->id, $reversal->reverses_entry_id);

        // Only a source that registered how its entries are reversed may say yes, and the invoicing sources say yes only while DocumentVoids writes.
        $sources = app(EntrySources::class);
        $invoiceEntry = (int) Invoice::query()->where('number', 'INV-1054')->value('entry_id');
        $this->assertFalse($sources->mayReverse('invoice', $invoiceEntry));
        $this->assertFalse($sources->mayReverse(JournalDrafts::SOURCE_TYPE, $journal->id));
        $this->assertFalse($sources->mayReverse('no_such_source', $invoiceEntry));
    }

    private function refusalOf(int $entryId): string
    {
        try {
            app(Reversal::class)->reverse($entryId, '2027-04-30');
        } catch (Refused $refused) {
            return $refused->refusals()[0]->sentence;
        }

        return '';
    }
}
