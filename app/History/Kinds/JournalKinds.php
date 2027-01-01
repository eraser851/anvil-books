<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Http\Sales\Settling;

/** Transfers, journal entries and their drafts, and the closing of the books. */
final class JournalKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        return [
            Action::TRANSFER_RECORDED => new Kind(
                Group::Journal,
                static fn (Record $r): string => Words::numbered('Transfer', $r->id()).' recorded'.Words::after(': ', trim($r->is->money('amount_minor').Words::after(' from ', $r->is->account('from_account_id')).Words::after(' to ', $r->is->account('to_account_id')))),
                static fn (Record $r): array => [
                    new Row('Transfer', Words::numbered('Transfer', $r->id())),
                    new Row('Date', $r->is->date('transfer_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('From', $r->is->account('from_account_id')),
                    new Row('To', $r->is->account('to_account_id')),
                    new Row('Reference', $r->is->text('reference')),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                self::transfer(...),
            ),

            Action::TRANSFER_VOIDED => new Kind(
                Group::Journal,
                static fn (Record $r): string => Words::numbered('Transfer', $r->id()).' voided',
                static fn (Record $r): array => [new Row('Transfer', Words::numbered('Transfer', $r->id())), ...Words::void($r)],
                self::transfer(...),
            ),

            Action::DRAFT_CREATED => self::draft('started'),
            Action::DRAFT_CHANGED => self::draft('changed'),
            Action::DRAFT_DISCARDED => self::draft('discarded'),

            Action::DRAFT_POSTED => new Kind(
                Group::Journal,
                static fn (Record $r): string => "Journal entry {$r->is->text('number')} posted".Words::after(': ', (string) $r->names->get('entry', $r->is->whole('posted_entry_id'))?->memo),
                static fn (Record $r): array => [
                    ...self::entry($r, $r->is->whole('posted_entry_id')),
                    $r->entryNumbered('Reversed by', $r->is, 'reversed_by'),
                ],
                static fn (Record $r): ?Row => $r->link('Entry', $r->is->text('number'), 'journal.entry', $r->is->whole('posted_entry_id')),
            ),

            Action::ENTRY_POSTED => new Kind(
                Group::Journal,
                static fn (Record $r): string => (($r->is->raw('kind') ?? $r->subject('entry')?->kind) === 'opening' ? 'Opening entry' : 'Journal entry')." {$r->is->text('number')} posted".Words::after(': ', $r->is->text('memo')),
                static fn (Record $r): array => self::entry($r, $r->id()),
                self::page(...),
            ),

            Action::ENTRY_REVERSED => new Kind(
                Group::Journal,
                static fn (Record $r): string => "Journal entry {$r->is->text('reverses')} reversed by {$r->is->text('number')}",
                static fn (Record $r): array => [
                    $r->entryNumbered('Entry reversed', $r->is, 'reverses'),
                    ...self::entry($r, $r->id()),
                ],
                self::page(...),
            ),

            Action::BOOKS_CLOSED => new Kind(
                Group::Journal,
                static fn (Record $r): string => 'Books closed'.Words::after(' through ', $r->is->date('closed_through')),
                self::lock(...),
                static fn (Record $r): ?Row => $r->link('Closing', 'Close the books', 'close'),
            ),
            Action::YEAR_CLOSED => new Kind(
                Group::Journal,
                static fn (Record $r): string => Words::numbered('Fiscal year', $r->is->whole('fiscal_year')).' closed',
                self::lock(...),
                static fn (Record $r): ?Row => $r->is->whole('fiscal_year') === null ? null : $r->link('Closing', "Fiscal year {$r->is->whole('fiscal_year')}", 'close.year', $r->is->whole('fiscal_year')),
            ),
            Action::BOOKS_REOPENED => new Kind(
                Group::Journal,
                static fn (Record $r): string => 'Books reopened, '.(($date = $r->is->date('closed_through')) === '' ? 'nothing closed now' : "now closed through {$date}"),
                self::lock(...),
                static fn (Record $r): ?Row => $r->link('Closing', 'Close the books', 'close'),
            ),
        ];
    }

    private static function draft(string $verb): Kind
    {
        return new Kind(
            Group::Journal,
            static function (Record $r) use ($verb): string {
                $schedule = $r->names->originOf('journal_draft', $r->id(), $r->entry->id)->schedule ?? null;
                $copied = $r->is->text('copied_from');

                return 'Journal entry draft'.match (true) {
                    $schedule !== null => " made from the schedule {$schedule}".($verb === 'started' ? '' : " {$verb}"),
                    $copied !== '' => " copied from {$copied}",
                    default => " {$verb}",
                }.Words::after(': ', $schedule === null ? $r->any()->text('memo') : '');
            },
            static function (Record $r) use ($verb): array {
                $r->was->leave('version');
                $r->is->leave('version');
                $of = $r->any();

                return $verb === 'changed' ? [
                    ...$r->changes([
                        'Date' => ['entry_date', static fn (Values $of): string => $of->date('entry_date')],
                        'Memo' => ['memo', static fn (Values $of): string => $of->text('memo')],
                        'Reverse on' => ['reverse_on', static fn (Values $of): string => $of->date('reverse_on')],
                    ]),
                    ...$r->lineChanges([
                        'Account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
                        'Amount' => ['amount_minor', Words::side(...)],
                        'Contact' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
                        'Memo' => ['memo', static fn (Values $of): string => $of->text('memo')],
                    ]),
                ] : [
                    $r->entryNumbered('Copied from', $of, 'copied_from'),
                    new Row('Date', $of->date('entry_date')),
                    new Row('Memo', $of->text('memo')),
                    new Row('Reverse on', $of->date('reverse_on')),
                    ...$r->lines($of, Words::entryLine(...)),
                ];
            },
            static fn (Record $r): ?Row => Words::draftNow($r, 'journal_draft', $r->id()),
        );
    }

    /**
     * An entry: what the record holds of it, and what it does not (older ones, and a draft's), from the entry, which never changes.
     *
     * @return list<Row>
     */
    private static function entry(Record $r, ?int $id): array
    {
        $r->is->leave('kind', 'source');
        $entry = $r->names->get('entry', $id);
        $held = new Values(['entry_date' => $entry?->entry_date, 'debits_minor' => $entry->debits ?? null], $r->names);
        $or = static fn (string $said, string $otherwise): string => $said !== '' ? $said : $otherwise;

        return [
            $r->entryNumbered('Entry', $r->is, 'number'),
            new Row('Date', $or($r->is->date('entry_date'), $held->date('entry_date'))),
            new Row('Memo', $or($r->is->text('memo'), (string) $entry?->memo)),
            new Row('Total', $or($r->is->money('debits_minor'), $held->money('debits_minor'))),
            new Row('Lines', (string) $r->is->whole('lines')),
        ];
    }

    /** @return list<Row|null> */
    private static function lock(Record $r): array
    {
        $r->is->leave('kind');
        $checks = $r->is->inside('checklist');
        $record = $r->is->inside('record');
        $totals = $record?->ids('trial_balance_totals') ?? [];

        return [
            $r->change('Closed through', 'closed_through', static fn (Values $of): string => $of->date('closed_through')),
            new Row('Fiscal year', (string) $r->is->whole('fiscal_year')),
            new Row('Reason', $r->is->text('reason')),
            new Row('Debits and credits were equal', (string) $checks?->yesOrNo('trial_balance_balances')),
            new Row('Drafts left with a date in the year', self::many($checks, 'drafts_dated_in_year')),
            new Row('There was an opening entry', (string) $checks?->yesOrNo('opening_entry_exists')),
            new Row('The ledger check passed', (string) $checks?->yesOrNo('fingerprint_check_passes')),
            new Row('Entries posted by then', self::many($record, 'entries_posted')),
            $record === null ? null : $r->entryNumbered('The last of them', $record, 'last_number'),
            new Row('Debits and credits in all', count($totals) === 2 ? Settling::words($totals[0]).' and '.Settling::words($totals[1]) : ''),
            new Row('Net income of the year', (string) $record?->money('net_income_of_the_year')),
        ];
    }

    private static function many(?Values $of, string $key): string
    {
        $many = $of?->whole($key);

        return $many === null ? '' : number_format($many);
    }

    private static function transfer(Record $r): ?Row
    {
        return $r->subject('transfer') === null ? null : $r->link('Transfer', "Transfer {$r->id()}", 'expenses.transfers.show');
    }

    private static function page(Record $r): ?Row
    {
        return $r->subject('entry') === null ? null : $r->link('Entry', $r->is->text('number'), 'journal.entry');
    }
}
