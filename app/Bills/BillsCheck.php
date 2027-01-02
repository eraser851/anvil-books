<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\FaultPlace;
use App\Ledger\LedgerFault;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bills' part of `php artisan anvil:documents:check` (the bills plan's
 * section J), reading the rows themselves, never through the models, so a row
 * changed outside the app is found and named:
 *
 *  - a bill's and a vendor credit's lines add up to its total, and a
 *    carried-in one has no line (totals_differ);
 *  - every document that is not carried in has its own entry, of its date,
 *    that moves payables by its amount for its vendor and for no one else, and
 *    a carried-in one has none (entry_differs);
 *  - a void one's entry is turned around by the reversal its void names, dated
 *    the void's date, and an entry turned around is a void one's
 *    (void_differs), so what is owed and payables change on the same day;
 *  - an application is of a payment or a credit of its bill's vendor, above
 *    zero, and dated on or after both; a release turns around exactly the
 *    application it names, on or after its day (application_differs);
 *  - on no day is more applied to a bill than its total (applied_over_bill),
 *    or more taken from a payment or a credit, by bills and refunds together,
 *    than it has (applied_over_source); a void one has nothing applied from
 *    the void's date;
 *  - a refund's draws are of its own vendor's credits and payments, none
 *    dated after it, and add up to it (draws_differ);
 *  - a credit for a bill is of the bill's vendor, and the credits for one bill,
 *    void ones left out, are at most the bill (credits_over_bill);
 *  - payables, vendor by vendor, moved from the payables start date by exactly
 *    what the documents say (payables_differ).
 *
 * notes() names each vendor whose carried-in bills less carried-in credits are
 * not what payables hold for it from before the start date, as CarriedInCheck
 * reads it (PayablesLedger gives both): an entry of that time reversed later
 * counts no longer. That is not a fault: an item may not be entered yet.
 *
 * With no start date and no document there is nothing to check (covers() is
 * false), so books that keep bills with journal entries pass as they did. It
 * only reads.
 */
final class BillsCheck
{
    public const TOTALS_DIFFER = 'totals_differ';

    public const ENTRY_DIFFERS = 'entry_differs';

    public const VOID_DIFFERS = 'void_differs';

    public const APPLICATION_DIFFERS = 'application_differs';

    public const APPLIED_OVER_BILL = 'applied_over_bill';

    public const APPLIED_OVER_SOURCE = 'applied_over_source';

    public const DRAWS_DIFFER = 'draws_differ';

    public const CREDITS_OVER_BILL = 'credits_over_bill';

    public const PAYABLES_DIFFER = 'payables_differ';

    /** Each document: its table, its date and amount columns, its label, its entry's event, and how it moves payables (plus lowers what is owed). */
    private const DOCUMENTS = [
        VendorBill::DOCUMENT_TYPE => ['table' => 'vendor_bills', 'date' => 'bill_date', 'amount' => 'total_minor', 'label' => 'Bill', 'event' => 'recorded', 'moves' => -1],
        VendorCredit::DOCUMENT_TYPE => ['table' => 'vendor_credits', 'date' => 'credit_date', 'amount' => 'total_minor', 'label' => 'Vendor credit', 'event' => 'recorded', 'moves' => 1],
        BillPayment::DOCUMENT_TYPE => ['table' => 'bill_payments', 'date' => 'payment_date', 'amount' => 'amount_minor', 'label' => 'Bill payment', 'event' => 'paid', 'moves' => 1],
        VendorCreditRefund::DOCUMENT_TYPE => ['table' => 'vendor_credit_refunds', 'date' => 'refund_date', 'amount' => 'amount_minor', 'label' => 'Credit refund', 'event' => 'refunded', 'moves' => -1],
    ];

    /** What an application or a draw names (from_type) => the document type it is. */
    private const SOURCES = [BillApplication::FROM_PAYMENT => BillPayment::DOCUMENT_TYPE, BillApplication::FROM_CREDIT => VendorCredit::DOCUMENT_TYPE];

