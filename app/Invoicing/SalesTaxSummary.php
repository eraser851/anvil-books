<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\Reversal;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The sales tax summary for any two dates (the invoicing plan's section F;
 * the fixture's sales_tax_summary convention; the approved sales tax sheets):
 * taxable, exempt and non-taxable sales and the tax charged, by rate, as
 * invoices issued in the dates, less credit notes dated in them, less voids
 * dated in them, and the net; then the account check, beside it: what the
 * account with the sales_tax_payable role moved by the invoicing documents'
 * entries in the dates, what other entries moved it (each named), what it
 * moved in all, and the difference between the net tax and the documents'
 * movement (zero when they agree).
 *
 *  - Taxable sales: lines marked taxable, to customers not marked exempt.
 *    Exempt sales: taxable lines to a tax-exempt customer. Non-taxable: lines
 *    not marked taxable. The tax: what each document charged.
 *  - Invoices count by their issue date (carried-in invoices charged nothing
 *    here and are left out); credit notes by their own date at their own
 *    rate (the rate their invoice charged); a void by its own date at the
 *    figures and rate of the document it voids, whatever that document's
 *    date. A voided credit note gives its tax back again, so it is a minus
 *    in the voids column (it adds to the net).
 *  - A write-off leaves the tax as charged: it is not in the summary, and
 *    its entry does not touch the account.
 *  - A net below zero is carried as a number below zero; a page writes it in
 *    brackets with the sentence below_zero_sentence gives. Money is in whole
 *    cents on the side that raises the tax owed, so a plain amount raises it
 *    and a minus lowers it.
 *
 * The rates are in rate order, a document that charged no rate last.
 */
final class SalesTaxSummary
{
    /** The plan's own sentence, said wherever the summary is shown. */
    public const WHAT_ANVIL_DOES = 'Anvil works out sales tax at the rate you enter, on the lines you mark taxable, for customers you have not marked exempt. Whether that is right for your sales is for your state\'s rules or your accountant.';

    /** What it does not do, as the approved sheet says it. */
    public const WHAT_ANVIL_DOES_NOT_DO = 'Anvil Books does not know which of your sales are taxable and does not look up rates. It handles one rate at a time: not tax by the customer\'s location, several jurisdictions, prices that include tax, use tax, tax on shipping, or tax recovered on bad debts. It does not prepare, file or check a return. Paying the tax over is a journal entry. Nothing here is tax advice.';

    public const HOW_DOCUMENTS_COUNT = 'Invoices count by their issue date; credit notes and voids by their own date, at the figures and rate of the invoice they lower.';

    public const HOW_BRACKETS_READ = 'An amount in brackets lowers the tax owed (tax paid over, or tax given back); a plain amount raises it.';

    public const MOVED_THE_SAME = 'Sales tax payable moved by the same amount from invoicing.';

    /** The four figures, in the order a page shows them. */
    public const FIGURES = ['taxable', 'exempt', 'non_taxable', 'tax'];

    /** The figures' headings. */
    public const FIGURE_LABELS = [
        'taxable' => 'Taxable sales',
        'exempt' => 'Exempt sales',
        'non_taxable' => 'Non-taxable sales',
        'tax' => 'Sales tax charged',
    ];

    /** Each kind of entry the documents post, by source type. */
    private const DOCUMENT_SOURCES = [Invoices::SOURCE_TYPE, CreditNotes::SOURCE_TYPE, CustomerPayments::SOURCE_TYPE, CustomerRefunds::SOURCE_TYPE, WriteOffs::SOURCE_TYPE];

    /**
     * @return array{
     *     from: string, to: string,
     *     by_rate: list<array{rate_millionths: int|null, rate: string|null, invoices: array<string, int>, credit_notes: array<string, int>, voids: array<string, int>, net: array<string, int>}>,
     *     net: array<string, int>,
     *     below_zero: bool,
     *     below_zero_sentence: string|null,
     *     account: array{code: string, name: string}|null,
     *     account_moved_by_documents: int,
     *     account_moved_by_other_entries: int,
     *     other_entries: list<array{entry: string, date: string, memo: string, amount: int}>,
     *     account_moved: int,
     *     difference: int,
     *     agrees: bool,
     * }
     */
    public function between(string $from, string $to): array
    {
        Dates::require($from);
        Dates::require($to);

        if ($to < $from) {
            throw new InvalidArgumentException("The summary ends ({$to}) before it starts ({$from}).");
        }

        $rows = [];
        $add = static function (?int $rate, string $column, object $document, int $sign) use (&$rows): void {
            $key = $rate === null ? 'none' : (string) $rate;
            $zero = array_fill_keys(self::FIGURES, 0);
            $rows[$key] ??= ['rate_millionths' => $rate, 'rate' => $rate === null ? null : self::percent($rate), 'invoices' => $zero, 'credit_notes' => $zero, 'voids' => $zero];
            $taxable = Money::ofMinor((string) $document->taxable_minor)->minor();
            $exempt = Money::ofMinor((string) $document->exempt_minor)->minor();
            $figures = [
                'taxable' => $taxable,
                'exempt' => $exempt,
                'non_taxable' => Money::ofMinor((string) $document->subtotal_minor)->minor() - $taxable - $exempt,
                'tax' => Money::ofMinor((string) $document->tax_minor)->minor(),
            ];

            foreach (self::FIGURES as $figure) {
                $rows[$key][$column][$figure] += $sign * $figures[$figure];
            }
        };
        $columns = ['subtotal_minor', 'taxable_minor', 'exempt_minor', 'tax_minor', 'tax_rate_millionths'];

        foreach (DB::table('invoices')->where('kind', 'invoice')->whereBetween('issue_date', [$from, $to])->orderBy('id')->get($columns) as $invoice) {
            $add(self::rate($invoice->tax_rate_millionths), 'invoices', $invoice, 1);
        }

        foreach (DB::table('credit_notes')->where('kind', 'credit_note')->whereBetween('credit_date', [$from, $to])->orderBy('id')->get($columns) as $note) {
            $add(self::rate($note->tax_rate_millionths), 'credit_notes', $note, 1);
        }

        $voided = DB::table('voids')->whereBetween('void_date', [$from, $to])->whereIn('document_type', ['invoice', 'credit_note'])->orderBy('id')->get(['document_type', 'document_id']);
        $voidedInvoices = DB::table('invoices')->where('kind', 'invoice')->whereIn('id', $voided->where('document_type', 'invoice')->pluck('document_id')->all() ?: [0])->orderBy('id')->get($columns);
        $voidedNotes = DB::table('credit_notes')->where('kind', 'credit_note')->whereIn('id', $voided->where('document_type', 'credit_note')->pluck('document_id')->all() ?: [0])->orderBy('id')->get($columns);

        foreach ($voidedInvoices as $invoice) {
            $add(self::rate($invoice->tax_rate_millionths), 'voids', $invoice, 1);
        }

        foreach ($voidedNotes as $note) {
            $add(self::rate($note->tax_rate_millionths), 'voids', $note, -1);
        }

        ksort($rows, SORT_STRING);
        $net = array_fill_keys(self::FIGURES, 0);

        foreach ($rows as $key => $row) {
            foreach (self::FIGURES as $figure) {
                $rows[$key]['net'][$figure] = $row['invoices'][$figure] - $row['credit_notes'][$figure] - $row['voids'][$figure];
                $net[$figure] += $rows[$key]['net'][$figure];
            }
        }

        [$account, $byDocuments, $byOthers, $others] = $this->accountMoved($from, $to);

        return [
            'from' => $from,
            'to' => $to,
            'by_rate' => array_values($rows),
            'net' => $net,
            'below_zero' => $net['tax'] < 0,
            'below_zero_sentence' => $net['tax'] < 0 ? sprintf('Net tax is below zero for these dates: %s.', self::bracketed($net['tax'])) : null,
            'account' => $account,
            'account_moved_by_documents' => $byDocuments,
            'account_moved_by_other_entries' => $byOthers,
            'other_entries' => $others,
            'account_moved' => $byDocuments + $byOthers,
            'difference' => $net['tax'] - $byDocuments,
            'agrees' => $net['tax'] === $byDocuments,
        ];
    }

    /**
     * Each calendar month from the first date's month to the last date's,
     * each cut to the dates given.
     *
     * @return list<array<string, mixed>> as between() gives them, each with its month ("2027-03")
     */
    public function byMonth(string $from, string $to): array
    {
        Dates::require($from);
        Dates::require($to);
        $months = [];
        $start = $from;

        while ($start <= $to) {
            $end = min(Dates::monthEnd($start), $to);
            $months[] = ['month' => substr($start, 0, 7)] + $this->between($start, $end);
            $start = Dates::addDays($end, 1);
        }

        return $months;
    }

    /** A rate in millionths as a page writes it: 80000 is "8%", 82500 is "8.25%". */
    public static function percent(int $millionths): string
    {
        $whole = intdiv($millionths, 10000);
        $part = rtrim(str_pad((string) ($millionths % 10000), 4, '0', STR_PAD_LEFT), '0');

        return $whole.($part === '' ? '' : '.'.$part).'%';
    }

    /** An amount as the summary writes it: "1.59", or "(0.31)" below zero. */
    public static function bracketed(int $minor): string
    {
        $plain = Money::ofMinor(abs($minor))->plain();

        return $minor < 0 ? "({$plain})" : $plain;
    }

    private static function rate(mixed $millionths): ?int
    {
        return $millionths === null ? null : (int) $millionths;
    }

    /**
     * What the account with the sales_tax_payable role moved in the dates
     * (on the side that raises the tax owed): by the invoicing documents'
     * entries and their reversals, and by every other entry, each named.
     *
     * @return array{0: array{code: string, name: string}|null, 1: int, 2: int, 3: list<array{entry: string, date: string, memo: string, amount: int}>}
     */
    private function accountMoved(string $from, string $to): array
    {
        $account = LedgerAccount::query()->where('role', 'sales_tax_payable')->first();

        if ($account === null) {
            return [null, 0, 0, []];
        }

        $lines = DB::table('ledger_lines')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->leftJoin('ledger_entries AS reversed', 'reversed.id', '=', 'ledger_entries.reverses_entry_id')
            ->where('ledger_lines.account_id', $account->id)
            ->whereBetween('ledger_lines.entry_date', [$from, $to])
            ->orderBy('ledger_lines.entry_date')
            ->orderBy('ledger_lines.entry_id')
            ->orderBy('ledger_lines.line_no')
            ->get(['ledger_lines.amount_minor', 'ledger_lines.entry_date', 'ledger_entries.number', 'ledger_entries.memo', 'ledger_entries.source_type', 'reversed.source_type AS reversed_source_type']);
        $byDocuments = 0;
        $byOthers = 0;
        $others = [];

        foreach ($lines as $line) {
            $amount = -Money::ofMinor((string) $line->amount_minor)->minor();
            $source = $line->source_type === Reversal::SOURCE_TYPE ? $line->reversed_source_type : $line->source_type;

            if (in_array($source, self::DOCUMENT_SOURCES, true)) {
                $byDocuments += $amount;

                continue;
            }

            $byOthers += $amount;
            $others[] = ['entry' => (string) $line->number, 'date' => Dates::plain((string) $line->entry_date), 'memo' => (string) $line->memo, 'amount' => $amount];
        }

        return [['code' => (string) $account->code, 'name' => (string) $account->name], $byDocuments, $byOthers, $others];
    }
}
