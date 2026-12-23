<?php

/*
 * Larkspur Piano Service, August and September 2027: the bank fixture's
 * expected figures, worked out from bank.json, the statement files in files/
 * and the three fixtures it continues (../LarkspurYear/year.json,
 * ../LarkspurInvoicing/invoicing.json and ../LarkspurExpenses/expenses.json;
 * their expected.json files are only compared with, never used to work a
 * figure). BOOKS_0.9_BANK_IMPORT_PLAN.md, section L. The business, the bank
 * and every figure are SYNTHETIC.
 *
 * Like the scripts beside it, this one uses none of Books' classes, no
 * framework and no Composer autoload, so it cannot share a mistake with the
 * engine it checks. It does not load the other three scripts: it posts the
 * year, the invoicing period and the expenses period again with its own code,
 * and it reads the statement files with small readers of its own. Money is
 * whole cents in PHP integers and no float appears: an amount in a file is
 * read as digits.
 *
 *     php tests/Support/LarkspurBank/expectations.php                      writes expected.json
 *     php tests/Support/LarkspurBank/expectations.php --check              fails if expected.json is stale or a check fails
 *     php tests/Support/LarkspurBank/expectations.php --support=DIR        reads LarkspurYear, LarkspurInvoicing and LarkspurExpenses from DIR
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules: the earlier fixtures' for the ledger, invoices, payments,
 * expenses and transfers; and the bank plan's sections B to J and M on Tony's
 * approval of T1 to T26, with rulings R1 to R24 of December 23, 2026:
 *
 * - B1 A file is told by its content and refused whole, with one reason, when
 *   it cannot be read or is not the account's or its kind's (section B, R7).
 * - B2 A bank line's amount is plus when it raises the ledger account's debit
 *   side, on a card too; a card's balance is typed as owed (section C).
 * - B3 Which lines are new: the bank's id with date and amount, or counted
 *   date, amount, words and check number; what looks alike is shown and not
 *   ticked; each line in one group, six counts with what the person left out
 *   (section D, R4, R6). Nothing brought in writes no row (R5).
 * - B4 A match is a group on one account with equal sums; no line is in two
 *   standing matches; taking one off writes a removal (section E). A line
 *   settled at the start is in none (R12); money lines alone may be a group
 *   when they sum to zero, with a reason (R13a).
 * - B5 A document recorded from a bank line is the one its form would record,
 *   with the match; its key holds the line, the kind and the attempt (E).
 * - B6 A deposit: the bank up by the total, undeposited funds down by each
 *   payment, then the other lines (section G).
 * - B7 A bank start: the books' balance less what is outstanding is the bank's
 *   (section H).
 * - B8 A statement is finished when every line is matched and the start plus
 *   the lines is the closing balance; closing = books - outstanding +
 *   straddling (section I, R1).
 * - B9 What is matched, settled or reconciled is not reversed, except by the
 *   returned-payment door, which voids the payment and matches the void or a
 *   deposit row of kind return to the bank's line (section J). A return, and
 *   a deposit under one, is not voided (R15).
 *
 * Every invariant is checked here, not assumed; a failed check is listed in
 * expected.json under "checks".
 */

$larkspurBankSupportDir = __DIR__.'/..'; // Where the three earlier fixtures' folders are.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--support=')) {
            $larkspurBankSupportDir = substr($arg, 10);
        }
    }
}

