<?php

namespace App\Banking;

use App\Models\Contact;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;

/**
 * One deposit, read for its page (the bank import plan's order step 13): the
 * payments it holds, its other lines, its void, and which of its payments the
 * bank returned. It writes nothing and takes no lock.
 */
final class DepositReading
{
    /**
     * A payment the bank returned stays among the payments: the deposit was
     * made with it, and stands. "returned" gives the return, by payment.
     *
     * @return array{deposit: Deposit, payments: list<array{line: DepositLine, customer: string}>, lines: list<DepositLine>, void: DocumentVoid|null, returned: array<int, Deposit>}
     */
    public function read(Deposit $deposit): array
    {
        $lines = $deposit->lines()->with(['payment', 'account'])->get();
        $payments = $lines->whereNotNull('customer_payment_id');
        $names = Contact::query()->whereIn('id', $payments->map(static fn (DepositLine $line): ?int => $line->payment?->contact_id)->filter()->unique()->values()->all())->pluck('name', 'id');

        return [
            'deposit' => $deposit,
            'payments' => $payments->map(static fn (DepositLine $line): array => ['line' => $line, 'customer' => (string) ($names[$line->payment?->contact_id] ?? '')])->values()->all(),
            'lines' => $lines->whereNull('customer_payment_id')->values()->all(),
            'void' => DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->where('document_id', $deposit->id)->first(),
            'returned' => Deposit::query()->where('kind', Deposit::KIND_RETURN)->whereIn('returned_payment_id', $payments->pluck('customer_payment_id')->all())->orderBy('id')->get()->keyBy('returned_payment_id')->all(),
        ];
    }
}