    private int $count = 0;

    private bool $covers = false;

    /** @var list<string> */
    private array $notes = [];

    /** @var array<string, array<int, array{label: string, at: FaultPlace, contact: int, date: string, amount: int, carried_in: bool, entry: int|null, void: string|null, bill: int|null}>> document type => id => what it says */
    private array $documents = [];

    /** @var array<int, string> contact id => name */
    private array $names = [];

    public function __construct(
        private readonly PayablesSettings $settings,
        private readonly PayablesLedger $payables,
    ) {}

    /** @return list<LedgerFault> every fault found; none when bills are whole, or there are none */
    public function run(): array
    {
        $this->notes = [];
        $this->read();
        $start = $this->settings->startDate();
        $this->covers = $start !== null || $this->count > 0;

        if (! $this->covers) {
            return [];
        }

        $this->names = DB::table('contacts')->pluck('name', 'id')->all();
        ['moves' => $ownMoves, 'before' => $before, 'since' => $since] = $this->payables->read($start);

        return [
            ...$this->totals(),
            ...$this->entries($ownMoves),
            ...$this->voids(),
            ...$this->applications(),
            ...$this->draws(),
            ...$this->credits(),
            ...$this->byVendor($before, $since, $start),
        ];
    }

    /** Whether the last run had anything to check: a start date or a document. */
    public function covers(): bool
    {
        return $this->covers;
    }

    /** How many documents the last run checked: bills, bill payments, vendor credits and their refunds. */
    public function count(): int
    {
        return $this->count;
    }

    /** @return list<string> what the last run found that is not a fault: see the class */
    public function notes(): array
    {
        return $this->notes;
    }

    private function read(): void
    {
        $this->documents = [];
        $this->count = 0;
        $voids = DB::table('voids')->whereIn('document_type', array_keys(self::DOCUMENTS))->get(['document_type', 'document_id', 'void_date'])->groupBy('document_type');

        foreach (self::DOCUMENTS as $type => $of) {
            $voided = ($voids[$type] ?? new Collection)->pluck('void_date', 'document_id');
            $this->documents[$type] = [];

            foreach (DB::table($of['table'])->orderBy('id')->get() as $row) {
                $this->count++;
                $void = $voided[$row->id] ?? null;
                $this->documents[$type][(int) $row->id] = [
                    'label' => "{$of['label']} {$row->id}",
                    'at' => new FaultPlace($type, (int) $row->id, "{$of['label']} {$row->id}"),
                    'contact' => (int) $row->contact_id,
                    'date' => Dates::plain((string) $row->{$of['date']}),
                    'amount' => (int) $row->{$of['amount']},
                    'carried_in' => ($row->kind ?? null) === VendorBill::KIND_CARRIED_IN,
                    'entry' => $row->entry_id === null ? null : (int) $row->entry_id,
                    'void' => $void === null ? null : Dates::plain((string) $void),
                    'bill' => isset($row->vendor_bill_id) ? (int) $row->vendor_bill_id : null,
                ];
            }
        }
    }

    /** @return list<LedgerFault> */
    private function totals(): array
    {
        $faults = [];

        foreach ([VendorBill::DOCUMENT_TYPE => ['vendor_bill_lines', 'vendor_bill_id'], VendorCredit::DOCUMENT_TYPE => ['vendor_credit_lines', 'vendor_credit_id']] as $type => [$table, $column]) {
            $sums = [];

            foreach (DB::table($table)->get([$column, 'amount_minor']) as $line) {
                $sums[(int) $line->{$column}] = ($sums[(int) $line->{$column}] ?? 0) + (int) $line->amount_minor;
            }

            foreach ($this->documents[$type] as $id => $document) {
                if ($document['carried_in'] && isset($sums[$id])) {
                    $faults[] = new LedgerFault(self::TOTALS_DIFFER, "{$document['label']}: it is carried in, so it has no lines, but there are some.", $document['at']);
                } elseif (! $document['carried_in'] && ($sums[$id] ?? 0) !== $document['amount']) {
                    $faults[] = new LedgerFault(self::TOTALS_DIFFER, sprintf('%s: its total is %s, but its lines add up to %s.', $document['label'], self::money($document['amount']), self::money($sums[$id] ?? 0)), $document['at']);
                }
            }
        }

        return $faults;
    }

