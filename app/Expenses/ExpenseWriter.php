<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use App\Contacts\Contacts;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\Transfer;
use LogicException;

/**
 * Writes a checked document of the expenses table: its entry, its row, its
 * lines, its history line and the receipts given with it. The services (Expenses, VendorRefunds,
 * SalesTaxPayments) call it inside their transaction, holding the vendor's row and the ledger, once
 * nothing is refused; it refuses nothing itself.
 *
 * The entry (the expenses plan's section I): the money account is always line
 * 1, then one ledger line for each line of the form, in its order, never added
 * together by account, each with its memo. An expense and a sales tax payment
 * take the money account down and each line's account up; a refund does the
 * opposite. The vendor,
 * when there is one, is named on every line.
 */
final class ExpenseWriter
{
    /** By kind: the entry's source event, how the amount moves the money account, and the history's action. */
    private const KINDS = [
        Expense::KIND_EXPENSE => ['event' => 'paid', 'money' => -1, 'action' => Action::EXPENSE_RECORDED],
        Expense::KIND_VENDOR_REFUND => ['event' => 'refunded', 'money' => 1, 'action' => Action::VENDOR_REFUND_RECORDED],
        Expense::KIND_SALES_TAX_PAYMENT => ['event' => 'paid', 'money' => -1, 'action' => Action::SALES_TAX_PAYMENT_RECORDED],
    ];

    public function __construct(
        private readonly Posting $posting,
        private readonly Contacts $contacts,
        private readonly Receipts $receipts,
    ) {}

    /**
     * The document a form already made, if any. Every kind is a row of one
     * table with one unique key, so a key another kind of form used is a fault,
     * never an answer.
     *
     * A plain read: every writer of the table holds the ledger by now and has
     * read nothing plainly before it, so it sees the newest. A void of the
     * document may hold its row while it waits for the ledger (with no vendor,
     * nothing else has the two take turns), so its lock is not asked for.
     */
    public function byRequestKey(string $requestKey, string $kind): ?Expense
    {
        $found = Expense::query()->where('request_key', $requestKey)->first();

        if ($found !== null && $found->kind !== $kind) {
            throw new LogicException("The request key was used by another kind of document ({$found->kind}).");
        }

        return $found;
    }

    /**
     * The id a new row takes: the next after the largest. Insert-only rows are written once, whole, and their entry
     * names the id, so it is chosen first. Every writer of the table holds the ledger's lock, so no two choose the same.
     *
     * A plain read, on purpose. A locking one asks for the table's last row, which a void or a refund may hold while it
     * waits for the ledger this writer has: each would wait for the other. It sees every row committed before the ledger
     * was taken, since nothing is read plainly before that; were a caller to break that rule, the id would be one already
     * used, which the posting and the primary key both refuse.
     *
     * @param  class-string<Expense|Transfer>  $model
     */
    public static function nextId(string $model): int
    {
        return (int) $model::query()->max('id') + 1;
    }

    /**
     * @param  array{expense_date: string, account_id: int, amount_minor: int, method: string|null, reference: string|null, memo: string|null, refunds_expense_id?: int|null, copied_from_expense_id?: int|null, tax_from?: string, tax_to?: string}  $values
     * @param  list<array{account_id: int, amount_minor: int, memo: string|null}>  $rows
     * @param  list<ReceiptFile>  $files  the receipts given with the form (Receipts::given())
     */
    public function write(string $kind, ?Contact $contact, array $values, array $rows, array $files, string $requestKey): Expense
    {
        ['event' => $event, 'action' => $action] = self::KINDS[$kind];
        $batch = History::batch();

        // A contact paid for the first time becomes a vendor, with a history line of its own.
        if ($contact !== null && ! $contact->is_vendor) {
            $this->contacts->change($contact, ['is_vendor' => true], $batch);
        }

        $document = new Expense($values + [
            'kind' => $kind,
            'contact_id' => $contact?->id,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        $document->id = self::nextId(Expense::class);

        $entry = $this->posting->post(new EntryInput(
            new Source($kind, $document->id, $event),
            $values['expense_date'],
            mb_substr(self::entryMemo($document, $contact), 0, 500),
            $kind,
            self::lines($kind, $contact?->id, $values['account_id'], $values['amount_minor'], $rows),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for {$kind} {$document->id} was posted already.");
        }

        $document->entry_id = $entry->id;
        $document->save();

        foreach ($rows as $index => $row) {
            ExpenseLine::query()->create(['expense_id' => $document->id, 'line_no' => $index + 1] + $row);
        }

        History::record($action, Action::SUBJECT_EXPENSE, $document->id, null, [
            'contact_id' => $contact?->id,
            ...array_diff_key($values, ['memo' => true]),
            'entry' => $entry->number,
            'lines' => array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'amount_minor' => $row['amount_minor']], $rows),
        ], $batch);

        $this->receipts->keepWith($document, $files, $requestKey, $batch);

        return $document;
    }

    /**
     * The entry's lines (see the class): what write() posts, and what a form's question page shows before it does.
     *
     * @param  list<array{account_id: int, amount_minor: int, memo: string|null}>  $rows
     * @return list<LineInput>
     */
    public static function lines(string $kind, ?int $contactId, int $accountId, int $amount, array $rows): array
    {
        $sign = self::KINDS[$kind]['money'];

        return [
            new LineInput($accountId, $sign * $amount, $contactId),
            ...array_map(static fn (array $row): LineInput => new LineInput($row['account_id'], -$sign * $row['amount_minor'], $contactId, $row['memo']), $rows),
        ];
    }

    /**
     * "Expense 14, Corliss Fuel and Auto, debit card", "Refund 7 from Keyline Parts Supply, card", "Tax payment 21,
     * Brindlewick Revenue Office, April 1, 2027 to June 30, 2027, bank transfer Q2-2027".
     */
    private static function entryMemo(Expense $document, ?Contact $contact): string
    {
        $name = $contact === null ? '' : ($document->kind === Expense::KIND_VENDOR_REFUND ? ' from ' : ', ').$contact->name;

        $covers = $document->kind === Expense::KIND_SALES_TAX_PAYMENT ? ', '.Dates::words((string) $document->tax_from).' to '.Dates::words((string) $document->tax_to) : '';

        return $document->label().$name.$covers.ExpenseForms::methodAndReference($document->method, $document->reference);
    }
}
