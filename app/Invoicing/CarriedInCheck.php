<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * The moving-in check (the invoicing plan's section J): on the day before the
 * invoicing start date, for every customer, the carried-in invoices less the
 * carried-in credits equal what the receivables account holds for that
 * customer in the ledger. Until they do, the invoices' open balances and the
 * customer's credit would not match receivables from the first day, so the
 * moving-in screen shows the difference for each customer until it is zero.
 *
 * Each row: the customer, its carried-in invoices (their amounts as entered:
 * nothing can be applied to them before the start date), its carried-in
 * credits, the net of the two, receivables by contact on the day before the
 * start date (every line on the receivables account dated on or before it
 * that names the contact), and the difference, receivables less the net:
 * zero when they agree; above zero when receivables hold more than was
 * carried in (an invoice not entered yet), below zero when less. Every
 * customer has a row, in id order, and so does any other contact with a
 * carried-in item or receivables on that day. Sums are whole cents read as
 * integers (MySQL and MariaDB give a sum as a decimal string of digits).
 */
final class CarriedInCheck
{
    public function __construct(private readonly InvoicingSettings $settings) {}

    /** The day the check is made on: the day before the invoicing start date, or null while none is set. */
    public function on(): ?string
    {
        $start = $this->settings->startDate();

        return $start === null ? null : Dates::addDays($start, -1);
    }

    /**
     * The check, customer by customer, keyed by contact id in id order; empty
     * while no start date is set.
     *
     * @return array<int, array{contact_id: int, name: string, carried_in_invoices: int, carried_in_credits: int, net: int, receivables: int, difference: int}>
     */
    public function byCustomer(): array
    {
        $on = $this->on();

        if ($on === null) {
            return [];
        }

        $invoices = self::sums(Invoice::query()->where('kind', Invoice::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        $credits = self::sums(CreditNote::query()->where('kind', CreditNote::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        $receivablesId = LedgerAccount::query()->where('role', 'receivables')->value('id');
        $receivables = $receivablesId === null ? [] : self::sums(DB::table('ledger_lines')
            ->where('account_id', $receivablesId)
            ->whereNotNull('contact_id')
            ->where('entry_date', '<=', $on)
            ->groupBy('contact_id')
            ->selectRaw('contact_id, sum(amount_minor) as total')
            ->get());

        $ids = array_keys($invoices + $credits + $receivables);
        $contacts = Contact::query()->where('is_customer', true)->orWhereIn('id', $ids)->orderBy('id')->get(['id', 'name']);
        $rows = [];

        foreach ($contacts as $contact) {
            $net = ($invoices[$contact->id] ?? 0) - ($credits[$contact->id] ?? 0);
            $held = $receivables[$contact->id] ?? 0;
            $rows[$contact->id] = [
                'contact_id' => $contact->id,
                'name' => $contact->name,
                'carried_in_invoices' => $invoices[$contact->id] ?? 0,
                'carried_in_credits' => $credits[$contact->id] ?? 0,
                'net' => $net,
                'receivables' => $held,
                'difference' => $held - $net,
            ];
        }

        return $rows;
    }

    /** Whether every customer matches: a start date is set and every difference is zero. */
    public function matches(): bool
    {
        if ($this->on() === null) {
            return false;
        }

        foreach ($this->byCustomer() as $row) {
            if ($row['difference'] !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  iterable<object>  $rows  each with contact_id and total
     * @return array<int, int> contact id => total
     */
    private static function sums(iterable $rows): array
    {
        $sums = [];

        foreach ($rows as $row) {
            $sums[(int) $row->contact_id] = self::integer($row->total);
        }

        return $sums;
    }

    /** A sum as an integer: SQLite gives an integer, MySQL and MariaDB a decimal string of digits. */
    private static function integer(mixed $sum): int
    {
        $text = (string) $sum;

        if (preg_match('/\A(-?\d+)(?:\.0+)?\z/', $text, $digits) !== 1) {
            throw new \UnexpectedValueException("A sum of whole cents was read as \"{$text}\".");
        }

        return (int) $digits[1];
    }
}
