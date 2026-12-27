<?php

namespace App\Http\Bills;

use App\Bills\BillPayments;
use App\Bills\BillSettlements;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\Contact;
use Illuminate\Http\Request;

/**
 * The form that uses what a vendor holds on open bills, as typed
 * (mockups/books-0.11, BM300). The amounts are filled the oldest due first, up
 * to the credit held, again for another vendor or date while none was typed
 * over; never over what a person typed. Which credit each comes from is the
 * service's to say (App\Bills\CreditUses::proposeUses()): the oldest first.
 */
final class UseForm
{
    /**
     * @param  array<int, string>  $rows  bill id => the amount typed for it
     * @param  array<int, string>  $filled  the rows the server filled last
     */
    private function __construct(
        public readonly string $vendor,
        public readonly string $date,
        public readonly array $rows,
        public readonly array $filled,
        public readonly string $shownVendor,
        public readonly string $shownDate,
        public readonly string $key,
    ) {}

    public static function blank(string $date, string $vendor = ''): self
    {
        return new self($vendor, $date, [], [], '', '', RequestKeys::make());
    }

    public static function fromRequest(Request $request, string $today): self
    {
        $date = Sent::text($request, 'date');

        return new self(Sent::text($request, 'vendor'), $date === '' ? $today : $date, Sent::byId($request, 'apply'), Sent::byId($request, 'filled'), Sent::text($request, 'shown_vendor'), Sent::text($request, 'shown_date'), Sent::key($request));
    }

    public function filled(BillPayments $payments, BillSettlements $settlements): self
    {
        $another = $this->vendor !== $this->shownVendor;
        $contact = $this->contact();
        [$rows, $filled] = $another ? [[], []] : [$this->rows, $this->filled];

        if ($contact !== null && Dates::isDate($this->date) && ($another || ($this->date !== $this->shownDate && array_filter($rows) == array_filter($filled)))) {
            $rows = [];

            foreach ($payments->proposeFill($contact->id, $this->date, array_sum(array_column($settlements->held($contact->id, $this->date), 'left')))['rows'] as $row) {
                $rows[$row['bill']->id] = $row['amount_minor'] === 0 ? '' : Settling::typed($row['amount_minor']);
            }

            $filled = $rows;
        }

        return new self($this->vendor, $this->date, $rows, $filled, $this->vendor, Dates::isDate($this->date) ? $this->date : $this->shownDate, $this->key);
    }

    public function contact(): ?Contact
    {
        $id = Sent::id($this->vendor);

        return $id === null ? null : Contact::query()->find($id);
    }

    /** What the rows come to, those that can't be read left out. */
    public function applied(): int
    {
        return array_sum(array_map(static fn (string $typed): int => (int) Settling::amount($typed, new Problems, '', ''), $this->rows));
    }

    /** @return array<int, int> bill id => cents, of the bills given an amount; one that can't be read is a problem on its box */
    public function amounts(Problems $problems): array
    {
        $amounts = [];

        foreach ($this->rows as $id => $typed) {
            $amount = Settling::amount($typed, $problems, "a-{$id}", "the amount for Bill {$id}");

            if ($amount !== null && $amount !== 0) {
                $amounts[$id] = $amount;
            }
        }

        return $amounts;
    }
}
