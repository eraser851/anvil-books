<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use App\Ledger\Dates;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\WriteOff;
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
 *    less its refunds not void by then (conventions, customer_credit).
 *
 * "Over the open balance" and "credit below zero" are measured on the date
 * of the change and on every later date on which anything is already
 * recorded (December 19, 2026), so lowestOpenBalanceFrom() and
 * lowestCreditFrom() look at that date and every later date on which the
 * figure can move. Both are step functions that move only on such dates, so
 * the lowest of them is the lowest on any later day.
 *
 * The writers (apply(), the releases) join the caller's transaction. The
 * caller holds the locks that make the reads it based them on still true
 * (the invoice's row, and the ledger's writer lock its posting takes).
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

        foreach ($this->sources($contactId) as [$fromType, $id, $sourceDate, $amount, $voidDate]) {
            if ($sourceDate <= $date && ($voidDate === null || $voidDate > $date)) {
                $credit += $amount - $this->appliedFrom($fromType, $id, $date);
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
        $dates = [$date];

        foreach ($this->sources($contactId) as [$fromType, $id, $sourceDate, , $voidDate]) {
            $dates[] = $sourceDate;

            if ($voidDate !== null) {
                $dates[] = $voidDate;
            }

            foreach ($this->applicationsFrom($fromType, $id) as $application) {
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

        return min(array_map(fn (string $on): int => $this->creditOn($contactId, $on) + ($change === null ? 0 : $change($on)), self::onOrAfter($dates, $date)));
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
     * A customer's sources of credit: [from_type, id, date, amount, void date or null].
     *
     * @return list<array{0: string, 1: int, 2: string, 3: int, 4: string|null}>
     */
    private function sources(int $contactId): array
    {
        $sources = [];

        foreach (CustomerPayment::query()->where('contact_id', $contactId)->orderBy('id')->get() as $payment) {
            $sources[] = [InvoiceApplication::FROM_PAYMENT, $payment->id, Dates::plain((string) $payment->payment_date), $payment->amount_minor, $this->voidDate('customer_payment', $payment->id)];
        }

        foreach (CreditNote::query()->where('contact_id', $contactId)->orderBy('id')->get() as $note) {
            $sources[] = [InvoiceApplication::FROM_CREDIT_NOTE, $note->id, Dates::plain((string) $note->credit_date), $note->total_minor, $this->voidDate('credit_note', $note->id)];
        }

        return $sources;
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
