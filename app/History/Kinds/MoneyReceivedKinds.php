<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;

/** What customers paid, what was done with their credit, and what was paid back to them. */
final class MoneyReceivedKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        return [
            Action::PAYMENT_RECORDED => new Kind(
                Group::MoneyReceived,
                static fn (Record $r): string => Words::numbered('Payment', $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(' from ', $r->is->contact('contact_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Payment', Words::numbered('Payment', $r->id())),
                    new Row('Customer', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('payment_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('How', $r->is->how()),
                    new Row('Into', $r->is->account('account_id')),
                    new Row('Paid', $r->is->joined('applications', static fn (Values $of): string => Words::onInvoice($of))),
                    new Row('Kept as credit', $r->is->money('kept_as_credit_minor', zero: false)),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                self::payment(...),
            ),

            Action::PAYMENT_VOIDED => new Kind(
                Group::MoneyReceived,
                static function (Record $r): string {
                    $r->is->text('number');

                    return Words::numbered('Payment', $r->id()).Words::after(' from ', $r->contactName($r->subject('customer_payment')?->contact_id)).' voided';
                },
                static fn (Record $r): array => [
                    new Row('Payment', Words::numbered('Payment', $r->id())),
                    new Row('Customer', $r->contactName($r->subject('customer_payment')?->contact_id)),
                    ...Words::void($r, new Row('Taken off', $r->is->joined('released', static fn (Values $of): string => Words::onInvoice($of)))),
                ],
                self::payment(...),
            ),

            Action::CREDIT_APPLIED => new Kind(
                Group::MoneyReceived,
                static function (Record $r): string {
                    $uses = $r->is->each('applications');
                    $invoices = array_values(array_unique(array_map(static fn (Values $of): string => $of->text('number'), $uses)));

                    return 'Credit'.Words::after(' of ', $r->is->contact('contact_id')).' applied'.match (count($invoices)) {
                        0 => '',
                        1 => " to {$invoices[0]}",
                        default => ' to '.count($invoices).' invoices',
                    }.Words::after(', ', self::sum($uses));
                },
                static fn (Record $r): array => [
                    new Row('Customer', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('applied_date')),
                    new Row('Applied', $r->is->joined('applications', static fn (Values $of): string => Words::onInvoice($of, source: true))),
                ],
                static fn (Record $r): ?Row => $r->link('Customer', $r->is->contact('contact_id'), 'sales.customer', $r->is->whole('contact_id')),
            ),

            Action::REFUND_PAID => new Kind(
                Group::MoneyReceived,
                static fn (Record $r): string => Words::numbered('Refund', $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(' to ', $r->is->contact('contact_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Refund', Words::numbered('Refund', $r->id())),
                    new Row('Customer', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('refund_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('How', $r->is->how()),
                    new Row('From', $r->is->account('account_id')),
                    new Row('Credit paid back', $r->is->joined('drawn_from', static fn (Values $of): string => Words::drawn($of, false))),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                self::refund(...),
            ),

            Action::REFUND_VOIDED => new Kind(
                Group::MoneyReceived,
                static function (Record $r): string {
                    $r->is->text('number');

                    return Words::numbered('Refund', $r->id()).Words::after(' to ', $r->contactName($r->subject('customer_refund')?->contact_id)).' voided';
                },
                static fn (Record $r): array => [
                    new Row('Refund', Words::numbered('Refund', $r->id())),
                    new Row('Customer', $r->contactName($r->subject('customer_refund')?->contact_id)),
                    ...Words::void($r, new Row('Taken off', $r->is->joined('released', static fn (Values $of): string => Words::onInvoice($of)))),
                ],
                self::refund(...),
            ),
        ];
    }

    /** @param  list<Values>  $uses */
    private static function sum(array $uses): string
    {
        $amounts = array_map(static fn (Values $of): ?int => $of->whole('amount_minor'), $uses);

        return $amounts === [] || in_array(null, $amounts, true) ? '' : (new Values(['sum' => array_sum($amounts)], $uses[0]->names))->money('sum');
    }

    private static function payment(Record $r): ?Row
    {
        return $r->subject('customer_payment') === null ? null : $r->link('Payment', "Payment {$r->id()}", 'sales.payment');
    }

    private static function refund(Record $r): ?Row
    {
        return $r->subject('customer_refund') === null ? null : $r->link('Refund', "Refund {$r->id()}", 'sales.refund');
    }
}
