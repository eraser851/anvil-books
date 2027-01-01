<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;

/** Invoices, their drafts, credit notes and write-offs. */
final class InvoiceKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        return [
            Action::INVOICE_DRAFT_CREATED => self::draft('started'),
            Action::INVOICE_DRAFT_CHANGED => self::draft('changed'),
            Action::INVOICE_DRAFT_DISCARDED => self::draft('discarded'),

            Action::INVOICE_ISSUED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => $r->is->text('number')." issued to {$r->is->contact('contact_id')}, {$r->is->money('total_minor')}",
                static function (Record $r): array {
                    $r->is->leave('draft_id', 'pdf_sha256');

                    return [
                        new Row('Invoice', $r->is->text('number')),
                        new Row('Customer', $r->is->contact('contact_id')),
                        new Row('Date', $r->is->date('issue_date')),
                        new Row('Due', $r->is->date('due_date')),
                        new Row('Total', $r->is->money('total_minor')),
                        new Row('Sales tax in it', $r->is->money('tax_minor', zero: false)),
                        $r->entryNumbered('Entry', $r->is, 'entry'),
                    ];
                },
                self::invoice(...),
            ),

            Action::INVOICE_VOIDED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => self::numberOf($r, 'invoice', 'Invoice').' voided',
                static fn (Record $r): array => [
                    new Row('Invoice', self::numberOf($r, 'invoice', '')),
                    ...Words::void($r, new Row('Credit given back', $r->is->joined('released', static fn (Values $of): string => Words::drawn($of, false)))),
                ],
                self::invoice(...),
            ),

            Action::CARRIED_IN_INVOICE_ADDED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => "Carried-in invoice {$r->is->text('number')}".Words::after(' for ', $r->is->contact('contact_id')).' added'.Words::after(', ', $r->is->money('amount_minor')),
                static fn (Record $r): array => [
                    new Row('Invoice', $r->is->text('number')),
                    new Row('Customer', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('issue_date')),
                    new Row('Due', $r->is->date('due_date')),
                    new Row('Still owed', $r->is->money('amount_minor')),
                ],
                self::invoice(...),
            ),

            Action::CREDIT_NOTE_ISSUED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => "{$r->is->text('number')} issued to {$r->is->contact('contact_id')} on {$r->is->text('invoice')}, {$r->is->money('total_minor')}",
                static function (Record $r): array {
                    $r->is->leave('application_id', 'pdf_sha256');

                    return [
                        new Row('Credit note', $r->is->text('number')),
                        new Row('Customer', $r->is->contact('contact_id')),
                        new Row('On invoice', $r->is->text('invoice')),
                        new Row('Date', $r->is->date('credit_date')),
                        new Row('Reason', $r->is->text('reason')),
                        new Row('Total', $r->is->money('total_minor')),
                        new Row('Sales tax in it', $r->is->money('tax_minor', zero: false)),
                        new Row('Taken off the invoice', $r->is->money('applied_minor', zero: false)),
                        new Row('Kept as credit', $r->is->money('kept_as_credit_minor', zero: false)),
                        $r->entryNumbered('Entry', $r->is, 'entry'),
                    ];
                },
                self::creditNote(...),
            ),

            Action::CREDIT_NOTE_VOIDED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => self::numberOf($r, 'credit_note', 'Credit note').' voided',
                static fn (Record $r): array => [
                    new Row('Credit note', self::numberOf($r, 'credit_note', '')),
                    ...Words::void($r, new Row('Taken off', $r->is->joined('released', static fn (Values $of): string => Words::onInvoice($of)))),
                ],
                self::creditNote(...),
            ),

            Action::CARRIED_IN_CREDIT_ADDED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => "Carried-in credit {$r->is->text('number')}".Words::after(' for ', $r->is->contact('contact_id')).' added'.Words::after(', ', $r->is->money('amount_minor')),
                static fn (Record $r): array => [
                    new Row('Credit', $r->is->text('number')),
                    new Row('Customer', $r->is->contact('contact_id')),
                    new Row('Date', $r->is->date('credit_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('Note', $r->is->text('note')),
                ],
                self::creditNote(...),
            ),

            Action::WRITE_OFF_RECORDED => new Kind(
                Group::Invoices,
                static fn (Record $r): string => 'Write-off'.Words::after(' of ', $r->is->money('amount_minor')).Words::after(' on ', $r->is->text('number')).' recorded',
                static function (Record $r): array {
                    $r->is->leave('invoice_id', 'application_id');

                    return [
                        new Row('Invoice', $r->is->text('number')),
                        new Row('Customer', $r->is->contact('contact_id')),
                        new Row('Date', $r->is->date('write_off_date')),
                        new Row('Amount', $r->is->money('amount_minor')),
                        new Row('To', $r->is->account('account_id')),
                        new Row('Reason', $r->is->text('reason')),
                        $r->entryNumbered('Entry', $r->is, 'entry'),
                    ];
                },
                self::writeOff(...),
            ),

            Action::WRITE_OFF_UNDONE => new Kind(
                Group::Invoices,
                static fn (Record $r): string => 'Write-off'.Words::after(' on ', $r->is->text('number')).' undone',
                static fn (Record $r): array => [
                    new Row('Invoice', $r->is->text('number')),
                    ...Words::void($r, new Row('Owed again', $r->is->joined('released', static fn (Values $of): string => Words::onInvoice($of)))),
                ],
                self::writeOff(...),
            ),
        ];
    }

    /** A draft started, changed or discarded. One that was copied from an estimate or made from a schedule is named after it. */
    private static function draft(string $verb): Kind
    {
        return new Kind(
            Group::Invoices,
            static function (Record $r) use ($verb): string {
                $from = $r->names->originOf('invoice_draft', $r->id(), $r->entry->id);

                $made = match (true) {
                    isset($from->estimate) => " made from {$from->estimate}",
                    isset($from->schedule) => " made from the schedule {$from->schedule}",
                    default => null,
                };

                return match (true) {
                    $made === null => 'Invoice draft'.Words::after(' for ', $r->any()->contact('contact_id'))." {$verb}",
                    $verb === 'started' => "Invoice draft{$made}",
                    default => "Invoice draft{$made} {$verb}",
                };
            },
            static function (Record $r) use ($verb): array {
                $r->was->leave('version');
                $r->is->leave('version');
                $of = $r->any();

                return $verb === 'changed' ? [
                    ...$r->changes([
                        'Customer' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
                        'Date' => ['issue_date', static fn (Values $of): string => $of->date('issue_date')],
                        'Due' => ['due_date', static fn (Values $of): string => $of->date('due_date')],
                        'Payment terms' => ['terms_days', static fn (Values $of): string => $of->days('terms_days')],
                        'Note' => ['note', static fn (Values $of): string => $of->text('note')],
                        'Memo' => ['memo', static fn (Values $of): string => $of->text('memo')],
                    ]),
                    ...$r->lineChanges(Words::saleFields()),
                ] : [
                    new Row('Customer', $of->contact('contact_id')),
                    new Row('Date', $of->date('issue_date')),
                    new Row('Due', $of->date('due_date')),
                    new Row('Payment terms', $of->days('terms_days')),
                    ...$r->lines($of, Words::saleLine(...)),
                    new Row('Note', $of->text('note')),
                    new Row('Memo', $of->text('memo')),
                ];
            },
            static fn (Record $r): ?Row => Words::draftNow($r, 'invoice_draft', $r->id()),
        );
    }

    private static function numberOf(Record $r, string $of, string $otherwise): string
    {
        $number = $r->is->text('number');

        return $number !== '' ? $number : (string) ($r->subject($of)->number ?? $otherwise);
    }

    private static function invoice(Record $r): ?Row
    {
        return $r->link('Invoice', (string) $r->subject('invoice')?->number, 'sales.invoice');
    }

    private static function creditNote(Record $r): ?Row
    {
        return $r->link('Credit note', (string) $r->subject('credit_note')?->number, 'sales.credit-note');
    }

    private static function writeOff(Record $r): ?Row
    {
        $number = (string) $r->names->get('invoice', $r->subject('write_off')?->invoice_id)?->number;

        return $number === '' ? null : $r->link('Write-off', "Write-off of {$number}", 'sales.write-off');
    }
}
