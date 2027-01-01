<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Http\Books\Figures;

/** Money spent, vendors' bills and credits, and the receipts kept with them. */
final class ExpenseKinds
{
    /** What a receipt can be kept with: subject => [what it is called, its page]. */
    private const KEEPS_RECEIPTS = [
        Action::SUBJECT_EXPENSE => ['Expense', 'expenses.show'],
        Action::SUBJECT_TRANSFER => ['Transfer', 'expenses.transfers.show'],
        Action::SUBJECT_VENDOR_BILL => ['Bill', 'expenses.bills.show'],
        Action::SUBJECT_VENDOR_CREDIT => ['Vendor credit', 'expenses.bills.credits.show'],
    ];

    /** @return array<string, Kind> */
    public static function all(): array
    {
        return [
            Action::EXPENSE_RECORDED => self::spent('Expense', 'to', 'From'),
            Action::VENDOR_REFUND_RECORDED => self::spent('Refund', 'from', 'Into'),
            Action::SALES_TAX_PAYMENT_RECORDED => self::spent('Tax payment', 'to', 'From'),
            Action::EXPENSE_VOIDED => self::voided('Expense', 'expense', 'expenses.show'),
            Action::VENDOR_REFUND_VOIDED => self::voided('Refund', 'expense', 'expenses.show'),
            Action::SALES_TAX_PAYMENT_VOIDED => self::voided('Tax payment', 'expense', 'expenses.show'),

            Action::VENDOR_BILL_RECORDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => self::bill($r).Words::after(' from ', $r->is->contact('contact_id')).' recorded'.Words::after(', ', $r->is->money('total_minor')),
                static fn (Record $r): array => [
                    new Row('Bill', self::bill($r)),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row("Vendor's number", $r->is->text('number')),
                    new Row('Date', $r->is->date('bill_date')),
                    new Row('Due', $r->is->date('due_date')),
                    new Row('Total', $r->is->money('total_minor')),
                    new Row('For', $r->is->joined('lines', Words::onAccount(...))),
                    new Row('Copied from', self::numbered($r->is, 'copied_from_vendor_bill_id', 'Bill')),
                    new Row('Same number as', self::numbered($r->is, 'same_number_as', 'Bill')),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Bill', 'vendor_bill', 'expenses.bills.show'),
            ),

            Action::CARRIED_IN_BILL_ADDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => 'Carried-in '.lcfirst(self::bill($r)).Words::after(' from ', $r->is->contact('contact_id')).' added'.Words::after(', ', $r->is->money('total_minor')),
                static fn (Record $r): array => [
                    new Row('Bill', self::bill($r)),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row("Vendor's number", $r->is->text('number')),
                    new Row('Date', $r->is->date('bill_date')),
                    new Row('Due', $r->is->date('due_date')),
                    new Row('Still owed', $r->is->money('total_minor')),
                    new Row('Same number as', self::numbered($r->is, 'same_number_as', 'Bill')),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Bill', 'vendor_bill', 'expenses.bills.show'),
            ),

            Action::VENDOR_BILL_VOIDED => self::voided('Bill', 'vendor_bill', 'expenses.bills.show', credits: true),

            Action::VENDOR_CREDIT_RECORDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => Words::numbered('Vendor credit', $r->id()).Words::after(' of ', $r->is->money('total_minor')).Words::after(' from ', $r->is->contact('contact_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Vendor credit', Words::numbered('Vendor credit', $r->id())),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row("Vendor's number", $r->is->text('number')),
                    new Row('Date', $r->is->date('credit_date')),
                    new Row('For', $r->is->joined('lines', Words::onAccount(...))),
                    new Row('About', self::numbered($r->is, 'vendor_bill_id', 'Bill')),
                    new Row('Total', $r->is->money('total_minor')),
                    new Row('Taken off', $r->is->joined('applications', static fn (Values $of): string => Words::onBill($of))),
                    new Row('Kept as credit', $r->is->money('kept_as_credit_minor', zero: false)),
                    new Row('Copied from', self::numbered($r->is, 'copied_from_vendor_credit_id', 'Vendor credit')),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Vendor credit', 'vendor_credit', 'expenses.bills.credits.show'),
            ),

            Action::CARRIED_IN_VENDOR_CREDIT_ADDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => Words::numbered('Carried-in vendor credit', $r->id()).Words::after(' from ', $r->is->contact('contact_id')).' added'.Words::after(', ', $r->is->money('total_minor')),
                static fn (Record $r): array => [
                    new Row('Vendor credit', Words::numbered('Vendor credit', $r->id())),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row("Vendor's number", $r->is->text('number')),
                    new Row('Date', $r->is->date('credit_date')),
                    new Row('Amount', $r->is->money('total_minor')),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Vendor credit', 'vendor_credit', 'expenses.bills.credits.show'),
            ),

            Action::VENDOR_CREDIT_VOIDED => self::voided('Vendor credit', 'vendor_credit', 'expenses.bills.credits.show'),

            Action::BILL_PAYMENT_RECORDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => Words::numbered('Bill payment', $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(' to ', $r->is->contact('contact_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Bill payment', Words::numbered('Bill payment', $r->id())),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('payment_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('How', $r->is->how()),
                    new Row('From', $r->is->account('account_id')),
                    new Row('Paid', $r->is->joined('applications', static fn (Values $of): string => Words::onBill($of))),
                    new Row('Kept as credit', $r->is->money('kept_as_credit_minor', zero: false)),
                    new Row('Copied from', self::numbered($r->is, 'copied_from_bill_payment_id', 'Bill payment')),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Bill payment', 'bill_payment', 'expenses.bills.payments.show'),
            ),

            Action::BILL_PAYMENT_VOIDED => self::voided('Bill payment', 'bill_payment', 'expenses.bills.payments.show'),

            Action::VENDOR_CREDIT_USED => new Kind(
                Group::Expenses,
                static function (Record $r): string {
                    $uses = $r->is->each('applications');
                    $bills = array_values(array_unique(array_map(static fn (Values $of): string => Words::numbered('Bill', $of->whole('vendor_bill_id')), $uses)));
                    $amounts = array_map(static fn (Values $of): ?int => $of->whole('amount_minor'), $uses);
                    $sum = $amounts === [] || in_array(null, $amounts, true) ? '' : (new Values(['sum' => array_sum($amounts)], $r->names))->money('sum');

                    return 'Credit'.Words::after(' from ', $r->is->contact('contact_id')).' used'.($bills === [] ? '' : ' on '.(count($bills) === 1 ? $bills[0] : count($bills).' bills')).Words::after(', ', $sum);
                },
                static fn (Record $r): array => [
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('applied_date')),
                    new Row('Used', $r->is->joined('applications', static fn (Values $of): string => Words::onBill($of, source: true))),
                ],
                static fn (Record $r): ?Row => $r->link('Vendor', $r->is->contact('contact_id'), 'contacts.show', $r->is->whole('contact_id')),
            ),

            Action::BILL_APPLICATION_TAKEN_OFF => new Kind(
                Group::Expenses,
                static fn (Record $r): string => (($amount = $r->is->money('amount_minor')) === '' ? 'A credit or payment' : $amount).' taken off '.Words::numbered('Bill', $r->is->whole('vendor_bill_id')).Words::after(' from ', $r->is->contact('contact_id')),
                static function (Record $r): array {
                    $r->is->leave('application_id');

                    return [
                        new Row('Vendor', $r->is->contact('contact_id')),
                        new Row('Bill', Words::numbered('Bill', $r->is->whole('vendor_bill_id'))),
                        new Row('Amount', $r->is->money('amount_minor')),
                        new Row('It came from', Words::source($r->is, true)),
                        new Row('Date', $r->is->date('applied_date')),
                        new Row('Reason', $r->is->text('reason')),
                    ];
                },
                static fn (Record $r): ?Row => $r->names->get('vendor_bill', $r->is->whole('vendor_bill_id')) === null ? null : $r->link('Bill', "Bill {$r->is->whole('vendor_bill_id')}", 'expenses.bills.show', $r->is->whole('vendor_bill_id')),
            ),

            Action::VENDOR_CREDIT_REFUND_RECORDED => new Kind(
                Group::Expenses,
                static fn (Record $r): string => Words::numbered('Credit refund', $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(' from ', $r->is->contact('contact_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Credit refund', Words::numbered('Credit refund', $r->id())),
                    new Row('Vendor', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('refund_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('How', $r->is->how()),
                    new Row('Into', $r->is->account('account_id')),
                    new Row('Credit paid back', $r->is->joined('drawn_from', static fn (Values $of): string => Words::drawn($of, true))),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                static fn (Record $r): ?Row => self::page($r, 'Credit refund', 'vendor_credit_refund', 'expenses.bills.refunds.show'),
            ),

            Action::VENDOR_CREDIT_REFUND_VOIDED => self::voided('Credit refund', 'vendor_credit_refund', 'expenses.bills.refunds.show'),

            Action::RECEIPT_ATTACHED => self::receipt('Receipt added to'),
            Action::RECEIPT_REMOVED => self::receipt('Receipt removed from'),
        ];
    }

    /** An expense, a vendor's refund or a payment of sales tax: one table, told apart by what they are called. */
    private static function spent(string $what, string $word, string $account): Kind
    {
        return new Kind(
            Group::Expenses,
            static fn (Record $r): string => Words::numbered($what, $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(" {$word} ", $r->is->contact('contact_id')).' recorded',
            static fn (Record $r): array => [
                new Row($what, Words::numbered($what, $r->id())),
                new Row('Vendor', $r->is->contact('contact_id')),
                new Row('Date', $r->is->date('expense_date')),
                new Row('Amount', $r->is->money('amount_minor')),
                new Row('How', $r->is->how()),
                new Row($account, $r->is->account('account_id')),
                new Row('For', $r->is->joined('lines', Words::onAccount(...))),
                new Row('Sales tax from', $r->is->date('tax_from')),
                new Row('Sales tax to', $r->is->date('tax_to')),
                new Row('Refund of', self::numbered($r->is, 'refunds_expense_id', 'Expense')),
                new Row('Copied from', self::numbered($r->is, 'copied_from_expense_id', 'Expense')),
                $r->entryNumbered('Entry', $r->is, 'entry'),
            ],
            static fn (Record $r): ?Row => self::page($r, $what, 'expense', 'expenses.show'),
        );
    }

    private static function voided(string $what, string $of, string $route, bool $credits = false): Kind
    {
        return new Kind(
            Group::Expenses,
            static fn (Record $r): string => Words::numbered($what, $r->id()).Words::after(in_array($what, ['Expense', 'Tax payment', 'Bill payment'], true) ? ' to ' : ' from ', $r->contactName($r->subject($of)?->contact_id)).' voided',
            static fn (Record $r): array => [
                new Row($what, Words::numbered($what, $r->id())),
                new Row('Vendor', $r->contactName($r->subject($of)?->contact_id)),
                ...Words::void($r, new Row($credits ? 'Credit given back' : 'Taken off', $r->is->joined('taken_off', static fn (Values $of): string => Words::onBill($of)))),
            ],
            static fn (Record $r): ?Row => self::page($r, $what, $of, $route),
        );
    }

    private static function receipt(string $says): Kind
    {
        $of = static fn (Record $r): string => match (true) {
            $r->entry->subject_type === Action::SUBJECT_EXPENSE => Words::expense($r, $r->id()),
            isset(self::KEEPS_RECEIPTS[$r->entry->subject_type]) => Words::numbered(self::KEEPS_RECEIPTS[$r->entry->subject_type][0], $r->id()),
            default => 'a document',
        };

        return new Kind(
            Group::Expenses,
            static fn (Record $r): string => "{$says} {$of($r)}".Words::after(': ', $r->is->bankText('name')),
            static function (Record $r) use ($of): array {
                $r->is->leave('receipt_id', 'sha256');

                return [
                    new Row('Kept with', $of($r)),
                    new Row('File', $r->is->bankText('name')),
                    new Row('Kind of file', $r->is->oneOf('media_type', ['application/pdf' => 'PDF', 'image/jpeg' => 'JPEG picture', 'image/png' => 'PNG picture', 'image/webp' => 'WebP picture'])),
                    new Row('Size', ($bytes = $r->is->whole('size_bytes')) === null ? '' : Figures::fileSize($bytes)),
                    new Row('Reason', $r->is->text('reason')),
                ];
            },
            static function (Record $r) use ($of): ?Row {
                [$what, $route] = self::KEEPS_RECEIPTS[$r->entry->subject_type] ?? [null, null];

                return $what === null || $r->subject($r->entry->subject_type) === null ? null : $r->link($what, $of($r), $route);
            },
        );
    }

    private static function bill(Record $r): string
    {
        return Words::numbered('Bill', $r->id());
    }

    private static function numbered(Values $of, string $key, string $what): string
    {
        $id = $of->whole($key);

        return $id === null ? '' : "{$what} {$id}";
    }

    private static function page(Record $r, string $what, string $of, string $route): ?Row
    {
        return $r->subject($of) === null ? null : $r->link($what, Words::numbered($what, $r->id()), $route);
    }
}
