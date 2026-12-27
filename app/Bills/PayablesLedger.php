<?php

namespace App\Bills;

use App\Ledger\Dates;
use App\Ledger\Reversal;
use App\Models\BillPayment;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use App\Opening\OpeningEntry;
use Illuminate\Support\Facades\DB;

/**
 * What the payables account holds in the ledger, vendor by vendor, told apart
 * into what is from before the payables start date and what the documents of
 * bills moved since. The one reading of it: the check of the carried-in items
 * (CarriedInCheck), the documents check (BillsCheck) and what you owe
 * (Payables) all take "from before" from here, so none can say an item is
 * right that another says is wrong.
 *
 * An entry is from before when it is the opening entry, whatever its date, or
 * is no document's of bills and dated before the start date; with no start
 * date, whenever it is no document's. A reversal goes with the entry it turns
 * around, whatever its own date: an old entry reversed after the start date
 * was never owed, so what was carried in for it is wrong from then on.
 *
 * It reads the rows themselves, never the models. Amounts are the ledger's:
 * below zero is owed. A line that names no contact is under 0.
 */
final class PayablesLedger
{
    /** What an entry of a document of bills says it is from. */
    private const DOCUMENTS = [VendorBill::DOCUMENT_TYPE, VendorCredit::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE, VendorCreditRefund::DOCUMENT_TYPE];

    /**
     * @param  string|null  $start  the payables start date
     * @param  string|null  $through  only the entries dated on or before it; every one when left out
     * @return array{moves: array<int, array<int, int>>, before: array<int, int>, since: array<int, int>} entry => contact => moved; contact => from before; contact => since
     */
    public function read(?string $start, ?string $through = null): array
    {
        $account = LedgerAccount::query()->where('role', 'payables')->value('id');
        [$isBefore, $read] = [[], ['moves' => [], 'before' => [], 'since' => []]];

        if ($account === null) {
            return $read;
        }

        $entries = DB::table('ledger_entries')
            ->whereIn('id', DB::table('ledger_lines')->select('entry_id')->where('account_id', $account))
            ->orderBy('id')->get(['id', 'kind', 'entry_date', 'source_type', 'reverses_entry_id']);

        // A reversal is posted after its original, so the original's answer is there already.
        foreach ($entries as $entry) {
            $isBefore[(int) $entry->id] = $entry->source_type === Reversal::SOURCE_TYPE && $entry->reverses_entry_id !== null
                ? $isBefore[(int) $entry->reverses_entry_id] ?? false
                : $entry->kind === OpeningEntry::KIND || (! in_array($entry->source_type, self::DOCUMENTS, true) && ($start === null || Dates::plain((string) $entry->entry_date) < $start));
        }

        $lines = DB::table('ledger_lines')->where('account_id', $account)
            ->when($through !== null, static fn ($query) => $query->where('entry_date', '<=', $through))
            ->orderBy('id')->get(['entry_id', 'contact_id', 'amount_minor']);

        foreach ($lines as $line) {
            [$entry, $contact, $amount] = [(int) $line->entry_id, (int) $line->contact_id, (int) $line->amount_minor];
            $read['moves'][$entry][$contact] = ($read['moves'][$entry][$contact] ?? 0) + $amount;
            $part = $isBefore[$entry] ? 'before' : 'since';
            $read[$part][$contact] = ($read[$part][$contact] ?? 0) + $amount;
        }

        return $read;
    }
}