$larkspurBank = (static function (string $supportDir): array {
    $read = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $y = $read($supportDir.'/LarkspurYear/year.json');
    $v = $read($supportDir.'/LarkspurInvoicing/invoicing.json');
    $x = $read($supportDir.'/LarkspurExpenses/expenses.json');
    $b = $read(__DIR__.'/bank.json');
    $oldYear = $read($supportDir.'/LarkspurYear/expected.json'); // These three are compared with; never used to work a figure.
    $oldInv = $read($supportDir.'/LarkspurInvoicing/expected.json');
    $oldExp = $read($supportDir.'/LarkspurExpenses/expected.json');

    $checks = [];
    $check = static function (string $name, bool $ok) use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok];
    };

    // ---------------------------------------------------------------- arithmetic and dates
    $utc = new DateTimeZone('UTC');
    $addDays = static fn (string $d, int $n): string => (new DateTimeImmutable($d, $utc))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $days = static function (string $from, string $to) use ($addDays): array {
        $out = [];
        for ($d = $from; $d <= $to; $d = $addDays($d, 1)) {
            $out[] = $d;
        }

        return $out;
    };
    $longDate = static fn (string $d): string => (new DateTimeImmutable($d, $utc))->format('F j, Y');
    $halfUp = static fn (int $n, int $d): int => $n < 0 ? -intdiv(2 * -$n + $d, 2 * $d) : intdiv(2 * $n + $d, 2 * $d); // n / d, half away from zero.

    // ---------------------------------------------------------------- the chart and the contacts
    $accounts = [];
    foreach ([$y['accounts'], $v['setup']['new_accounts'], $x['setup']['new_accounts']] as $list) {
        foreach ($list as $a) {
            $accounts[(string) $a['code']] = $a + ['role' => null];
        }
    }
    ksort($accounts, SORT_STRING);
    $role = [];
    foreach ($accounts as $code => $a) {
        if ($a['role'] !== null) {
            $role[$a['role']] = (string) $code;
        }
    }
    [$AR, $AP, $TAX, $RE, $UF] = [$role['receivables'], $role['payables'], $role['sales_tax_payable'], $role['retained_earnings'], $role['undeposited_funds']];
    $isBank = static fn (string $code): bool => in_array($accounts[$code]['subtype'], ['bank', 'credit_card'], true);
    $isPl = static fn (string $code): bool => in_array($accounts[$code]['type'], ['income', 'expense'], true);
    $acctLabel = static fn (string $code): string => $code.' '.$accounts[$code]['name'];
    $contacts = array_column([...$y['contacts'], ...$x['setup']['new_vendors']], null, 'key');
    $cname = static fn (?string $k): ?string => $k === null ? null : $contacts[$k]['name'];
    $customers = array_column($v['setup']['customers'], null, 'contact');

    // ---------------------------------------------------------------- the ledger
    $entries = [];
    $numbers = [];
    $lock = null;
    $seqDefs = $y['conventions']['sequences'];
    $seqFor = $y['conventions']['sequence_for_kind'] + $v['conventions']['sequence_for_kind'] + $x['conventions']['sequence_for_kind'] + $b['conventions']['sequence_for_kind'];
    $post = static function (string $kind, string $date, string $postedOn, array $source, string $memo, ?array $lines, ?int $reverses, string $key, ?string $document = null) use (&$entries, &$numbers, &$lock, $seqDefs, $seqFor, $accounts, $AR, $AP, $check): int {
        if ($kind === 'reversal') {
            $lines = array_map(static fn (array $l): array => ['amount' => -$l['amount']] + $l, $entries[$reverses]['lines']);
        }
        $out = [];
        $sound = count($lines) >= 2;
        foreach (array_values($lines) as $i => $l) {
            $out[] = ['line_no' => $i + 1, 'account' => (string) $l['account'], 'amount' => $l['amount'], 'contact' => $l['contact'] ?? null, 'memo' => $l['memo'] ?? null];
            $sound = $sound && $l['amount'] !== 0 && isset($accounts[$l['account']]) && (! in_array((string) $l['account'], [$AR, $AP], true) || ($l['contact'] ?? null) !== null);
        }
        $check('entry '.$key.' balances, has two lines or more, none of zero, and names a contact where it must', $sound && array_sum(array_column($out, 'amount')) === 0);
        $check('entry '.$key.' is dated after the lock and reverses nothing twice', ($lock === null || $date > $lock) && ($reverses === null || ($entries[$reverses]['reversed_by'] === null && $date >= $entries[$reverses]['date'])));
        $id = count($entries) + 1;
        $seq = $seqFor[$kind];
        $n = $numbers[$seq] = ($numbers[$seq] ?? 0) + 1;
        $entries[$id] = [
            'id' => $id, 'key' => $key, 'number' => $seqDefs[$seq]['prefix'].str_pad((string) $n, $seqDefs[$seq]['padding'], '0', STR_PAD_LEFT),
            'kind' => $kind, 'date' => $date, 'posted_on' => $postedOn, 'source' => $source, 'memo' => $memo,
            'reverses' => $reverses, 'reversed_by' => null, 'lines' => $out, 'document' => $document,
        ];
        if ($reverses !== null) {
            $entries[$reverses]['reversed_by'] = $id;
        }

        return $id;
    };

    // ---------------------------------------------------------------- the state: 0.7's and 0.8's documents, and 0.9's bank tables
    $D = [
        'ids' => [], 'invoices' => [], 'credit_notes' => [], 'payments' => [], 'refunds' => [], 'write_offs' => [], 'expenses' => [], 'transfers' => [], 'deposits' => [], 'voids' => [],
        'apps' => [], 'credits_in' => [], 'rates' => $v['setup']['tax_rates'], 'next_invoice' => 1045, 'next_credit_note' => 1,
        'starts' => [], 'start_items' => [], 'imports' => [], 'import_removals' => [], 'lines' => [], 'matches' => [], 'match_removals' => [], 'reconciliations' => [], 'rules' => [],
        'csv_answers_kept' => [], 'account_keys' => [], 'done' => [], 'request_keys' => [],
    ];
    $nextId = static function (string $table) use (&$D): int {
        return $D['ids'][$table] = ($D['ids'][$table] ?? 0) + 1;
    };
    foreach ($v['setup']['carried_in'] as $c) {
        $D['invoices'][$c['key']] = ['id' => $nextId('invoices'), 'number' => $c['old_number'], 'contact' => $c['contact'], 'date' => $c['issue_date'], 'due_date' => $c['due_date'], 'total' => $c['amount'], 'entry' => null];
    }
    foreach ($v['setup']['carried_in_credits'] as $c) {
        $nextId('credit_notes');
        $D['credits_in'][] = $c;
    }
    $D['ids']['invoice_drafts'] = 0;

    // ---------------------------------------------------------------- invoices, payments and their applications (0.7's rules, worked again)
    $voidOf = static function (string $key, ?string $date = null) use (&$D): ?array {
        foreach ($D['voids'] as $q) {
            if ($q['document'] === $key && ($date === null || $q['date'] <= $date)) {
                return $q;
            }
        }

        return null;
    };
    $openOn = static function (string $inv, ?string $date = null) use (&$D, $voidOf): int {
        if ($voidOf($inv, $date) !== null) {
            return 0;
        }
        $t = $D['invoices'][$inv]['total'];
        foreach ($D['apps'] as $a) {
            $t -= $a['invoice'] === $inv && ($date === null || $a['date'] <= $date) ? $a['amount'] : 0;
        }

        return $t;
    };
    $apply = static function (string $inv, string $from, ?string $document, int $amount, string $date) use (&$D): void {
        $D['apps'][] = ['invoice' => $inv, 'from' => $from, 'document' => $document, 'amount' => $amount, 'date' => $date];
    };
    // Receivables by customer from the documents: open invoices, less what each customer paid or was credited and has not applied.
    $arFromDocuments = static function (string $date) use (&$D, $openOn, $voidOf): array {
        $t = [];
        $add = static function (string $c, int $a) use (&$t): void {
            $t[$c] = ($t[$c] ?? 0) + $a;
        };
        foreach ($D['invoices'] as $k => $i) {
            if ($i['date'] <= $date) {
                $add($i['contact'], $openOn($k, $date));
            }
        }
        foreach (['payments' => -1, 'credit_notes' => -1, 'refunds' => 1] as $table => $sign) {
            foreach ($D[$table] as $k => $d) {
                if ($d['date'] <= $date && $voidOf($k, $date) === null) {
                    $add($d['contact'], $sign * $d['amount']);
                }
            }
        }
        foreach ($D['credits_in'] as $c) {
            $add($c['contact'], $c['date'] <= $date ? -$c['amount'] : 0);
        }
        foreach ($D['apps'] as $a) {
            // Applied credit is not credit any more; a write-off was never credit.
            $add($D['invoices'][$a['invoice']]['contact'], $a['from'] !== 'write_off' && $a['date'] <= $date ? $a['amount'] : 0);
        }
        $t = array_filter($t);
        ksort($t);

        return $t;
    };
    $ledgerBy = static function (string $account, string $date) use (&$entries): array {
        $t = [];
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                if ($l['account'] === $account && $e['date'] <= $date) {
                    $t[$l['contact'] ?? ''] = ($t[$l['contact'] ?? ''] ?? 0) + $l['amount'];
                }
            }
        }
        $t = array_filter($t);
        ksort($t);

        return $t;
    };
    $vm = $v['conventions']['memos'];
    $xm = $x['conventions']['memos'];
    $bm = $b['conventions']['memos'];
    $ref = static fn (?string $method, ?string $reference): string => ($method === null ? ($reference === null ? '' : ', ') : ', '.$x['conventions']['method_labels'][$method].($reference === null ? '' : ' ')).($reference ?? '');
    $lineAmounts = static function (array $lines) use ($halfUp): array {
        $out = [];
        foreach ($lines as $i => $l) {
            [$whole, $part] = explode('.', $l['quantity']);
            $out[] = ['line_no' => $i + 1, 'description' => $l['description'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'amount' => $halfUp(((int) $whole * 10000 + (int) $part) * $l['unit_price'], 10000), 'account' => $l['account'], 'taxable' => $l['taxable']];
        }

        return $out;
    };
    $totals = static function (array $lines, bool $exempt, ?int $rate, ?int $taxLeft = null) use ($halfUp): array {
        $by = [];
        $sub = $taxable = 0;
        foreach ($lines as $l) {
            $by[$l['account']] = ($by[$l['account']] ?? 0) + $l['amount'];
            $sub += $l['amount'];
            $taxable += $l['taxable'] && ! $exempt ? $l['amount'] : 0;
        }
        ksort($by, SORT_STRING);
        $tax = $halfUp($taxable * ($rate ?? 0), 1000000);
        $tax = $taxLeft === null ? $tax : min($tax, $taxLeft);

        return [$by, $sub, $tax, $sub + $tax];
    };

    // The kinds of entry the three earlier stories and this one record with forms the app already has.
    $record = [];
    $record['invoice'] = static function (array $ev) use (&$D, $nextId, $post, $lineAmounts, $totals, $customers, $vm, $cname, $addDays, $v, $AR, $TAX): void {
        $rate = null;
        foreach ($D['rates'] as $r) {
            if ($r['starts_on'] <= $ev['date'] && $r['entered_on'] <= $ev['done_on'] && ($rate === null || $r['starts_on'] > $rate['starts_on'])) {
                $rate = $r;
            }
        }
        $lines = $lineAmounts($ev['lines']);
        [$by, $sub, $tax, $total] = $totals($lines, $customers[$ev['contact']]['tax_exempt'], $rate['rate_millionths']);
        $id = $nextId('invoices');
        $number = 'INV-'.$D['next_invoice']++;
        $el = [['account' => $AR, 'amount' => $total, 'contact' => $ev['contact']]];
        foreach ($by as $code => $a) {
            $el[] = ['account' => (string) $code, 'amount' => -$a];
        }
        if ($tax !== 0) {
            $el[] = ['account' => $TAX, 'amount' => -$tax];
        }
        $entry = $post('invoice', $ev['date'], $ev['done_on'], ['type' => 'invoice', 'id' => $id, 'event' => 'issued'], strtr($vm['invoice'], ['{number}' => $number, '{customer}' => $cname($ev['contact'])]), $el, null, $ev['key'], $number);
        $terms = $customers[$ev['contact']]['terms_days'] ?? $v['setup']['default_terms_days'];
        $D['ids']['invoice_drafts'] = max($D['ids']['invoice_drafts'], $ev['draft']);
        $D['invoices'][$ev['key']] = ['id' => $id, 'number' => $number, 'draft' => $ev['draft'], 'contact' => $ev['contact'], 'date' => $ev['date'], 'due_date' => $addDays($ev['date'], $terms), 'lines' => $lines, 'subtotal' => $sub, 'tax' => $tax, 'rate' => $rate['rate_millionths'], 'total' => $total, 'entry' => $entry];
    };
    $record['payment'] = static function (array $ev) use (&$D, $nextId, $post, $vm, $ref, $cname, $openOn, $apply, $accounts, $check, $AR, $UF): void {
        $sum = 0;
        $within = true;
        foreach ($ev['applications'] as $a) {
            $within = $within && $a['amount'] > 0 && $a['amount'] <= $openOn($a['invoice']) && $D['invoices'][$a['invoice']]['contact'] === $ev['contact'];
            $sum += $a['amount'];
        }
        $check('payment '.$ev['key'].': into a bank account or undeposited funds, applied within the customer\'s open invoices, any rest kept as credit', ($accounts[$ev['account']]['subtype'] === 'bank' || $ev['account'] === $UF) && $within && ($sum === $ev['amount'] || ($sum < $ev['amount'] && $ev['keep_credit'])));
        $id = $nextId('customer_payments');
        $entry = $post('customer_payment', $ev['date'], $ev['done_on'], ['type' => 'customer_payment', 'id' => $id, 'event' => 'received'], strtr($vm['customer_payment'], ['{customer}' => $cname($ev['contact']), '{ref}' => $ref($ev['method'], $ev['reference'])]), [
            ['account' => $ev['account'], 'amount' => $ev['amount']],
            ['account' => $AR, 'amount' => -$ev['amount'], 'contact' => $ev['contact']],
        ], null, $ev['key']);
        $D['payments'][$ev['key']] = ['id' => $id, 'entry' => $entry] + array_intersect_key($ev, array_flip(['contact', 'date', 'amount', 'method', 'reference', 'account', 'keep_credit', 'done_on']));
        foreach ($ev['applications'] as $a) {
            $apply($a['invoice'], 'payment', $ev['key'], $a['amount'], $ev['date']);
        }
    };
    $record['refund'] = static function (array $ev) use (&$D, $nextId, $post, $vm, $ref, $cname, $AR): void {
        $id = $nextId('customer_refunds');
        $entry = $post('customer_refund', $ev['date'], $ev['done_on'], ['type' => 'customer_refund', 'id' => $id, 'event' => 'paid'], strtr($vm['customer_refund'], ['{customer}' => $cname($ev['contact']), '{ref}' => $ref($ev['method'], $ev['reference'])]), [
            ['account' => $AR, 'amount' => $ev['amount'], 'contact' => $ev['contact']],
            ['account' => $ev['account'], 'amount' => -$ev['amount']],
        ], null, $ev['key']);
        $D['refunds'][$ev['key']] = ['id' => $id, 'contact' => $ev['contact'], 'date' => $ev['date'], 'amount' => $ev['amount'], 'entry' => $entry];
    };
    $record['credit_note'] = static function (array $ev) use (&$D, $nextId, $post, $lineAmounts, $totals, $vm, $cname, $openOn, $apply, $AR, $TAX): void {
        $inv = $D['invoices'][$ev['invoice']];
        [$by, , $tax, $total] = $totals($lineAmounts($ev['lines']), false, $inv['rate'], $inv['tax']);
        $id = $nextId('credit_notes');
        $number = 'CN-'.str_pad((string) $D['next_credit_note']++, 4, '0', STR_PAD_LEFT);
        $el = [];
        foreach ($by as $code => $a) {
            $el[] = ['account' => (string) $code, 'amount' => $a];
        }
        if ($tax !== 0) {
            $el[] = ['account' => $TAX, 'amount' => $tax];
        }
        $el[] = ['account' => $AR, 'amount' => -$total, 'contact' => $inv['contact']];
        $entry = $post('credit_note', $ev['date'], $ev['done_on'], ['type' => 'credit_note', 'id' => $id, 'event' => 'issued'], strtr($vm['credit_note'], ['{number}' => $number, '{invoice}' => $inv['number'], '{customer}' => $cname($inv['contact'])]), $el, null, $ev['key'], $number);
        $D['credit_notes'][$ev['key']] = ['id' => $id, 'contact' => $inv['contact'], 'date' => $ev['date'], 'amount' => $total, 'entry' => $entry];
        $apply($ev['invoice'], 'credit_note', $ev['key'], min($total, $openOn($ev['invoice'])), $ev['date']);
    };
    $record['write_off'] = static function (array $ev) use (&$D, $nextId, $post, $vm, $cname, $openOn, $apply, $AR): void {
        $inv = $D['invoices'][$ev['invoice']];
        $amount = $openOn($ev['invoice']);
        $id = $nextId('write_offs');
        $entry = $post('write_off', $ev['date'], $ev['done_on'], ['type' => 'write_off', 'id' => $id, 'event' => 'written_off'], strtr($vm['write_off'], ['{invoice}' => $inv['number'], '{customer}' => $cname($inv['contact'])]), [
            ['account' => $ev['account'], 'amount' => $amount],
            ['account' => $AR, 'amount' => -$amount, 'contact' => $inv['contact']],
        ], null, $ev['key']);
        $D['write_offs'][$ev['key']] = ['id' => $id, 'entry' => $entry];
        $apply($ev['invoice'], 'write_off', $ev['key'], $amount, $ev['date']);
    };
    $record['apply_credit'] = static function (array $ev) use ($apply): void {
        foreach ($ev['applications'] as $a) {
            $apply($a['invoice'], 'credit', null, $a['amount'], $ev['date']);
        }
    };
    $record['tax_rate'] = static function (array $ev) use (&$D): void {
        $D['rates'][] = $ev['rate'] + ['entered_on' => $ev['date']];
    };
    $record['receipt'] = static function (array $ev): void {}; // Posts nothing, and 0.9 does not look at receipts.
    $record['journal'] = static function (array $ev) use (&$D, $post): void {
        $post('journal', $ev['date'], $ev['done_on'], ['type' => 'journal_draft', 'id' => $ev['draft'], 'event' => 'posted'], $ev['memo'], $ev['lines'], null, $ev['key']);
        $D['ids']['journal_drafts'] = $ev['draft'];
    };
    foreach (['expense' => 'paid', 'vendor_refund' => 'refunded', 'sales_tax_payment' => 'paid'] as $kind => $sourceEvent) {
        $record[$kind] = static function (array $ev) use ($kind, $sourceEvent, &$D, $nextId, $post, $xm, $ref, $cname, $longDate, $isBank, $check, $AR, $TAX, $UF): void {
            $sign = $kind === 'vendor_refund' ? 1 : -1; // The money line's: a refund puts money in.
            $money = $kind === 'vendor_refund' ? $ev['paid_into'] : $ev['paid_from'];
            $lines = $kind === 'sales_tax_payment' ? [['account' => $TAX, 'amount' => $ev['tax_paid_over'], 'memo' => null], ...$ev['lines']] : $ev['lines'];
            $allowed = array_filter($lines, static fn (array $l): bool => $isBank($l['account']) || $l['account'] === $AR || $l['account'] === $UF || ($l['account'] === $TAX && $kind !== 'sales_tax_payment')) === [];
            $check('document '.$ev['key'].': from or into a bank or card account, its lines on accounts they may name and adding up to its amount', $isBank($money) && $allowed && $ev['amount'] > 0 && array_sum(array_column($lines, 'amount')) === $ev['amount']);
            if (($ev['refunds'] ?? null) !== null) {
                $check('refund '.$ev['key'].' is the same vendor\'s and not above what it refunds', $D['expenses'][$ev['refunds']]['vendor'] === $ev['vendor'] && $ev['amount'] <= $D['expenses'][$ev['refunds']]['amount']);
            }
            $id = $nextId('expenses');
            $el = [['account' => $money, 'amount' => $sign * $ev['amount'], 'contact' => $ev['vendor']]];
            foreach ($lines as $l) {
                $el[] = ['account' => $l['account'], 'amount' => -$sign * $l['amount'], 'contact' => $ev['vendor'], 'memo' => $l['memo']];
            }
            $memo = strtr($xm[$kind], ['{id}' => (string) $id, '{vendor}' => $ev['vendor'] === null ? '' : ', '.$cname($ev['vendor']), '{vendor_name}' => (string) $cname($ev['vendor']), '{from}' => isset($ev['tax_from']) ? $longDate($ev['tax_from']) : '', '{to}' => isset($ev['tax_to']) ? $longDate($ev['tax_to']) : '', '{ref}' => $ref($ev['method'], $ev['reference'])]);
            $entry = $post($kind, $ev['date'], $ev['done_on'], ['type' => $kind, 'id' => $id, 'event' => $sourceEvent], $memo, $el, null, $ev['key']);
            $D['expenses'][$ev['key']] = ['id' => $id, 'kind' => $kind, 'label' => ['expense' => 'Expense ', 'vendor_refund' => 'Refund ', 'sales_tax_payment' => 'Tax payment '][$kind].$id, 'vendor' => $ev['vendor'], 'date' => $ev['date'], 'done_on' => $ev['done_on'], 'account' => $money, 'method' => $ev['method'], 'reference' => $ev['reference'], 'memo' => $ev['memo'], 'amount' => $ev['amount'], 'lines' => $lines, 'refunds' => $ev['refunds'] ?? null, 'entry' => $entry];
        };
    }
    $record['transfer'] = static function (array $ev) use (&$D, $nextId, $post, $xm, $ref, $acctLabel, $isBank, $ledgerBy, $check): void {
        if (($ev['pays_card_balance_of'] ?? null) !== null) {
            $check('transfer '.$ev['key'].' pays the card\'s balance of '.$ev['pays_card_balance_of'], -array_sum($ledgerBy($ev['to'], $ev['pays_card_balance_of'])) === $ev['amount']);
        }
        $check('transfer '.$ev['key'].' is between two different bank or card accounts', $isBank($ev['from']) && $isBank($ev['to']) && $ev['from'] !== $ev['to'] && $ev['amount'] > 0);
        $id = $nextId('transfers');
        $entry = $post('transfer', $ev['date'], $ev['done_on'], ['type' => 'transfer', 'id' => $id, 'event' => 'made'], strtr($xm['transfer'], ['{id}' => (string) $id, '{from}' => $acctLabel($ev['from']), '{to}' => $acctLabel($ev['to']), '{ref}' => $ref(null, $ev['reference'])]), [
            ['account' => $ev['from'], 'amount' => -$ev['amount']],
            ['account' => $ev['to'], 'amount' => $ev['amount']],
        ], null, $ev['key']);
        $D['transfers'][$ev['key']] = ['id' => $id, 'entry' => $entry] + array_intersect_key($ev, array_flip(['date', 'done_on', 'from', 'to', 'amount', 'reference', 'memo']));
    };
    $tableOf = static function (string $key) use (&$D): ?string {
        foreach (['invoices', 'payments', 'expenses', 'transfers', 'deposits', 'credit_notes', 'refunds'] as $t) {
            if (isset($D[$t][$key])) {
                return $t;
            }
        }

        return null;
    };
    $docLabel = static function (string $key) use (&$D, $tableOf, $vm, $cname): string {
        $t = (string) $tableOf($key);
        $d = $D[$t][$key];

        return match ($t) {
            'invoices' => $d['number'],
            'payments' => strtr($vm['payment_label'], ['{id}' => (string) $d['id'], '{customer}' => $cname($d['contact'])]),
            'expenses' => $d['label'],
            'transfers' => 'Transfer '.$d['id'],
            'deposits' => ($d['kind'] === 'return' ? 'Return ' : 'Deposit ').$d['id'],
            default => $t.' '.$d['id'],
        };
    };
    $record['void'] = static function (array $ev) use (&$D, $nextId, $post, $tableOf, $docLabel, $xm, $apply): void {
        $t = $tableOf($ev['document']);
        $doc = $D[$t][$ev['document']];
        $entry = $post('reversal', $ev['date'], $ev['done_on'], ['type' => 'ledger_entry', 'id' => $doc['entry'], 'event' => 'reversed'], strtr($xm['void'], ['{document}' => $docLabel($ev['document']), '{reason}' => $ev['reason']]), null, $doc['entry'], $ev['key']);
        $D['voids'][$ev['key']] = ['id' => $nextId('voids'), 'document' => $ev['document'], 'document_type' => ['invoices' => 'invoice', 'payments' => 'customer_payment', 'expenses' => 'expense', 'transfers' => 'transfer', 'deposits' => 'deposit'][$t], 'date' => $ev['date'], 'reason' => $ev['reason'], 'entry' => $entry];
        // What the document applied, or had applied to it, is released on the void's date.
        foreach ($D['apps'] as $a) {
            if (($t === 'invoices' && $a['invoice'] === $ev['document']) || ($t === 'payments' && $a['document'] === $ev['document'])) {
                $apply($a['invoice'], $a['from'], null, -$a['amount'], $ev['date']);
            }
        }
    };

    // ---------------------------------------------------------------- the three earlier stories, posted again
    $locksAfter = static function (array $changes, string $by): array {
        $out = [];
        foreach ($changes as $c) {
            $out[$c[$by]][] = $c['closed_through'];
        }

        return $out;
    };
    $yearIds = [];
    $locks = $locksAfter($y['lock_changes'], 'after_entry');
    foreach ($y['entries'] as $e) {
        $yearIds[$e['key']] = $post($e['kind'], $e['date'], $e['posted_on'], $e['source'], $e['memo'], $e['lines'] ?? null, isset($e['reverses']) ? $yearIds[$e['reverses']] : null, $e['key']);
        foreach ($locks[$e['key']] ?? [] as $through) {
            $lock = $through;
        }
    }
    $yearCount = count($entries);
    $ends = [];
    foreach (['invoicing' => $v, 'expenses' => $x] as $name => $story) {
        $check($name.' continues where the fixture before it ends', count($entries) === $story['continues']['entries_before'] && end($entries)['number'] === $story['continues']['last_entry_number'] && $lock === $story['continues']['closed_through']);
        $locks = $locksAfter($story['lock_changes'], 'after_event');
        foreach ($story['events'] as $ev) {
            $record[$ev['type']]($ev);
            foreach ($locks[$ev['key']] ?? [] as $through) {
                $lock = $through;
            }
        }
        $ends[$name] = count($entries);
    }
    $before = $b['continues'];
    $check('the expenses fixture ends where bank.json says it continues', count($entries) === $before['entries_before'] && end($entries)['number'] === $before['last_entry_number'] && $lock === $before['closed_through']);
    $check('the rows before August 1, 2027 are as bank.json says', $before['rows_before'] === ['invoices' => $D['ids']['invoices'], 'customer_payments' => $D['ids']['customer_payments'], 'voids' => $D['ids']['voids'], 'expenses' => $D['ids']['expenses'], 'transfers' => $D['ids']['transfers']]);
    $check('the drafts before August 1, 2027 are as bank.json says', [$before['journal_drafts_before'], $before['invoice_drafts_before']] === [$D['ids']['journal_drafts'], $D['ids']['invoice_drafts']]);
    $oldCount = count($entries);
    $oldVoids = count($D['voids']);
    $oldKeys = ['expenses' => array_keys($D['expenses']), 'transfers' => array_keys($D['transfers']), 'invoices' => array_keys($D['invoices']), 'payments' => array_keys($D['payments'])];
    $entriesOfJuly = $entries;

    // ---------------------------------------------------------------- the reports' arithmetic (the ledger's rules)
    $linesOf = static function (array $es): array {
        $out = [];
        foreach ($es as $e) {
            foreach ($e['lines'] as $l) {
                $out[] = $l + ['entry' => $e['id'], 'date' => $e['date']];
            }
        }
        usort($out, static fn (array $a, array $c): int => [$a['date'], $a['entry'], $a['line_no']] <=> [$c['date'], $c['entry'], $c['line_no']]);

        return $out;
    };
    $sumBy = static function (array $lines, string $from, string $to): array {
        $out = [];
        foreach ($lines as $l) {
            if ($l['date'] >= $from && $l['date'] <= $to) {
                $out[$l['account']] = ($out[$l['account']] ?? 0) + $l['amount'];
            }
        }

        return $out;
    };
    $netIncome = static function (array $lines, string $from, string $to) use ($sumBy, $isPl): int {
        $t = 0;
        foreach ($sumBy($lines, $from, $to) as $code => $a) {
            $t -= $isPl((string) $code) ? $a : 0;
        }

        return $t;
    };
    $check('the fiscal year starts in January, as the reports here assume', $y['business']['fiscal_year_start_month'] === 1);
    $yearStart = static fn (string $d): string => substr($d, 0, 4).'-01-01';
    $retained = static function (array $lines, string $date) use ($yearStart, $netIncome, $sumBy, $addDays, $RE): array {
        $posted = -($sumBy($lines, '0000-01-01', $date)[$RE] ?? 0);
        $earlier = $netIncome($lines, '0000-01-01', $addDays($yearStart($date), -1));

        return ['posted' => $posted, 'earlier_years_net_income' => $earlier, 'retained_earnings' => $posted + $earlier, 'net_income_this_year' => $netIncome($lines, $yearStart($date), $date)];
    };
    $trialBalance = static function (array $lines, string $date) use ($accounts, $isPl, $sumBy, $yearStart, $retained, $RE): array {
        $all = $sumBy($lines, '0000-01-01', $date);
        $year = $sumBy($lines, $yearStart($date), $date);
        $out = ['rows' => [], 'debit_total' => 0, 'credit_total' => 0];
        foreach ($accounts as $code => $a) {
            $code = (string) $code;
            $bal = $code === $RE ? -$retained($lines, $date)['retained_earnings'] : (($isPl($code) ? $year : $all)[$code] ?? 0);
            if ($bal !== 0) {
                $out['rows'][] = ['code' => $code, 'name' => $a['name'], 'debit' => max($bal, 0), 'credit' => max(-$bal, 0)];
                $out['debit_total'] += max($bal, 0);
                $out['credit_total'] += max(-$bal, 0);
            }
        }

        return $out;
    };
    $balanceSheet = static function (array $lines, string $date) use ($accounts, $sumBy, $retained, $y, $RE): array {
        $all = $sumBy($lines, '0000-01-01', $date);
        $sec = $tot = [];
        foreach (['asset' => 1, 'liability' => -1, 'equity' => -1] as $type => $sign) {
            $sec[$type] = [];
            $tot[$type] = 0;
            foreach (array_keys($y['subtypes']) as $st) {
                foreach ($accounts as $code => $a) {
                    if ($a['type'] === $type && $a['subtype'] === $st && (string) $code !== $RE && ($all[$code] ?? 0) !== 0) {
                        $sec[$type][$st][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $sign * $all[$code]];
                        $tot[$type] += $sign * $all[$code];
                    }
                }
            }
        }
        $re = $retained($lines, $date);
        $tot['equity'] += $re['retained_earnings'] + $re['net_income_this_year'];

        return [
            'assets' => $sec['asset'], 'liabilities' => $sec['liability'], 'equity' => $sec['equity'],
            'retained_earnings' => $re['retained_earnings'], 'net_income_this_year' => $re['net_income_this_year'],
            'total_assets' => $tot['asset'], 'total_liabilities' => $tot['liability'], 'total_equity' => $tot['equity'],
            'total_liabilities_and_equity' => $tot['liability'] + $tot['equity'],
        ];
    };
    $incomeStatement = static function (array $lines, string $from, string $to) use ($accounts, $sumBy): array {
        $p = $sumBy($lines, $from, $to);
        $sec = $tot = [];
        foreach (['income', 'cost_of_sales', 'expense', 'other_income', 'other_expense'] as $st) {
            $sec[$st] = [];
            $tot[$st] = 0;
            foreach ($accounts as $code => $a) {
                if ($a['subtype'] === $st && ($p[$code] ?? 0) !== 0) {
                    $shown = $a['type'] === 'income' ? -$p[$code] : $p[$code];
                    $sec[$st][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $shown];
                    $tot[$st] += $shown;
                }
            }
        }
        $gross = $tot['income'] - $tot['cost_of_sales'];

        return [
            'from' => $from, 'to' => $to, 'income' => $sec['income'], 'total_income' => $tot['income'],
            'cost_of_sales' => $sec['cost_of_sales'], 'total_cost_of_sales' => $tot['cost_of_sales'], 'gross_profit' => $gross,
            'expenses' => $sec['expense'], 'total_expenses' => $tot['expense'],
            'other_income' => $sec['other_income'], 'total_other_income' => $tot['other_income'],
            'other_expenses' => $sec['other_expense'], 'total_other_expenses' => $tot['other_expense'],
            'net_income' => $gross - $tot['expense'] + $tot['other_income'] - $tot['other_expense'],
        ];
    };
    $byContact = static function (array $lines, string $date, string $code, int $sign) use ($contacts): array {
        $out = [];
        foreach ($contacts as $key => $c) {
            $t = 0;
            foreach ($lines as $l) {
                $t += $l['account'] === $code && $l['contact'] === $key && $l['date'] <= $date ? $sign * $l['amount'] : 0;
            }
            if ($t !== 0) {
                $out[$c['name']] = $t;
            }
        }

        return ['by_contact' => $out, 'total' => array_sum($out)];
    };
    $ledgers = static function (array $lines, string $from, string $to) use ($accounts, $isPl, $yearStart, &$entries, $cname): array {
        $out = [];
        foreach ($accounts as $code => $a) {
            $code = (string) $code;
            $start = 0;
            $rows = [];
            foreach ($lines as $l) {
                if ($l['account'] !== $code || $l['date'] > $to) {
                    continue;
                }
                if ($l['date'] < $from) {
                    $start += ! $isPl($code) || $l['date'] >= $yearStart($from) ? $l['amount'] : 0;

                    continue;
                }
                $rows[] = ['date' => $l['date'], 'number' => $entries[$l['entry']]['number'], 'memo' => $entries[$l['entry']]['memo'], 'line_memo' => $l['memo'], 'contact' => $cname($l['contact']), 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0)];
            }
            $run = $start;
            foreach ($rows as $i => $r) {
                $rows[$i]['balance'] = $run += $r['debit'] - $r['credit'];
            }
            if ($rows !== [] || $start !== 0) {
                $out[$code] = ['name' => $a['name'], 'balance_before' => $start, 'lines' => $rows, 'balance_after' => $run];
            }
        }

        return $out;
    };
    $equation = static function (array $lines, array $dayList) use ($balanceSheet): array {
        $out = [];
        foreach ($dayList as $d) {
            $s = $balanceSheet($lines, $d);
            $out[$d] = [$s['total_assets'], $s['total_liabilities'], $s['total_equity']];
        }

        return $out;
    };
    $entryOut = static function (array $e, bool $memos) use (&$entries, $cname): array {
        return [
            'id' => $e['id'], 'key' => $e['key'], 'number' => $e['number'], 'kind' => $e['kind'], 'date' => $e['date'], 'posted_on' => $e['posted_on'], 'source' => $e['source'], 'memo' => $e['memo'],
            'reverses' => $e['reverses'] === null ? null : $entries[$e['reverses']]['number'],
            'reversed_by' => $e['reversed_by'] === null ? null : $entries[$e['reversed_by']]['number'],
            'debits' => array_sum(array_map(static fn (array $l): int => max($l['amount'], 0), $e['lines'])),
            'lines' => array_map(static fn (array $l): array => ['line_no' => $l['line_no'], 'account' => $l['account'], 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'contact' => $cname($l['contact'])] + ($memos ? ['memo' => $l['memo']] : []), $e['lines']),
        ];
    };

    // ---------------------------------------------------------------- July 31, 2027, proved against the earlier expected.json files
    $leaves = static function ($node) use (&$leaves): int {
        return is_array($node) ? array_sum(array_map($leaves, $node)) : 1;
    };
    $compared = ['year' => 0, 'invoicing' => 0, 'expenses' => 0];
    $same = static function (string $fixture, string $what, $mine, $theirs) use ($check, &$compared, $leaves): void {
        $compared[$fixture] += $leaves($theirs);
        $check('the '.$fixture.' fixture is untouched: '.$what, $mine === $theirs);
    };
    $slice = static fn (int $from, int $to): array => array_values(array_slice($entries, $from, $to - $from, true));
    $same('year', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false), $slice(0, $yearCount)), $oldYear['entries']);
    $same('invoicing', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false) + ['document' => $e['document']], $slice($yearCount, $ends['invoicing'])), $oldInv['entries']);
    $same('expenses', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($ends['invoicing'], $oldCount)), $oldExp['entries']);
    $julyLines = $linesOf($entries);
    foreach ($x['report_dates']['month_ends'] as $d) {
        $same('expenses', "the trial balance on $d", $trialBalance($julyLines, $d), $oldExp['trial_balances'][$d]);
        $same('expenses', "the balance sheet on $d", $balanceSheet($julyLines, $d), $oldExp['balance_sheets'][$d]);
        $same('expenses', "retained earnings on $d", $retained($julyLines, $d), $oldExp['retained_earnings'][$d]);
        $same('expenses', "receivables on $d", $byContact($julyLines, $d, $AR, 1), $oldExp['receivables'][$d]);
        $same('expenses', "payables on $d", $byContact($julyLines, $d, $AP, -1), $oldExp['payables'][$d]);
    }
    foreach ($x['report_dates']['periods'] as $p) {
        $same('expenses', 'the income statement '.$p['label'], $incomeStatement($julyLines, $p['from'], $p['to']), $oldExp['income_statements'][$p['label']]);
    }
    $lr = $x['report_dates']['ledger_range'];
    $same('expenses', 'the ledgers '.$lr['from'].' to '.$lr['to'], $ledgers($julyLines, $lr['from'], $lr['to']), $oldExp['ledgers'][$lr['from'].' to '.$lr['to']]);
    $same('expenses', 'the accounting equation on each day', $equation($julyLines, array_keys($oldExp['equation_by_day']['days'])), $oldExp['equation_by_day']['days']);
    $same('expenses', 'its invoices\' totals and open balances', array_map(static fn (string $k): array => [$k, $D['invoices'][$k]['number'], $D['invoices'][$k]['total'], $openOn($k)], array_column($oldExp['invoices'], 'key')), array_map(static fn (array $i): array => [$i['key'], $i['number'], $i['total'], end($i['open_balance_from'])], $oldExp['invoices']));
    $check('the earlier fixtures\' own checks all passed', $oldYear['checks']['failed'] === [] && $oldInv['checks']['failed'] === [] && $oldExp['checks']['failed'] === []);
    $july = $b['plan_says']['july_31'];
    $julyMine = $sumBy($julyLines, '0000-01-01', '2027-07-31');
    $julyAr = $byContact($julyLines, '2027-07-31', $AR, 1);
    $check('July 31, 2027 is what section L of the plan says', ['1010' => $julyMine['1010'], '1020' => $julyMine['1020'], '2010' => $julyMine['2010'], 'receivables' => $julyAr['total']] + $julyAr['by_contact'] + ['last_entry' => end($entries)['number'], 'closed_through' => $lock] === $july);

    // ---------------------------------------------------------------- the statement files, read here (B1, B2)
    $bankSetup = array_column($b['setup']['bank_accounts'], null, 'account');
    $cents = static function (string $text): ?int {
        // Digits, a sign, thousands commas in their places, a point and two decimals (or none). Nothing else is an amount.
        if (preg_match('/^([+-]?)([0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.([0-9]{2}))?$/', trim($text), $m) !== 1) {
            return null;
        }

        return ($m[1] === '-' ? -1 : 1) * ((int) str_replace(',', '', $m[2]) * 100 + (int) ($m[3] ?? '0'));
    };
    $ymd = static fn (string $yr, string $mo, string $da): ?string => checkdate((int) $mo, (int) $da, (int) $yr) ? sprintf('%04d-%02d-%02d', $yr, $mo, $da) : null;
    $sixteenDigits = static fn (string $text): array => preg_match_all('/[0-9]{12,19}/', $text, $m) > 0 ? array_map(static fn (string $r): string => substr($r, -4), $m[0]) : [];
    $refuse = static fn (string $why, ?int $line = null): array => ['refused' => $why, 'file_line' => $line];
    $toText = static function (string $bytes): array {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return [substr($bytes, 3), 'UTF-8'];
        }

        return preg_match('//u', $bytes) === 1 ? [$bytes, 'UTF-8'] : [(string) iconv('Windows-1252', 'UTF-8', $bytes), 'Windows-1252'];
    };
    // An OFX body as a list of [path, value], the path from the root down: in the tag form a tag with a value has no end.
    $ofxLeaves = static function (string $text): array {
        $path = [];
        $out = [];
        $block = 0;
        preg_match_all('/<(\/?)([A-Z0-9_.]+)>([^<]*)/', $text, $m, PREG_SET_ORDER);
        foreach ($m as [, $end, $tag, $value]) {
            if ($end === '/') {
                if (end($path) === $tag) {
                    array_pop($path);
                }

                continue;
            }
            $value = html_entity_decode(trim($value), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if ($value !== '') {
                $out[] = ['block' => $block, 'path' => implode('/', $path), 'tag' => $tag, 'value' => $value];

                continue;
            }
            $path[] = $tag;
            $block += $tag === 'STMTTRN' ? 1 : 0;
        }

        return $out;
    };
    $readOfx = static function (string $text) use ($ofxLeaves, $refuse, $cents, $ymd, $b): array {
        $flat = $ofxLeaves($text);
        $first = static function (string $tag, string $under) use ($flat): ?string {
            foreach ($flat as $l) {
                if ($l['tag'] === $tag && str_contains('/'.$l['path'].'/', '/'.$under.'/')) {
                    return $l['value'];
                }
            }

            return null;
        };
        if ($first('SEVERITY', 'SONRS') === 'ERROR') {
            return $refuse('file_sign_on_error');
        }
        $kind = $first('CURDEF', 'STMTRS') !== null ? 'bank' : ($first('CURDEF', 'CCSTMTRS') !== null ? 'card' : null);
        if ($kind === null) {
            return $refuse($first('CURDEF', 'INVSTMTRS') !== null ? 'file_investments_only' : 'file_not_read');
        }
        $under = $kind === 'bank' ? 'STMTRS' : 'CCSTMTRS';
        if ($first('CURDEF', $under) !== $b['setup']['currency']) {
            return $refuse('file_other_currency');
        }
        $number = (string) $first('ACCTID', $under);
        $blocks = [];
        foreach ($flat as $l) {
            if (str_ends_with($l['path'], 'BANKTRANLIST/STMTTRN')) {
                $blocks[$l['block']][$l['tag']] = $l['value'];
            }
        }
        $lines = [];
        foreach (array_values($blocks) as $i => $t) {
            $amount = $cents($t['TRNAMT']);
            if ($amount === null) {
                return $refuse('amount_not_read', $i + 1);
            }
            $lines[] = ['line' => $i + 1, 'date' => $ymd(substr($t['DTPOSTED'], 0, 4), substr($t['DTPOSTED'], 4, 2), substr($t['DTPOSTED'], 6, 2)), 'amount' => $amount, 'description' => $t['NAME'], 'memo' => $t['MEMO'] ?? null, 'check_number' => $t['CHECKNUM'] ?? null, 'fitid' => $t['FITID'], 'type' => $t['TRNTYPE']];
        }
        $bal = $first('BALAMT', $under);
        $on = $first('DTASOF', 'LEDGERBAL');

        return [
            'refused' => null, 'file_line' => null, 'format' => str_contains($text, '<INTU.BID>') ? 'qfx' : 'ofx', 'form' => preg_match('/^OFXHEADER:/', $text) === 1 ? 'tags (OFX 1.x)' : 'XML (OFX 2.x)',
            'key_text' => $kind === 'bank' ? 'bank|'.$first('BANKID', $under).'|'.$number.'|'.$first('ACCTTYPE', $under) : 'card|'.$number, 'last_four' => substr($number, -4),
            'balance' => $bal === null ? null : $cents($bal), 'balance_date' => $on === null ? null : $ymd(substr($on, 0, 4), substr($on, 4, 2), substr($on, 6, 2)), 'lines' => $lines,
        ];
    };
    $readCsv = static function (string $text, ?array $answers) use ($refuse, $cents, $ymd): array {
        $rows = explode("\n", rtrim(str_replace("\r\n", "\n", $text), "\n"));
        $sep = ',';
        foreach ([';', "\t", '|'] as $s) {
            $sep = substr_count($rows[0], $s) > substr_count($rows[0], $sep) ? $s : $sep;
        }
        $cells = array_map(static fn (string $r): array => str_getcsv($r, $sep, '"', ''), $rows);
        $head = array_shift($cells);
        $col = static fn (array $row, ?string $name): string => $name === null ? '' : trim((string) $row[(int) array_search($name, $head, true)]);
        foreach (array_diff_key($answers, ['date_order' => 1]) as $name) {
            if ($name !== null && ! in_array($name, $head, true)) {
                return $refuse('columns_not_found');
            }
        }
        $lines = [];
        $orders = ['month_first' => true, 'day_first' => true];
        $balance = $balanceDate = null;
        foreach ($cells as $i => $row) {
            [$p, $q, $yr] = explode('/', $col($row, $answers['date']));
            $either = ['month_first' => $ymd($yr, $p, $q), 'day_first' => $ymd($yr, $q, $p)];
            foreach ($either as $o => $d) {
                $orders[$o] = $orders[$o] && $d !== null;
            }
            if ($answers['amount'] !== null) {
                $amount = $cents($col($row, $answers['amount']));
            } else {
                // Money out and money in, each without a sign, one of them empty.
                [$out, $in] = [$col($row, $answers['money_out']), $col($row, $answers['money_in'])];
                $amount = ($out === '') === ($in === '') ? null : ($out === '' ? $cents($in) : ($cents($out) === null ? null : -$cents($out)));
            }
            if ($amount === null) {
                return $refuse('amount_not_read', $i + 2);
            }
            if ($either[$answers['date_order']] === null) {
                return $refuse('date_not_read', $i + 2);
            }
            $check = $col($row, $answers['check_number']);
            $rowBalance = $cents($col($row, $answers['balance']));
            if ($balanceDate === null || $either[$answers['date_order']] >= $balanceDate) {
                [$balance, $balanceDate] = [$rowBalance, $either[$answers['date_order']]]; // The latest date's (R10).
            }
            $lines[] = ['line' => $i + 1, 'date' => $either[$answers['date_order']], 'amount' => $amount, 'description' => $col($row, $answers['description']), 'memo' => null, 'check_number' => $check === '' ? null : $check, 'fitid' => null, 'type' => null, 'balance' => $rowBalance];
        }

        return [
            'refused' => null, 'file_line' => null, 'format' => 'csv', 'form' => 'separated by '.[',' => 'comma', ';' => 'semicolon', "\t" => 'tab', '|' => 'bar'][$sep], 'headings' => $head, 'date_order_asked' => $orders['month_first'] && $orders['day_first'],
            'key_text' => null, 'last_four' => null, 'balance' => $balance, 'balance_date' => $balanceDate, 'lines' => $lines,
        ];
    };
    $readFile = static function (string $file, ?string $answers) use ($b, $toText, $readOfx, $readCsv, $refuse): array {
        $bytes = (string) file_get_contents(__DIR__.'/files/'.$file);
        [$text, $encoding] = $toText($bytes);
        $kind = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (strlen($bytes) > $b['setup']['file_limit_bytes']) {
            $r = $refuse('file_too_large');
        } elseif ($kind === 'application/pdf') {
            $r = $refuse('file_is_a_pdf');
        } elseif (str_contains($text, '<OFX>')) {
            $r = $readOfx($text);
        } elseif (stripos($text, '<html') !== false) {
            $r = $refuse('file_is_a_web_page');
        } else {
            $r = $readCsv($text, $b['setup']['csv_answers'][$answers ?? 'one-amount-month-first']);
        }

        return $r + ['file' => $file, 'encoding' => $encoding, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'text' => $text];
    };
    $turn = static fn (array $r): array => ['balance' => $r['balance'] === null ? null : -$r['balance'], 'lines' => array_map(static fn (array $l): array => ['amount' => -$l['amount']] + $l, $r['lines'])] + $r;
    $signsReversed = static function (array $r): bool {
        $debits = array_filter($r['lines'], static fn (array $l): bool => $l['type'] === 'DEBIT');

        return $debits !== [] && min(array_column($debits, 'amount')) > 0;
    };

    // ---------------------------------------------------------------- which lines are new (B3)
    $words = static fn (string $d): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($d)), 'UTF-8');
    $identityText = static fn (array $l): string => $l['fitid'] !== null
        ? 'id|'.strtolower($l['fitid']).'|'.$l['date'].'|'.$l['amount']
        : 'counted|'.$l['date'].'|'.$l['amount'].'|'.$words($l['description']).'|'.($l['check_number'] ?? '');
    $standingLines = static function (?string $account = null) use (&$D): array {
        return array_filter($D['lines'], static fn (array $l): bool => ($account === null || $l['account'] === $account) && ! isset($D['import_removals'][$l['import']]));
    };
    $lastEnd = static function (string $account) use (&$D): ?string {
        $e = null;
        foreach ($D['reconciliations'] as $r) {
            $e = $r['account'] === $account && ! ($r['undone'] ?? false) ? max((string) $e, $r['end_date']) : $e;
        }

        return $e;
    };
    $startOf = static function (string $account) use (&$D): ?array {
        foreach ($D['starts'] as $s) {
            if ($s['account'] === $account) {
                return $s;
            }
        }

        return null;
    };
    $sort = static function (string $account, array $lines, array $unticked = []) use ($standingLines, $identityText, $words, $lastEnd, $startOf): array {
        $here = $standingLines($account);
        $seen = [];
        $out = [];
        foreach ($lines as $l) {
            $id = $identityText($l);
            $held = count(array_filter($here, static fn (array $h): bool => $identityText($h) === $id));
            $n = $seen[$id] = ($seen[$id] ?? 0) + 1; // The nth of this identity in the file.
            $alike = array_values(array_filter($here, static fn (array $h): bool => $h['date'] === $l['date'] && $h['amount'] === $l['amount'] && (($h['fitid'] === null) !== ($l['fitid'] === null) || $words($h['description']) !== $words($l['description']))));
            $usedBefore = $l['fitid'] !== null && array_filter([...$here, ...array_column($out, 'read')], static fn (array $h): bool => $h['fitid'] !== null && strtolower($h['fitid']) === strtolower($l['fitid']) && [$h['date'], $h['amount']] !== [$l['date'], $l['amount']]) !== [];
            $group = match (true) {
                $n <= $held => 'already_here',
                $l['date'] <= $startOf($account)['start_date'] => 'before_the_start',
                $lastEnd($account) !== null && $l['date'] <= $lastEnd($account) => 'in_a_reconciled_statement',
                $alike !== [] => 'looks_alike',
                in_array($l['line'], $unticked, true) => 'left_out_by_the_person',
                default => 'new',
            };
            $out[] = ['read' => $l, 'group' => $group, 'like' => $group === 'looks_alike' ? array_column($alike, 'id') : [], 'flag' => $group === 'new' && $usedBefore ? 'id_used_before' : null];
        }

        return $out;
    };
    $countGroups = static function (array $sorted): array {
        $c = array_fill_keys(['new', 'already_here', 'looks_alike', 'before_the_start', 'in_a_reconciled_statement', 'left_out_by_the_person'], 0);
        foreach ($sorted as $s) {
            $c[$s['group']]++;
        }

        return $c;
    };
    $bringIn = static function (string $key, string $account, string $format, array $file, array $sorted, string $doneOn) use (&$D, $nextId, $identityText, $countGroups): void {
        $id = $nextId('bank_imports');
        $positions = [];
        foreach ($sorted as $s) {
            if ($s['group'] !== 'new') {
                $positions[$s['read']['line']] = null;

                continue;
            }
            $text = $identityText($s['read']);
            $used = array_filter($D['lines'], static fn (array $l): bool => $l['account'] === $account && $l['identity_text'] === $text); // Every line ever, taken off or not.
            $lineId = $nextId('bank_lines');
            $positions[$s['read']['line']] = $lineId;
            $D['lines'][$lineId] = ['id' => $lineId, 'import' => $key, 'account' => $account] + $s['read'] + ['identity_text' => $text, 'identity' => hash('sha256', $text), 'ordinal' => $used === [] ? 1 : max(array_column($used, 'ordinal')) + 1, 'flag' => $s['flag']];
        }
        $dates = array_column($file['lines'], 'date');
        $D['imports'][$key] = ['id' => $id, 'account' => $account, 'format' => $format, 'file' => $file['file'] ?? null, 'size' => $file['size'] ?? null, 'sha256' => $file['sha256'] ?? null, 'first_date' => min($dates), 'last_date' => max($dates), 'bank_balance' => $file['balance'] ?? null, 'bank_balance_date' => $file['balance_date'] ?? null, 'lines' => count($file['lines']), 'counts' => $countGroups($sorted), 'done_on' => $doneOn, 'positions' => $positions];
    };

    // The account is asked about when its file names one and it has no key yet; a yes keeps the key at once (R5).
    $confirmAccount = static function (string $account, array $r, ?bool $yes, string $name) use (&$D, $bankSetup, $check): bool {
        $asked = $r['key_text'] !== null && ! isset($D['account_keys'][$account]);
        $check('file read for '.$name.': the account is asked about only when it has no key yet, and is the right one', $asked === ($yes !== null) && ($r['key_text'] === null || $r['last_four'] === $bankSetup[$account]['last_four']));
        if ($asked && $yes) {
            $D['account_keys'][$account] = hash('sha256', $r['key_text']);
        }

        return $asked;
    };

    // ---------------------------------------------------------------- matches (B4) and what holds an entry (B9)
    $lineAt = static function (array $where) use (&$D): ?int {
        return $D['imports'][$where['import']]['positions'][$where['line']] ?? null;
    };
    $entryOf = static function (string $key) use (&$D, $tableOf): int {
        return isset($D['voids'][$key]) ? $D['voids'][$key]['entry'] : $D[$tableOf($key)][$key]['entry'];
    };
    // A document's money line on an account, or on its own bank account when it has none there.
    $moneyLine = static function (int $entry, string $account) use (&$entries, $isBank): array {
        $lines = array_values(array_filter($entries[$entry]['lines'], static fn (array $l): bool => $isBank($l['account'])));
        foreach ($lines as $l) {
            if ($l['account'] === $account) {
                $lines = [$l];
            }
        }

        return ['entry' => $entry, 'line_no' => $lines[0]['line_no'], 'account' => $lines[0]['account'], 'amount' => $lines[0]['amount'], 'date' => $entries[$entry]['date']];
    };
    $standingMatches = static function () use (&$D): array {
        return array_filter($D['matches'], static fn (string $k): bool => ! isset($D['match_removals'][$k]), ARRAY_FILTER_USE_KEY);
    };
    $matchOf = static function (string $side, $id) use ($standingMatches): ?string {
        foreach ($standingMatches() as $k => $m) {
            foreach ($m[$side] as $h) {
                if ($h === $id) {
                    return $k;
                }
            }
        }

        return null;
    };
    $moneyId = static fn (array $l): string => $l['entry'].':'.$l['line_no'];
    $attemptOf = static function (int $lineId) use (&$D): int {
        return count(array_filter($D['match_removals'], static fn (array $r, string $k): bool => in_array($lineId, $D['matches'][$k]['bank_lines'], true), ARRAY_FILTER_USE_BOTH));
    };
    $makeMatch = static function (string $key, string $account, string $made, array $bankLines, array $moneyLines, array $items, ?string $rule, ?array $document, string $requestKey, string $on) use (&$D, $nextId, $moneyId): void {
        $D['matches'][$key] = ['id' => $nextId('bank_matches'), 'account' => $account, 'made' => $made, 'rule' => $rule, 'document' => $document, 'bank_lines' => $bankLines, 'money_lines' => array_map($moneyId, $moneyLines), 'start_items' => $items, 'request_key' => $requestKey, 'done_on' => $on];
    };
    $sides = static function (array $m) use (&$D, &$entries): array {
        $bank = $money = 0;
        $on = [];
        foreach ($m['bank_lines'] as $id) {
            $bank += $D['lines'][$id]['amount'];
            $on[] = $D['lines'][$id]['account'];
        }
        foreach ($m['money_lines'] as $id) {
            [$e, $n] = array_map('intval', explode(':', $id));
            $money += $entries[$e]['lines'][$n - 1]['amount'];
            $on[] = $entries[$e]['lines'][$n - 1]['account'];
        }
        foreach ($m['start_items'] as $k) {
            $money += $D['start_items'][$k]['amount'];
            $on[] = $D['start_items'][$k]['account'];
        }

        return [$bank, $money, array_values(array_unique($on))];
    };
    $matchFrom = static function (array $p) use ($lineAt, $moneyLine, $entryOf): array {
        return ['bank_lines' => array_map($lineAt, $p['bank_lines']), 'money' => array_map(static fn (string $k): array => $moneyLine($entryOf($k), $p['account']), $p['money']), 'start_items' => $p['start_items']];
    };
    $isSettled = static function (int $entry, string $account) use (&$D, &$entries, $startOf): bool {
        $s = $startOf($account);

        return $s !== null && $entry <= $s['last_entry_id'] && $entries[$entry]['date'] <= $s['start_date'] && array_filter($D['start_items'], static fn (array $i): bool => $i['account'] === $account && $i['entry'] === $entry) === [];
    };
    $heldAs = static function (int $entry) use (&$D, &$entries, $isBank, $matchOf, $lastEnd, $isSettled): array {
        $why = [];
        foreach ($entries[$entry]['lines'] as $l) {
            if (! $isBank($l['account'])) {
                continue;
            }
            $end = $lastEnd($l['account']);
            if ($isSettled($entry, $l['account'])) {
                $why[] = 'entry_settled'; // Before a statement is finished and after (R19).
            }
            $item = array_keys(array_filter($D['start_items'], static fn (array $i): bool => $i['entry'] === $entry && $i['account'] === $l['account']))[0] ?? null;
            $m = $matchOf('money_lines', $entry.':'.$l['line_no']) ?? ($item === null ? null : $matchOf('start_items', $item));
            if ($m !== null) {
                $dates = array_map(static fn (int $i): string => $D['lines'][$i]['date'], $D['matches'][$m]['bank_lines']);
                $why[] = $end !== null && $dates !== [] && min($dates) <= $end ? 'entry_reconciled' : 'entry_matched';
            }
        }

        return array_values(array_unique($why));
    };

    // ---------------------------------------------------------------- a statement's figures (B8)
    $figures = static function (string $account, string $end, int $lastEntry) use (&$D, &$entries, $startOf, $standingLines, $standingMatches, $matchOf, $isSettled, $moneyId): array {
        $start = $startOf($account);
        $shownBy = static function (?string $match) use (&$D, $end): bool {
            return $match !== null && array_filter($D['matches'][$match]['bank_lines'], static fn (int $i): bool => $D['lines'][$i]['date'] <= $end) !== [];
        };
        // Money lines alone, summing to zero, all by the end date and by the last entry id, are off the list (R13a).
        $settlesItself = static function (?string $match) use (&$D, &$entries, $end, $lastEntry): bool {
            return $match !== null && $D['matches'][$match]['bank_lines'] === []
                && array_filter($D['matches'][$match]['money_lines'], static fn (string $id): bool => (int) $id > $lastEntry || $entries[(int) $id]['date'] > $end) === [];
        };
        $bank = 0;
        $unmatched = [];
        $n = 0;
        foreach ($standingLines($account) as $l) {
            if ($l['date'] > $start['start_date'] && $l['date'] <= $end) {
                $n++;
                $bank += $l['amount'];
                if ($matchOf('bank_lines', $l['id']) === null) {
                    $unmatched[] = $l['id'];
                }
            }
        }
        $books = 0;
        $outstanding = $straddling = [];
        foreach ($entries as $e) {
            if ($e['id'] > $lastEntry) {
                break;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] !== $account) {
                    continue;
                }
                $books += $e['date'] <= $end ? $l['amount'] : 0;
                $row = ['entry' => $e['number'], 'line_no' => $l['line_no'], 'date' => $e['date'], 'memo' => $e['memo'], 'amount' => $l['amount']];
                $item = array_filter($D['start_items'], static fn (array $i): bool => $i['account'] === $account && $i['entry'] === $e['id']);
                $match = $item !== [] ? $matchOf('start_items', array_key_first($item)) : $matchOf('money_lines', $moneyId(['entry' => $e['id'], 'line_no' => $l['line_no']]));
                if ($e['date'] <= $end && ! $isSettled($e['id'], $account) && ! $shownBy($match) && ! $settlesItself($match)) {
                    $outstanding[] = $row;
                }
            }
        }
        // For each match the bank shows by the end date: its bank lines by then less its money lines by then (R1).
        foreach ($standingMatches() as $k => $m) {
            if ((string) $m['account'] !== $account || ! $shownBy($k)) {
                continue;
            }
            $bankSide = $moneySide = 0;
            foreach ($m['bank_lines'] as $id) {
                $bankSide += $D['lines'][$id]['date'] <= $end ? $D['lines'][$id]['amount'] : 0;
            }
            foreach ($m['money_lines'] as $id) {
                [$entryId, $lineNo] = array_map('intval', explode(':', $id));
                $moneySide += $entries[$entryId]['date'] <= $end ? $entries[$entryId]['lines'][$lineNo - 1]['amount'] : 0;
            }
            foreach ($m['start_items'] as $i) {
                $moneySide += $D['start_items'][$i]['amount']; // Dated by the start, so by any end.
            }
            if ($bankSide !== $moneySide) {
                $straddling[] = ['match' => $k, 'bank_lines_by_then' => $bankSide, 'money_lines_by_then' => $moneySide, 'amount' => $bankSide - $moneySide];
            }
        }

        return [
            'start_balance' => $start['bank'], 'bank_lines' => $n, 'bank_lines_total' => $bank, 'bank_balance' => $start['bank'] + $bank, 'unmatched' => $unmatched,
            'books' => $books, 'outstanding' => $outstanding, 'outstanding_total' => array_sum(array_column($outstanding, 'amount')),
            'straddling' => $straddling, 'straddling_total' => array_sum(array_column($straddling, 'amount')),
        ];
    };
    $asKept = static fn (array $typed): int => $typed['owed'] ? -$typed['amount'] : $typed['amount'];

    // ---------------------------------------------------------------- undeposited funds, from the documents (section G)
    $undeposited = static function (string $date) use (&$D, $UF, $voidOf): array {
        $f = ['received' => 0, 'voided' => 0, 'deposited' => 0, 'returned' => 0];
        foreach ($D['payments'] as $k => $p) {
            if ($p['account'] === $UF) {
                $f['received'] += $p['date'] <= $date ? $p['amount'] : 0;
                $f['voided'] += $voidOf($k, $date) !== null ? $p['amount'] : 0;
            }
        }
        foreach ($D['deposits'] as $k => $dep) {
            foreach ($dep['rows'] as $r) {
                if ($r['account'] === $UF && $dep['date'] <= $date && $voidOf($k, $date) === null) {
                    $f[$dep['kind'] === 'return' ? 'returned' : 'deposited'] += $r['amount'];
                }
            }
        }

        return $f + ['balance' => $f['received'] - $f['voided'] - $f['deposited'] + $f['returned']];
    };
    $inDeposit = static function (string $payment) use (&$D, $voidOf): ?string {
        foreach ($D['deposits'] as $k => $dep) {
            if (in_array($payment, array_column($dep['rows'], 'payment'), true) && $voidOf($k) === null) {
                return $k;
            }
        }

        return null;
    };

    // ---------------------------------------------------------------- the rules each new action must keep, and the action (B4 to B9)
    $lineKey = static fn (int $line, string $kind, int $attempt): string => substr(hash('sha256', 'bank-line|'.$line.'|'.$kind.'|'.$attempt), 0, 32);
    $why = [];
    $act = [];
    $startFigures = static function (array $p) use (&$entries, $entryOf, $moneyLine, $asKept): array {
        $books = 0;
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                $books += $l['account'] === $p['account'] && $e['date'] <= $p['start_date'] ? $l['amount'] : 0;
            }
        }

        return [$books, array_map(static fn (string $k): array => $moneyLine($entryOf($k), $p['account']), array_combine($p['outstanding'], $p['outstanding'])), $asKept($p['balance'])];
    };
    $why['bank_start'] = static function (array $p) use ($startFigures): array {
        [$books, $items, $bank] = $startFigures($p);

        return $books - array_sum(array_column($items, 'amount')) === $bank ? [] : ['start_does_not_agree'];
    };
    $act['bank_start'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $startFigures): void {
        [$books, $items, $bank] = $startFigures($p);
        $D['starts'][$key] = ['id' => $nextId('bank_starts'), 'account' => $p['account'], 'start_date' => $p['start_date'], 'bank' => $bank, 'books' => $books, 'last_entry_id' => count($entries), 'done_on' => $on];
        foreach ($items as $k => $i) {
            $D['start_items'][$k] = ['id' => $nextId('bank_start_items'), 'start' => $key, 'account' => $p['account'], 'entry' => $i['entry'], 'line_no' => $i['line_no'], 'amount' => $i['amount'], 'date' => $i['date']];
        }
        $D['done'][$key] = 'bank start '.$D['starts'][$key]['id'];
    };
    $why['import'] = static function (array $p) use (&$D, $readFile, $b, $accounts): array {
        if ($p['file'] === null) {
            return $p['made_by_the_test']['size_bytes'] > $b['setup']['file_limit_bytes'] ? ['file_too_large'] : [];
        }
        $r = $readFile($p['file'], $p['answers']);
        if ($r['refused'] !== null) {
            return [$r['refused']];
        }

        // The kind first, whichever file came first (R7).
        if ($r['key_text'] !== null && str_starts_with($r['key_text'], 'card|') !== ($accounts[$p['account']]['subtype'] === 'credit_card')) {
            return ['file_of_another_kind'];
        }

        return $r['key_text'] !== null && array_filter($D['account_keys'], static fn (string $k, string $a): bool => $k === hash('sha256', $r['key_text']) && $a !== (string) $p['account'], ARRAY_FILTER_USE_BOTH) !== [] ? ['file_of_another_account'] : [];
    };
    $act['import'] = static function (array $p, string $key, string $on) use (&$D, $readFile, $sort, $bringIn, $turn, $signsReversed, $b, $confirmAccount, $check): void {
        $r = $readFile($p['file'], $p['answers']);
        $check('import '.$key.': the signs are asked about only when every DEBIT is above zero', $signsReversed($r) === ($p['signs_reversed'] !== null));
        $r = $p['signs_reversed'] === true ? $turn($r) : $r;
        $confirmAccount($p['account'], $r, $p['account_confirmed'], $key);
        $sorted = $sort($p['account'], $r['lines'], $p['unticked']);
        $check('import '.$key.': it brings in a line, so it writes a row', in_array('new', array_column($sorted, 'group'), true));
        $bringIn($key, $p['account'], $r['format'], $r, $sorted, $on);
        if ($p['answers'] !== null) {
            $D['csv_answers_kept'][$p['account']] = $b['setup']['csv_answers'][$p['answers']];
        }
        $D['done'][$key] = 'import '.$D['imports'][$key]['id'];
    };
    $typed = static fn (array $lines): array => array_map(static fn (array $l, int $i): array => ['line' => $i + 1, 'date' => $l['date'], 'amount' => $l['amount'], 'description' => $l['description'], 'memo' => null, 'check_number' => $l['check_number'], 'fitid' => null, 'type' => null], $lines, array_keys($lines));
    $why['typed_lines'] = static function (array $p) use ($sort, $typed): array {
        return array_filter($sort($p['account'], $typed($p['lines'])), static fn (array $s): bool => $s['group'] === 'in_a_reconciled_statement') !== [] ? ['date_in_reconciled_statement'] : [];
    };
    $act['typed_lines'] = static function (array $p, string $key, string $on) use (&$D, $sort, $typed, $bringIn): void {
        $bringIn($key, $p['account'], 'typed', ['lines' => $typed($p['lines'])], $sort($p['account'], $typed($p['lines'])), $on);
        $D['done'][$key] = 'import '.$D['imports'][$key]['id'];
    };
    $why['import_removal'] = static function (array $p) use (&$D, $matchOf): array {
        return array_filter($D['imports'][$p['import']]['positions'], static fn (?int $id): bool => $id !== null && $matchOf('bank_lines', $id) !== null) !== [] ? ['import_has_a_match'] : [];
    };
    $act['import_removal'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $D['import_removals'][$p['import']] = ['id' => $nextId('bank_import_removals'), 'key' => $key, 'reason' => $p['reason'], 'done_on' => $on];
        $D['done'][$key] = 'import removal '.$D['import_removals'][$p['import']]['id'];
    };
    // The shapes a match may have (section E, R13a): equal sums; one side alone sums to zero, money lines alone with a reason.
    $shapeRefusals = static function (array $bank, array $money, ?string $reason): array {
        return array_values(array_filter([
            array_sum($bank) !== array_sum($money) || ($bank === [] && $money === []) ? 'sides_not_equal' : null,
            $bank === [] && $reason === null ? 'group_without_a_reason' : null,
        ]));
    };
    foreach ([
        'one to one' => [[-5], [-5], null, []], 'two to one' => [[-3, -2], [-5], null, []], 'one to two' => [[5], [3, 2], null, []], 'bank lines alone' => [[5, -5], [], null, []],
        'money lines alone, with a reason' => [[], [5, -5], 'Entered twice.', []], 'money lines alone, without' => [[], [5, -5], null, ['group_without_a_reason']],
        'money lines alone that leave something' => [[], [5, -4], 'Entered twice.', ['sides_not_equal']], 'a cent off' => [[5], [4], null, ['sides_not_equal']],
    ] as $shape => [$bankSide, $moneySide, $reason, $refused]) {
        $check('the shape '.$shape.' is '.($refused === [] ? 'allowed' : 'refused'), $shapeRefusals($bankSide, $moneySide, $reason) === $refused);
    }
    $why['match'] = static function (array $p) use (&$D, $matchFrom, $matchOf, $moneyId, $attemptOf, $isSettled, $shapeRefusals): array {
        $m = $matchFrom($p);
        $out = [];
        $bank = $money = [];
        foreach ($p['bank_lines'] as $i => $where) {
            $out[] = $attemptOf($m['bank_lines'][$i]) !== $where['attempt'] ? 'line_changed' : null; // R11.
        }
        foreach ($m['bank_lines'] as $id) {
            $bank[] = $D['lines'][$id]['amount'];
            $out[] = $matchOf('bank_lines', $id) !== null ? 'bank_line_matched' : null;
            $out[] = $D['lines'][$id]['account'] !== $p['account'] ? 'another_account' : null;
        }
        foreach ($m['money'] as $l) {
            $money[] = $l['amount'];
            $out[] = $matchOf('money_lines', $moneyId($l)) !== null ? 'money_line_matched' : null;
            $out[] = $isSettled($l['entry'], $l['account']) ? 'money_line_settled' : null; // R12, and the next.
            $out[] = array_filter($D['start_items'], static fn (array $i): bool => [$i['entry'], $i['line_no']] === [$l['entry'], $l['line_no']]) !== [] ? 'start_item_by_its_line' : null;
            $out[] = $l['account'] !== $p['account'] ? 'another_account' : null;
        }
        foreach ($m['start_items'] as $k) {
            $money[] = $D['start_items'][$k]['amount'];
            $out[] = $matchOf('start_items', $k) !== null ? 'money_line_matched' : null;
        }

        return array_values(array_unique([...array_filter($out), ...$shapeRefusals($bank, $money, $p['reason'] ?? null)]));
    };
    $act['match'] = static function (array $p, string $key, string $on) use (&$D, $matchFrom, $makeMatch): void {
        $m = $matchFrom($p);
        $makeMatch($key, $p['account'], 'matched', $m['bank_lines'], $m['money'], $m['start_items'], null, null, $key, $on);
        $D['done'][$key] = 'match '.$D['matches'][$key]['id'];
    };
    $why['match_removal'] = static function (array $p) use (&$D, $lastEnd): array {
        $m = $D['matches'][$p['match']];
        $end = $lastEnd($m['account']);

        return $end !== null && array_filter($m['bank_lines'], static fn (int $i): bool => $D['lines'][$i]['date'] <= $end) !== [] ? ['match_reconciled'] : [];
    };
    $act['match_removal'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $D['match_removals'][$p['match']] = ['id' => $nextId('bank_match_removals'), 'key' => $key, 'reason' => $p['reason'], 'done_on' => $on];
        $D['done'][$key] = 'match removal '.$D['match_removals'][$p['match']]['id'];
    };
    $why['record_from_line'] = static function (array $p) use ($attemptOf, $matchOf, $lineAt): array {
        $line = $lineAt($p['from_line']);

        return $attemptOf($line) !== $p['attempt'] ? ['line_changed'] : ($matchOf('bank_lines', $line) !== null ? ['bank_line_matched'] : []);
    };
    $act['rule'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $D['rules'][$key] = ['id' => $nextId('bank_rules')] + array_intersect_key($p, array_flip(['order', 'account', 'how', 'text', 'direction', 'amount', 'kind', 'vendor', 'to_account', 'memo', 'done_on']));
        $D['done'][$key] = 'rule '.$D['rules'][$key]['id'];
    };
    $why['rule'] = static fn (array $p): array => [];
    $ruleHits = static function (array $r, array $l): bool {
        $d = mb_strtolower($l['description'], 'UTF-8');
        $t = mb_strtolower($r['text'], 'UTF-8');

        return ($r['account'] === null || $r['account'] === $l['account']) && ($r['direction'] === 'either' || ($r['direction'] === 'out') === ($l['amount'] < 0)) && ($r['amount'] === null || $r['amount'] === $l['amount'])
            && match ($r['how']) {
                'contains' => str_contains($d, $t), 'starts_with' => str_starts_with($d, $t), 'is_exactly' => $d === $t
            };
    };
    $why['deposit'] = static function (array $p) use (&$D, $accounts, $isBank, $voidOf, $inDeposit, $UF): array {
        $ok = $accounts[$p['account']]['subtype'] === 'bank' && $p['amount'] > 0;
        $sum = 0;
        foreach ($p['payments'] as $k) {
            $ok = $ok && $D['payments'][$k]['account'] === $UF && $voidOf($k) === null && $inDeposit($k) === null && $D['payments'][$k]['date'] <= $p['date'];
            $sum += $D['payments'][$k]['amount'];
        }
        foreach ($p['lines'] as $l) {
            // 0.8's rule for a line, no more and no fewer (R17).
            $ok = $ok && ! $isBank($l['account']) && ! in_array($accounts[$l['account']]['role'], ['receivables', 'sales_tax_payable', 'undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity'], true) && $l['amount'] !== 0;
            $sum += $l['amount'];
        }

        return $ok && $sum === $p['amount'] ? [] : ['deposit_not_sound'];
    };
    $act['deposit'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $bm, $acctLabel, $UF): void {
        $id = $nextId('deposits');
        $rows = [];
        foreach ($p['payments'] as $k) {
            $rows[] = ['payment' => $k, 'account' => $UF, 'amount' => $D['payments'][$k]['amount'], 'memo' => null];
        }
        foreach ($p['lines'] as $l) {
            $rows[] = ['payment' => null, 'account' => $l['account'], 'amount' => $l['amount'], 'memo' => $l['memo']];
        }
        $entry = $post('deposit', $p['date'], $on, ['type' => 'deposit', 'id' => $id, 'event' => 'made'], strtr($bm['deposit'], ['{id}' => (string) $id, '{to}' => $acctLabel($p['account'])]), [
            ['account' => $p['account'], 'amount' => $p['amount']],
            ...array_map(static fn (array $r): array => ['account' => $r['account'], 'amount' => -$r['amount'], 'memo' => $r['memo']], $rows),
        ], null, $key);
        $D['deposits'][$key] = ['id' => $id, 'kind' => 'deposit', 'account' => $p['account'], 'date' => $p['date'], 'amount' => $p['amount'], 'memo' => $p['memo'], 'returned_payment' => null, 'entry' => $entry, 'rows' => $rows, 'request_key' => $key];
        $D['done'][$key] = 'Deposit '.$id.' ('.$entries[$entry]['number'].')';
    };
    $why['returned_payment'] = static function (array $p) use (&$D, $lineAt, $why, $voidOf, $accounts, $inDeposit, $UF): array {
        $l = $D['lines'][$lineAt($p['from_line'])];
        $pay = $D['payments'][$p['payment']];
        $placed = $pay['account'] === $l['account'] || ($pay['account'] === $UF && ($dep = $inDeposit($p['payment'])) !== null && $D['deposits'][$dep]['account'] === $l['account']);
        $sound = $l['amount'] === -$pay['amount'] && $voidOf($p['payment']) === null && $l['date'] >= $pay['date'] && $placed && $accounts[$l['account']]['subtype'] === 'bank';

        return [...$why['record_from_line']($p), ...($sound ? [] : ['return_not_sound'])];
    };
    $act['returned_payment'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $record, $lineAt, $lineKey, $makeMatch, $moneyLine, $bm, $acctLabel, $cname, $UF): void {
        $line = $D['lines'][$lineAt($p['from_line'])];
        $pay = $D['payments'][$p['payment']];
        $requestKey = $lineKey($line['id'], 'returned_payment', $p['attempt']);
        $record['void'](['key' => $key, 'document' => $p['payment'], 'date' => $line['date'], 'done_on' => $on, 'reason' => 'The bank returned this payment.']);
        $entry = $D['voids'][$key]['entry'];
        $made = 'void '.$D['voids'][$key]['id'].' ('.$entries[$entry]['number'].')';
        $document = ['type' => 'void', 'id' => $D['voids'][$key]['id']];
        if ($pay['account'] === $UF) {
            $id = $nextId('deposits');
            $entry = $post('deposit', $line['date'], $on, ['type' => 'deposit', 'id' => $id, 'event' => 'returned'], strtr($bm['deposit_return'], ['{id}' => (string) $id, '{from}' => $acctLabel($line['account']), '{payment_id}' => (string) $pay['id'], '{customer}' => $cname($pay['contact'])]), [
                ['account' => $line['account'], 'amount' => -$pay['amount']],
                ['account' => $UF, 'amount' => $pay['amount']],
            ], null, $key.'/return');
            $D['deposits'][$key] = ['id' => $id, 'kind' => 'return', 'account' => $line['account'], 'date' => $line['date'], 'amount' => $pay['amount'], 'memo' => null, 'returned_payment' => $p['payment'], 'entry' => $entry, 'rows' => [['payment' => null, 'account' => $UF, 'amount' => $pay['amount'], 'memo' => null]], 'request_key' => $requestKey];
            $made .= ' and Return '.$id.' ('.$entries[$entry]['number'].')';
            $document = ['type' => 'deposit', 'id' => $id];
        }
        $makeMatch($key, $line['account'], 'returned', [$line['id']], [$moneyLine($entry, $line['account'])], [], null, $document, $requestKey, $on);
        $D['done'][$key] = $made;
    };
    $why['reconcile'] = static function (array $p) use (&$entries, $figures, $lastEnd, $startOf, $asKept): array {
        $f = $figures($p['account'], $p['end_date'], count($entries));
        $after = $lastEnd($p['account']) ?? $startOf($p['account'])['start_date'];

        return array_values(array_filter([$f['unmatched'] !== [] ? 'bank_line_unmatched' : null, $f['bank_balance'] !== $asKept($p['closing']) ? 'closing_balance_differs' : null, $p['end_date'] <= $after ? 'end_date_not_later' : null]));
    };
    $act['reconcile'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $figures, $asKept): void {
        $D['reconciliations'][$key] = ['id' => $nextId('reconciliations'), 'account' => $p['account'], 'end_date' => $p['end_date'], 'closing' => $asKept($p['closing']), 'last_entry_id' => count($entries), 'done_on' => $on, 'figures' => $figures($p['account'], $p['end_date'], count($entries))];
        $D['done'][$key] = 'reconciliation '.$D['reconciliations'][$key]['id'];
    };
    $why['reconciliation_undo'] = static function (array $p) use (&$D, $lastEnd): array {
        $r = $D['reconciliations'][$p['reconciliation']];

        return $lastEnd($r['account']) > $r['end_date'] ? ['not_the_latest_statement'] : [];
    };
    $act['reconciliation_undo'] = static function (array $p) use (&$D): void {
        $D['reconciliations'][$p['reconciliation']]['undone'] = true;
    };
    $why['void'] = static function (array $p) use (&$D, $heldAs, $tableOf, $inDeposit, $voidOf): array {
        $table = $tableOf($p['document']);
        $doc = $D[$table][$p['document']];
        $under = $table === 'deposits' && array_filter($D['deposits'], static fn (array $q, string $k): bool => $q['kind'] === 'return' && $voidOf($k) === null && in_array($q['returned_payment'], array_column($doc['rows'], 'payment'), true), ARRAY_FILTER_USE_BOTH) !== [];

        return [
            ...$heldAs($doc['entry']),
            ...($table === 'payments' && $inDeposit($p['document']) !== null ? ['payment_in_deposit'] : []),
            ...($under ? ['deposit_has_return'] : []), // R15, and the next.
            ...($table === 'deposits' && $doc['kind'] === 'return' ? ['return_not_voided'] : []),
        ];
    };
    $why['reverse_entry'] = static function (array $p) use (&$entries, $heldAs): array {
        return $heldAs((int) array_search($p['entry'], array_column($entries, 'number', 'id'), true));
    };

    // ---------------------------------------------------------------- what must be true of the whole state, whoever wrote it
    // Read from the rows with code of its own: the second way for each attempt, and the check after every event.
    $broken = static function () use (&$D, &$entries, $sides, $standingMatches, $undeposited, $UF, $oldCount): array {
        $out = [];
        $seen = [];
        $dates = [];
        foreach ($standingMatches() as $m) {
            [$bank, $money, $on] = $sides($m);
            $out[] = $bank !== $money ? 'sides_not_equal' : null;
            $out[] = $on !== [(string) $m['account']] ? 'another_account' : null;
            foreach (['bank_lines' => 'bank_line_matched', 'money_lines' => 'money_line_matched', 'start_items' => 'money_line_matched'] as $side => $reason) {
                foreach ($m[$side] as $id) {
                    $out[] = isset($seen[$side][$id]) ? $reason : null;
                    $seen[$side][$id] = $m;
                }
            }
            foreach ($m['bank_lines'] as $id) {
                $out[] = isset($D['import_removals'][$D['lines'][$id]['import']]) ? 'import_has_a_match' : null;
            }
        }
        // No match names a line the start settled, or an item of the start by its ledger line.
        foreach (array_keys($seen['money_lines'] ?? []) as $id) {
            [$e, $n] = array_map('intval', explode(':', $id));
            $item = array_filter($D['start_items'], static fn (array $i): bool => $i['entry'] === $e && $i['line_no'] === $n) !== [];
            foreach ($D['starts'] as $s) {
                if ($s['account'] === $entries[$e]['lines'][$n - 1]['account'] && $e <= $s['last_entry_id'] && $entries[$e]['date'] <= $s['start_date']) {
                    $out[] = $item ? 'start_item_by_its_line' : 'money_line_settled';
                }
            }
        }
        foreach ($D['starts'] as $s) {
            $items = array_sum(array_column(array_filter($D['start_items'], static fn (array $i): bool => $i['account'] === $s['account']), 'amount'));
            $out[] = $s['bank'] !== $s['books'] - $items ? 'start_does_not_agree' : null;
        }
        foreach ($D['reconciliations'] as $k => $r) {
            foreach ($D['reconciliations'] as $later) {
                if ($later['account'] === $r['account'] && $later['id'] > $r['id']) {
                    $out[] = $later['end_date'] <= $r['end_date'] ? 'end_date_not_later' : null;
                    $out[] = ($r['undone'] ?? false) && ! ($later['undone'] ?? false) ? 'not_the_latest_statement' : null;
                }
            }
            $sum = array_values(array_filter($D['starts'], static fn (array $s): bool => $s['account'] === $r['account']))[0]['bank'];
            foreach ($D['lines'] as $l) {
                if ($l['account'] === $r['account'] && $l['date'] <= $r['end_date'] && ! isset($D['import_removals'][$l['import']])) {
                    $sum += $l['amount'];
                    $out[] = ! isset($seen['bank_lines'][$l['id']]) ? 'bank_line_unmatched' : null;
                }
            }
            $out[] = $sum !== $r['closing'] ? 'closing_balance_differs' : null;
        }
        // A reversed entry the bank has shown needs a reversal the bank has shown too: only the door makes one.
        foreach ($entries as $e) {
            if ($e['reversed_by'] === null || $e['reversed_by'] <= $oldCount) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                $back = $seen['money_lines'][$e['reversed_by'].':'.$l['line_no']] ?? null;
                $bankLine = $seen['money_lines'][$e['id'].':'.$l['line_no']] ?? null;
                $settled = array_filter($D['starts'], static fn (array $s): bool => $s['account'] === $l['account'] && $e['id'] <= $s['last_entry_id']) !== [];
                if ($back === null && ($bankLine !== null || $settled)) {
                    $finished = array_filter($D['reconciliations'], static fn (array $r): bool => ! $settled && $r['account'] === $l['account'] && $D['lines'][$bankLine['bank_lines'][0]]['date'] <= $r['end_date']) !== [];
                    $out[] = $settled ? 'entry_settled' : ($finished ? 'entry_reconciled' : 'entry_matched');
                }
            }
        }
        // Undeposited funds: a voided payment is in a standing deposit exactly when one standing return stands beside it;
        // then the ledger's balance is the payments waiting, and the parts add up to it.
        $voided = array_column($D['voids'], 'document');
        $waiting = 0;
        $sound = true;
        foreach ($D['payments'] as $k => $p) {
            if ($p['account'] !== $UF) {
                continue;
            }
            $standing = $returns = $returnsEver = 0;
            foreach ($D['deposits'] as $q => $dep) {
                $stands = ! in_array($q, $voided, true);
                $standing += $stands && in_array($k, array_column($dep['rows'], 'payment'), true) ? 1 : 0;
                $returns += $stands && $dep['returned_payment'] === $k ? 1 : 0;
                $returnsEver += $dep['returned_payment'] === $k ? 1 : 0;
            }
            if (! in_array($k, $voided, true)) {
                $waiting += $standing === 0 ? $p['amount'] : 0;
            } elseif ($standing !== $returns) {
                $sound = false;
                $out[] = $returns > $standing ? 'deposit_has_return' : ($returnsEver > 0 ? 'return_not_voided' : 'payment_in_deposit');
            }
        }
        $funds = 0;
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                $funds += $l['account'] === $UF ? $l['amount'] : 0;
            }
        }
        $out[] = $undeposited('9999-12-31')['balance'] !== $funds || ($sound && $funds !== $waiting) ? 'undeposited_funds_wrong' : null;
        $out = array_values(array_unique(array_filter($out)));
        sort($out);

        return $out;
    };

    // ---------------------------------------------------------------- the attempts and the side readings
    $state = static function () use (&$D, &$entries, &$lock, &$numbers): string {
        return hash('sha256', serialize([$D, $entries, $lock, $numbers]));
    };
    $grouped = static function (array $list): array {
        $out = [];
        foreach ($list as $i) {
            $out[$i['after']][] = $i;
        }

        return $out;
    };
    $attemptsAfter = $grouped($b['not_posted']);
    $readingsAfter = $grouped($b['side_readings']);
    $eventsByKey = array_column($b['events'], null, 'key');
    // The second way for a file: the plain marks of each fault in its text, without the readers above.
    $marks = static function (array $p) use ($b, $toText): array {
        if ($p['file'] === null) {
            return $p['made_by_the_test']['size_bytes'] - $b['setup']['file_limit_bytes'] > 0 ? ['file_too_large'] : [];
        }
        $bytes = (string) file_get_contents(__DIR__.'/files/'.$p['file']);
        [$text] = $toText($bytes);
        preg_match_all('/<(CC|BANK)ACCTFROM>/', $text, $m);
        $kinds = str_contains($text, '<CURDEF>USD') && ! str_contains($text, '<SEVERITY>ERROR') ? array_values(array_unique($m[1])) : [];
        $owner = [];
        foreach ($b['setup']['bank_accounts'] as $a) {
            if ($a['number'] !== null && preg_match('/<ACCTID>'.$a['number'].'\b/', $text) === 1) {
                $owner[] = $a['account'];
            }
        }

        return array_values(array_filter([
            pathinfo($p['file'], PATHINFO_EXTENSION) === 'csv' && ! str_starts_with($text, 'Date') ? 'file_is_a_pdf' : null,
            preg_match('/<title>.*sign in/i', $text) === 1 ? 'file_is_a_web_page' : null,
            preg_match('/<SONRS>.*<SEVERITY>ERROR.*<\/SONRS>/s', $text) === 1 ? 'file_sign_on_error' : null,
            str_contains($text, '<INVSTMTRS>') && preg_match('/<(CC)?STMTRS>/', $text) !== 1 ? 'file_investments_only' : null,
            preg_match('/<CURDEF>(?!USD)/', $text) === 1 ? 'file_other_currency' : null,
            $kinds !== [] && $kinds !== [$p['account'] === '2010' ? 'CC' : 'BANK'] ? 'file_of_another_kind' : null,
            $kinds === ['BANK'] && $owner !== [] && $owner !== [$p['account']] && $p['account'] !== '2010' ? 'file_of_another_account' : null,
            preg_match('/,-?[0-9]+\.[0-9]{3,},/', $text) === 1 ? 'amount_not_read' : null,
        ]));
    };
    $notPosted = [];
    $removalsOf = static function (int $line) use (&$D): int {
        $n = 0;
        foreach ($D['match_removals'] as $k => $r) {
            $n += in_array($line, $D['matches'][$k]['bank_lines'], true) ? 1 : 0;
        }

        return $n;
    };
    $attempt = static function (array $np) use ($removalsOf, &$D, &$entries, &$lock, &$numbers, &$notPosted, $why, $act, $record, $post, $attemptOf, $lineAt, $lineKey, $state, $broken, $marks, $readFile, $sort, $countGroups, $eventsByKey, $check): void {
        $beforeIt = $state();
        $returns = null;
        $breaks = [];
        $fileLine = null;
        $counts = null;
        if ($np['action'] === 'repeat') {
            // The key of the form sent again was used by the event it repeats: what that made is returned.
            $returns = $D['request_keys'][$np['of']] ?? null;
            $reasons = [];
            $made = $D['matches'][$np['of']] ?? null;
            $from = $eventsByKey[$np['of']]['from_line'] ?? null;
            if ($from !== null) {
                $kind = $eventsByKey[$np['of']]['type'];
                $check('repeat '.$np['key'].': the key worked again from the line, the kind and the attempt is the match\'s', $made['request_key'] === $lineKey($lineAt($from), $kind, $attemptOf($lineAt($from))));
            }
            $check('repeat '.$np['key'].': the form\'s own key is the one its first sending used', $returns === $D['done'][$np['of']] && isset($eventsByKey[$np['of']]));
        } else {
            $p = $np[$np['action']] ?? $np;
            $reasons = $why[$np['action']]($p);
            if ($np['action'] === 'import' && $p['file'] !== null) {
                $r = $readFile($p['file'], $p['answers']);
                $fileLine = $r['file_line'];
                $counts = $reasons === [] ? $countGroups($sort($p['account'], $r['lines'])) : null;
            }
            // Applying it anyway, in the head: the state it would leave breaks the rule named.
            $kept = [$D, $entries, $lock, $numbers];
            switch ($np['action']) {
                case 'import':
                    $breaks = $marks($p);
                    if ($counts !== null) {
                        // A good file with nothing to bring in: brought in all the same, the finished statement no longer adds up.
                        foreach ($r['lines'] as $line) {
                            $D['lines'][] = ['id' => max(array_column($D['lines'], 'id')) + 1, 'import' => 'nowhere', 'account' => $p['account']] + $line;
                        }
                        $breaks = $broken() === ['bank_line_unmatched', 'closing_balance_differs'] ? ['date_in_reconciled_statement'] : $broken();
                    }
                    break;
                case 'record_from_line':
                    // The form's key is not the one the line has now.
                    $line = $lineAt($p['from_line']);
                    $now = $removalsOf($line);
                    $breaks = $lineKey($line, $p['kind'], $p['attempt']) !== $lineKey($line, $p['kind'], $now) ? ['line_changed'] : [];
                    break;
                case 'void':
                    $record['void'](['key' => $np['key'], 'done_on' => $np['attempted_on']] + $np);
                    $breaks = $broken();
                    break;
                case 'reverse_entry':
                    $id = (int) array_search($np['entry'], array_column($entries, 'number', 'id'), true);
                    $post('reversal', $np['date'], $np['attempted_on'], ['type' => 'ledger_entry', 'id' => $id, 'event' => 'reversed'], '', null, $id, $np['key']);
                    $breaks = $broken();
                    break;
                case 'typed_lines':
                    // Brought in as if no statement were finished: the finished one no longer adds up.
                    $line = $p['lines'][0];
                    $D['lines'][] = ['id' => 0, 'import' => 'nowhere', 'account' => $p['account']] + $line;
                    $breaks = $broken() === ['bank_line_unmatched', 'closing_balance_differs'] ? ['date_in_reconciled_statement'] : $broken();
                    break;
                default:
                    $act[$np['action']]($p, $np['key'], $np['attempted_on']);
                    $breaks = $broken();
                    foreach ($np['action'] === 'match' ? $p['bank_lines'] : [] as $where) {
                        $breaks = $removalsOf($lineAt($where)) !== $where['attempt'] ? [...$breaks, 'line_changed'] : $breaks;
                    }
                    if ($np['action'] === 'match_removal' && $breaks === ['bank_line_unmatched']) {
                        $breaks = ['match_reconciled']; // The finished statement would hold a line nothing accounts for.
                    }
            }
            [$D, $entries, $lock, $numbers] = $kept;
            sort($reasons);
            $leftOut = $counts !== null && $counts['new'] === 0 && $counts['in_a_reconciled_statement'] > 0;
            $check('attempt '.$np['key'].': applying it anyway would break exactly what is named', $breaks === ($leftOut ? ['date_in_reconciled_statement'] : $reasons));
        }
        $outcome = $returns !== null ? 'returns_existing' : ($reasons !== [] ? 'refused' : ($leftOut ? 'left_out' : 'would_post'));
        $check('attempt '.$np['key'].' ends as bank.json says', $outcome === $np['outcome'] && $reasons === $np['refused_because'] && $fileLine === ($np['file_line'] ?? null));
        $check('attempt '.$np['key'].' changes nothing', $state() === $beforeIt);
        $notPosted[] = ['key' => $np['key'], 'after' => $np['after'], 'action' => $np['action'], 'attempted_on' => $np['attempted_on'], 'outcome' => $outcome, 'refused_because' => $reasons, 'file_line' => $fileLine, 'counts' => $counts, 'returns' => $returns, 'applying_it_would_break' => $breaks];
    };
    $sideReadings = [];
    $sideReading = static function (array $s) use (&$D, &$entries, &$sideReadings, $readFile, $turn, $signsReversed, $sort, $countGroups, $bringIn, $confirmAccount, $state, $check): void {
        $r = $readFile($s['file'], $s['answers']);
        $asked = $signsReversed($r);
        $check('reading '.$s['key'].': the signs are asked about only when every DEBIT is above zero', $asked === ($s['signs_reversed'] !== null));
        $r = $s['signs_reversed'] === true ? $turn($r) : $r;
        $accountAsked = $confirmAccount($s['account'], $r, $s['account_confirmed'], $s['key']);
        $beforeIt = $state(); // What was confirmed about the account stays; nothing else is written.
        $sorted = $sort($s['account'], $r['lines'], $s['unticked']);
        $counts = $countGroups($sorted);
        $later = null;
        if ($s['brought_in_later'] ?? false) {
            // On a copy: brought in without what was unticked, then the file given again with every new line ticked.
            [$kept, $n] = [$D, count($D['lines'])];
            $bringIn($s['key'], $s['account'], $r['format'], $r, $sorted, $s['read_on']);
            $first = count($D['lines']) - $n;
            $again = $sort($s['account'], $r['lines']);
            $bringIn($s['key'].'/later', $s['account'], $r['format'], $r, $again, $s['read_on']);
            $later = ['brought_in_first' => $first, 'counts' => $countGroups($again), 'brought_in_then' => count($D['lines']) - $n - $first, 'given_once_more' => $countGroups($sort($s['account'], $r['lines']))];
            $check('reading '.$s['key'].': what was left out is new again, and then the whole file is here once', $later['brought_in_then'] === count($s['unticked']) && count($D['lines']) - $n === count($r['lines']) && $later['given_once_more']['already_here'] === count($r['lines']));
            $D = $kept;
        }
        $check('reading '.$s['key'].': the six counts add up to the file\'s lines, and no row is written', array_sum($counts) === count($r['lines']) && $state() === $beforeIt);
        $sideReadings[$s['key']] = ['after' => $s['after'], 'read_on' => $s['read_on'], 'account' => $s['account'], 'file' => $s['file'], 'signs_asked' => $asked, 'signs_reversed' => $s['signs_reversed'], 'account_asked' => $accountAsked, 'account_confirmed' => $s['account_confirmed'], 'unticked' => $s['unticked'], 'lines' => count($r['lines']), 'counts' => $counts, 'flagged' => count(array_filter(array_column($sorted, 'flag'))), 'brought_in_later' => $later,
            'each_line' => array_map(static fn (array $q): array => ['line' => $q['read']['line'], 'date' => $q['read']['date'], 'amount' => $q['read']['amount'], 'group' => $q['group'], 'like_bank_lines' => $q['like'], 'flag' => $q['flag']], $sorted)];
    };

    // ---------------------------------------------------------------- the two months, event by event
    $check('the setup day is after the expenses fixture\'s last day', $b['setup']['date'] > $x['report_dates']['daily']['to']);
    $afterEvent = static function (string $key) use ($readingsAfter, $attemptsAfter, $sideReading, $attempt): void {
        foreach ($readingsAfter[$key] ?? [] as $s) {
            $sideReading($s);
        }
        foreach ($attemptsAfter[$key] ?? [] as $np) {
            $attempt($np);
        }
    };
    $afterEvent('setup');
    $previous = $b['setup']['date'];
    $done = ['setup' => $previous];
    $postsNothing = ['bank_start', 'import', 'typed_lines', 'import_removal', 'match', 'match_removal', 'rule', 'reconcile'];
    $reworks = 0;
    foreach ($b['events'] as $ev) {
        $key = $ev['key'];
        $on = $done[$key] = $ev['done_on'];
        $check('event '.$key.' is done on or after the one before', $on >= $previous);
        $previous = $on;
        $ledgerBefore = $entries;
        $formLine = isset($ev['from_line']) ? $D['lines'][$lineAt($ev['from_line'])] : null;
        if (isset($why[$ev['type']])) {
            $check('event '.$key.' breaks no rule', $why[$ev['type']]($ev) === []);
            $act[$ev['type']]($ev, $key, $on);
        } else {
            if ($formLine !== null) {
                $check('event '.$key.' is recorded from a line not matched, by a form of its attempt', $why['record_from_line']($ev) === []);
                $sign = $ev['type'] === 'vendor_refund' ? 1 : -1;
                $check('event '.$key.' has the line\'s account and amount, and its date', ($ev['paid_from'] ?? $ev['paid_into']) === $formLine['account'] && $sign * $ev['amount'] === $formLine['amount'] && $ev['date'] === $formLine['date']);
                $suggests = array_filter($D['rules'], static fn (array $r): bool => $ruleHits($r, $formLine));
                $check('event '.$key.' follows the rule that speaks, or none does', array_key_first($suggests) === $ev['rule'] && ($ev['rule'] === null ? $ev['memo'] === $formLine['description'] : [$ev['vendor'], $ev['lines'][0]['account'], $ev['memo'], $ev['type']] === [$D['rules'][$ev['rule']]['vendor'], $D['rules'][$ev['rule']]['to_account'], $D['rules'][$ev['rule']]['memo'], $D['rules'][$ev['rule']]['kind']]));
            }
            $record[$ev['type']]($ev);
            $D['done'][$key] = $docLabel($key).' ('.$entries[$entryOf($key)]['number'].')';
            if ($formLine !== null) {
                $requestKey = $lineKey($formLine['id'], $ev['type'], $ev['attempt']);
                $D['expenses'][$key]['request_key'] = $requestKey;
                $makeMatch($key, $formLine['account'], 'recorded', [$formLine['id']], [$moneyLine($entryOf($key), $formLine['account'])], [], $ev['rule'], ['type' => $ev['type'], 'id' => $D['expenses'][$key]['id']], $requestKey, $on);
                $D['done'][$key] .= ' and match '.$D['matches'][$key]['id'];
            }
        }
        $D['request_keys'][$key] = $D['done'][$key];
        $check('after '.$key.': the whole state is sound', $broken() === []);
        $check('after '.$key.': '.(in_array($ev['type'], $postsNothing, true) ? 'nothing was posted' : 'no earlier entry changed but to name its reversal'), in_array($ev['type'], $postsNothing, true) ? $entries === $ledgerBefore : count($entries) > count($ledgerBefore) && array_map(static fn (array $e): array => ['reversed_by' => null] + $e, array_slice($entries, 0, count($ledgerBefore), true)) === array_map(static fn (array $e): array => ['reversed_by' => null] + $e, $ledgerBefore));
        $check('after '.$key.': receivables by customer in the ledger are the documents\'', $ledgerBy($AR, '9999-12-31') === $arFromDocuments('9999-12-31'));
        foreach ($D['reconciliations'] as $k => $r) {
            // Worked again from the entries up to its last entry id, a finished statement says what it said.
            $again = $figures($r['account'], $r['end_date'], $r['last_entry_id']);
            $check('after '.$key.': the statement '.$k.' worked again is unchanged and its equation holds', $again === $r['figures'] && $r['closing'] === $again['books'] - $again['outstanding_total'] + $again['straddling_total'] && $r['closing'] === $again['bank_balance']);
            $reworks++;
        }
        $afterEvent($key);
    }
    $check('every attempt and every side reading was made', count($notPosted) === count($b['not_posted']) && count($sideReadings) === count($b['side_readings']));
    foreach ([...$b['not_posted'], ...$b['side_readings']] as $np) {
        $check($np['key'].' is tried no earlier than what it follows', ($np['attempted_on'] ?? $np['read_on']) >= $done[$np['after']]);
    }

    foreach ($D['imports'] as $k => $i) {
        $check('import '.$k.': its six counts add up to its lines, and its new ones are its bank lines', count($i['counts']) === 6 && array_sum($i['counts']) === $i['lines'] && $i['counts']['new'] === count(array_filter($D['lines'], static fn (array $l): bool => $l['import'] === $k)));
    }

    foreach ($D['reconciliations'] as $k => $r) {
        $check('statement '.$k.': its count of bank lines is the account\'s standing lines up to its end date', $r['figures']['bank_lines'] === count(array_filter($standingLines($r['account']), static fn (array $l): bool => $l['date'] <= $r['end_date'])));
    }

    // ---------------------------------------------------------------- R1 and R13a where the story has no case: four worked on copies
    // Checking on August 31 as it stands at the end, with one more match each time.
    $formulaCases = [];
    foreach ([
        'at the bank in August, in the books in September' => ['bank' => ['2027-08-30' => -500], 'books' => ['2027-09-02' => -500], 'hand' => [374171, 362671, -12000, 1, -500]],
        'one document, a bank line on each side of the end date' => ['bank' => ['2027-08-31' => -300, '2027-09-01' => -200], 'books' => ['2027-08-31' => -500], 'hand' => [374371, 362171, -12000, 1, 200]],
        'money lines alone, both in August' => ['bank' => [], 'books' => ['2027-08-29' => 1000, '2027-08-30' => -1000], 'hand' => [374671, 362671, -12000, 1, 0]],
        'money lines alone, one in August and one in September' => ['bank' => [], 'books' => ['2027-08-29' => 1000, '2027-09-02' => -1000], 'hand' => [374671, 363671, -11000, 2, 0]],
    ] as $case => $c) {
        $kept = [$D, $entries, $lock, $numbers];
        [$bankIds, $money] = [[], []];
        foreach ($c['bank'] as $d => $amount) {
            $id = $nextId('bank_lines');
            $D['lines'][$id] = ['id' => $id, 'import' => 'import-checking-sep', 'account' => '1010', 'date' => $d, 'amount' => $amount];
            $bankIds[] = $id;
        }
        foreach ($c['books'] as $d => $amount) {
            $money[] = $moneyLine($post('journal', $d, '2027-10-01', ['type' => 'case', 'id' => 0, 'event' => 'case'], $case, [['account' => '1010', 'amount' => $amount], ['account' => '6040', 'amount' => -$amount]], null, 'case '.$d), '1010');
        }
        $check('case "'.$case.'": an allowed shape', $shapeRefusals(array_values($c['bank']), array_values($c['books']), $bankIds === [] ? 'Entered twice.' : null) === []);
        $makeMatch('case', '1010', 'matched', $bankIds, $money, [], null, null, 'case', '2027-10-01');
        $f = $figures('1010', '2027-08-31', count($entries));
        $worked = [$f['bank_balance'], $f['books'], $f['outstanding_total'], count($f['outstanding']), $f['straddling_total']];
        $check('case "'.$case.'": the figures are those worked by hand and the equation holds', $worked === $c['hand'] && $worked[0] === $worked[1] - $worked[2] + $worked[4]);
        $formulaCases[$case] = ['end_date' => '2027-08-31', 'bank_lines' => $c['bank'], 'money_lines' => $c['books'], 'bank' => $worked[0], 'books' => $worked[1], 'outstanding_total' => $worked[2], 'outstanding_count' => $worked[3], 'straddling_total' => $worked[4]];
        [$D, $entries, $lock, $numbers] = $kept;
    }

    // ---------------------------------------------------------------- the files, a second way
    $files = [];
    foreach ($b['files'] as $f) {
        $p = array_values(array_filter([...$b['events'], ...$b['side_readings']], static fn (array $e): bool => ($e['file'] ?? null) === $f['file']));
        $r = $readFile($f['file'], $p[0]['answers'] ?? null);
        $good = $r['refused'] === null;
        $check('file '.$f['file'].' has the format bank.json names, and LF line ends', ($f['format'] === null || $f['format'] === $r['format']) && ! str_contains($r['text'], "\r"));
        if ($good && $r['format'] !== 'csv') {
            // Another reading: the amounts by pattern, and the XML form by PHP's own XML reader.
            preg_match_all('/<TRNAMT>(-?)([0-9]+)\.([0-9]{2})/', $r['text'], $m, PREG_SET_ORDER);
            $check('file '.$f['file'].': the amounts by pattern are the reader\'s', array_map(static fn (array $q): int => (int) ($q[1].$q[2].$q[3]), $m) === array_column($r['lines'], 'amount'));
            if (str_starts_with($r['text'], '<?xml')) {
                $xml = new SimpleXMLElement($r['text']);
                $check('file '.$f['file'].': PHP\'s XML reader finds the same lines', array_map(static fn (SimpleXMLElement $t): array => [(string) $t->FITID, (string) $t->NAME, str_replace('-', '', $r['lines'][0]['date']) === substr((string) $xml->xpath('//STMTTRN')[0]->DTPOSTED, 0, 8)], $xml->xpath('//STMTTRN')) === array_map(static fn (array $l): array => [$l['fitid'], $l['description'], true], $r['lines']));
            }
        }
        if ($good && $r['format'] === 'csv') {
            // The bank's own running balance: each row's is the one before plus its amount.
            $ok = true;
            foreach ($r['lines'] as $i => $l) {
                $ok = $ok && ($i === 0 || $l['balance'] === $r['lines'][$i - 1]['balance'] + $l['amount']);
            }
            $check('file '.$f['file'].': its running balance follows its amounts', $ok);
        }
        $files[$f['file']] = ['plan_item' => $f['plan_item'], 'size' => $r['size'], 'sha256' => $r['sha256'], 'encoding' => $r['encoding'], 'refused' => $good ? null : $r['refused'], 'file_line' => $r['file_line']] + ($good ? [
            'format' => $r['format'], 'form' => $r['form'], 'headings' => $r['headings'] ?? null, 'date_order_asked' => $r['date_order_asked'] ?? null, 'signs_look_reversed' => $signsReversed($r),
            'account_key_text' => $r['key_text'], 'account_key' => $r['key_text'] === null ? null : hash('sha256', $r['key_text']), 'last_four' => $r['last_four'],
            'bank_balance' => $r['balance'], 'bank_balance_date' => $r['balance_date'], 'total' => array_sum(array_column($r['lines'], 'amount')),
            'lines' => array_map(static fn (array $l): array => ['line' => $l['line'], 'date' => $l['date'], 'amount' => $l['amount'], 'description' => $l['description'], 'memo' => $l['memo'], 'check_number' => $l['check_number'], 'fitid' => $l['fitid'], 'type' => $l['type'], 'long_digit_runs_end' => $sixteenDigits($l['description'])], $r['lines']),
        ] : []);
    }
    $stored = array_map('basename', (array) glob(__DIR__.'/files/*'));
    sort($stored);
    $named = array_column($b['files'], 'file');
    sort($named);
    $check('files/ holds exactly the files bank.json names', $stored === $named);
    $check('the three CSV files run on: each starts from the bank\'s balance before it', $files['checking-aug-a.csv']['bank_balance'] === 574765 + $files['checking-aug-a.csv']['total'] && $files['checking-sep.csv']['bank_balance'] === $files['checking-aug-b.csv']['bank_balance'] + $files['checking-sep.csv']['total']);
    $check('the QFX is the two CSV files\' month: the same dates and amounts', array_map(static fn (array $l): array => [$l['date'], $l['amount']], $files['checking-aug.qfx']['lines']) === array_map(static fn (array $l): array => [$l['date'], $l['amount']], [...$files['checking-aug-a.csv']['lines'], ...array_slice($files['checking-aug-b.csv']['lines'], 1)]));
    $check('the reversed file is the card\'s with every sign turned', array_map(static fn (array $l): array => [strtolower($l['fitid']), $l['date'], -$l['amount'], $l['description']], $files['card-reversed.ofx']['lines']) === array_map(static fn (array $l): array => [strtolower($l['fitid']), $l['date'], $l['amount'], $l['description']], $files['card-aug.ofx']['lines']) && $files['card-reversed.ofx']['bank_balance'] === -$files['card-aug.ofx']['bank_balance']);
    $check('only the September file is not ASCII, and only it is Windows-1252', array_keys(array_filter($files, static fn (array $f): bool => $f['encoding'] === 'Windows-1252')) === ['checking-sep.csv'] && array_filter($named, static fn (string $f): bool => $f !== 'checking-sep.csv' && preg_match('/[^\x00-\x7F]/', (string) file_get_contents(__DIR__.'/files/'.$f)) === 1) === []);

    // Any two cuts of August that meet or overlap bring in the month exactly, but for the one the plan names: the first
    // ends after the first of two alike and the second begins with only the second.
    $month = array_map($identityText, array_map(static fn (array $l): array => ['fitid' => null] + $l, [...$files['checking-aug-a.csv']['lines'], ...array_slice($files['checking-aug-b.csv']['lines'], 1)]));
    $n = count($month);
    $whole = array_count_values($month);
    $exact = $short = 0;
    for ($end = 0; $end <= $n; $end++) {
        for ($from = 0; $from <= $end; $from++) {
            $have = array_count_values(array_slice($month, 0, $end));
            foreach (array_count_values(array_slice($month, $from)) as $id => $count) {
                $have[$id] = ($have[$id] ?? 0) + max(0, $count - ($have[$id] ?? 0));
            }
            ksort($have);
            ksort($whole);
            $exact += $have === $whole ? 1 : 0;
            $short += $have !== $whole && [$end, $from] === [7, 7] && array_sum($have) === $n - 1 ? 1 : 0;
        }
    }
    $check('of the 91 pairs of cuts, 90 bring in the month exactly and the one the plan warns of is a line short', [$exact, $short] === [90, 1]);

    // ---------------------------------------------------------------- the bank and the books, day by day
    $allLines = $linesOf($entries);
    $perDay = $days($b['report_dates']['daily']['from'], $b['report_dates']['daily']['to']);
    $byDay = [];
    foreach (array_keys($bankSetup) as $account) {
        $account = (string) $account;
        foreach ($perDay as $d) {
            $f = $figures($account, $d, count($entries));
            $check("on $d the bank's balance of $account is the books' less outstanding", $f['bank_balance'] === $f['books'] - $f['outstanding_total'] + $f['straddling_total']);
            $byDay[$account][$d] = [$f['bank_balance'], $f['books'], $f['outstanding_total'], $f['straddling_total']];
        }
    }
    $fundsByDay = [];
    foreach ($perDay as $d) {
        $u = $undeposited($d);
        $check("on $d undeposited funds is its payments less its deposits", $u['balance'] === array_sum($ledgerBy($UF, $d)));
        $check("on $d receivables by customer are the documents'", $ledgerBy($AR, $d) === $arFromDocuments($d));
        $fundsByDay[$d] = $u['balance'];
    }
    // The bank's own running balances in the CSV files are the days' balances here.
    foreach (['checking-aug-a.csv', 'checking-aug-b.csv', 'checking-sep.csv'] as $file) {
        $r = $readFile($file, $file === 'checking-sep.csv' ? 'out-and-in-day-first' : 'one-amount-month-first');
        foreach (array_column($r['lines'], 'balance', 'date') as $d => $bal) {
            if ($file !== 'checking-aug-a.csv' || $d !== '2027-08-12') { // The first file has one of that day's two lines.
                $check("$file: the bank's balance after $d is the one worked here", $byDay['1010'][$d][0] === $bal);
            }
        }
    }

    // ---------------------------------------------------------------- a returned payment restores the books (Done when)
    foreach (['return-pinecrest' => 'pay-pinecrest-aug', 'return-hollis' => 'pay-hollis-aug'] as $door => $payment) {
        $without = $D['payments'][$payment];
        $move = [];
        foreach ($entries as $e) {
            if (in_array($e['key'], [$door, $door.'/return', $payment], true)) {
                foreach ($e['lines'] as $l) {
                    $move[$l['account'].'|'.$l['contact']] = ($move[$l['account'].'|'.$l['contact']] ?? 0) + $l['amount'];
                }
            }
        }
        // Hollis's own deposit stays, so its money is taken out of checking against undeposited funds.
        $check('the return of '.$payment.' leaves receivables as if it had never been paid', $move[$AR.'|'.$without['contact']] === 0);
        $check('the return of '.$payment.' takes its amount out of the bank and leaves undeposited funds', $door === 'return-pinecrest' ? array_filter($move) === [] : ($move['1010|'] === -$without['amount'] && $move[$UF.'|'] === $without['amount'] && $inDeposit($payment) === 'dep-checks-aug'));
    }

    // ---------------------------------------------------------------- the period's entries and the reports
    $newEntries = array_slice($entries, $oldCount, null, true);
    $check('the first 174 entries are July\'s, unchanged', array_slice($entries, 0, $oldCount, true) === $entriesOfJuly);
    $check('the whole ledger sums to zero', array_sum(array_column($allLines, 'amount')) === 0);
    $gapless = true;
    foreach (array_values(array_filter(array_column($entries, 'number'), static fn (string $q): bool => str_starts_with($q, 'J-'))) as $i => $q) {
        $gapless = $gapless && $q === 'J-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
    }
    $check('entry numbers J-0001 onwards have no gap', $gapless);
    foreach ($newEntries as $e) {
        $check('entry '.$e['number'].' is dated in the two months and not after the day it was recorded', $e['date'] >= '2027-08-01' && $e['date'] <= $e['posted_on']);
        $bankLines = array_filter($e['lines'], static fn (array $l): bool => $isBank($l['account']));
        $check('entry '.$e['number'].': every bank or card line it has is matched once, and it is the first line but for a transfer\'s second', array_filter($bankLines, static fn (array $l): bool => $matchOf('money_lines', $e['id'].':'.$l['line_no']) === null) === [] && ($e['kind'] === 'transfer' || $bankLines === [] || (count($bankLines) === 1 && $e['lines'][0] === reset($bankLines))));
    }
    $tb = $bs = $re = $ar = $ap = $funds = [];
    foreach ($b['report_dates']['month_ends'] as $d) {
        $tb[$d] = $trialBalance($allLines, $d);
        $bs[$d] = $balanceSheet($allLines, $d);
        $re[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, $AR, 1);
        $ap[$d] = $byContact($allLines, $d, $AP, -1);
        $funds[$d] = $undeposited($d);
        $check("the trial balance on $d balances", $tb[$d]['debit_total'] === $tb[$d]['credit_total']);
        $check("the balance sheet on $d balances", $bs[$d]['total_assets'] === $bs[$d]['total_liabilities_and_equity']);
    }
    $check('July 31\'s reports are the expenses fixture\'s, the two months posted', [$tb['2027-07-31'], $bs['2027-07-31'], $ar['2027-07-31']] === [$oldExp['trial_balances']['2027-07-31'], $oldExp['balance_sheets']['2027-07-31'], $oldExp['receivables']['2027-07-31']]);
    $is = [];
    foreach ($b['report_dates']['periods'] as $p) {
        $is[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
        $check('the income statement '.$p['label'].' agrees with the entries', $is[$p['label']]['net_income'] === $netIncome($allLines, $p['from'], $p['to']));
    }
    $check('the two months\' net income is the change in net assets', $is['2027-08-to-09']['net_income'] === $bs['2027-09-30']['total_equity'] - $bs['2027-07-31']['total_equity']);
    $eq = $equation($allLines, $perDay);
    foreach ($eq as $d => [$a, $l, $q]) {
        $check("assets equal liabilities and equity on $d", $a === $l + $q);
    }
    $range = $b['report_dates']['ledger_range'];

    // ---------------------------------------------------------------- the plan's own table, compared
    $agrees = [];
    $compare = static function (string $what, $mine, $plan) use (&$agrees): void {
        $agrees[] = ['what' => $what, 'worked' => $mine, 'plan' => $plan, 'agrees' => $mine === $plan];
    };
    $says = $b['plan_says'];
    $august = array_filter($newEntries, static fn (array $e): bool => $e['date'] <= '2027-08-31');
    $compare('entries dated in August', count($august), $says['entries']['august']);
    $compare('entries dated in September', count($newEntries) - count($august), $says['entries']['september']);
    $compare('the first, August\'s last and the last entry', [reset($newEntries)['number'], end($august)['number'], end($newEntries)['number']], [$says['entries']['first'], $says['entries']['last_of_august'], $says['entries']['last']]);
    foreach (['2027-08-31', '2027-09-30'] as $d) {
        $s = $says[$d];
        foreach (['checking' => '1010', 'card' => '2010', 'savings' => '1020'] as $name => $code) {
            $compare("$name, books, $d", $byDay[$code][$d][1], $s[$name.'_books']);
            $compare("$name, bank, $d", $byDay[$code][$d][0], $s[$name.'_bank']);
        }
        $compare("outstanding on checking, $d", $byDay['1010'][$d][2], $s['outstanding']);
        $compare("undeposited funds, $d", $fundsByDay[$d], $s['undeposited_funds']);
        $compare("receivables, $d", $ar[$d]['total'], $s['receivables']);
        $compare("receivables by customer, $d", $ar[$d]['by_contact'], $s['by_customer']);
    }
    foreach ($says['files'] as $k => $s) {
        $c = isset($D['imports'][$k]) ? ['lines' => $D['imports'][$k]['lines']] + $D['imports'][$k]['counts'] : ['lines' => $sideReadings[$k]['lines']] + $sideReadings[$k]['counts'];
        $compare('lines of '.$k, array_intersect_key($c, $s), $s);
    }
    $compare('lines flagged in reused-id.ofx', $sideReadings['reused-id']['flagged'], 1);
    $check('every figure of section L agrees with what is worked here', array_filter($agrees, static fn (array $q): bool => ! $q['agrees']) === []);

    // ---------------------------------------------------------------- the figures as they are stored
    $new = static fn (string $table): array => array_diff_key($D[$table], array_flip($oldKeys[$table] ?? []));
    $keyed = static fn (array $rows, callable $out): array => array_values(array_map(static fn (string $k, array $r): array => ['id' => $r['id'], 'key' => $k] + $out($r, $k), array_keys($rows), $rows));
    $lineLabel = static function (string $id) use (&$entries): string {
        [$e, $n] = explode(':', $id);

        return $entries[(int) $e]['number'].' line '.$n;
    };
    $num = static fn (int $id): string => $entries[$id]['number'];
    $removed = static fn (?array $r): ?array => $r === null ? null : ['id' => $r['id'], 'reason' => $r['reason'], 'on' => $r['done_on']];
    $made = array_count_values(array_column($standingMatches(), 'made'));
    ksort($made);
    $kinds = array_count_values(array_column($newEntries, 'kind'));
    ksort($kinds);
    ksort($D['ids']);

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from bank.json, files/, ../LarkspurExpenses/expenses.json, ../LarkspurInvoicing/invoicing.json and ../LarkspurYear/year.json: Larkspur Piano Service\'s bank lines, matches and statements, August and September 2027, continuing the three earlier fixtures. Amounts in cents with the ledger\'s sign unless a report shows them on the account\'s normal side. Not edited by hand.',
        'counts' => [
            'entries_before' => $oldCount, 'entries_posted' => count($newEntries), 'entries' => count($entries), 'first_new_entry' => reset($newEntries)['number'], 'last_new_entry' => end($newEntries)['number'], 'by_kind' => $kinds,
            'events' => count($b['events']), 'imports' => count($D['imports']), 'bank_lines' => count($D['lines']), 'bank_lines_standing' => count($standingLines()), 'matches' => count($D['matches']), 'matches_standing' => count($standingMatches()), 'matches_standing_by_made' => $made,
            'reconciliations' => count($D['reconciliations']), 'side_readings' => count($sideReadings), 'not_posted' => count($notPosted), 'not_posted_by_outcome' => array_count_values(array_column($notPosted, 'outcome')),
            'statements_worked_again' => $reworks, 'earlier_figures_compared' => $compared,
        ],
        'last_ids' => $D['ids'],
        'plan_figures' => $agrees,
        'files' => $files,
        'side_readings' => $sideReadings,
        'bank_accounts' => array_map(static fn (string $a): array => ['account' => $acctLabel($a), 'file_key' => $D['account_keys'][$a] ?? null, 'last_four' => isset($D['account_keys'][$a]) ? $bankSetup[$a]['last_four'] : null, 'csv_answers' => $D['csv_answers_kept'][$a] ?? null], array_map('strval', array_keys($bankSetup))),
        'bank_starts' => $keyed($D['starts'], static fn (array $s): array => ['account' => $s['account'], 'start_date' => $s['start_date'], 'bank' => $s['bank'], 'books' => $s['books'], 'last_entry_id' => $s['last_entry_id'], 'done_on' => $s['done_on'], 'outstanding' => $keyed(array_filter($D['start_items'], static fn (array $i): bool => $i['account'] === $s['account']), static fn (array $i): array => ['money_line' => $num($i['entry']).' line '.$i['line_no'], 'date' => $i['date'], 'amount' => $i['amount']])]),
        'imports' => $keyed($D['imports'], static fn (array $i, string $k): array => array_diff_key($i, ['id' => 1, 'positions' => 1]) + ['taken_off' => $removed($D['import_removals'][$k] ?? null)]),
        'bank_lines' => array_values(array_map(static fn (array $l): array => ['id' => $l['id'], 'import' => $l['import'], 'line' => $l['line'], 'account' => $l['account'], 'date' => $l['date'], 'amount' => $l['amount'], 'description' => $l['description'], 'memo' => $l['memo'], 'check_number' => $l['check_number'], 'fitid' => $l['fitid'], 'identity_text' => $l['identity_text'], 'identity' => $l['identity'], 'ordinal' => $l['ordinal'], 'flag' => $l['flag'], 'counts' => ! isset($D['import_removals'][$l['import']]), 'match' => $matchOf('bank_lines', $l['id']), 'attempt' => $attemptOf($l['id'])], $D['lines'])),
        'rules' => $keyed($D['rules'], static fn (array $r, string $k): array => array_diff_key($r, ['id' => 1]) + ['speaks_for_bank_lines' => array_values(array_column(array_filter($standingLines(), static fn (array $l): bool => $ruleHits($r, $l)), 'id'))]),
        'matches' => $keyed($D['matches'], static fn (array $m, string $k): array => ['account' => $m['account'], 'made' => $m['made'], 'rule' => $m['rule'], 'document' => $m['document'], 'bank_lines' => $m['bank_lines'], 'money_lines' => array_map($lineLabel, $m['money_lines']), 'start_items' => array_map(static fn (string $i): int => $D['start_items'][$i]['id'], $m['start_items']), 'bank_side' => $sides($m)[0], 'books_side' => $sides($m)[1], 'request_key' => $m['request_key'], 'done_on' => $m['done_on'], 'taken_off' => $removed($D['match_removals'][$k] ?? null)]),
        'reconciliations' => $keyed($D['reconciliations'], static fn (array $r): array => [
            'account' => $r['account'], 'end_date' => $r['end_date'], 'closing' => $r['closing'], 'done_on' => $r['done_on'], 'last_entry_id' => $r['last_entry_id'], 'last_entry' => $num($r['last_entry_id']),
            'every_line_matched' => $r['figures']['unmatched'] === [], 'start_balance' => $r['figures']['start_balance'], 'bank_lines' => $r['figures']['bank_lines'], 'bank_lines_total' => $r['figures']['bank_lines_total'], 'bank_balance' => $r['figures']['bank_balance'], 'balance_agrees' => $r['figures']['bank_balance'] === $r['closing'],
            'books' => $r['figures']['books'], 'outstanding' => $r['figures']['outstanding'], 'outstanding_total' => $r['figures']['outstanding_total'], 'outstanding_count' => count($r['figures']['outstanding']), 'straddling' => $r['figures']['straddling'], 'straddling_total' => $r['figures']['straddling_total'],
            'books_differ_line' => sprintf('%d = %d - (%d) + (%d)', $r['closing'], $r['figures']['books'], $r['figures']['outstanding_total'], $r['figures']['straddling_total']),
            'recorded_since' => array_values(array_map(static fn (array $e): string => $e['number'], array_filter($entries, static fn (array $e): bool => $e['id'] > $r['last_entry_id'] && $e['date'] <= $r['end_date'] && in_array($r['account'], array_column($e['lines'], 'account'), true)))),
        ]),
        'formula_cases' => $formulaCases,
        'deposits' => $keyed($D['deposits'], static fn (array $q): array => ['kind' => $q['kind'], 'account' => $q['account'], 'date' => $q['date'], 'amount' => $q['amount'], 'memo' => $q['memo'], 'returned_payment_id' => $q['returned_payment'] === null ? null : $D['payments'][$q['returned_payment']]['id'], 'entry' => $num($q['entry']), 'lines' => array_map(static fn (array $r, int $i): array => ['line_no' => $i + 1, 'customer_payment_id' => $r['payment'] === null ? null : $D['payments'][$r['payment']]['id'], 'account' => $r['account'], 'amount' => $r['amount'], 'memo' => $r['memo']], $q['rows'], array_keys($q['rows'])), 'request_key' => $q['request_key']]),
        'expenses' => $keyed($new('expenses'), static fn (array $q, string $k): array => ['label' => $q['label'], 'kind' => $q['kind'], 'date' => $q['date'], 'recorded_on' => $q['done_on'], 'vendor' => $cname($q['vendor']), 'account' => $q['account'], 'method' => $q['method'], 'reference' => $q['reference'], 'memo' => $q['memo'], 'amount' => $q['amount'], 'lines' => $q['lines'], 'refunds' => $q['refunds'] === null ? null : $docLabel($q['refunds']), 'entry' => $num($q['entry']), 'request_key' => $q['request_key'] ?? $k]),
        'transfers' => $keyed($new('transfers'), static fn (array $q): array => ['date' => $q['date'], 'from' => $q['from'], 'to' => $q['to'], 'amount' => $q['amount'], 'memo' => $q['memo'], 'entry' => $num($q['entry'])]),
        'invoices' => $keyed($new('invoices'), static fn (array $q, string $k): array => ['number' => $q['number'], 'draft' => $q['draft'], 'customer' => $cname($q['contact']), 'issue_date' => $q['date'], 'due_date' => $q['due_date'], 'subtotal' => $q['subtotal'], 'tax' => $q['tax'], 'total' => $q['total'], 'entry' => $num($q['entry']), 'open' => array_combine(['2027-08-31', '2027-09-30'], [$openOn($k, '2027-08-31'), $openOn($k, '2027-09-30')])]),
        'earlier_invoices_open' => ['INV-1054' => [$openOn('inv-1054', '2027-08-31'), $openOn('inv-1054', '2027-09-30')], 'INV-1056' => [$openOn('inv-1056', '2027-08-31'), $openOn('inv-1056', '2027-09-30')]],
        'payments' => $keyed($new('payments'), static fn (array $q, string $k): array => ['customer' => $cname($q['contact']), 'date' => $q['date'], 'amount' => $q['amount'], 'method' => $q['method'], 'reference' => $q['reference'], 'account' => $q['account'], 'entry' => $num($q['entry']), 'deposit' => $inDeposit($k) === null ? null : $D['deposits'][$inDeposit($k)]['id'], 'void' => $voidOf($k) === null ? null : ['date' => $voidOf($k)['date'], 'entry' => $num($voidOf($k)['entry'])]]),
        'voids' => $keyed(array_slice($D['voids'], $oldVoids), static fn (array $q): array => ['document_type' => $q['document_type'], 'document' => $docLabel($q['document']), 'date' => $q['date'], 'reason' => $q['reason'], 'reversal_entry' => $num($q['entry']), 'reverses' => $num($entries[$q['entry']]['reverses'])]),
        'entries' => array_values(array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $newEntries)),
        'not_posted' => $notPosted,
        'bank_and_books_by_day' => ['columns' => ['bank', 'books', 'outstanding', 'straddling'], 'accounts' => $byDay],
        'undeposited_funds_by_day' => $fundsByDay,
        'undeposited_funds' => $funds,
        'trial_balances' => $tb,
        'balance_sheets' => $bs,
        'retained_earnings' => $re,
        'income_statements' => $is,
        'receivables' => $ar,
        'payables' => $ap,
        'ledgers' => [$range['from'].' to '.$range['to'] => $ledgers($allLines, $range['from'], $range['to'])],
        'equation_by_day' => ['columns' => ['assets', 'liabilities', 'equity'], 'days' => $eq],
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})($larkspurBankSupportDir);

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspurBank, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspurBank['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspurBank['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspurBank['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspurBank['checks']['total'].' checks, '.count($larkspurBank['checks']['failed'])." failed.\n";
}

return $larkspurBank;
