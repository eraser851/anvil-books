<?php

namespace Tests\Support;

use App\Invoicing\DocumentsCheck;
use App\Invoicing\DocumentStore;
use App\Invoicing\Receivables;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Dates;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The invoicing plan's "Done when" invariants as assertions any test can run
 * on any state of the books, each named so a failure says which one broke.
 * Like ChecksLedgerInvariants they read the stored rows with plain queries
 * (a fixed number of them, whatever the size of the books) and work every
 * figure again here with their own arithmetic; no service under test is
 * asked for a figure it is checked against, except where the check is that
 * a report agrees with these figures (the aging, the tax summary, the
 * documents check):
 *
 *  - every issued invoice and credit note posts exactly its totals
 *    (receivables by its total for its customer, each income account by its
 *    net, sales tax payable by its tax), and every payment, refund,
 *    write-off and void posts exactly what section G says; no document entry
 *    without its document;
 *  - every invoice's and credit note's totals are its lines (section E's
 *    rounding, worked here), and a credit note's tax keeps section D's cap;
 *  - receivables by customer equal the customer's open invoices (carried-in
 *    ones included) less its credit, on every day from the invoicing start
 *    date (each side is a step function of the date, so it is compared on
 *    the start date and on every date on which anything of that customer
 *    moves, which is every day on which the two could differ);
 *  - every invoice's applied amount stays between zero and its total, every
 *    payment's and credit note's applied and refunded amount between zero
 *    and its amount, and every customer's credit at or above zero, on every
 *    date; every release turns around one earlier application, once;
 *  - the aging's total equals receivables on every month end, customer by
 *    customer, with each open invoice in the bucket its days past due give;
 *  - tax charged (invoices less credit notes less voided invoices plus voided
 *    credit notes) equals the tax account's movement from documents, in
 *    every month, and the sales tax summary says the same figures;
 *  - every stored PDF matches its kept SHA-256, and the documents store holds
 *    no file no document keeps;
 *  - document numbers are given once each and with no gap, per sequence;
 *  - and the ledger's own invariants (ChecksLedgerInvariants) and the
 *    documents check (anvil:documents:check's service) pass.
 *
 * invoicingSnapshot() / assertNothingAtAllWritten(): every row of every table
 * and every stored file, for "a refusal writes nothing at all".
 */
trait ChecksInvoicingInvariants
{
    use ChecksLedgerInvariants;

    /**
     * @param  list<string>|null  $ledgerDates  the dates the ledger's reports are compared on; null leaves the ledger's invariants out
     * @param  string|null  $monthEndsAfter  compare the aging and the tax summary only on the month ends after this date (a run
     *                                       that checked them up to the lock date before: nothing dated on or before it can change)
     */
    protected function assertTheInvoicingInvariantsHold(string $context = '', ?array $ledgerDates = [], ?string $monthEndsAfter = null): void
    {
        $books = $this->invoicingBooks();

        $this->assertEveryDocumentPostsExactlyWhatItSays($books, $context);
        $this->assertDocumentTotalsAreTheirLines($books, $context);
        $this->assertReceivablesByCustomerAreOpenInvoicesLessCredit($books, $context);
        $this->assertAppliedAmountsStayInBounds($books, $context);
        $this->assertTheAgingTotalsEqualReceivables($books, $context, $monthEndsAfter);
        $this->assertTaxChargedEqualsTheTaxAccountsMovement($books, $context, $monthEndsAfter);
        $this->assertEveryStoredPdfMatchesItsChecksum($books, $context);
        $this->assertDocumentNumbersAreGapless($books, $context);

        if ($ledgerDates !== null) {
            $this->assertTheLedgerInvariantsHold([...$ledgerDates, ...array_slice($this->monthEnds($books), -3)], $context);
            $faults = array_map(static fn ($fault): string => "{$fault->code}: {$fault->sentence}", app(DocumentsCheck::class)->run());
            $this->assertSame([], $faults, "invariant documents-check: anvil:documents:check finds nothing {$context}");
        }
    }

    // ---- The books, read once ------------------------------------------------------------------

    /**
     * Every row the checks read, with integers as integers and dates as Y-m-d.
     *
     * @return array<string, mixed>
     */
    protected function invoicingBooks(): array
    {
        $all = static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $int = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
        $date = static fn (mixed $value): ?string => $value === null ? null : Dates::plain((string) $value);

        $books = ['accounts' => [], 'roles' => [], 'entries' => [], 'lines' => [], 'invoices' => [], 'invoice_lines' => [], 'credit_notes' => [], 'credit_note_lines' => [],
            'payments' => [], 'refunds' => [], 'write_offs' => [], 'applications' => [], 'voids' => [], 'draws' => [], 'sequences' => []];

        foreach ($all('ledger_accounts') as $row) {
            $books['accounts'][(int) $row['id']] = ['code' => (string) $row['code'], 'type' => (string) $row['type'], 'subtype' => (string) $row['subtype'], 'role' => $row['role'], 'retired' => $row['retired_at'] !== null];

            if ($row['role'] !== null) {
                $books['roles'][(string) $row['role']] = (int) $row['id'];
            }
        }

        foreach ($all('ledger_entries') as $row) {
            $books['entries'][(int) $row['id']] = ['number' => (string) $row['number'], 'date' => $date($row['entry_date']), 'kind' => (string) $row['kind'],
                'source' => [(string) $row['source_type'], (int) $row['source_id'], (string) $row['source_event']], 'reverses' => $int($row['reverses_entry_id'])];
        }

        foreach (DB::table('ledger_lines')->orderBy('entry_id')->orderBy('line_no')->get() as $row) {
            $books['lines'][(int) $row->entry_id][] = [(int) $row->account_id, (int) $row->amount_minor, $int($row->contact_id), $date($row->entry_date)];
        }

        $document = static fn (array $row): array => [
            'id' => (int) $row['id'], 'kind' => (string) $row['kind'], 'number' => (string) $row['number'], 'contact' => (int) $row['contact_id'],
            'rate' => $int($row['tax_rate_millionths']), 'exempt' => (bool) $row['tax_exempt'],
            'subtotal' => (int) $row['subtotal_minor'], 'taxable' => (int) $row['taxable_minor'], 'exempt_amount' => (int) $row['exempt_minor'],
            'tax' => (int) $row['tax_minor'], 'total' => (int) $row['total_minor'], 'entry' => $int($row['entry_id']), 'pdf' => $row['pdf_sha256'] === null ? null : (string) $row['pdf_sha256'],
        ];

        foreach ($all('invoices') as $row) {
            $books['invoices'][(int) $row['id']] = $document($row) + ['date' => $date($row['issue_date']), 'due' => $date($row['due_date'])];
        }

        foreach ($all('credit_notes') as $row) {
            $books['credit_notes'][(int) $row['id']] = $document($row) + ['date' => $date($row['credit_date']), 'invoice' => $int($row['invoice_id']), 'issued_at' => (string) $row['issued_at']];
        }

        foreach (['invoice_lines' => 'invoice_id', 'credit_note_lines' => 'credit_note_id'] as $table => $owner) {
            foreach (DB::table($table)->orderBy($owner)->orderBy('line_no')->get() as $row) {
                $books[$table][(int) $row->{$owner}][] = ['line_no' => (int) $row->line_no, 'quantity' => (string) $row->quantity, 'price' => (int) $row->unit_price_minor,
                    'amount' => (int) $row->amount_minor, 'account' => (int) $row->account_id, 'taxable' => (bool) $row->taxable];
            }
        }

        foreach ($all('customer_payments') as $row) {
            $books['payments'][(int) $row['id']] = ['contact' => (int) $row['contact_id'], 'date' => $date($row['payment_date']), 'amount' => (int) $row['amount_minor'], 'account' => (int) $row['account_id'], 'entry' => (int) $row['entry_id'], 'recorded_at' => (string) $row['recorded_at']];
        }

        foreach ($all('customer_refunds') as $row) {
            $books['refunds'][(int) $row['id']] = ['contact' => (int) $row['contact_id'], 'date' => $date($row['refund_date']), 'amount' => (int) $row['amount_minor'], 'account' => (int) $row['account_id'], 'entry' => (int) $row['entry_id']];
        }

        foreach ($all('write_offs') as $row) {
            $books['write_offs'][(int) $row['id']] = ['invoice' => (int) $row['invoice_id'], 'date' => $date($row['write_off_date']), 'amount' => (int) $row['amount_minor'], 'account' => (int) $row['account_id'], 'entry' => (int) $row['entry_id']];
        }

        foreach ($all('applications') as $row) {
            $books['applications'][(int) $row['id']] = ['invoice' => (int) $row['invoice_id'], 'from' => [(string) $row['from_type'], (int) $row['from_id']], 'amount' => (int) $row['amount_minor'],
                'date' => $date($row['applied_date']), 'releases' => $int($row['releases_application_id'])];
        }

        foreach ($all('voids') as $row) {
            $books['voids'][(string) $row['document_type']][(int) $row['document_id']] = ['date' => $date($row['void_date']), 'reversal' => (int) $row['reversal_entry_id'], 'at' => (string) $row['voided_at']];
        }

        foreach ($all('refund_draws') as $row) {
            $books['draws'][] = ['refund' => (int) $row['refund_id'], 'from' => [(string) $row['from_type'], (int) $row['from_id']], 'amount' => (int) $row['amount_minor']];
        }

        foreach (DB::table('sequences')->orderBy('id')->get() as $row) {
            $books['sequences'][(string) $row->key][(int) $row->year] = ['prefix' => (string) $row->prefix, 'next' => (int) $row->next_number, 'padding' => (int) $row->padding];
        }

        $start = DB::table('invoicing_settings')->value('start_date');
        $books['start'] = $start === null ? null : Dates::plain((string) $start);

        // Indexes, so a figure for one customer or document reads only its own rows.
        $books['by'] = ['receivables' => [], 'applied_to' => [], 'applied_from' => [], 'drawn_from' => [], 'invoices' => [], 'payments' => [], 'credit_notes' => [], 'refunds' => [], 'write_offs' => []];
        $receivables = $books['roles']['receivables'] ?? null;

        foreach ($books['lines'] as $lines) {
            foreach ($lines as [$account, $amount, $contactId, $lineDate]) {
                if ($account === $receivables) {
                    $books['by']['receivables'][$contactId ?? 0][] = [$lineDate, $amount];
                }
            }
        }

        foreach ($books['applications'] as $id => $application) {
            $books['by']['applied_to'][$application['invoice']][$id] = $application;
            $books['by']['applied_from'][implode(':', $application['from'])][$id] = $application;
        }

        foreach ($books['draws'] as $draw) {
            $books['by']['drawn_from'][implode(':', $draw['from'])][] = $draw;
        }

        foreach (['invoices', 'payments', 'credit_notes', 'refunds'] as $table) {
            foreach ($books[$table] as $id => $row) {
                $books['by'][$table][$row['contact']][$id] = $row;
            }
        }

        foreach ($books['write_offs'] as $id => $writeOff) {
            $books['by']['write_offs'][$writeOff['invoice']][$id] = $writeOff;
        }

        return $books;
    }

    // ---- What each document posts ----------------------------------------------------------------

    /** @param array<string, mixed> $books */
    protected function assertEveryDocumentPostsExactlyWhatItSays(array $books, string $context = ''): void
    {
        $receivables = $books['roles']['receivables'] ?? null;
        $tax = $books['roles']['sales_tax_payable'] ?? null;
        $claimed = [];

        $expect = function (string $what, ?int $entryId, array $source, string $date, array $lines) use ($books, &$claimed, $context): void {
            $this->assertNotNull($entryId, "invariant posts-its-totals: {$what} has an entry {$context}");
            $entry = $books['entries'][$entryId] ?? null;
            $this->assertNotNull($entry, "invariant posts-its-totals: {$what}'s entry {$entryId} exists {$context}");
            $this->assertSame($source, $entry['source'], "invariant posts-its-totals: {$what}'s entry names it as its source {$context}");
            $this->assertSame($date, $entry['date'], "invariant posts-its-totals: {$what}'s entry is dated as the document {$context}");
            $posted = array_map(static fn (array $line): array => [$line[0], $line[1], $line[2]], $books['lines'][$entryId] ?? []);
            $this->assertSame(self::sortedLines($lines), self::sortedLines($posted), "invariant posts-its-totals: {$what} ({$entry['number']}) posts exactly its totals {$context}");
            $this->assertArrayNotHasKey($entryId, $claimed, "invariant posts-its-totals: {$entry['number']} belongs to one document {$context}");
            $claimed[$entryId] = $what;
        };

        // Each income account by its lines added up (none when they net to zero).
        $byAccount = static function (array $lines, int $sign): array {
            $nets = [];

            foreach ($lines as $line) {
                $nets[$line['account']] = ($nets[$line['account']] ?? 0) + $line['amount'];
            }

            $posted = [];

            foreach ($nets as $account => $net) {
                if ($net !== 0) {
                    $posted[] = [$account, $sign * $net, null];
                }
            }

            return $posted;
        };

        foreach ($books['invoices'] as $id => $invoice) {
            if ($invoice['kind'] === 'carried_in') {
                $this->assertSame([null, null, [], 0, 0], [$invoice['entry'], $invoice['pdf'], $books['invoice_lines'][$id] ?? [], $invoice['tax'], $invoice['taxable']], "invariant carried-in: {$invoice['number']} posts nothing and has no lines, tax or PDF {$context}");

                continue;
            }

            $lines = [[$receivables, $invoice['total'], $invoice['contact']], ...$byAccount($books['invoice_lines'][$id] ?? [], -1)];

            if ($invoice['tax'] !== 0) {
                $lines[] = [$tax, -$invoice['tax'], null];
            }

            $expect("invoice {$invoice['number']}", $invoice['entry'], ['invoice', $id, 'issued'], $invoice['date'], $lines);
        }

        foreach ($books['credit_notes'] as $id => $note) {
            if ($note['kind'] === 'carried_in') {
                $this->assertSame([null, null, null, [], 0], [$note['entry'], $note['pdf'], $note['invoice'], $books['credit_note_lines'][$id] ?? [], $note['tax']], "invariant carried-in: {$note['number']} posts nothing and names no invoice {$context}");

                continue;
            }

            $lines = [...$byAccount($books['credit_note_lines'][$id] ?? [], 1), [$receivables, -$note['total'], $note['contact']]];

            if ($note['tax'] !== 0) {
                $lines[] = [$tax, $note['tax'], null];
            }

            $this->assertSame($books['invoices'][$note['invoice']]['contact'] ?? null, $note['contact'], "invariant posts-its-totals: {$note['number']} is its invoice's customer's {$context}");
            $expect("credit note {$note['number']}", $note['entry'], ['credit_note', $id, 'issued'], $note['date'], $lines);
        }

        foreach ($books['payments'] as $id => $payment) {
            $into = $books['accounts'][$payment['account']] ?? null;
            $this->assertTrue($into !== null && ($into['subtype'] === 'bank' || $into['role'] === 'undeposited_funds'), "invariant posts-its-totals: payment {$id} went into a bank-type account or undeposited funds {$context}");
            $this->assertGreaterThan(0, $payment['amount'], "invariant posts-its-totals: payment {$id} is above zero {$context}");
            $expect("payment {$id}", $payment['entry'], ['customer_payment', $id, 'received'], $payment['date'], [[$payment['account'], $payment['amount'], null], [$receivables, -$payment['amount'], $payment['contact']]]);
        }

        foreach ($books['refunds'] as $id => $refund) {
            $expect("refund {$id}", $refund['entry'], ['customer_refund', $id, 'paid'], $refund['date'], [[$receivables, $refund['amount'], $refund['contact']], [$refund['account'], -$refund['amount'], null]]);
        }

        foreach ($books['write_offs'] as $id => $writeOff) {
            $invoice = $books['invoices'][$writeOff['invoice']];
            $this->assertSame('expense', $books['accounts'][$writeOff['account']]['type'] ?? null, "invariant posts-its-totals: write-off {$id} goes to an expense account {$context}");
            $expect("write-off {$id}", $writeOff['entry'], ['write_off', $id, 'written_off'], $writeOff['date'], [[$writeOff['account'], $writeOff['amount'], null], [$receivables, -$writeOff['amount'], $invoice['contact']]]);
        }

        // A void is the exact reverse of its document's entry, dated the void's date.
        $documents = ['invoice' => 'invoices', 'credit_note' => 'credit_notes', 'customer_payment' => 'payments', 'customer_refund' => 'refunds', 'write_off' => 'write_offs'];

        foreach ($books['voids'] as $type => $voids) {
            foreach ($voids as $id => $void) {
                $original = $books[$documents[$type]][$id]['entry'] ?? null;
                $this->assertNotNull($original, "invariant void-reverses: the {$type} {$id} that was voided has an entry {$context}");
                $turned = array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2]], $books['lines'][$original] ?? []);
                $expect("the void of {$type} {$id}", $void['reversal'], ['ledger_entry', $original, 'reversed'], $void['date'], $turned);
                $this->assertSame($original, $books['entries'][$void['reversal']]['reverses'], "invariant void-reverses: the void of {$type} {$id} reverses its entry {$context}");
            }
        }

        // Every entry a document's source names belongs to that document.
        foreach ($books['entries'] as $entryId => $entry) {
            if (in_array($entry['source'][0], ['invoice', 'credit_note', 'customer_payment', 'customer_refund', 'write_off'], true)) {
                $this->assertArrayHasKey($entryId, $claimed, "invariant posts-its-totals: {$entry['number']} ({$entry['source'][0]} {$entry['source'][1]}) is the entry of its document {$context}");
            }
        }
    }

    /**
     * @param  list<array{0: int|null, 1: int, 2: int|null}>  $lines
     * @return list<array{0: int|null, 1: int, 2: int|null}>
     */
    private static function sortedLines(array $lines): array
    {
        usort($lines, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2] ?? 0] <=> [$b[0], $b[1], $b[2] ?? 0]);

        return array_values($lines);
    }

    // ---- Section E's arithmetic ------------------------------------------------------------------

    /** @param array<string, mixed> $books */
    protected function assertDocumentTotalsAreTheirLines(array $books, string $context = ''): void
    {
        foreach (['invoices' => 'invoice_lines', 'credit_notes' => 'credit_note_lines'] as $table => $linesTable) {
            foreach ($books[$table] as $id => $document) {
                if ($document['kind'] === 'carried_in') {
                    $this->assertSame([$document['total'], 0, 0], [$document['subtotal'], $document['exempt_amount'], $document['tax']], "invariant totals: carried-in {$document['number']} is its amount alone {$context}");

                    continue;
                }

                $subtotal = 0;
                $taxableLines = 0;

                foreach ($books[$linesTable][$id] ?? [] as $line) {
                    $amount = self::lineAmountWorkedHere($line['quantity'], $line['price']);
                    $this->assertSame($amount, $line['amount'], "invariant totals: {$document['number']} line {$line['line_no']} is its quantity times its price, rounded half away from zero {$context}");
                    $this->assertNotSame(0, $amount, "invariant totals: {$document['number']} line {$line['line_no']} is not \$0.00 {$context}");
                    $this->assertSame('income', $books['accounts'][$line['account']]['type'] ?? null, "invariant totals: {$document['number']} line {$line['line_no']} names an income account {$context}");
                    $subtotal += $amount;
                    $taxableLines += $line['taxable'] ? $amount : 0;
                }

                $this->assertNotSame([], $books[$linesTable][$id] ?? [], "invariant totals: {$document['number']} has lines {$context}");
                $taxable = $document['exempt'] ? 0 : $taxableLines;
                $this->assertSame([$subtotal, $taxable, $document['exempt'] ? $taxableLines : 0, $document['subtotal'] + $document['tax']], [$document['subtotal'], $document['taxable'], $document['exempt_amount'], $document['total']], "invariant totals: {$document['number']}'s subtotal, taxable, exempt and total are its lines' {$context}");
                $this->assertGreaterThan(0, $document['total'], "invariant totals: {$document['number']}'s total is above zero {$context}");
                $this->assertGreaterThanOrEqual(0, $taxableLines, "invariant totals: {$document['number']}'s taxable lines are not below zero {$context}");

                if ($table === 'invoices') {
                    $this->assertSame($document['rate'] === null || $taxable <= 0 ? 0 : self::taxWorkedHere($taxable, $document['rate']), $document['tax'], "invariant totals: {$document['number']}'s tax is its taxable amount at its rate, rounded once, half away from zero {$context}");

                    continue;
                }

                // A credit note's tax (section D): at its invoice's rate, never more than the invoice's tax not yet credited,
                // and exactly that when it takes all of the taxable amount not yet credited. "Not yet credited" by the
                // credit notes on the invoice issued before it and not void when it was issued.
                $invoice = $books['invoices'][$document['invoice']];
                $this->assertSame([$invoice['rate'], $invoice['exempt']], [$document['rate'], $document['exempt']], "invariant credit-note-tax: {$document['number']} keeps its invoice's rate and exemption {$context}");
                $taxableLeft = $invoice['taxable'];
                $taxLeft = $invoice['tax'];

                foreach ($books['credit_notes'] as $otherId => $other) {
                    $void = $books['voids']['credit_note'][$otherId] ?? null;

                    if ($otherId < $id && $other['invoice'] === $document['invoice'] && ($void === null || $void['at'] > $document['issued_at'])) {
                        $taxableLeft -= $other['taxable'];
                        $taxLeft -= $other['tax'];
                    }
                }

                $expected = match (true) {
                    $taxable <= 0 || $document['rate'] === null => 0,
                    $taxable >= $taxableLeft => max(0, $taxLeft),
                    default => min(self::taxWorkedHere($taxable, $document['rate']), max(0, $taxLeft)),
                };
                $this->assertSame($expected, $document['tax'], "invariant credit-note-tax: {$document['number']}'s tax keeps section D's rule {$context}");
            }
        }
    }

    /** Quantity × unit price, rounded to a whole cent half away from zero, worked here (section E). */
    protected static function lineAmountWorkedHere(string $quantity, int $priceMinor): int
    {
        return BigDecimal::of($quantity)->multipliedBy($priceMinor)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** Taxable amount × rate in millionths, rounded once to a whole cent half away from zero, worked here. */
    protected static function taxWorkedHere(int $taxableMinor, int $rateMillionths): int
    {
        return BigDecimal::of($taxableMinor)->multipliedBy($rateMillionths)->dividedBy(1000000, 0, RoundingMode::HalfUp)->toInt();
    }

    // ---- Receivables by customer -------------------------------------------------------------------

    /**
     * Each customer's figures on a date, worked from the rows: what the
     * ledger's receivables hold for it, its open invoices, its credit.
     *
     * @param  array<string, mixed>  $books
     * @return array{ledger: int, open: int, credit: int}
     */
    protected function customerFiguresOn(array $books, int $contact, string $date): array
    {
        $ledger = 0;

        foreach ($books['by']['receivables'][$contact] ?? [] as [$lineDate, $amount]) {
            $ledger += $lineDate <= $date ? $amount : 0;
        }

        $open = 0;

        foreach (array_keys($books['by']['invoices'][$contact] ?? []) as $id) {
            $open += $this->openWorkedHere($books, $id, $date);
        }

        return ['ledger' => $ledger, 'open' => $open, 'credit' => $this->creditWorkedHere($books, $contact, $date)];
    }

    /** An invoice's open balance on a date: nothing before its date or from its void's date; else its total less what is applied by then. */
    protected function openWorkedHere(array $books, int $invoiceId, string $date): int
    {
        $invoice = $books['invoices'][$invoiceId];
        $void = $books['voids']['invoice'][$invoiceId] ?? null;

        if ($invoice['date'] > $date || ($void !== null && $void['date'] <= $date)) {
            return 0;
        }

        return $invoice['total'] - $this->appliedToWorkedHere($books, $invoiceId, $date);
    }

    protected function appliedToWorkedHere(array $books, int $invoiceId, string $date): int
    {
        $applied = 0;

        foreach ($books['by']['applied_to'][$invoiceId] ?? [] as $application) {
            $applied += $application['date'] <= $date ? $application['amount'] : 0;
        }

        return $applied;
    }

    /** What a payment or credit note ("payment:12", "credit_note:3") has applied by a date, releases counted. */
    protected function appliedFromWorkedHere(array $books, string $from, string $date): int
    {
        $applied = 0;

        foreach ($books['by']['applied_from'][$from] ?? [] as $application) {
            $applied += $application['date'] <= $date ? $application['amount'] : 0;
        }

        return $applied;
    }

    /**
     * A customer's credit on a date: its payments, credit notes and carried-in
     * credits dated by then and not void by then, each less what it applied by
     * then, less its refunds dated by then and not void by then.
     */
    protected function creditWorkedHere(array $books, int $contact, string $date): int
    {
        $credit = 0;

        foreach ([['payments', 'customer_payment', 'payment', 'amount'], ['credit_notes', 'credit_note', 'credit_note', 'total']] as [$table, $voidType, $fromType, $amount]) {
            foreach ($books['by'][$table][$contact] ?? [] as $id => $source) {
                $void = $books['voids'][$voidType][$id] ?? null;

                if ($source['date'] <= $date && ($void === null || $void['date'] > $date)) {
                    $credit += $source[$amount] - $this->appliedFromWorkedHere($books, "{$fromType}:{$id}", $date);
                }
            }
        }

        foreach ($books['by']['refunds'][$contact] ?? [] as $id => $refund) {
            $void = $books['voids']['customer_refund'][$id] ?? null;

            if ($refund['date'] <= $date && ($void === null || $void['date'] > $date)) {
                $credit -= $refund['amount'];
            }
        }

        return $credit;
    }

    /**
     * Every date on which anything of a customer moves: its documents' dates,
     * their applications, voids and refunds, and its receivables lines.
     *
     * @return list<string>
     */
    protected function customerDates(array $books, int $contact): array
    {
        $dates = [];

        foreach (array_keys($books['by']['invoices'][$contact] ?? []) as $id) {
            $dates[] = $books['invoices'][$id]['date'];
            $dates[] = $books['voids']['invoice'][$id]['date'] ?? null;

            foreach ($books['by']['applied_to'][$id] ?? [] as $application) {
                $dates[] = $application['date'];
            }

            foreach ($books['by']['write_offs'][$id] ?? [] as $writeOffId => $writeOff) {
                $dates[] = $writeOff['date'];
                $dates[] = $books['voids']['write_off'][$writeOffId]['date'] ?? null;
            }
        }

        foreach ([['payments', 'customer_payment', 'payment'], ['credit_notes', 'credit_note', 'credit_note'], ['refunds', 'customer_refund', null]] as [$table, $voidType, $fromType]) {
            foreach ($books['by'][$table][$contact] ?? [] as $id => $row) {
                $dates[] = $row['date'];
                $dates[] = $books['voids'][$voidType][$id]['date'] ?? null;

                foreach ($fromType === null ? [] : $books['by']['applied_from']["{$fromType}:{$id}"] ?? [] as $application) {
                    $dates[] = $application['date'];
                }
            }
        }

        foreach ($books['by']['receivables'][$contact] ?? [] as [$lineDate]) {
            $dates[] = $lineDate;
        }

        $dates = array_values(array_unique(array_filter($dates, static fn (?string $date): bool => $date !== null)));
        sort($dates);

        return $dates;
    }

    /** @return list<int> every contact that has a document or a receivables line */
    protected function customersInTheBooks(array $books): array
    {
        $ids = [];

        foreach (['invoices', 'credit_notes', 'payments', 'refunds', 'receivables'] as $index) {
            foreach (array_keys($books['by'][$index]) as $contact) {
                if ($contact !== 0) {
                    $ids[$contact] = true;
                }
            }
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /** @param array<string, mixed> $books */
    protected function assertReceivablesByCustomerAreOpenInvoicesLessCredit(array $books, string $context = ''): void
    {
        if ($books['start'] === null) {
            return;
        }

        foreach ($this->customersInTheBooks($books) as $contact) {
            $dates = [$books['start'], ...array_filter($this->customerDates($books, $contact), static fn (string $date): bool => $date > $books['start'])];

            foreach ($dates as $date) {
                $figures = $this->customerFiguresOn($books, $contact, $date);
                $this->assertSame($figures['ledger'], $figures['open'] - $figures['credit'], sprintf(
                    'invariant receivables-by-customer: contact %d on %s: the ledger holds %d, open invoices %d less credit %d %s',
                    $contact, $date, $figures['ledger'], $figures['open'], $figures['credit'], $context,
                ));
            }
        }
    }

    // ---- Applications in bounds ----------------------------------------------------------------------

    /** @param array<string, mixed> $books */
    protected function assertAppliedAmountsStayInBounds(array $books, string $context = ''): void
    {
        $byInvoice = [];
        $byFrom = [];

        foreach ($books['applications'] as $id => $application) {
            $byInvoice[$application['invoice']][] = $application;
            $byFrom[implode(':', $application['from'])][] = $application;

            if ($application['releases'] !== null) {
                $released = $books['applications'][$application['releases']] ?? null;
                $this->assertNotNull($released, "invariant releases: application {$id} releases one that exists {$context}");
                $this->assertSame([$released['invoice'], $released['from'], -$released['amount']], [$application['invoice'], $application['from'], $application['amount']], "invariant releases: application {$id} turns around application {$application['releases']} exactly {$context}");
                $this->assertGreaterThanOrEqual($released['date'], $application['date'], "invariant releases: application {$id} is dated on or after what it releases {$context}");
                $this->assertNull($released['releases'], "invariant releases: a release is never released {$context}");
            } else {
                $this->assertGreaterThan(0, $application['amount'], "invariant releases: application {$id} applies more than nothing {$context}");
            }
        }

        $releases = array_filter(array_column($books['applications'], 'releases'), static fn (?int $id): bool => $id !== null);
        $this->assertSame(count($releases), count(array_unique($releases)), "invariant releases: each application is released at most once {$context}");

        foreach ($byInvoice as $invoiceId => $applications) {
            $total = $books['invoices'][$invoiceId]['total'];

            foreach (array_unique(array_column($applications, 'date')) as $date) {
                $applied = array_sum(array_map(static fn (array $application): int => $application['date'] <= $date ? $application['amount'] : 0, $applications));
                $this->assertTrue($applied >= 0 && $applied <= $total, "invariant applied-in-bounds: invoice {$books['invoices'][$invoiceId]['number']} has {$applied} applied on {$date}, between 0 and its total {$total} {$context}");
            }
        }

        // A payment's or credit note's applications and refunds drawn from it stay between zero and its amount.
        $sources = [];

        foreach ($books['payments'] as $id => $payment) {
            $sources["payment:{$id}"] = [$payment['amount'], $payment['date']];
        }

        foreach ($books['credit_notes'] as $id => $note) {
            $sources["credit_note:{$id}"] = [$note['total'], $note['date']];
        }

        $draws = [];

        foreach ($books['draws'] as $draw) {
            $draws[implode(':', $draw['from'])][] = $draw;
        }

        foreach ($sources as $key => [$amount, $sourceDate]) {
            $dates = [$sourceDate, ...array_column($byFrom[$key] ?? [], 'date')];

            foreach ($draws[$key] ?? [] as $draw) {
                $dates[] = $books['refunds'][$draw['refund']]['date'];
                $dates[] = $books['voids']['customer_refund'][$draw['refund']]['date'] ?? $sourceDate;
            }

            foreach (array_unique($dates) as $date) {
                $used = array_sum(array_map(static fn (array $application): int => $application['date'] <= $date ? $application['amount'] : 0, $byFrom[$key] ?? []));
                $this->assertTrue($used >= 0 && $used <= $amount, "invariant applied-in-bounds: {$key} has applied {$used} on {$date}, between 0 and its amount {$amount} {$context}");

                foreach ($draws[$key] ?? [] as $draw) {
                    $refund = $books['refunds'][$draw['refund']];
                    $void = $books['voids']['customer_refund'][$draw['refund']] ?? null;
                    $used += $refund['date'] <= $date && ($void === null || $void['date'] > $date) ? $draw['amount'] : 0;
                }

                $this->assertTrue($used >= 0 && $used <= $amount, "invariant applied-in-bounds: {$key} has applied and refunded {$used} on {$date}, between 0 and its amount {$amount} {$context}");
            }
        }

        // Each refund drew exactly its amount from the customer's own credits.
        foreach ($books['refunds'] as $id => $refund) {
            $drawn = 0;

            foreach ($books['draws'] as $draw) {
                if ($draw['refund'] === $id) {
                    $drawn += $draw['amount'];
                    $source = $draw['from'][0] === 'payment' ? $books['payments'][$draw['from'][1]] : $books['credit_notes'][$draw['from'][1]];
                    $this->assertSame($refund['contact'], $source['contact'], "invariant refund-draws: refund {$id} draws from its own customer's credit {$context}");
                    $this->assertLessThanOrEqual($refund['date'], $source['date'], "invariant refund-draws: refund {$id} draws from a credit dated on or before it {$context}");
                }
            }

            $this->assertSame($refund['amount'], $drawn, "invariant refund-draws: refund {$id} drew exactly its amount {$context}");
        }

        // No customer's credit is ever below zero.
        foreach ($this->customersInTheBooks($books) as $contact) {
            foreach ($this->customerDates($books, $contact) as $date) {
                $credit = $this->creditWorkedHere($books, $contact, $date);
                $this->assertGreaterThanOrEqual(0, $credit, "invariant credit-not-below-zero: contact {$contact} has {$credit} of credit on {$date} {$context}");
            }
        }
    }

    // ---- The aging and the tax summary -------------------------------------------------------------

    /** @return list<string> the month ends from the invoicing start date's month (or the first after $after) to the last date in the books */
    protected function monthEnds(array $books, ?string $after = null): array
    {
        if ($books['start'] === null) {
            return [];
        }

        $last = $books['start'];

        foreach (['invoices', 'credit_notes', 'payments', 'refunds', 'write_offs', 'applications'] as $table) {
            foreach ($books[$table] as $row) {
                $last = max($last, $row['date']);
            }
        }

        foreach ($books['voids'] as $voids) {
            foreach ($voids as $void) {
                $last = max($last, $void['date']);
            }
        }

        $ends = [];

        for ($end = Dates::monthEnd($books['start']); $end <= Dates::monthEnd($last); $end = Dates::monthEnd(Dates::addDays($end, 1))) {
            if ($after === null || $end > $after) {
                $ends[] = $end;
            }
        }

        return $ends;
    }

    /** @param array<string, mixed> $books */
    protected function assertTheAgingTotalsEqualReceivables(array $books, string $context = '', ?string $monthEndsAfter = null): void
    {
        $receivables = $books['roles']['receivables'] ?? null;

        foreach ($this->monthEnds($books, $monthEndsAfter) as $end) {
            $aging = app(Receivables::class)->agingOn($end);
            $ledger = 0;

            foreach ($books['lines'] as $lines) {
                foreach ($lines as [$account, $amount, , $lineDate]) {
                    $ledger += $account === $receivables && $lineDate <= $end ? $amount : 0;
                }
            }

            $this->assertSame($ledger, $aging->totals['total_minor'], "invariant aging-equals-receivables: the aging's total on {$end} equals receivables {$ledger} {$context}");
            $this->assertSame($ledger, $aging->receivablesMinor, "invariant aging-equals-receivables: the aging reads receivables on {$end} as the ledger holds them {$context}");

            foreach ($aging->customers as $row) {
                $figures = $this->customerFiguresOn($books, (int) $row['contact_id'], $end);
                $this->assertSame([$figures['ledger'], -$figures['credit']], [$row['total_minor'], $row['credit_minor']], "invariant aging-equals-receivables: contact {$row['contact_id']}'s aging total and credit on {$end} {$context}");
            }

            // Each open invoice, with its open balance, in the bucket its days past due give, worked here.
            $mine = [];

            foreach ($books['invoices'] as $id => $invoice) {
                $open = $this->openWorkedHere($books, $id, $end);

                if ($open !== 0) {
                    $days = max(0, intdiv(Dates::parse($end)->getTimestamp() - Dates::parse($invoice['due'])->getTimestamp(), 86400));
                    $bucket = match (true) {
                        $days === 0 => 'current',
                        $days <= 30 => '1-30',
                        $days <= 60 => '31-60',
                        $days <= 90 => '61-90',
                        default => 'over-90',
                    };
                    $mine[$id] = [$open, $bucket, $days];
                }
            }

            $theirs = [];

            foreach ($aging->invoices as $invoice) {
                $theirs[(int) $invoice['invoice_id']] = [(int) $invoice['open_minor'], (string) $invoice['bucket'], (int) $invoice['days_past_due']];
            }

            ksort($theirs);
            $this->assertSame($mine, $theirs, "invariant aging-buckets: the open invoices on {$end}, their open balances, buckets and days past due {$context}");
        }
    }

    /** @param array<string, mixed> $books */
    protected function assertTaxChargedEqualsTheTaxAccountsMovement(array $books, string $context = '', ?string $monthEndsAfter = null): void
    {
        $tax = $books['roles']['sales_tax_payable'] ?? null;
        $documentSources = ['invoice', 'credit_note', 'customer_payment', 'customer_refund', 'write_off'];
        $ends = $this->monthEnds($books, $monthEndsAfter);

        foreach ($ends as $end) {
            $from = substr($end, 0, 8).'01';
            $net = ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0];
            $add = static function (array $document, int $sign) use (&$net): void {
                $net['taxable'] += $sign * $document['taxable'];
                $net['exempt'] += $sign * $document['exempt_amount'];
                $net['non_taxable'] += $sign * ($document['subtotal'] - $document['taxable'] - $document['exempt_amount']);
                $net['tax'] += $sign * $document['tax'];
            };
            $in = static fn (?string $date): bool => $date !== null && $date >= $from && $date <= $end;

            foreach ($books['invoices'] as $id => $invoice) {
                if ($invoice['kind'] === 'invoice') {
                    $in($invoice['date']) && $add($invoice, 1);
                    $in($books['voids']['invoice'][$id]['date'] ?? null) && $add($invoice, -1);
                }
            }

            foreach ($books['credit_notes'] as $id => $note) {
                if ($note['kind'] === 'credit_note') {
                    $in($note['date']) && $add($note, -1);
                    $in($books['voids']['credit_note'][$id]['date'] ?? null) && $add($note, 1);
                }
            }

            $moved = 0;

            foreach ($books['lines'] as $entryId => $lines) {
                $entry = $books['entries'][$entryId];
                $source = $entry['reverses'] === null ? $entry['source'][0] : $books['entries'][$entry['reverses']]['source'][0];

                foreach ($lines as [$account, $amount, , $lineDate]) {
                    if ($account === $tax && $in($lineDate) && in_array($source, $documentSources, true)) {
                        $moved -= $amount;
                    }
                }
            }

            $this->assertSame($net['tax'], $moved, "invariant tax-equals-account: tax charged {$net['tax']} from {$from} to {$end} equals the tax account's movement from documents {$moved} {$context}");

            $summary = app(SalesTaxSummary::class)->between($from, $end);
            $this->assertSame([$net, $moved, true], [$summary['net'], $summary['account_moved_by_documents'], $summary['agrees']], "invariant tax-summary: the sales tax summary from {$from} to {$end} says the same figures {$context}");
        }
    }

    // ---- Stored PDFs and numbers -----------------------------------------------------------------------

    /** @param array<string, mixed> $books */
    protected function assertEveryStoredPdfMatchesItsChecksum(array $books, string $context = ''): void
    {
        $store = DocumentStore::store();
        $kept = [];

        foreach (['invoices', 'credit_notes'] as $table) {
            foreach ($books[$table] as $document) {
                if ($document['kind'] === 'carried_in') {
                    continue;
                }

                $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $document['pdf'], "invariant stored-pdf: {$document['number']} keeps a SHA-256 {$context}");
                $path = $store->path((string) $document['pdf']);
                $this->assertFileExists($path, "invariant stored-pdf: {$document['number']}'s PDF is stored {$context}");
                $this->assertSame($document['pdf'], hash_file('sha256', $path), "invariant stored-pdf: {$document['number']}'s stored PDF matches its kept SHA-256 {$context}");
                $kept[$document['pdf']] = true;
            }
        }

        // An issued estimate keeps its PDF in the same store (its own rules are the estimates' tests').
        foreach (Schema::hasTable('estimates') ? DB::table('estimates')->pluck('pdf_sha256') : [] as $pdf) {
            $kept[$pdf] = true;
        }

        $stored = $store->hashes();
        sort($stored);
        $kept = array_keys($kept);
        sort($kept);
        $this->assertSame($kept, $stored, "invariant stored-pdf: the documents store holds exactly the PDFs documents keep, nothing a refusal left {$context}");
    }

    /** @param array<string, mixed> $books */
    protected function assertDocumentNumbersAreGapless(array $books, string $context = ''): void
    {
        $numbered = [
            'invoice' => array_column(array_filter($books['invoices'], static fn (array $invoice): bool => $invoice['kind'] === 'invoice'), 'number'),
            'credit_note' => array_column(array_filter($books['credit_notes'], static fn (array $note): bool => $note['kind'] === 'credit_note'), 'number'),
            'carried_in_credit' => array_column(array_filter($books['credit_notes'], static fn (array $note): bool => $note['kind'] === 'carried_in'), 'number'),
        ];

        foreach ($numbered as $key => $numbers) {
            $sequence = $books['sequences'][$key][0] ?? null;

            if ($numbers === []) {
                continue;
            }

            $this->assertNotNull($sequence, "invariant document-numbers: the {$key} sequence exists {$context}");
            $found = [];

            foreach ($numbers as $number) {
                $this->assertSame(1, preg_match('/^'.preg_quote($sequence['prefix'], '/').'(\d+)$/', $number, $match), "invariant document-numbers: {$number} is a {$key} number {$context}");
                $this->assertGreaterThanOrEqual($sequence['padding'], strlen($match[1]), "invariant document-numbers: {$number} is padded {$context}");
                $found[] = (int) $match[1];
            }

            $this->assertSame(count($found), count(array_unique($found)), "invariant document-numbers: no {$key} number is given twice {$context}");
            $this->assertSame($found, range(min($found), $sequence['next'] - 1), "invariant document-numbers: the {$key} numbers run from the first to the next less one, in order, with no gap {$context}");
        }
    }

    // ---- Nothing written ---------------------------------------------------------------------------------

    /**
     * Every row of every table, in a fixed order, and every stored file.
     *
     * @return array<string, mixed>
     */
    protected function invoicingSnapshot(): array
    {
        $snapshot = [];

        foreach (self::allTables() as $table) {
            $rows = DB::table($table)->get()->map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $snapshot[$table] = $rows;
        }

        $files = DocumentStore::store()->hashes();
        sort($files);
        $snapshot['files in the documents store'] = $files;

        return $snapshot;
    }

    /** A refusal writes nothing at all: no row in any table changes, no number is taken, no file is stored. */
    protected function assertNothingAtAllWritten(array $before, string $context = ''): void
    {
        $after = $this->invoicingSnapshot();

        foreach ($before as $table => $rows) {
            $this->assertSame($rows, $after[$table], "invariant refusal-writes-nothing: {$table} is unchanged {$context}");
        }
    }

    /** @return list<string> */
    private static function allTables(): array
    {
        $names = array_map(static fn (array $table): string => (string) $table['name'], Schema::getTables());
        sort($names);

        return array_values(array_filter($names, static fn (string $name): bool => ! str_starts_with($name, 'sqlite_')));
    }
}
