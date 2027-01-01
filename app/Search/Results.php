<?php

namespace App\Search;

use App\Estimates\EstimateReader;
use App\Ledger\Dates;
use App\Models\BillApplication;
use App\Models\Estimate;
use App\Models\InvoiceApplication;
use Illuminate\Support\Facades\DB;

/**
 * The results of one page of a search, read whole for the page to show: their
 * names, dates, amounts and states, who they are about and what they were for.
 * A few queries for each kind on the page, however many were found in all.
 */
final class Results
{
    public function __construct(private readonly EstimateReader $estimates) {}

    /**
     * @param  array<string, list<array{Kind, int, string}>>  $shown  group => kind, id and where it was found (a key of Search::REASONS)
     * @param  array<string, int>  $counts  group => how many were found in it, on every page
     * @return list<array{group: string, count: int, results: list<SearchResult>}>
     */
    public function read(array $shown, array $counts, SearchText $text): array
    {
        $ids = [];

        foreach ($shown as $results) {
            foreach ($results as [$kind, $id]) {
                $ids[$kind->value][] = $id;
            }
        }

        $rows = [];

        foreach ($ids as $kind => $some) {
            $rows[$kind] = self::rowsOf(Kind::from($kind), $some);
        }

        $entries = self::entries($rows);
        $names = self::namesIn($rows, $entries);
        $states = $this->states($ids, array_keys($entries));
        $about = self::about($ids, $rows, $entries);
        $groups = [];

        foreach ($shown as $group => $results) {
            $groups[] = ['group' => $group, 'count' => $counts[$group], 'results' => array_map(static function (array $found) use ($rows, $entries, $names, $states, $about, $text): SearchResult {
                [$kind, $id, $reason] = $found;
                $row = $rows[$kind->value][$id];
                $entry = $entries[(int) ($row->entry_id ?? 0)] ?? null;
                $who = [];

                foreach ([(int) ($row->contact_id ?? 0), (int) ($row->other_contact_id ?? 0), ...$entry['contacts'] ?? []] as $contact) {
                    if (isset($names[$contact])) {
                        $who[$contact] = $names[$contact];
                    }
                }

                return new SearchResult(
                    $kind,
                    $id,
                    $kind->name($row),
                    $kind->theirNumber($row),
                    $states[$kind->value][$id] ?? '',
                    Dates::plain((string) $row->on_date),
                    implode(', ', $who),
                    $about[$kind->value][$id] ?? self::inItsWords($kind, $row, $entry['memo'] ?? ''),
                    Search::REASONS[$reason].(in_array($reason, [Search::TOTAL, Search::LINE], true) ? ' '.$text->amount?->plain() : ''),
                    $kind === Kind::Entry ? (int) ($entry['debits'] ?? 0) : abs((int) $row->total_minor),
                );
            }, $results)];
        }

        return $groups;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    private static function rowsOf(Kind $kind, array $ids): array
    {
        // A reversal is no row of its own kind in Kind::rows(), and is shown as an entry all the same.
        $rows = $kind === Kind::Entry
            ? DB::table('ledger_entries')->select(['id', 'id as entry_id', 'number', 'entry_date as on_date', 'memo as words'])->whereIn('id', $ids)->orderBy('id')->get()
            : $kind->rows()->whereIn('d.id', $ids)->orderBy('d.id')->get();

        return $rows->keyBy('id')->all();
    }

    /**
     * The entries of the page's results: the memo, the debits and the contacts of each, in the order of its lines.
     *
     * @param  array<string, array<int, object>>  $rows
     * @return array<int, array{memo: string, debits: int, contacts: list<int>}>
     */
    private static function entries(array $rows): array
    {
        $ids = [];

        foreach ($rows as $some) {
            array_push($ids, ...array_filter(array_map(static fn (object $row): int => (int) ($row->entry_id ?? 0), array_values($some))));
        }

        $entries = [];

        foreach (DB::table('ledger_entries')->whereIn('id', $ids)->orderBy('id')->get(['id', 'memo']) as $entry) {
            $entries[(int) $entry->id] = ['memo' => (string) $entry->memo, 'debits' => 0, 'contacts' => []];
        }

        foreach (DB::table('ledger_lines')->whereIn('entry_id', $ids)->orderBy('entry_id')->orderBy('line_no')->get(['entry_id', 'amount_minor', 'contact_id']) as $line) {
            $entry = &$entries[(int) $line->entry_id];
            $entry['debits'] += max(0, (int) $line->amount_minor);

            if ($line->contact_id !== null) {
                $entry['contacts'][] = (int) $line->contact_id;
            }

            unset($entry);
        }

        return $entries;
    }

    /**
     * @param  array<string, array<int, object>>  $rows
     * @param  array<int, array{memo: string, debits: int, contacts: list<int>}>  $entries
     * @return array<int, string> a contact's id => its name
     */
    private static function namesIn(array $rows, array $entries): array
    {
        $ids = array_merge(...array_values(array_column($entries, 'contacts')), ...array_map(static fn (array $some): array => array_merge(...array_map(static fn (object $row): array => [(int) ($row->contact_id ?? 0), (int) ($row->other_contact_id ?? 0)], array_values($some))), array_values($rows)));
        $names = [];

        foreach (array_chunk(array_values(array_unique(array_filter($ids))), 500) as $some) {
            $names += DB::table('contacts')->whereIn('id', $some)->orderBy('id')->pluck('name', 'id')->all();
        }

        return $names;
    }

    /**
     * "Void" on a document that was voided, "Reversed" on an entry of its own that was, and what an estimate reads today.
     *
     * @param  array<string, list<int>>  $ids
     * @param  list<int>  $entries
     * @return array<string, array<int, string>>
     */
    private function states(array $ids, array $entries): array
    {
        $states = [];

        foreach (DB::table('voids')->whereIn('document_type', array_keys($ids))->whereIn('document_id', array_merge(...array_values($ids) ?: [[]]))->orderBy('id')->get(['document_type', 'document_id']) as $void) {
            $states[(string) $void->document_type][(int) $void->document_id] = 'Void';
        }

        if (isset($ids[Kind::Entry->value])) {
            foreach (DB::table('ledger_entries')->whereIn('reverses_entry_id', $entries)->orderBy('id')->pluck('reverses_entry_id') as $reversed) {
                $states[Kind::Entry->value][(int) $reversed] = 'Reversed';
            }
        }

        if (isset($ids[Kind::Estimate->value])) {
            foreach ($this->estimates->now(Estimate::query()->whereIn('id', $ids[Kind::Estimate->value])->orderBy('id')->get()) as $id => $reading) {
                $states[Kind::Estimate->value][$id] = $reading->state->label();
            }
        }

        return $states;
    }

    /**
     * What a document was for, where that is not its memo: the first line of an invoice, an estimate, a credit note or
     * a bill, and a payment's check and what it paid.
     *
     * @param  array<string, list<int>>  $ids
     * @param  array<string, array<int, object>>  $rows
     * @param  array<int, array{memo: string, debits: int, contacts: list<int>}>  $entries
     * @return array<string, array<int, string>>
     */
    private static function about(array $ids, array $rows, array $entries): array
    {
        $about = [];

        foreach ([Kind::Invoice, Kind::Estimate, Kind::CreditNote, Kind::Bill] as $kind) {
            foreach (isset($ids[$kind->value]) ? self::firstLines($kind, $ids[$kind->value]) : [] as $id => [$first, $more]) {
                $row = $rows[$kind->value][$id];
                $words = $first !== '' ? $first : self::inItsWords($kind, $row, $entries[(int) ($row->entry_id ?? 0)]['memo'] ?? '');
                $about[$kind->value][$id] = $words.($more === 0 ? '' : " and {$more} more ".($more === 1 ? 'line' : 'lines'));
            }
        }

        $paid = [
            Kind::Payment->value => ['customer_payments', static fn (array $some): array => self::paid(
                DB::table('applications as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('a.from_type', InvoiceApplication::FROM_PAYMENT)->whereIn('a.from_id', $some)->orderBy('a.id')->get(['a.from_id', 'i.number as paid'])->all(),
                static fn (string $number): string => ctype_digit($number) ? "invoice {$number}" : $number,
            )],
            Kind::BillPayment->value => ['bill_payments', static fn (array $some): array => self::paid(
                DB::table('bill_applications')->where('from_type', BillApplication::FROM_PAYMENT)->whereIn('from_id', $some)->orderBy('id')->get(['from_id', 'vendor_bill_id as paid'])->all(),
                static fn (string $bill): string => "Bill {$bill}",
            )],
            Kind::Refund->value => ['customer_refunds', static fn (array $some): array => []],
        ];

        foreach ($paid as $kind => [$table, $of]) {
            if (! isset($ids[$kind])) {
                continue;
            }

            $paidBy = $of($ids[$kind]);

            foreach (DB::table($table)->whereIn('id', $ids[$kind])->orderBy('id')->get(['id', 'method', 'reference']) as $row) {
                $reference = trim((string) $row->reference);
                $check = $reference !== '' && ($row->method === 'check' || ctype_digit($reference)) ? "Check {$reference}" : $reference;
                $words = implode(', ', array_filter([$check, isset($paidBy[(int) $row->id]) ? 'paid '.implode(', ', $paidBy[(int) $row->id]) : ''], static fn (string $part): bool => $part !== ''));

                if ($words !== '') {
                    $about[$kind][(int) $row->id] = mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
                }
            }
        }

        return $about;
    }

    /**
     * What each payment paid, each once, in the order it was recorded.
     *
     * @param  array<int, object>  $rows  from_id, paid
     * @param  callable(string): string  $words
     * @return array<int, list<string>>
     */
    private static function paid(array $rows, callable $words): array
    {
        $paid = [];

        foreach ($rows as $row) {
            $paid[(int) $row->from_id][(string) $row->paid] = $words((string) $row->paid);
        }

        return array_map(array_values(...), $paid);
    }

    /**
     * What the first line of each document says, and how many more lines it has. A document without lines is left out.
     *
     * @param  list<int>  $ids
     * @return array<int, array{string, int}>
     */
    private static function firstLines(Kind $kind, array $ids): array
    {
        [$table, $document] = $kind->lines() ?? throw new \LogicException("{$kind->value} has no lines.");
        $words = $kind->describesItsLines() ? 'description' : 'memo';
        $lines = [];

        foreach (DB::table($table)->whereIn($document, $ids)->orderBy($document)->orderBy('line_no')->get([$document.' as document_id', $words.' as words']) as $line) {
            $lines[(int) $line->document_id][] = trim((string) $line->words);
        }

        return array_map(static fn (array $all): array => [$all[0], count($all) - 1], $lines);
    }

    /** What is said of any other: what a person typed on it, or else the sentence its entry has. */
    private static function inItsWords(Kind $kind, object $row, string $memo): string
    {
        $typed = trim((string) $row->words);

        return match (true) {
            $typed !== '' => $typed,
            $memo !== '' => $memo,
            in_array($kind, [Kind::Invoice, Kind::Bill], true) => 'Carried in from before, posts nothing',
            default => '',
        };
    }
}