    /**
     * @param  array<int, array<int, int>>  $moves  entry => contact => what it moved on payables
     * @return list<LedgerFault>
     */
    private function entries(array $moves): array
    {
        $faults = [];
        $entries = DB::table('ledger_entries')->whereIn('source_type', array_keys(self::DOCUMENTS))->get(['id', 'number', 'entry_date', 'source_type', 'source_id', 'source_event'])->keyBy('id');

        foreach ($this->documents as $type => $documents) {
            foreach ($documents as $id => $document) {
                if ($document['carried_in']) {
                    if ($document['entry'] !== null) {
                        $faults[] = new LedgerFault(self::ENTRY_DIFFERS, "{$document['label']}: it is carried in, so nothing posts, but it names an entry.", $document['at']);
                    }

                    continue;
                }

                $entry = $document['entry'] === null ? null : $entries->get($document['entry']);

                if ($entry === null || [$entry->source_type, (int) $entry->source_id, $entry->source_event] !== [$type, $id, self::DOCUMENTS[$type]['event']]) {
                    $faults[] = new LedgerFault(self::ENTRY_DIFFERS, "{$document['label']}: it has no entry of its own.", $document['at']);

                    continue;
                }

                if (Dates::plain((string) $entry->entry_date) !== $document['date']) {
                    $faults[] = new LedgerFault(self::ENTRY_DIFFERS, sprintf('%s: it is dated %s, but its entry %s is dated %s.', $document['label'], Dates::words($document['date']), $entry->number, Dates::words(Dates::plain((string) $entry->entry_date))), $document['at']);
                }

                $should = self::DOCUMENTS[$type]['moves'] * $document['amount'];

                if (($moves[$document['entry']] ?? []) !== [$document['contact'] => $should]) {
                    $faults[] = new LedgerFault(self::ENTRY_DIFFERS, sprintf('%s: its entry %s does not move payables by its %s for %s alone.', $document['label'], $entry->number, self::money($document['amount']), $this->name($document['contact'])), $document['at']);
                }
            }
        }

        return $faults;
    }

