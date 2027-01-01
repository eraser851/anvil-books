<?php

namespace App\History;

use App\Models\ScheduleOccurrence;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The names and numbers behind the ids the history holds, as they are today.
 *
 * They are read in groups, whatever the number of records: a name asked for the
 * first time is noted and answered with null; told() asks everything once, reads
 * what was noted, and asks again until nothing new is needed. So a page asks the
 * database a handful of questions and no kind of record has to say beforehand
 * which names it needs.
 */
final class Names
{
    /** What is read of each: table => columns beside the id. */
    private const TABLES = [
        'user' => ['users', ['name']],
        'contact' => ['contacts', ['name']],
        'account' => ['ledger_accounts', ['code', 'name', 'subtype']],
        'item' => ['items', ['name']],
        'invoice' => ['invoices', ['number', 'contact_id']],
        'invoice_draft' => ['invoice_drafts', ['issued_invoice_id']],
        'credit_note' => ['credit_notes', ['number', 'contact_id']],
        'estimate' => ['estimates', ['number', 'contact_id']],
        'estimate_draft' => ['estimate_drafts', ['issued_estimate_id']],
        'customer_payment' => ['customer_payments', ['contact_id', 'amount_minor']],
        'customer_refund' => ['customer_refunds', ['contact_id']],
        'write_off' => ['write_offs', ['invoice_id', 'amount_minor']],
        'expense' => ['expenses', ['kind', 'contact_id', 'amount_minor']],
        'void' => ['voids', ['document_type', 'document_id']],
        'transfer' => ['transfers', ['amount_minor']],
        'vendor_bill' => ['vendor_bills', ['contact_id', 'total_minor']],
        'vendor_credit' => ['vendor_credits', ['contact_id']],
        'vendor_credit_refund' => ['vendor_credit_refunds', ['contact_id']],
        'bill_payment' => ['bill_payments', ['contact_id']],
        'deposit' => ['deposits', ['kind', 'returned_payment_id']],
        'journal_draft' => ['journal_drafts', ['posted_entry_id']],
        'schedule' => ['schedules', ['name', 'kind']],
        'sales_tax_rate' => ['sales_tax_rates', ['name', 'rate_millionths', 'starts_on']],
        'bank_start' => ['bank_starts', ['account_id']],
        'bank_import' => ['bank_imports', ['account_id', 'file_name']],
        'bank_match' => ['bank_matches', ['account_id']],
        'bank_rule' => ['bank_rules', ['text', 'retired_at']],
        'reconciliation' => ['reconciliations', ['account_id']],
    ];

    private const CHUNK = 500;

    /** More rounds than any record needs: a draft's estimate is found in two. */
    private const ROUNDS = 8;

    /** @var array<string, array<int|string, object|null>> */
    private array $known = [];

    /** @var array<string, array<int|string, true>> */
    private array $wanted = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $tell
     * @return T what it tells once every name it asks for is known
     */
    public function told(Closure $tell): mixed
    {
        for ($round = 1; ; $round++) {
            $told = $tell();

            if ($this->wanted === [] || $round === self::ROUNDS) {
                return $told;
            }

            $this->read();
        }
    }

    /** The row of an id, or null when there is none (any more), or when it is not read yet. */
    public function get(string $of, int|string|null $key): ?object
    {
        if ($key === null || $key === 0 || $key === '') {
            return null;
        }

        if (! array_key_exists($key, $this->known[$of] ?? [])) {
            $this->wanted[$of][$key] = true;

            return null;
        }

        return $this->known[$of][$key];
    }

    /**
     * Where a draft's lines came from, when it was copied from an estimate or made from a schedule: estimate (its
     * number) or schedule (its name). Null for a draft someone started, and once more for a later draft that was
     * given the number of a discarded one (Lines::MADE says how the two are told apart).
     */
    public function originOf(string $draft, ?int $id, int $recordId): ?object
    {
        $found = $this->get("{$draft} origin", $id);
        $started = null;

        foreach ($found->started ?? [] as $next => $at) {
            if ($next <= $recordId) {
                $started = $at;
            } elseif ($started !== null) {
                $until = $at;
                break;
            }
        }

        foreach ($found->from ?? [] as $origin) {
            if (($started === null || $origin->at >= $started) && (! isset($until) || $origin->at < $until)) {
                return $origin;
            }
        }

        return null;
    }

