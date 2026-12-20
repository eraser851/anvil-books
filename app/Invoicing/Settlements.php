<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\RefundDraw;
use App\Models\WriteOff;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The settlement records (the invoicing plan's section I): the applications
 * table read and written. Every application is a dated, insert-only row: an
 * invoice, what paid it (a payment, a credit note of either kind, a
 * write-off), the amount (plus to apply, minus to release) and the date. A
 * release names the application it turns around, carries its invoice and its
 * source, and is dated the day of the void or undo that released it.
 *
 * Read from them, on any date:
 *  - an invoice's open balance: its total less every application dated on or
 *    before the date, and zero from its void's date;
 *  - a customer's credit: over its payments, credit notes and carried-in
 *    credits not void by then, each one's amount less what it has applied,
 *    less its refunds not void by then (conventions, customer_credit);
 *  - what is left of each of those credits: its amount less what it has
 *    applied and less what refunds not void by then drew from it
 *    (refund_draws), from its own date until its void's date.
 *
 * openBalances() and creditsOn() give the first two for many invoices or
 * customers at once, by the same rules, in a few grouped queries, for the
 * reading side (Receivables, Statements, CustomerPage).
 *
 * Credit is drawn oldest first (approved December 19, 2026): by the credit's
 * date, then the one recorded first: the earlier recorded_at (a payment) or
 * issued_at (a credit note of either kind), then a credit note before a
 * payment, then the lower id. planDraws() works out which credit an amount is
 * drawn from, each credit giving at most the least it has left on the date
 * and on every later date, so no credit is spent twice on any day.
 *
 * "Over the open balance" and "credit below zero" are measured on the date
 * of the change and on every later date on which anything is already
 * recorded (December 19, 2026), so lowestOpenBalanceFrom() and
 * lowestCreditFrom() look at that date and every later date on which the
 * figure can move. Both are step functions that move only on such dates, so
 * the lowest of them is the lowest on any later day.
 *
 * The writers (apply(), the releases) join the caller's transaction. The
 * caller holds the locks that make the reads it based them on still true, in
 * the order every invoicing writer keeps: the customer's contact row (every
 * writer that lowers a customer's credit holds it), the invoices in id order,
 * the document's own row, a document sequence, the ledger's writer lock.
 */
final class Settlements
{
    /** An invoice's open balance on a date. */
    public function openBalance(Invoice $invoice, string $date): int
    {
        $void = $this->voidOf('invoice', $invoice->id);

        if ($void !== null && Dates::plain((string) $void->void_date) <= $date) {
            return 0;
        }

        return $invoice->total_minor - $this->appliedTo($invoice->id, $date);
    }

    /**
     * Many invoices' open balances on a date, by invoice id, by the same rule
     * as openBalance() and in a fixed number of queries whatever their number
     * (the reading side: aging, statements, a customer's page).
     *
     * @param  iterable<Invoice>  $invoices
     * @return array<int, int>
     */
    public function openBalances(iterable $invoices, string $date): array
    {
        Dates::require($date);
        $totals = [];

        foreach ($invoices as $invoice) {
            $totals[$invoice->id] = $invoice->total_minor;
        }

        $applied = [];
        $void = [];

        foreach (array_chunk(array_keys($totals), 500) as $ids) {
            $sums = InvoiceApplication::query()->toBase()->whereIn('invoice_id', $ids)->where('applied_date', '<=', $date)
                ->groupBy('invoice_id')->select('invoice_id', DB::raw('SUM(amount_minor) AS total'))->get();

            foreach ($sums as $row) {
                $applied[(int) $row->invoice_id] = Money::ofMinor((string) $row->total)->minor();
            }

            foreach (DocumentVoid::query()->where('document_type', 'invoice')->whereIn('document_id', $ids)->where('void_date', '<=', $date)->pluck('document_id') as $id) {
                $void[(int) $id] = true;
            }
        }

        $open = [];

        foreach ($totals as $id => $total) {
            $open[$id] = isset($void[$id]) ? 0 : $total - ($applied[$id] ?? 0);
        }

        return $open;
    }

    /**
     * Customers' credit on a date, by contact id (only those with credit other
     * than zero), by the same rule as creditOn() and in a fixed number of
     * queries: every customer's, or only the ids given.
     *
     * @param  list<int>|null  $contactIds
     * @return array<int, int>
     */
    public function creditsOn(string $date, ?array $contactIds = null): array
    {
        Dates::require($date);
        $only = static fn (Builder $query): Builder => $contactIds === null ? $query : $query->whereIn('contact_id', $contactIds === [] ? [0] : $contactIds);
        $voids = [];

        foreach (DocumentVoid::query()->whereIn('document_type', ['customer_payment', 'credit_note', 'customer_refund'])->where('void_date', '<=', $date)->get(['document_type', 'document_id']) as $void) {
            $voids[$void->document_type][$void->document_id] = true;
        }

        $applied = [];
        $sums = InvoiceApplication::query()->toBase()->whereIn('from_type', [InvoiceApplication::FROM_PAYMENT, InvoiceApplication::FROM_CREDIT_NOTE])->where('applied_date', '<=', $date)
            ->groupBy('from_type', 'from_id')->select('from_type', 'from_id', DB::raw('SUM(amount_minor) AS total'))->get();

        foreach ($sums as $row) {
            $applied[$row->from_type][(int) $row->from_id] = Money::ofMinor((string) $row->total)->minor();
        }

        $credit = [];
        $sources = [
            [InvoiceApplication::FROM_PAYMENT, 'customer_payment', $only(DB::table('customer_payments'))->where('payment_date', '<=', $date)->get(['id', 'contact_id', 'amount_minor AS amount'])],
            [InvoiceApplication::FROM_CREDIT_NOTE, 'credit_note', $only(DB::table('credit_notes'))->where('credit_date', '<=', $date)->get(['id', 'contact_id', 'total_minor AS amount'])],
        ];

        foreach ($sources as [$fromType, $voidType, $rows]) {
            foreach ($rows as $row) {
                if (! isset($voids[$voidType][(int) $row->id])) {
                    $contact = (int) $row->contact_id;
                    $credit[$contact] = ($credit[$contact] ?? 0) + Money::ofMinor((string) $row->amount)->minor() - ($applied[$fromType][(int) $row->id] ?? 0);
                }
            }
        }

        foreach ($only(DB::table('customer_refunds'))->where('refund_date', '<=', $date)->get(['id', 'contact_id', 'amount_minor']) as $refund) {
            if (! isset($voids['customer_refund'][(int) $refund->id])) {
                $contact = (int) $refund->contact_id;
                $credit[$contact] = ($credit[$contact] ?? 0) - Money::ofMinor((string) $refund->amount_minor)->minor();
            }
        }

        ksort($credit);

        return array_filter($credit, static fn (int $amount): bool => $amount !== 0);
    }

    /** The lowest open balance an invoice has on a date or any later date. */
    public function lowestOpenBalanceFrom(Invoice $invoice, string $date): int
    {
        $dates = [$date];

        foreach ($this->applicationsTo($invoice->id) as $application) {
            $dates[] = Dates::plain((string) $application->applied_date);
        }

        $void = $this->voidOf('invoice', $invoice->id);

        if ($void !== null) {
            $dates[] = Dates::plain((string) $void->void_date);
        }

        return min(array_map(fn (string $on): int => $this->openBalance($invoice, $on), self::onOrAfter($dates, $date)));
    }

    /** What is applied to an invoice on a date, releases taken off. */
    public function appliedTo(int $invoiceId, string $date): int
    {
        $applied = 0;

        foreach ($this->applicationsTo($invoiceId) as $application) {
            if (Dates::plain((string) $application->applied_date) <= $date) {
                $applied += $application->amount_minor;
            }
        }

        return $applied;
    }

    /** What a payment or credit note has applied on a date, releases taken off. */
    public function appliedFrom(string $fromType, int $fromId, string $date): int
    {
        $applied = 0;

        foreach ($this->applicationsFrom($fromType, $fromId) as $application) {
            if (Dates::plain((string) $application->applied_date) <= $date) {
                $applied += $application->amount_minor;
            }
        }

        return $applied;
    }

    /**
     * A customer's credit on a date: over its payments, credit notes and
     * carried-in credits dated on or before it and not void by then, each
     * one's amount less what it has applied by then, less its refunds dated on
     * or before it and not void by then.
     */
    public function creditOn(int $contactId, string $date): int
    {
        $credit = 0;

        foreach ($this->creditSources($contactId) as $source) {
            if ($source['date'] <= $date && ($source['void'] === null || $source['void'] > $date)) {
                $credit += $source['amount'] - $this->appliedFrom($source['type'], $source['id'], $date);
            }
        }

        foreach (CustomerRefund::query()->where('contact_id', $contactId)->orderBy('id')->get() as $refund) {
            $voidDate = $this->voidDate('customer_refund', $refund->id);

            if (Dates::plain((string) $refund->refund_date) <= $date && ($voidDate === null || $voidDate > $date)) {
                $credit -= $refund->amount_minor;
            }
        }

        return $credit;
    }

    /**
     * The lowest credit a customer has on a date or any later date, with an
     * optional change: $change(on) is added to the credit on each date.
     *
     * @param  (\Closure(string): int)|null  $change
     */
    public function lowestCreditFrom(int $contactId, string $date, ?\Closure $change = null): int
    {
        return min(array_map(fn (string $on): int => $this->creditOn($contactId, $on) + ($change === null ? 0 : $change($on)), self::onOrAfter([$date, ...$this->creditDates($contactId)], $date)));
    }

    /**
     * A customer's credits, oldest first: its payments and its credit notes of
     * either kind (a carried-in credit is one), void or not.
     *
     * @return list<array{type: string, id: int, date: string, amount: int, void: string|null, recorded: string}>
     */
    public function creditSources(int $contactId): array
    {
        $sources = [];

        foreach (CustomerPayment::query()->where('contact_id', $contactId)->orderBy('id')->get() as $payment) {
            $sources[] = ['type' => InvoiceApplication::FROM_PAYMENT, 'id' => $payment->id, 'date' => Dates::plain((string) $payment->payment_date), 'amount' => $payment->amount_minor,
                'void' => $this->voidDate('customer_payment', $payment->id), 'recorded' => $payment->recorded_at->format('Y-m-d H:i:s'), 'rank' => 1];
        }

        foreach (CreditNote::query()->where('contact_id', $contactId)->orderBy('id')->get() as $note) {
            $sources[] = ['type' => InvoiceApplication::FROM_CREDIT_NOTE, 'id' => $note->id, 'date' => Dates::plain((string) $note->credit_date), 'amount' => $note->total_minor,
                'void' => $this->voidDate('credit_note', $note->id), 'recorded' => $note->issued_at->format('Y-m-d H:i:s'), 'rank' => 0];
        }

        usort($sources, static fn (array $a, array $b): int => [$a['date'], $a['recorded'], $a['rank'], $a['id']] <=> [$b['date'], $b['recorded'], $b['rank'], $b['id']]);

        return array_map(static fn (array $source): array => array_diff_key($source, ['rank' => true]), $sources);
    }

    /** What refunds not void by a date, dated on or before it, drew from a payment or credit note. */
    public function drawnFrom(string $fromType, int $fromId, string $date): int
    {
        $drawn = 0;

        foreach (RefundDraw::query()->where('from_type', $fromType)->where('from_id', $fromId)->orderBy('id')->get() as $draw) {
            $refund = CustomerRefund::query()->findOrFail($draw->refund_id);
            $voidDate = $this->voidDate('customer_refund', $refund->id);

            if (Dates::plain((string) $refund->refund_date) <= $date && ($voidDate === null || $voidDate > $date)) {
                $drawn += $draw->amount_minor;
            }
        }

        return $drawn;
    }

    /**
     * What is left of one credit on a date: nothing before its date or from
     * its void's date; otherwise its amount less what it has applied and less
     * what refunds drew from it.
     *
     * @param  array{type: string, id: int, date: string, amount: int, void: string|null}  $source
     */
    public function leftOn(array $source, string $date): int
    {
        if ($source['date'] > $date || ($source['void'] !== null && $source['void'] <= $date)) {
            return 0;
        }

        return $source['amount'] - $this->appliedFrom($source['type'], $source['id'], $date) - $this->drawnFrom($source['type'], $source['id'], $date);
    }

    /**
     * Which of a customer's credits each amount is drawn from, oldest first, on
     * a date: each credit gives at most the least it has left on that date and
     * on every later date, less what the amounts before took from it.
     *
     * @param  list<array{0: int|string, 1: int}>  $amounts  [what it is for, amount above zero], in order
     * @return array{0: list<array{for: int|string, type: string, id: int, amount: int}>, 1: int} the draws, and what no credit covered
     */
    public function planDraws(int $contactId, string $date, array $amounts): array
    {
        $dates = self::onOrAfter([$date, ...$this->creditDates($contactId)], $date);
        $pool = [];

        foreach ($this->creditSources($contactId) as $source) {
            $left = min(array_map(fn (string $on): int => $this->leftOn($source, $on), $dates));

            if ($left > 0) {
                $pool[] = $source + ['left' => $left];
            }
        }

        $draws = [];
        $uncovered = 0;

        foreach ($amounts as [$for, $amount]) {
            foreach ($pool as $index => $source) {
                $take = min($source['left'], $amount);

                if ($take > 0) {
                    $draws[] = ['for' => $for, 'type' => $source['type'], 'id' => $source['id'], 'amount' => $take];
                    $pool[$index]['left'] -= $take;
                    $amount -= $take;
                }
            }

            $uncovered += $amount;
        }

        return [$draws, $uncovered];
    }

    /**
     * How much of a customer's credit can be used on a date, in a sentence for
     * the owner: "Westbrook Community Choir's credit on March 25, 2027 is
     * $300.00." When some of the credit held that day is already taken by
     * something dated later (credit applied, a refund, a void), the sentence
     * says how much is left to use; with no credit at all it says so.
     *
     * @param  int  $onDate  the credit held on the date (creditOn)
     * @param  int  $usable  what can be drawn on the date and every later date
     * @param  string  $used  "applied" or "refunded"
     */
    public static function creditWords(string $name, string $date, int $onDate, int $usable, string $used): string
    {
        $words = Dates::words($date);
        $usable = max(0, $usable);

        if ($onDate <= 0 && $usable === 0) {
            return "{$name} has no credit on {$words}.";
        }

        if ($usable < $onDate) {
            return sprintf(
                '%s\'s credit on %s is %s, and %s can be %s on that date: %s taken by something dated later (credit applied, a refund or a void).',
                $name,
                $words,
                Money::ofMinor($onDate)->format(),
                $usable === 0 ? 'none of it' : 'only '.Money::ofMinor($usable)->format(),
                $used,
                $usable === 0 ? 'it is' : 'the rest is',
            );
        }

        return sprintf('%s\'s credit on %s is %s.', $name, $words, Money::ofMinor($usable)->format());
    }

    /** The void of a document, if it has one. */
    public function voidOf(string $documentType, int $documentId): ?DocumentVoid
    {
        return DocumentVoid::query()->where('document_type', $documentType)->where('document_id', $documentId)->first();
    }

    /** The write-off of an invoice that stands (one not undone by a void), if any. */
    public function standingWriteOff(int $invoiceId): ?WriteOff
    {
        foreach (WriteOff::query()->where('invoice_id', $invoiceId)->orderBy('id')->get() as $writeOff) {
            if ($this->voidOf('write_off', $writeOff->id) === null) {
                return $writeOff;
            }
        }

        return null;
    }

    /**
     * The credit notes on an invoice that are not void.
     *
     * @return list<CreditNote>
     */
    public function creditNotesOn(int $invoiceId): array
    {
        return array_values(CreditNote::query()->where('invoice_id', $invoiceId)->where('kind', CreditNote::KIND_CREDIT_NOTE)->orderBy('id')->get()
            ->filter(fn (CreditNote $note): bool => $this->voidOf('credit_note', $note->id) === null)
            ->all());
    }

    /**
     * Apply an amount from a payment or credit note to an invoice, on a date.
     * The caller has checked it fits.
     */
    public function apply(int $invoiceId, string $fromType, int $fromId, int $amount, string $date, ?string $requestKey): InvoiceApplication
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('An application is above zero; a release is written by release().');
        }

        return InvoiceApplication::query()->create([
            'invoice_id' => $invoiceId,
            'from_type' => $fromType,
            'from_id' => $fromId,
            'amount_minor' => $amount,
            'applied_date' => Dates::require($date),
            'reason' => null,
            'releases_application_id' => null,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);
    }

    /**
     * Release every application to an invoice that is not released yet, in id
     * order: an invoice voided. What paid it becomes the customer's credit
     * again, on the void's date.
     *
     * @return list<InvoiceApplication> the releases written
     */
    public function releaseAllTo(int $invoiceId, string $date, string $reason, ?string $requestKey): array
    {
        return $this->releaseEach($this->unreleased($this->applicationsTo($invoiceId)), $date, $reason, $requestKey);
    }

    /**
     * Release every application from a payment, credit note or write-off that
     * is not released yet, in id order: the document voided or undone. What it
     * paid is owed again, on the void's date.
     *
     * @return list<InvoiceApplication> the releases written
     */
    public function releaseAllFrom(string $fromType, int $fromId, string $date, string $reason, ?string $requestKey): array
    {
        return $this->releaseEach($this->unreleased($this->applicationsFrom($fromType, $fromId)), $date, $reason, $requestKey);
    }

    /**
     * The latest date of any application to an invoice (releases included),
     * or null when there is none.
     */
    public function lastApplicationTo(int $invoiceId): ?string
    {
        return self::latest($this->applicationsTo($invoiceId));
    }

    /** The latest date of any application from a payment or credit note (releases included), or null. */
    public function lastApplicationFrom(string $fromType, int $fromId): ?string
    {
        return self::latest($this->applicationsFrom($fromType, $fromId));
    }

    /** @return list<InvoiceApplication> */
    public function applicationsTo(int $invoiceId): array
    {
        return array_values(InvoiceApplication::query()->where('invoice_id', $invoiceId)->orderBy('id')->get()->all());
    }

    /** @return list<InvoiceApplication> */
    public function applicationsFrom(string $fromType, int $fromId): array
    {
        return array_values(InvoiceApplication::query()->where('from_type', $fromType)->where('from_id', $fromId)->orderBy('id')->get()->all());
    }

    /**
     * @param  list<InvoiceApplication>  $applications
     * @return list<InvoiceApplication>
     */
    private function releaseEach(array $applications, string $date, string $reason, ?string $requestKey): array
    {
        $releases = [];

        foreach ($applications as $application) {
            $releases[] = InvoiceApplication::query()->create([
                'invoice_id' => $application->invoice_id,
                'from_type' => $application->from_type,
                'from_id' => $application->from_id,
                'amount_minor' => -$application->amount_minor,
                'applied_date' => Dates::require($date),
                'reason' => $reason,
                'releases_application_id' => $application->id,
                'request_key' => $requestKey,
                'recorded_at' => Clock::utc(),
                'recorded_by' => auth()->id(),
            ]);
        }

        return $releases;
    }

    /**
     * The applications (not releases) that no release names yet.
     *
     * @param  list<InvoiceApplication>  $applications
     * @return list<InvoiceApplication>
     */
    private function unreleased(array $applications): array
    {
        $ids = array_map(static fn (InvoiceApplication $application): int => $application->id, $applications);
        $released = $ids === [] ? [] : InvoiceApplication::query()->whereIn('releases_application_id', $ids)->pluck('releases_application_id')->map(static fn (mixed $id): int => (int) $id)->all();

        return array_values(array_filter($applications, static fn (InvoiceApplication $application): bool => $application->amount_minor > 0
            && $application->releases_application_id === null
            && ! in_array($application->id, $released, true)));
    }

    /**
     * Every date on which a customer's credit, or what is left of one of its
     * credits, can move: each credit's date and void date, each application
     * from it (releases included), each refund's date and void date.
     *
     * @return list<string>
     */
    private function creditDates(int $contactId): array
    {
        $dates = [];

        foreach ($this->creditSources($contactId) as $source) {
            $dates[] = $source['date'];

            if ($source['void'] !== null) {
                $dates[] = $source['void'];
            }

            foreach ($this->applicationsFrom($source['type'], $source['id']) as $application) {
                $dates[] = Dates::plain((string) $application->applied_date);
            }
        }

        foreach (CustomerRefund::query()->where('contact_id', $contactId)->get() as $refund) {
            $dates[] = Dates::plain((string) $refund->refund_date);
            $voidDate = $this->voidDate('customer_refund', $refund->id);

            if ($voidDate !== null) {
                $dates[] = $voidDate;
            }
        }

        return $dates;
    }

    private function voidDate(string $documentType, int $documentId): ?string
    {
        $void = $this->voidOf($documentType, $documentId);

        return $void === null ? null : Dates::plain((string) $void->void_date);
    }

    /** @param list<InvoiceApplication> $applications */
    private static function latest(array $applications): ?string
    {
        $dates = array_map(static fn (InvoiceApplication $application): string => Dates::plain((string) $application->applied_date), $applications);

        return $dates === [] ? null : max($dates);
    }

    /**
     * @param  list<string>  $dates
     * @return non-empty-list<string> the date and every later one, once each
     */
    private static function onOrAfter(array $dates, string $from): array
    {
        $later = array_values(array_unique(array_filter($dates, static fn (string $date): bool => $date >= $from)));
        sort($later);

        return $later === [] ? [$from] : $later;
    }
}
