<?php

namespace App\Search;

use App\Ledger\Dates;
use App\Models\InvoiceApplication;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One search over the books: what a person typed, looked for in the contacts'
 * names, in every document and in every journal entry. It only reads.
 *
 * What is typed is one piece of text, looked for anywhere within one field
 * (PlainText says what makes no difference). When it also reads as an amount
 * (AmountParser), it is looked for as one too, exactly, whichever side it is on.
 * A result says where it was found, the first of these that holds:
 *
 *  1. "Total": the document's total, or an entry's;
 *  2. "A line of": one line of its entry, or one of the document's own lines
 *     before sales tax. Lines are never added together;
 *  3. "Number": its number or name, a vendor's own number, its entry's number;
 *  4. "Check or reference number";
 *  5. "Invoice number": for a customer's payment or a credit note, the number
 *     of an invoice it was ever put to, also when the money was given back;
 *  6. "Name": its contact, a contact on a line of its entry, or for a payment
 *     the bank took back, the customer whose payment it was;
 *  7. "Words in it": a memo, a line's memo or description, an estimate's
 *     introduction, the reason of a credit or a write-off, or the reason the
 *     document was voided.
 *
 * A document and its entry are one result. The sentence the app writes on a
 * document's entry is not searched: what it says is searched already, or is an
 * account's name or a way of paying, which are not. A reversal is found by its
 * own full number only. Drafts, schedules, bank lines, accounts, items, files,
 * addresses, emails and phones are not looked at.
 *
 * How it reads: every row that can be searched, in pieces of AT_ONCE rows, a
 * few columns each, compared here and let go of, so that what is found is the
 * same on every engine. How many queries there are depends on how much the books
 * hold, never on how much is found. Only an amount is left to the database: a
 * whole number is equal or not, whatever the engine. Of what is found it keeps a
 * short key each, which sorts them, and then reads one page of them (Results).
 */
final class Search
{
    public const PER_PAGE = 25;

    private const AT_ONCE = 5000;

    public const TOTAL = 'total';

    public const LINE = 'line';

    /** Where a result was found => the words for it, in the order they are asked. */
    public const REASONS = [
        self::TOTAL => 'Total',
        self::LINE => 'A line of',
        'number' => 'Number',
        'reference' => 'Check or reference number',
        'invoice' => 'Invoice number',
        'name' => 'Name',
        'words' => 'Words in it',
    ];

    public function __construct(private readonly Results $results) {}

    /**
     * A page of what is found; a page before the first or after the last is the first or the last.
     *
     * @param  string|null  $from  the first day, which counts
     * @param  string|null  $to  the last day, which counts
     *
     * @throws InvalidArgumentException a date that is not one, or a first day after the last
     */
    public function for(SearchText $text, ?string $from = null, ?string $to = null, int $page = 1): SearchReading
    {
        foreach (array_filter([$from, $to], static fn (?string $date): bool => $date !== null) as $date) {
            Dates::require($date);
        }

        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException("The dates end ({$to}) before they start ({$from}).");
        }

        if ($text->isEmpty()) {
            return new SearchReading($text, $from, $to, [], 0, 0, [], 1, 1);
        }

        $contacts = self::contacts($text);
        $found = self::found($text, $contacts, $from, $to);
        $counts = array_map(count(...), $found);
        $count = array_sum($counts);
        $lastPage = max(1, (int) ceil($count / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);
        // A contact has no date, so none is listed when one is given.
        $listed = $from === null && $to === null ? array_values($contacts) : [];

        return new SearchReading($text, $from, $to, $page === 1 ? $listed : [], count($listed), $count, $this->results->read(self::page($found, $page), $counts, $text), $page, $lastPage);
    }

    /** @return array<int, array{id: int, name: string, is: string}> the contacts whose name holds it, by id, in the order of the alphabet */
    private static function contacts(SearchText $text): array
    {
        $contacts = [];

        foreach (self::read(DB::table('contacts')->select(['id', 'name', 'is_customer', 'is_vendor']), 'id') as $row) {
            if ($text->isIn($row->name)) {
                $is = array_filter([$row->is_customer ? 'customer' : null, $row->is_vendor ? 'vendor' : null]);
                $contacts[(int) $row->id] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'is' => $is === [] ? 'contact' : implode(' and ', $is)];
            }
        }

        uasort($contacts, static fn (array $a, array $b): int => strcmp(PlainText::of($a['name']), PlainText::of($b['name'])) ?: $a['id'] <=> $b['id']);

