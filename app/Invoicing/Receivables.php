<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\WriteOff;

/**
 * Receivables and their aging on any date (the invoicing plan's sections I
 * and L, the fixture's overdue_and_aging and status_order conventions): every
 * invoice issued or carried in on or before the date, with its open balance
 * on that date (Settlements, never today's), its days past due and its
 * bucket; each customer's row; the credit each customer holds; and the
 * ledger's receivables beside them, with the difference, so a page can say
 * "the total equals 1200 Accounts receivable" or name what differs.
 *
 *  - Days past due are the date less the due date, and 0 for an invoice not
 *    yet due, never a minus; due today is not overdue.
 *  - Buckets: current (0 days), 1 to 30, 31 to 60, 61 to 90, over 90; an
 *    invoice exactly 90 days past due is in 61 to 90.
 *  - A customer's credit (paid in and not yet applied) is its own column, as
 *    a minus, so a customer's total is what the ledger holds for it.
 *  - One status per invoice, the first that applies: void (voided on or
 *    before the date), written off (a write-off dated on or before it and not
 *    undone by then), paid (nothing open), overdue, part paid (something
 *    applied), open.
 *
 * Customers in the order they were added (contact id), as the ledger's
 * report by contact lists them; a customer whose row is all zero is left
 * out. Invoices by customer in that order, then in the order they were
 * written. Money is in whole cents, and days are whole numbers.
 *
 * Queries: a fixed number whatever the number of invoices or customers (the
 * invoices in one query, their applications summed and their voids and
 * write-offs in grouped queries, the credits and the ledger's receivables
 * in a few more); asked for one customer, each query is narrowed to it.
 */
final class Receivables
{
    public const STATUS_VOID = 'void';

    public const STATUS_WRITTEN_OFF = 'written_off';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_PART_PAID = 'part_paid';

    public const STATUS_OPEN = 'open';

    /** How each status reads on a page. */
    public const STATUS_LABELS = [
        self::STATUS_VOID => 'Void',
        self::STATUS_WRITTEN_OFF => 'Written off',
        self::STATUS_PAID => 'Paid',
        self::STATUS_OVERDUE => 'Overdue',
        self::STATUS_PART_PAID => 'Part paid',
        self::STATUS_OPEN => 'Open',
    ];

    /** The buckets, their headings as the approved aging sheet writes them, and the days each takes. */
    public const BUCKETS = [
        ['key' => 'current', 'label' => 'Current', 'from' => 0, 'to' => 0],
        ['key' => '1-30', 'label' => '1 to 30 days', 'from' => 1, 'to' => 30],
        ['key' => '31-60', 'label' => '31 to 60', 'from' => 31, 'to' => 60],
        ['key' => '61-90', 'label' => '61 to 90', 'from' => 61, 'to' => 90],
        ['key' => 'over-90', 'label' => 'Over 90', 'from' => 91, 'to' => null],
    ];

    public function __construct(
        private readonly Settlements $settlements,
        private readonly ByContact $byContact,
    ) {}

    /** The aging on a date: every customer, or one. */
    public function agingOn(string $date, ?int $contactId = null): AgingReport
    {
        Dates::require($date);
        $invoices = $this->invoicesOn($date, $contactId);
        $credits = $this->settlements->creditsOn($date, $contactId === null ? null : [$contactId]);
        $ledger = [];

        foreach ($this->byContact->on($date)->receivables['rows'] as $row) {
            if ($row['contact_id'] !== null && ($contactId === null || $row['contact_id'] === $contactId)) {
                $ledger[$row['contact_id']] = $row['amount']->minor();
            } elseif ($row['contact_id'] === null && $contactId === null) {
                $ledger[0] = $row['amount']->minor();
            }
        }

        $ids = array_unique([...array_column($invoices, 'contact_id'), ...array_keys($credits), ...array_keys($ledger)]);
        sort($ids);
        $names = Contact::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $zero = array_fill_keys(array_column(self::BUCKETS, 'key'), 0);
        $customers = [];
        $open = [];

        foreach ($ids as $id) {
            $customers[$id] = ['contact_id' => $id, 'customer' => (string) ($names[$id] ?? 'No contact'), 'buckets' => $zero, 'credit_minor' => -($credits[$id] ?? 0), 'total_minor' => 0, 'receivables_minor' => $ledger[$id] ?? 0, 'difference_minor' => 0];
        }

        foreach ($invoices as $invoice) {
            if ($invoice['open_minor'] !== 0) {
                $customers[$invoice['contact_id']]['buckets'][$invoice['bucket']] += $invoice['open_minor'];
                $open[] = $invoice;
            }
        }

        $totals = ['buckets' => $zero, 'credit_minor' => 0, 'total_minor' => 0];
        $rows = [];

        foreach ($customers as $id => $row) {
            $row['total_minor'] = array_sum($row['buckets']) + $row['credit_minor'];
            $row['difference_minor'] = $row['total_minor'] - $row['receivables_minor'];

            if ($row['total_minor'] === 0 && $row['credit_minor'] === 0 && $row['receivables_minor'] === 0) {
                continue;
            }

            foreach ($row['buckets'] as $key => $amount) {
                $totals['buckets'][$key] += $amount;
            }

            $totals['credit_minor'] += $row['credit_minor'];
            $totals['total_minor'] += $row['total_minor'];
            $rows[] = $row;
        }

        $receivables = array_sum($ledger);
        $overdue = array_values(array_filter($open, static fn (array $invoice): bool => $invoice['days_past_due'] > 0));

        return new AgingReport(
            date: $date,
            buckets: array_map(static fn (array $bucket): array => ['key' => $bucket['key'], 'label' => $bucket['label']], self::BUCKETS),
            customers: $rows,
            invoices: $open,
            totals: $totals,
            receivablesMinor: $receivables,
            differenceMinor: $totals['total_minor'] - $receivables,
            owedMinor: $totals['total_minor'],
            overdueMinor: array_sum(array_column($overdue, 'open_minor')),
            overdueCount: count($overdue),
            creditsMinor: -$totals['credit_minor'],
        );
    }