    /** @return list<LedgerFault> each void beside the reversal of its document's entry, and each reversal beside its void */
    private function voids(): array
    {
        $faults = [];
        $reversals = DB::table('ledger_entries')->whereIn('reverses_entry_id', DB::table('ledger_entries')->select('id')->whereIn('source_type', array_keys(self::DOCUMENTS)))
            ->get(['id', 'number', 'entry_date', 'reverses_entry_id'])->keyBy('reverses_entry_id');
        $named = DB::table('voids')->whereIn('document_type', array_keys(self::DOCUMENTS))->get(['document_type', 'document_id', 'reversal_entry_id'])
            ->keyBy(static fn (object $void): string => "{$void->document_type} {$void->document_id}");

        foreach ($this->documents as $type => $documents) {
            foreach ($documents as $id => $document) {
                $reversal = $document['entry'] === null ? null : $reversals->get($document['entry']);

                if ($document['void'] === null) {
                    if ($reversal !== null) {
                        $faults[] = new LedgerFault(self::VOID_DIFFERS, "{$document['label']}: its entry is turned around by {$reversal->number}, but it is not void.", $document['at']);
                    }

                    continue;
                }

                if ($reversal === null || (int) $named->get("{$type} {$id}")->reversal_entry_id !== (int) $reversal->id) {
                    $faults[] = new LedgerFault(self::VOID_DIFFERS, "{$document['label']}: it is void, but the entry its void names does not turn its own around.", $document['at']);
                } elseif (Dates::plain((string) $reversal->entry_date) !== $document['void']) {
                    $faults[] = new LedgerFault(self::VOID_DIFFERS, sprintf('%s: it is void from %s, but its reversal %s is dated %s.', $document['label'], Dates::words($document['void']), $reversal->number, Dates::words(Dates::plain((string) $reversal->entry_date))), $document['at']);
                }
            }
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private function applications(): array
    {
        $faults = [];
        $rows = DB::table('bill_applications')->orderBy('id')->get()->keyBy('id');
        // Document type => id => day => how much was put on it (a bill), or taken from it (a payment or a credit).
        $days = [];

        foreach ($rows as $id => $row) {
            $bill = $this->documents[VendorBill::DOCUMENT_TYPE][(int) $row->vendor_bill_id] ?? null;
            $type = self::SOURCES[$row->from_type] ?? null;
            $source = $type === null ? null : $this->documents[$type][(int) $row->from_id] ?? null;
            $amount = (int) $row->amount_minor;

            if ($bill === null || $source === null) {
                $faults[] = new LedgerFault(self::APPLICATION_DIFFERS, sprintf('Application %d: %s it names is not there.', $id, $bill === null ? 'the bill' : 'the payment or credit'), $bill['at'] ?? $source['at'] ?? new FaultPlace);

                continue;
            }

            if ($bill['contact'] !== $source['contact']) {
                $faults[] = new LedgerFault(self::APPLICATION_DIFFERS, sprintf('Application %d: %s is of %s, but %s is of %s.', $id, $source['label'], $this->name($source['contact']), $bill['label'], $this->name($bill['contact'])), $bill['at']);
            }

            $released = $row->releases_application_id === null ? null : $rows->get($row->releases_application_id);

            if ($row->releases_application_id === null ? $amount <= 0 : ($released === null || $amount >= 0 || $amount !== -(int) $released->amount_minor
                || [$row->vendor_bill_id, $row->from_type, $row->from_id] != [$released->vendor_bill_id, $released->from_type, $released->from_id])) {
                $faults[] = new LedgerFault(self::APPLICATION_DIFFERS, $row->releases_application_id === null
                    ? sprintf('Application %d: it applies %s to %s, not above $0.00.', $id, self::money($amount), $bill['label'])
                    : sprintf('Application %d: it does not turn around application %d, which it releases.', $id, $row->releases_application_id), $bill['at']);
            }

            $on = Dates::plain((string) $row->applied_date);
            $from = max($bill['date'], $source['date'], $released === null ? '' : Dates::plain((string) $released->applied_date));

            if ($on < $from) {
                $faults[] = new LedgerFault(self::APPLICATION_DIFFERS, sprintf('Application %d: it is dated %s, but what it names is dated %s.', $id, Dates::words($on), Dates::words($from)), $bill['at']);
            }

            $days[VendorBill::DOCUMENT_TYPE][(int) $row->vendor_bill_id][$on] = ($days[VendorBill::DOCUMENT_TYPE][(int) $row->vendor_bill_id][$on] ?? 0) + $amount;
            $days[$type][(int) $row->from_id][$on] = ($days[$type][(int) $row->from_id][$on] ?? 0) + $amount;
        }

        foreach (DB::table('vendor_credit_draws')->orderBy('id')->get() as $draw) {
            $type = self::SOURCES[$draw->from_type] ?? null;
            $refund = $this->documents[VendorCreditRefund::DOCUMENT_TYPE][(int) $draw->refund_id] ?? null;

            // One that names nothing is draws()' to say.
            if ($type === null || $refund === null || ! isset($this->documents[$type][(int) $draw->from_id])) {
                continue;
            }

            $drawn = (int) $draw->amount_minor;

            // A void of the refund gives the draw back from the void's date.
            foreach ([[$refund['date'], $drawn], [$refund['void'], -$drawn]] as [$on, $amount]) {
                if ($on !== null) {
                    $days[$type][(int) $draw->from_id][$on] = ($days[$type][(int) $draw->from_id][$on] ?? 0) + $amount;
                }
            }
        }

        foreach ($days as $type => $documents) {
            foreach ($documents as $id => $of) {
                $fault = $this->tooMuch($this->documents[$type][$id], $of, $type === VendorBill::DOCUMENT_TYPE);

                if ($fault !== null) {
                    $faults[] = $fault;
                }
            }
        }

        return $faults;
    }

    /**
     * The first day more is applied than there is, or less than nothing.
     *
     * @param  array{label: string, at: FaultPlace, contact: int, date: string, amount: int, carried_in: bool, entry: int|null, void: string|null, bill: int|null}  $document
     * @param  array<string, int>  $days
     */
    private function tooMuch(array $document, array $days, bool $isBill): ?LedgerFault
    {
        ksort($days);
        $sum = 0;

        foreach ($days as $on => $amount) {
            $sum += $amount;
            $most = $document['void'] !== null && $on >= $document['void'] ? 0 : $document['amount'];

            if ($sum < 0 || $sum > $most) {
                return new LedgerFault($isBill ? self::APPLIED_OVER_BILL : self::APPLIED_OVER_SOURCE, sprintf(
                    $isBill ? '%s: on %s, %s is applied to it, but it is of %s.' : '%s: on %s, %s of it is used, but it is of %s.',
                    $document['label'], Dates::words((string) $on), self::money($sum), $most === 0 ? self::money(0).', being void' : self::money($most),
                ), $document['at']);
            }
        }

        // A void with nothing dated on or after it: what stood the day before stands still.
        return $document['void'] !== null && $sum !== 0
            ? new LedgerFault($isBill ? self::APPLIED_OVER_BILL : self::APPLIED_OVER_SOURCE, sprintf('%s: it is void, but %s is still %s.', $document['label'], self::money($sum), $isBill ? 'applied to it' : 'used'), $document['at'])
            : null;
    }

    /** @return list<LedgerFault> */
    private function draws(): array
    {
        $faults = [];
        $sums = [];

        foreach (DB::table('vendor_credit_draws')->orderBy('id')->get() as $draw) {
            $refund = $this->documents[VendorCreditRefund::DOCUMENT_TYPE][(int) $draw->refund_id] ?? null;
            $type = self::SOURCES[$draw->from_type] ?? null;
            $source = $type === null ? null : $this->documents[$type][(int) $draw->from_id] ?? null;
            $sums[(int) $draw->refund_id] = ($sums[(int) $draw->refund_id] ?? 0) + (int) $draw->amount_minor;

            if ($refund === null || $source === null || $refund['contact'] !== $source['contact'] || (int) $draw->amount_minor <= 0) {
                $faults[] = new LedgerFault(self::DRAWS_DIFFER, sprintf('%s: a draw of %s is not from a credit or a payment of its own vendor.', $refund['label'] ?? "Credit refund {$draw->refund_id}", self::money((int) $draw->amount_minor)), $refund['at'] ?? new FaultPlace(VendorCreditRefund::DOCUMENT_TYPE));
            } elseif ($refund['date'] < $source['date']) {
                $faults[] = new LedgerFault(self::DRAWS_DIFFER, sprintf('%s: it is dated %s, but it draws from %s, dated %s.', $refund['label'], Dates::words($refund['date']), $source['label'], Dates::words($source['date'])), $refund['at']);
            }
        }

        foreach ($this->documents[VendorCreditRefund::DOCUMENT_TYPE] as $id => $refund) {
            if (($sums[$id] ?? 0) !== $refund['amount']) {
                $faults[] = new LedgerFault(self::DRAWS_DIFFER, sprintf('%s: it is of %s, but it draws %s from credits.', $refund['label'], self::money($refund['amount']), self::money($sums[$id] ?? 0)), $refund['at']);
            }
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private function credits(): array
    {
        $faults = [];
        $sums = [];

        foreach ($this->documents[VendorCredit::DOCUMENT_TYPE] as $credit) {
            $bill = $credit['bill'] === null ? null : $this->documents[VendorBill::DOCUMENT_TYPE][$credit['bill']] ?? null;

            if ($bill === null) {
                continue;
            }

            if ($bill['contact'] !== $credit['contact']) {
                $faults[] = new LedgerFault(self::CREDITS_OVER_BILL, sprintf('%s: it is for %s, a bill of %s, but it is of %s.', $credit['label'], $bill['label'], $this->name($bill['contact']), $this->name($credit['contact'])), $credit['at']);
            }

            if ($credit['void'] === null) {
                $sums[$credit['bill']] = ($sums[$credit['bill']] ?? 0) + $credit['amount'];
            }
        }

        foreach ($sums as $id => $sum) {
            $bill = $this->documents[VendorBill::DOCUMENT_TYPE][$id];

            if ($sum > $bill['amount']) {
                $faults[] = new LedgerFault(self::CREDITS_OVER_BILL, sprintf('%s: it is of %s, but the credits for it come to %s.', $bill['label'], self::money($bill['amount']), self::money($sum)), $bill['at']);
            }
        }

        return $faults;
    }

    /**
     * Payables by vendor beside the documents: since the start date, a fault; before it, a note.
     *
     * @param  array<int, int>  $before
     * @param  array<int, int>  $since
     * @return list<LedgerFault>
     */
    private function byVendor(array $before, array $since, ?string $start): array
    {
        [$carriedIn, $recorded] = [[], []];

        foreach ($this->documents as $type => $documents) {
            foreach ($documents as $document) {
                $moved = self::DOCUMENTS[$type]['moves'] * $document['amount'];

                if ($document['carried_in']) {
                    $carriedIn[$document['contact']] = ($carriedIn[$document['contact']] ?? 0) + $moved;
                } elseif ($document['void'] === null) {
                    $recorded[$document['contact']] = ($recorded[$document['contact']] ?? 0) + $moved;
                }
            }
        }

        $faults = [];
        $from = $start === null ? 'with no payables start date' : 'from the payables start date, '.Dates::words($start);

        foreach (self::contacts($since, $recorded) as $contact) {
            [$ledger, $documents] = [-($since[$contact] ?? 0), -($recorded[$contact] ?? 0)];

            if ($ledger !== $documents) {
                $faults[] = new LedgerFault(self::PAYABLES_DIFFER, sprintf('%s: %s, payables moved by %s, but the bills, payments and credits come to %s.', $this->name($contact), $from, self::money($ledger), self::money($documents)), new FaultPlace('contact', $contact === 0 ? null : $contact, $this->names[$contact] ?? null));
            }
        }

        if ($start !== null) {
            foreach (self::contacts($before, $carriedIn) as $contact) {
                [$ledger, $entered] = [-($before[$contact] ?? 0), -($carriedIn[$contact] ?? 0)];

                if ($ledger !== $entered) {
                    $this->notes[] = sprintf('%s: from before the payables start date, %s, payables hold %s, but what was carried in comes to %s.', $this->name($contact), Dates::words($start), self::money($ledger), self::money($entered));
                }
            }
        }

        return $faults;
    }

    /**
     * @param  array<int, int>  $one
     * @param  array<int, int>  $other
     * @return list<int> the contacts either names, in id order
     */
    private static function contacts(array $one, array $other): array
    {
        $ids = array_keys($one + $other);
        sort($ids);

        return $ids;
    }

    private function name(int $contact): string
    {
        return $this->names[$contact] ?? ($contact === 0 ? 'No vendor' : "Contact {$contact}");
    }

    private static function money(int $minor): string
    {
        return Money::ofMinor($minor)->format();
    }
}