        return $contacts;
    }

    /**
     * Everything found, a key each (key()), under its group and in order.
     *
     * @param  array<int, array{id: int, name: string, is: string}>  $contacts  those whose name holds it
     * @return array<string, list<string>> group => keys; a group with none is left out
     */
    private static function found(SearchText $text, array $contacts, ?string $from, ?string $to): array
    {
        [$numbers, $reversal] = self::entryNumbers($text);
        [$names, $memos] = self::entryLines($text, $contacts);
        $amounts = self::entriesWithALineOf($text);
        $voids = self::voidReasons($text);
        $invoices = self::settledInvoices($text);
        $found = [];

        foreach (Kind::cases() as $kind) {
            $totals = $kind === Kind::Entry ? self::entriesOf($text) : [];
            [$lines, $described] = self::ownLines($kind, $text);
            $keys = [];

            foreach (self::read($kind->rows($from, $to), 'd.id') as $row) {
                $id = (int) $row->id;
                $entry = isset($row->entry_id) ? (int) $row->entry_id : 0;
                $contact = (int) ($row->contact_id ?? 0);

                $reason = match (true) {
                    $text->amount !== null && ($kind === Kind::Entry ? isset($totals[$entry]) : abs((int) $row->total_minor) === $text->amount->minor()) => self::TOTAL,
                    isset($amounts[$entry]) || isset($lines[$id]) => self::LINE,
                    isset($numbers[$entry]) || $text->isIn($kind->name($row)) || $text->isIn($kind->theirNumber($row)) => 'number',
                    $text->isIn($row->reference ?? null) => 'reference',
                    isset($invoices[$kind->value][$id]) => 'invoice',
                    isset($contacts[$contact]) || isset($names[$entry]) || isset($contacts[(int) ($row->other_contact_id ?? 0)]) => 'name',
                    isset($memos[$entry]) || isset($described[$id]) || isset($voids[$kind->value][$id]) || $text->isIn($row->words) => 'words',
                    default => null,
                };

                if ($reason !== null) {
                    $keys[] = self::key($kind, $id, $entry, Dates::plain((string) $row->on_date), $reason);
                }
            }

            if ($kind === Kind::Entry && $reversal !== null && ($from === null || $reversal[1] >= $from) && ($to === null || $reversal[1] <= $to)) {
                $keys[] = self::key($kind, $reversal[0], $reversal[0], $reversal[1], 'number');
            }

            if ($keys !== []) {
                $found[$kind->group()] = [...$found[$kind->group()] ?? [], ...$keys];
            }
        }

        return array_map(static function (array $keys): array {
            rsort($keys, SORT_STRING);

            return $keys;
        }, $found);
    }

    /**
     * What is kept of a result until its page is read. Sorted as text, the last is the first to show: the newest date;
     * on one date those with an entry, the one posted last first; then, kind by kind, the highest id. The numbers are
     * as wide as the largest id, so that they sort as numbers.
     */
    private static function key(Kind $kind, int $id, int $entry, string $date, string $reason): string
    {
        return sprintf('%s %020d %02d %020d %s %s', $date, $entry, $entry > 0 ? 0 : 99 - array_search($kind, Kind::cases(), true), $id, $kind->value, $reason);
    }

    /**
     * The results of a page, counted through the groups in their order.
     *
     * @param  array<string, list<string>>  $found
     * @return array<string, list<array{Kind, int, string}>> group => kind, id and where it was found
     */
    private static function page(array $found, int $page): array
    {
        $before = ($page - 1) * self::PER_PAGE;
        $left = self::PER_PAGE;
        $shown = [];

        foreach ($found as $group => $keys) {
            foreach (array_slice($keys, $before, $left) as $key) {
                [, , , $id, $kind, $reason] = explode(' ', $key);
                $shown[$group][] = [Kind::from($kind), (int) $id, $reason];
                $left--;
            }

            if ($left === 0) {
                break;
            }

            $before = max(0, $before - count($keys));
        }

        return $shown;
    }

    /**
     * The entries whose number holds it, and the reversal whose full number it is, with its date.
     *
     * @return array{array<int, true>, array{int, string}|null}
     */
    private static function entryNumbers(SearchText $text): array
    {
        $numbers = [];
        $reversal = null;

        foreach (self::read(DB::table('ledger_entries')->select(['id', 'number', 'entry_date', 'reverses_entry_id']), 'id') as $row) {
            if (! $text->isIn($row->number)) {
                continue;
            }

            $numbers[(int) $row->id] = true;

            if ($row->reverses_entry_id !== null && $text->is((string) $row->number)) {
                $reversal = [(int) $row->id, Dates::plain((string) $row->entry_date)];
            }
        }

        return [$numbers, $reversal];
    }

    /**
     * The entries with a line that names one of the contacts, and those with a line whose memo holds it.
     *
     * @param  array<int, array{id: int, name: string, is: string}>  $contacts
     * @return array{array<int, true>, array<int, true>}
     */
    private static function entryLines(SearchText $text, array $contacts): array
    {
        $names = [];
        $memos = [];
        $lines = DB::table('ledger_lines')->select(['id', 'entry_id', 'contact_id', 'memo'])
            ->where(static fn (Builder $query): Builder => $query->whereNotNull('memo')->when($contacts !== [], static fn (Builder $query): Builder => $query->orWhereNotNull('contact_id')));

        foreach (self::read($lines, 'id') as $row) {
            if ($row->contact_id !== null && isset($contacts[(int) $row->contact_id])) {
                $names[(int) $row->entry_id] = true;
            }

            if ($text->isIn($row->memo)) {
                $memos[(int) $row->entry_id] = true;
            }
        }

        return [$names, $memos];
    }

    /** @return array<int, true> the entries with one line of the amount, on either side */
    private static function entriesWithALineOf(SearchText $text): array
    {
        return $text->amount === null ? [] : self::ids(DB::table('ledger_lines')->whereIn('amount_minor', self::eitherSide($text))->pluck('entry_id')->all());
    }

    /** @return array<int, true> the entries without a document whose debits come to the amount */
    private static function entriesOf(SearchText $text): array
    {
        return $text->amount === null ? [] : self::ids(
            DB::table('ledger_lines as l')->join('ledger_entries as e', 'e.id', '=', 'l.entry_id')->whereNotIn('e.source_type', Kind::POSTED_BY_DOCUMENTS)->where('l.amount_minor', '>', 0)
                ->groupBy('l.entry_id')->havingRaw('sum(l.amount_minor) = ?', [$text->amount->minor()])->pluck('l.entry_id')->all(),
        );
    }

    /**
     * The documents of a kind with a line of their own of the amount, and those with a line whose description holds it.
     *
     * @return array{array<int, true>, array<int, true>}
     */
    private static function ownLines(Kind $kind, SearchText $text): array
    {
        [$table, $document] = $kind->lines() ?? [null, null];

        if ($table === null) {
            return [[], []];
        }

        $described = [];

        if ($kind->describesItsLines()) {
            foreach (self::read(DB::table($table)->select(['id', "{$document} as document_id", 'description']), 'id') as $row) {
                if ($text->isIn($row->description)) {
                    $described[(int) $row->document_id] = true;
                }
            }
        }

        return [$text->amount === null ? [] : self::ids(DB::table($table)->whereIn('amount_minor', self::eitherSide($text))->pluck($document)->all()), $described];
    }

    /** @return array<string, array<int, true>> kind => the documents that were voided with a reason that holds it */
    private static function voidReasons(SearchText $text): array
    {
        $voids = [];

        foreach (self::read(DB::table('voids')->select(['id', 'document_type', 'document_id', 'reason']), 'id') as $row) {
            if ($text->isIn($row->reason)) {
                $voids[(string) $row->document_type][(int) $row->document_id] = true;
            }
        }

        return $voids;
    }

    /**
     * The customers' payments and the credit notes for an invoice whose number holds it: the invoice a credit note
     * was made for, and every one that money or credit was ever put to. Giving it back adds a row and takes none away.
     *
     * @return array<string, array<int, true>> kind => the documents
     */
    private static function settledInvoices(SearchText $text): array
    {
        $of = [InvoiceApplication::FROM_PAYMENT => Kind::Payment->value, InvoiceApplication::FROM_CREDIT_NOTE => Kind::CreditNote->value];
        $settled = [];
        $applications = DB::table('applications as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->whereIn('a.from_type', array_keys($of))->select(['a.id', 'a.from_type', 'a.from_id', 'i.number']);

        foreach (self::read($applications, 'a.id') as $row) {
            if ($text->isIn($row->number)) {
                $settled[$of[$row->from_type]][(int) $row->from_id] = true;
            }
        }

        foreach (self::read(DB::table('credit_notes as c')->join('invoices as i', 'i.id', '=', 'c.invoice_id')->select(['c.id', 'i.number']), 'c.id') as $row) {
            if ($text->isIn($row->number)) {
                $settled[Kind::CreditNote->value][(int) $row->id] = true;
            }
        }

        return $settled;
    }

    /** @return array{int, int} */
    private static function eitherSide(SearchText $text): array
    {
        $minor = (int) $text->amount?->minor();

        return [$minor, -$minor];
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, true>
     */
    private static function ids(array $ids): array
    {
        return array_fill_keys(array_map(intval(...), $ids), true);
    }

    /**
     * The rows of a query, AT_ONCE at a time, by their id.
     *
     * @param  string  $id  the column, as the query knows it; the rows have it as "id"
     * @return iterable<object>
     */
    private static function read(Builder $query, string $id): iterable
    {
        $last = 0;

        do {
            $rows = (clone $query)->where($id, '>', $last)->orderBy($id)->limit(self::AT_ONCE)->get();

            foreach ($rows as $row) {
                $last = (int) $row->id;

                yield $row;
            }
        } while ($rows->count() === self::AT_ONCE);
    }
}
