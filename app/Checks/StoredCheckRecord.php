<?php

namespace App\Checks;

use Anvil\Platform\Files\FileStore;
use App\Expenses\ReceiptFault;
use App\Expenses\ReceiptStore;
use App\History\Action;
use App\History\History;
use App\History\Names;
use App\History\Values;
use App\Invoicing\DocumentStore;
use App\Invoicing\StoredDocumentFault;
use App\Ledger\LedgerFault;
use App\Models\HistoryEntry;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The check of stored documents and files as the screens use it: "Check stored
 * documents and files" in Settings › About runs StoredCheck and keeps the
 * result as one line of the activity history (documents.checked), as
 * App\Ledger\LedgerCheckRecord does for the ledger. The server command
 * (php artisan anvil:documents:check) runs the same check and keeps nothing.
 *
 * What is kept: whether it passed, how many of each were checked (null for a
 * part that did not end), how many faults there were, at most MOST_KEPT of them
 * by code and plain facts, and what could not be finished or opened. A part
 * that stops on an error never counts as passed; the others are still checked.
 */
final class StoredCheckRecord
{
    /** The most faults kept and shown; the rest are counted. Of every code found there is at least one among them. */
    public const MOST_KEPT = 50;

    /** The parts, as the page and the history name one that did not end. */
    public const PARTS = [
        StoredCheck::DOCUMENTS => 'invoices and credit notes',
        StoredCheck::RECEIPTS => 'attached files',
        StoredCheck::BILLS => 'bills, their payments and vendor credits',
        StoredCheck::SCHEDULES => 'schedules',
        StoredCheck::ESTIMATES => 'estimates',
    ];

    /** The folders, as the page and the history name one that is not there or can't be opened. */
    public const FOLDERS = [DocumentStore::NAME => 'the folder of stored PDFs', ReceiptStore::NAME => 'the folder of attached files'];

    private const COUNTS = ['invoices', 'credit_notes', 'estimates', 'receipts', 'bills', 'schedules', 'answers'];

    /** What a fault is about => its table, its page, and the column that says a draft became something else. */
    private const PAGES = [
        'invoice' => ['invoices', 'sales.invoice'],
        'credit_note' => ['credit_notes', 'sales.credit-note'],
        'estimate' => ['estimates', 'sales.estimates.show'],
        'expense' => ['expenses', 'expenses.show'],
        'transfer' => ['transfers', 'expenses.transfers.show'],
        'vendor_bill' => ['vendor_bills', 'expenses.bills.show'],
        'bill_payment' => ['bill_payments', 'expenses.bills.payments.show'],
        'vendor_credit' => ['vendor_credits', 'expenses.bills.credits.show'],
        'vendor_credit_refund' => ['vendor_credit_refunds', 'expenses.bills.refunds.show'],
        'contact' => ['contacts', 'contacts.show'],
        'schedule' => ['schedules', 'recurring.schedules.show'],
        'invoice_draft' => ['invoice_drafts', 'sales.drafts.edit', 'issued_invoice_id'],
        'journal_draft' => ['journal_drafts', 'journal.edit', 'posted_entry_id'],
    ];

    public function __construct(private readonly StoredCheck $check) {}

    /** Run the check and keep its result. */
    public function run(): void
    {
        $counts = array_fill_keys(self::COUNTS, null);
        $faults = [];
        $unfinished = [];

        foreach (StoredCheck::PARTS as $name) {
            try {
                $part = $this->check->part($name);
                $counts = $part->counts + $counts;
                array_push($faults, ...$part->faults);
            } catch (Throwable $error) {
                report($error);
                $unfinished[] = ['part' => $name];
            }
        }

        $folders = self::foldersNotOpened(array_unique(array_column($faults, 'code')));

        History::record(Action::DOCUMENTS_CHECKED, Action::SUBJECT_DOCUMENTS, null, null, [
            'passed' => $faults === [] && $unfinished === [],
            ...array_replace(array_fill_keys(self::COUNTS, null), $counts),
            'found' => count($faults),
            'faults' => array_map(static fn (LedgerFault $fault): array => ['code' => $fault->code] + ($fault->about?->facts() ?? []), self::kept($faults)),
            'unfinished' => $unfinished,
            'folders' => $folders,
        ]);
    }