    /** Whether the draft that has this number today is the one the record is about. */
    public function isLastDraft(string $draft, ?int $id, int $recordId): bool
    {
        $started = array_keys($this->get("{$draft} origin", $id)->started ?? []);

        return $started === [] || max($started) <= $recordId;
    }

    private function read(): void
    {
        $wanted = $this->wanted;
        $this->wanted = [];

        foreach ($wanted as $of => $keys) {
            $keys = array_keys($keys);
            $rows = [];

            foreach (array_chunk($keys, self::CHUNK) as $some) {
                $rows += match ($of) {
                    'entry' => self::entries($some),
                    'entry numbered' => DB::table('ledger_entries')->whereIn('number', array_map(strval(...), $some))->orderBy('id')->get(['id', 'number'])->keyBy('number')->all(),
                    'invoice_draft origin', 'journal_draft origin', 'estimate_draft origin' => self::origins(substr($of, 0, -strlen(' origin')), $some),
                    default => self::rows($of, $some),
                };
            }

            $this->known[$of] = ($this->known[$of] ?? []) + $rows + array_fill_keys($keys, null);
        }
    }

    /**
     * @param  list<int|string>  $ids
     * @return array<int|string, object>
     */
    private static function rows(string $of, array $ids): array
    {
        [$table, $columns] = self::TABLES[$of];

        return DB::table($table)->whereIn('id', $ids)->orderBy('id')->get(['id', ...$columns])->keyBy('id')->all();
    }

    /**
     * An entry's number, date, memo and what its debits come to.
     *
     * @param  list<int|string>  $ids
     * @return array<int|string, object>
     */
    private static function entries(array $ids): array
    {
        $entries = DB::table('ledger_entries')->whereIn('id', $ids)->orderBy('id')->get(['id', 'number', 'kind', 'entry_date', 'memo'])->keyBy('id')->all();

        foreach (DB::table('ledger_lines')->whereIn('entry_id', $ids)->where('amount_minor', '>', 0)->groupBy('entry_id')->orderBy('entry_id')->selectRaw('entry_id, sum(amount_minor) as debits')->get() as $sum) {
            $entries[(int) $sum->entry_id]->debits = (int) $sum->debits;
        }

        return $entries;
    }

    /**
     * For each draft: started, the ids of the records that say a draft of this number was started => when; and from, what was copied or made into it.
     *
     * @param  list<int|string>  $ids
     * @return array<int|string, object>
     */
    private static function origins(string $draft, array $ids): array
    {
        $found = [];

        foreach ($ids as $id) {
            $found[$id] = (object) ['started' => [], 'from' => []];
        }

        foreach (DB::table('activity_history')->where('subject_type', $draft)->whereIn('subject_id', $ids)->where('action', "{$draft}.created")->orderBy('id')->get(['id', 'subject_id', 'happened_at']) as $row) {
            $found[$row->subject_id]->started[(int) $row->id] = (string) $row->happened_at;
        }

        if ($draft === Action::SUBJECT_INVOICE_DRAFT) {
            foreach (DB::table('estimate_invoicings as c')->join('estimate_lines as l', 'l.id', '=', 'c.estimate_line_id')->join('estimates as e', 'e.id', '=', 'l.estimate_id')
                ->whereIn('c.invoice_draft_id', $ids)->orderBy('c.id')->get(['c.invoice_draft_id', 'c.recorded_at as at', 'e.number as estimate']) as $row) {
                $found[$row->invoice_draft_id]->from[] = $row;
            }
        }

        foreach (DB::table('schedule_occurrences as o')->join('schedules as s', 's.id', '=', 'o.schedule_id')->where('o.document_type', $draft)->where('o.answer', ScheduleOccurrence::MADE)
            ->whereIn('o.document_id', $ids)->orderBy('o.id')->get(['o.document_id', 'o.recorded_at as at', 's.name as schedule']) as $row) {
            $found[$row->document_id]->from[] = $row;
        }

        return $found;
    }
}