    /**
     * Every invoice (issued or carried in) dated on or before the date, of
     * every customer or one, each with its figures and status on that date.
     *
     * @return list<array{invoice_id: int, number: string, kind: string, carried_in: bool, contact_id: int, issue_date: string, due_date: string, total_minor: int, open_minor: int, applied_minor: int, void_date: string|null, written_off: bool, status: string, status_label: string, days_past_due: int, bucket: string}>
     */
    public function invoicesOn(string $date, ?int $contactId = null): array
    {
        Dates::require($date);
        $query = Invoice::query()->where('issue_date', '<=', $date)->orderBy('contact_id')->orderBy('id');

        if ($contactId !== null) {
            $query->where('contact_id', $contactId);
        }

        $invoices = $query->get(['id', 'kind', 'number', 'contact_id', 'issue_date', 'due_date', 'total_minor']);
        $open = $this->settlements->openBalances($invoices, $date);
        $ids = $invoices->pluck('id')->all();
        $voids = [];
        $writtenOff = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DocumentVoid::query()->where('document_type', 'invoice')->whereIn('document_id', $chunk)->where('void_date', '<=', $date)->get(['document_id', 'void_date']) as $void) {
                $voids[$void->document_id] = Dates::plain((string) $void->void_date);
            }

            $writeOffs = WriteOff::query()->whereIn('invoice_id', $chunk)->where('write_off_date', '<=', $date)->get(['id', 'invoice_id']);
            $undone = DocumentVoid::query()->where('document_type', 'write_off')->whereIn('document_id', $writeOffs->pluck('id')->all() ?: [0])->where('void_date', '<=', $date)->pluck('document_id')->map(static fn (mixed $id): int => (int) $id)->all();

            foreach ($writeOffs as $writeOff) {
                if (! in_array($writeOff->id, $undone, true)) {
                    $writtenOff[$writeOff->invoice_id] = true;
                }
            }
        }

        $rows = [];

        foreach ($invoices as $invoice) {
            $due = Dates::plain((string) $invoice->due_date);
            $days = self::daysPastDue($due, $date);
            $openMinor = $open[$invoice->id];
            $applied = isset($voids[$invoice->id]) ? 0 : $invoice->total_minor - $openMinor;
            $status = match (true) {
                isset($voids[$invoice->id]) => self::STATUS_VOID,
                isset($writtenOff[$invoice->id]) => self::STATUS_WRITTEN_OFF,
                $openMinor === 0 => self::STATUS_PAID,
                $days > 0 => self::STATUS_OVERDUE,
                $applied !== 0 => self::STATUS_PART_PAID,
                default => self::STATUS_OPEN,
            };

            $rows[] = [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
                'kind' => $invoice->kind,
                'carried_in' => $invoice->kind === Invoice::KIND_CARRIED_IN,
                'contact_id' => $invoice->contact_id,
                'issue_date' => Dates::plain((string) $invoice->issue_date),
                'due_date' => $due,
                'total_minor' => $invoice->total_minor,
                'open_minor' => $openMinor,
                'applied_minor' => $applied,
                'void_date' => $voids[$invoice->id] ?? null,
                'written_off' => isset($writtenOff[$invoice->id]),
                'status' => $status,
                'status_label' => self::STATUS_LABELS[$status],
                'days_past_due' => $days,
                'bucket' => self::bucket($days),
            ];
        }

        return $rows;
    }

    /** Whole days from the due date to the date, and 0 when the invoice is not yet due (never a minus). */
    public static function daysPastDue(string $dueDate, string $date): int
    {
        $seconds = Dates::parse($date)->getTimestamp() - Dates::parse($dueDate)->getTimestamp();

        return max(0, intdiv($seconds, 86400));
    }

    /** The bucket a number of days past due falls in. */
    public static function bucket(int $daysPastDue): string
    {
        foreach (self::BUCKETS as $bucket) {
            if ($daysPastDue >= $bucket['from'] && ($bucket['to'] === null || $daysPastDue <= $bucket['to'])) {
                return $bucket['key'];
            }
        }

        throw new \InvalidArgumentException('Days past due are never below zero.');
    }
}