    /**
     * The last result kept, or null when the check has not been run here.
     *
     * @return array{at: string, passed: bool, counts: array<string, int|null>, found: int, faults: list<array{code: string, type: string, name: string, words: string, href: string|null, unreadable: bool}>, unfinished: list<string>, folders: list<string>}|null
     */
    public function last(): ?array
    {
        $row = HistoryEntry::query()->where('action', Action::DOCUMENTS_CHECKED)->orderByDesc('id')->first();

        if ($row === null) {
            return null;
        }

        $values = new Values((array) $row->new_values, new Names);
        $each = $values->each('faults');
        $there = self::there($each);
        $faults = array_map(static function (Values $fault) use ($there): array {
            $type = (string) $fault->raw('type');
            $id = $fault->whole('id');

            return [
                'code' => (string) $fault->raw('code'),
                'type' => $type,
                'name' => FaultWords::name($fault),
                'words' => FaultWords::of($fault),
                'href' => isset($there[$type][$id]) ? route(self::PAGES[$type][1], $id) : null,
                'unreadable' => $fault->raw('unreadable') === true,
            ];
        }, $each);

        return [
            'at' => $row->happened_at->format('Y-m-d H:i:s'),
            'passed' => $values->raw('passed') === true,
            'counts' => array_combine(self::COUNTS, array_map($values->whole(...), self::COUNTS)),
            'found' => max((int) $values->whole('found'), count($faults)),
            'faults' => $faults,
            'unfinished' => array_map(static fn (Values $of): string => $of->oneOf('part', self::PARTS), $values->each('unfinished')),
            'folders' => array_map(static fn (Values $of): string => $of->oneOf('of', self::FOLDERS), $values->each('folders')),
        ];
    }

    /**
     * At most MOST_KEPT of the faults, in the order they were found: the first of every code, then the second of each, and so on.
     *
     * @param  list<LedgerFault>  $faults
     * @return list<LedgerFault>
     */
    private static function kept(array $faults): array
    {
        $seen = [];
        $turn = [];

        foreach ($faults as $at => $fault) {
            $turn[$at] = $seen[$fault->code] = ($seen[$fault->code] ?? 0) + 1;
        }

        asort($turn);
        $kept = array_intersect_key($faults, array_slice($turn, 0, self::MOST_KEPT, true));

        return array_values($kept);
    }

    /**
     * Files are missing because the folder they are in is: worth saying, as it is one cause and not many.
     *
     * @param  array<int, string>  $codes
     * @return list<array{of: string}>
     */
    private static function foldersNotOpened(array $codes): array
    {
        $stores = [StoredDocumentFault::MISSING => DocumentStore::store(), ReceiptFault::MISSING => ReceiptStore::store()];
        $gone = array_filter($stores, static fn (FileStore $store, string $code): bool => in_array($code, $codes, true) && @scandir($store->folder()) === false, ARRAY_FILTER_USE_BOTH);

        return array_values(array_map(static fn (FileStore $store): array => ['of' => $store->name], $gone));
    }

    /**
     * Which of what the faults are about can be opened.
     *
     * @param  list<Values>  $faults
     * @return array<string, array<int, true>> type => id
     */
    private static function there(array $faults): array
    {
        $asked = [];

        foreach ($faults as $fault) {
            $type = (string) $fault->raw('type');
            $id = $fault->whole('id');

            if ($id !== null && isset(self::PAGES[$type])) {
                $asked[$type][$id] = $id;
            }
        }

        $there = [];

        foreach ($asked as $type => $ids) {
            [$table, , $became] = self::PAGES[$type] + [2 => null];
            $rows = DB::table($table)->whereIn('id', array_values($ids))->when($became !== null, static fn ($query) => $query->whereNull($became))->orderBy('id')->pluck('id');
            $there[$type] = array_fill_keys($rows->map(intval(...))->all(), true);
        }

        return $there;
    }
}
