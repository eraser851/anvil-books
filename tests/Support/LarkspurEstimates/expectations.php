<?php

/*
 * Larkspur Piano Service, February and March 2028: the estimates fixture's
 * expected figures, worked out from estimates.json and the six fixtures it
 * continues (../LarkspurYear/year.json, ../LarkspurInvoicing/invoicing.json,
 * ../LarkspurExpenses/expenses.json, ../LarkspurBank/bank.json with two of its
 * statement files, ../LarkspurBills/bills.json and
 * ../LarkspurRecurring/recurring.json; their expected.json files are only
 * compared with, never used to work a figure). BOOKS_ROAD_AFTER_0.9_PLAN.md,
 * Part 2, sections P and Q. The business and every figure are SYNTHETIC.
 *
 * Like the scripts beside it, this one uses none of Books' classes, no
 * framework and no Composer autoload, so it cannot share a mistake with the
 * engine it checks. It does not load the other six scripts: it posts all they
 * post again. Money is whole cents in PHP integers and no float appears.
 *
 *     php tests/Support/LarkspurEstimates/expectations.php                  writes expected.json
 *     php tests/Support/LarkspurEstimates/expectations.php --check          fails if expected.json is stale or a check fails
 *     php tests/Support/LarkspurEstimates/expectations.php --support=DIR    reads the six earlier fixtures' folders from DIR
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules: the earlier fixtures' for what they record; and the plan's
 * section P with decisions G24 to G28:
 *
 * - X1 An estimate posts nothing: every report is the same before and after
 *   each thing done with it (P, Q).
 * - X2 Issuing gives the next EST- number and fixes the estimate, with copies
 *   of the names, the addresses and the rate in force on its date (P).
 * - X3 Its figures are an invoice's: line amounts and one tax, each rounded
 *   half away from zero (P).
 * - X4 An answer is dated on or after the estimate, and the latest counts;
 *   past its date with none it is out of date, which is worked out (P).
 * - X5 A changed offer is a new estimate that names the one it replaces (P).
 * - X6 Lines are copied to an invoice draft, with a link by line that follows
 *   the draft to its invoice; a discarded draft and a void invoice no longer
 *   count; a line that counts needs a tick to be taken again (P).
 * - X7 The lock date is not asked of an estimate, and a contact becomes a
 *   customer with the first invoice, not before (P).
 *
 * Every invariant is checked here, not assumed; a failed check is listed in
 * expected.json under "checks".
 */

$larkspurEstimatesSupportDir = __DIR__.'/..'; // Where the six earlier fixtures' folders are.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--support=')) {
            $larkspurEstimatesSupportDir = substr($arg, 10);
        }
    }
}

$larkspurEstimates = (static function (string $supportDir): array {
    $read = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $y = $read($supportDir.'/LarkspurYear/year.json');
    $v = $read($supportDir.'/LarkspurInvoicing/invoicing.json');
    $x = $read($supportDir.'/LarkspurExpenses/expenses.json');
    $b = $read($supportDir.'/LarkspurBank/bank.json');
    $w = $read($supportDir.'/LarkspurBills/bills.json');
    $r12 = $read($supportDir.'/LarkspurRecurring/recurring.json');
    $e13 = $read(__DIR__.'/estimates.json');
    $old = []; // These six are compared with; never used to work a figure.
    foreach (['year' => 'Year', 'invoicing' => 'Invoicing', 'expenses' => 'Expenses', 'bank' => 'Bank', 'bills' => 'Bills', 'recurring' => 'Recurring'] as $name => $folder) {
        $old[$name] = $read($supportDir.'/Larkspur'.$folder.'/expected.json');
    }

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
    $contacts = array_column([...$y['contacts'], ...$x['setup']['new_vendors'], ...$e13['setup']['new_contacts']], null, 'key');
    $cname = static fn (?string $k): ?string => $k === null ? null : $contacts[$k]['name'];
    $customers = array_column([...$v['setup']['customers'], ...array_map(static fn (array $c): array => ['contact' => $c['key'], 'terms_days' => null, 'tax_exempt' => false, 'tax_exempt_note' => null], $e13['setup']['new_contacts'])], null, 'contact');

    // ---------------------------------------------------------------- the ledger
    $entries = [];
    $numbers = [];
    $lock = null;
    $lockAt = []; // The lock date as each entry posted, by entry id.
    $seqDefs = $y['conventions']['sequences'];
    $seqFor = $y['conventions']['sequence_for_kind'] + $v['conventions']['sequence_for_kind'] + $x['conventions']['sequence_for_kind'] + $b['conventions']['sequence_for_kind'] + $w['conventions']['sequence_for_kind'];
    $post = static function (string $kind, string $date, string $postedOn, array $source, string $memo, ?array $lines, ?int $reverses, string $key, ?string $document = null) use (&$entries, &$numbers, &$lock, &$lockAt, $seqDefs, $seqFor, $accounts, $AR, $AP, $check): int {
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
        $lockAt[$id] = $lock;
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

    // ---------------------------------------------------------------- the state: the documents of 0.7, 0.8 and 0.9, and the bills'
    $D = [
        'ids' => ['invoice_drafts' => 0], 'invoices' => [], 'credit_notes' => [], 'payments' => [], 'refunds' => [], 'write_offs' => [], 'expenses' => [], 'transfers' => [], 'deposits' => [], 'voids' => [],
        'apps' => [], 'credits_in' => [], 'rates' => $v['setup']['tax_rates'], 'next_invoice' => 1045, 'next_credit_note' => 1,
        'start_changes' => [], 'bills' => [], 'vendor_credits' => [], 'bill_payments' => [], 'credit_refunds' => [], 'draws' => [], 'bill_apps' => [],
        'imports' => [], 'lines' => [], 'matches' => [], 'retired' => [], 'done' => [],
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
    $wm = $w['conventions']['memos'];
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

    // The kinds of entry the earlier stories record, with forms the app already has.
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
        $D['refunds'][$ev['key']] = ['id' => $id, 'contact' => $ev['contact'], 'date' => $ev['date'], 'account' => $ev['account'], 'method' => $ev['method'], 'reference' => $ev['reference'], 'amount' => $ev['amount'], 'entry' => $entry];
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
    $tables = ['invoices' => 'invoice', 'payments' => 'customer_payment', 'expenses' => 'expense', 'transfers' => 'transfer', 'deposits' => 'deposit', 'bills' => 'vendor_bill', 'vendor_credits' => 'vendor_credit', 'bill_payments' => 'bill_payment', 'credit_refunds' => 'vendor_credit_refund'];
    $tableOf = static function (string $key) use (&$D, $tables): ?string {
        foreach (array_keys($tables) as $t) {
            if (isset($D[$t][$key])) {
                return $t;
            }
        }

        return null;
    };
    $docLabel = static function (string $key) use (&$D, $tables, $tableOf, $vm, $wm, $cname): string {
        $t = (string) $tableOf($key);
        $d = $D[$t][$key];

        return match ($t) {
            'invoices' => $d['number'],
            'payments' => strtr($vm['payment_label'], ['{id}' => (string) $d['id'], '{customer}' => $cname($d['contact'])]),
            'expenses' => $d['label'],
            'transfers' => 'Transfer '.$d['id'],
            'deposits' => ($d['kind'] === 'return' ? 'Return ' : 'Deposit ').$d['id'],
            default => strtr($wm['labels'][$tables[$t]], ['{id}' => (string) $d['id']]),
        };
    };
    $record['void'] = static function (array $ev) use (&$D, $nextId, $post, $tables, $tableOf, $docLabel, $xm, $apply): void {
        $t = $tableOf($ev['document']);
        $doc = $D[$t][$ev['document']];
        $entry = $post('reversal', $ev['date'], $ev['done_on'], ['type' => 'ledger_entry', 'id' => $doc['entry'], 'event' => 'reversed'], strtr($xm['void'], ['{document}' => $docLabel($ev['document']), '{reason}' => $ev['reason']]), null, $doc['entry'], $ev['key']);
        $D['voids'][$ev['key']] = ['id' => $nextId('voids'), 'document' => $ev['document'], 'document_type' => $tables[$t], 'date' => $ev['date'], 'reason' => $ev['reason'], 'entry' => $entry, 'request_key' => $ev['key']];
        // What an invoice or a customer's payment had applied is released on the void's date.
        foreach ($D['apps'] as $a) {
            if (($t === 'invoices' && $a['invoice'] === $ev['document']) || ($t === 'payments' && $a['document'] === $ev['document'])) {
                $apply($a['invoice'], $a['from'], null, -$a['amount'], $ev['date']);
            }
        }
        // And what a bill payment or a vendor credit settled: one release for each application (V6).
        foreach ($D['bill_apps'] as $a) {
            if (in_array($t, ['bill_payments', 'vendor_credits'], true) && $a['document'] === $ev['document'] && $a['amount'] > 0 && ! in_array($a['id'], array_column($D['bill_apps'], 'releases'), true)) {
                $id = $nextId('bill_applications');
                $D['bill_apps'][$id] = ['id' => $id, 'amount' => -$a['amount'], 'date' => $ev['date'], 'reason' => $ev['reason'], 'releases' => $a['id'], 'request_key' => $ev['key']] + $a;
            }
        }
    };

    // ---------------------------------------------------------------- the year, the invoicing period and the expenses period, posted again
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
    $yearsEnd = count($entries);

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
            // An income or expense account starts again at zero in a new fiscal year, as the app's general ledger shows it.
            $run = $start;
            $year = $yearStart($from);
            foreach ($rows as $i => $r) {
                if ($isPl($code) && $yearStart($r['date']) !== $year) {
                    $year = $yearStart($r['date']);
                    $run = 0;
                }
                $rows[$i]['balance'] = $run += $r['debit'] - $r['credit'];
            }
            if ($isPl($code) && $yearStart($to) !== $year) {
                $run = 0;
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

    // ---------------------------------------------------------------- the reports of the six earlier fixtures, drawn again
    $leaves = static function ($node) use (&$leaves): int {
        return is_array($node) ? array_sum(array_map($leaves, $node)) : 1;
    };
    $compared = ['year' => 0, 'invoicing' => 0, 'expenses' => 0, 'bank' => 0, 'bills' => 0, 'recurring' => 0];
    $same = static function (string $fixture, string $what, $mine, $theirs) use ($check, &$compared, $leaves): void {
        $compared[$fixture] += $leaves($theirs);
        $check('the '.$fixture.' fixture is untouched: '.$what, $mine === $theirs);
    };
    $redraw = static function (string $when, array $fixtures) use (&$entries, &$D, $old, $same, $linesOf, $trialBalance, $balanceSheet, $retained, $byContact, $incomeStatement, $ledgers, $equation, $openOn, $AR, $AP): void {
        $all = $linesOf($entries);
        foreach ($fixtures as $f) {
            foreach (array_keys($old[$f]['trial_balances']) as $d) {
                $same($f, "the trial balance on $d, $when", $trialBalance($all, $d), $old[$f]['trial_balances'][$d]);
                $same($f, "the balance sheet on $d, $when", $balanceSheet($all, $d), $old[$f]['balance_sheets'][$d]);
                $same($f, "retained earnings on $d, $when", $retained($all, $d), $old[$f]['retained_earnings'][$d]);
                $same($f, "receivables on $d, $when", $byContact($all, $d, $AR, 1), $old[$f]['receivables'][$d]);
                $same($f, "payables on $d, $when", $byContact($all, $d, $AP, -1), $old[$f]['payables'][$d]);
            }
            foreach ($old[$f]['income_statements'] as $label => $theirs) {
                $same($f, "the income statement $label, $when", $incomeStatement($all, $theirs['from'], $theirs['to']), $theirs);
            }
            foreach ($old[$f]['ledgers'] as $range => $theirs) {
                [$from, $to] = explode(' to ', $range);
                $mine = $ledgers($all, $from, $to);
                if (in_array($f, ['year', 'invoicing'], true)) { // Those two do not give a line's own memo.
                    $mine = array_map(static fn (array $l): array => ['lines' => array_map(static fn (array $r): array => array_diff_key($r, ['line_memo' => 1]), $l['lines'])] + $l, $mine);
                    $theirs = array_map(static fn (array $l): array => ['lines' => $l['lines']] + $l, $theirs); // The same order of keys.
                }
                $same($f, "the ledgers $range, $when", $mine, $theirs);
            }
            $same($f, "the accounting equation on each day, $when", $equation($all, array_keys($old[$f]['equation_by_day']['days'])), $old[$f]['equation_by_day']['days']);
        }
        $same('bank', "its invoices' open balances, $when", array_map(static fn (array $i): array => array_combine(array_keys($i['open']), array_map(static fn (string $d): int => $openOn($i['key'], $d), array_keys($i['open']))), $old['bank']['invoices']), array_column($old['bank']['invoices'], 'open'));
    };
    $slice = static function (int $from, ?int $to) use (&$entries): array {
        return array_values(array_slice($entries, $from, $to === null ? null : $to - $from, true));
    };
    $same('year', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false), $slice(0, $yearCount)), $old['year']['entries']);
    $same('invoicing', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false) + ['document' => $e['document']], $slice($yearCount, $ends['invoicing'])), $old['invoicing']['entries']);
    $same('expenses', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($ends['invoicing'], $yearsEnd)), $old['expenses']['entries']);
    $same('expenses', 'its invoices\' totals and open balances', array_map(static fn (string $k): array => [$k, $D['invoices'][$k]['number'], $D['invoices'][$k]['total'], $openOn($k)], array_column($old['expenses']['invoices'], 'key')), array_map(static fn (array $i): array => [$i['key'], $i['number'], $i['total'], end($i['open_balance_from'])], $old['expenses']['invoices']));
    foreach ($y['lock_changes'] as $c) {
        if ($c['kind'] === 'year_close') { // The close of 2026, in the form the close of 2027 is given below.
            $then = array_slice($entries, 0, $yearIds[$c['after_entry']], true);
            $tbThen = $trialBalance($linesOf($then), $c['closed_through']);
            $same('year', 'the close '.$c['key'], ['closed_through' => $c['closed_through'], 'entries_posted' => count($then), 'last_number' => end($then)['number'], 'trial_balance_totals' => [$tbThen['debit_total'], $tbThen['credit_total']], 'net_income_of_the_year' => $netIncome($linesOf($then), $c['fiscal_year'].'-01-01', $c['closed_through'])], $old['year']['year_closes'][$c['key']]);
        }
    }

    // ---------------------------------------------------------------- August and September 2027, posted again
    // Only what posts: a start, an import, a match or a finished statement moves no money, so the bank fixture's own
    // script is left to them. A returned payment is dated by the bank's line, which is read here from its file.
    $csvDate = static function (array $from) use ($b, $supportDir): array {
        $import = array_values(array_filter($b['events'], static fn (array $e): bool => $e['key'] === $from['import']))[0];
        $answers = $b['setup']['csv_answers'][$import['answers']];
        $rows = array_map(static fn (string $r): array => str_getcsv($r, str_contains($r, ';') ? ';' : ',', '"', ''), explode("\n", trim((string) file_get_contents($supportDir.'/LarkspurBank/files/'.$import['file']))));
        $row = array_combine($rows[0], $rows[$from['line']]);
        [$p, $q, $yr] = explode('/', $row[$answers['date']]);
        $amount = $answers['amount'] !== null ? $row[$answers['amount']] : '-'.$row[$answers['money_out']];

        return [$answers['date_order'] === 'month_first' ? "$yr-$p-$q" : "$yr-$q-$p", (int) str_replace(['.', ','], '', $amount), (string) $import['account']];
    };
    $record['deposit'] = static function (array $ev) use (&$D, $nextId, $post, $bm, $acctLabel, $UF): void {
        $id = $nextId('deposits');
        $lines = [['account' => $ev['account'], 'amount' => $ev['amount']]];
        foreach ($ev['payments'] as $k) {
            $lines[] = ['account' => $UF, 'amount' => -$D['payments'][$k]['amount']];
        }
        foreach ($ev['lines'] as $l) {
            $lines[] = ['account' => $l['account'], 'amount' => -$l['amount'], 'memo' => $l['memo']];
        }
        $entry = $post('deposit', $ev['date'], $ev['done_on'], ['type' => 'deposit', 'id' => $id, 'event' => 'made'], strtr($bm['deposit'], ['{id}' => (string) $id, '{to}' => $acctLabel($ev['account'])]), $lines, null, $ev['key']);
        $D['deposits'][$ev['key']] = ['id' => $id, 'kind' => 'deposit', 'entry' => $entry];
    };
    $record['returned_payment'] = static function (array $ev) use (&$D, $nextId, $post, $record, $csvDate, $check, $bm, $acctLabel, $cname, $UF): void {
        [$date, $amount, $account] = $csvDate($ev['from_line']);
        $pay = $D['payments'][$ev['payment']];
        $check('return '.$ev['key'].': the bank\'s line is the payment\'s amount going out', $amount === -$pay['amount']);
        $record['void'](['key' => $ev['key'], 'document' => $ev['payment'], 'date' => $date, 'done_on' => $ev['done_on'], 'reason' => 'The bank returned this payment.']);
        if ($pay['account'] === $UF) {
            $id = $nextId('deposits');
            $entry = $post('deposit', $date, $ev['done_on'], ['type' => 'deposit', 'id' => $id, 'event' => 'returned'], strtr($bm['deposit_return'], ['{id}' => (string) $id, '{from}' => $acctLabel($account), '{payment_id}' => (string) $pay['id'], '{customer}' => $cname($pay['contact'])]), [
                ['account' => $account, 'amount' => -$pay['amount']],
                ['account' => $UF, 'amount' => $pay['amount']],
            ], null, $ev['key'].'/return');
            $D['deposits'][$ev['key']] = ['id' => $id, 'kind' => 'return', 'entry' => $entry];
        }
    };
    $notMoney = ['bank_start', 'import', 'typed_lines', 'import_removal', 'match', 'match_removal', 'rule', 'reconcile'];
    $check('the bank fixture continues where the expenses fixture ends', count($entries) === $b['continues']['entries_before'] && end($entries)['number'] === $b['continues']['last_entry_number'] && $lock === $b['continues']['closed_through']);
    foreach ($b['events'] as $ev) {
        if (! in_array($ev['type'], $notMoney, true)) {
            $record[$ev['type']]($ev);
        }
    }
    $before = $w['continues'];
    $oldCount = count($entries); // Where October 2027 starts: the bills' own rules are checked from there on.
    $check('the bank fixture ends where bills.json says it continues', $oldCount === $before['entries_before'] && end($entries)['number'] === $before['last_entry_number'] && $lock === $before['closed_through']);
    foreach (['bank_imports', 'bank_lines', 'bank_matches'] as $table) {
        $D['ids'][$table] = $before['rows_before'][$table]; // No bank row is made again before October, so these ids start from bills.json.
    }
    $lastStatement = [];
    foreach ($b['events'] as $ev) {
        if ($ev['type'] === 'reconcile') {
            $lastStatement[$ev['account']] = max($lastStatement[$ev['account']] ?? '', $ev['end_date']);
        }
    }
    $same('bank', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($yearsEnd, null)), $old['bank']['entries']);

    // ---------------------------------------------------------------- what is owed, from the documents (V2, V5, V8)
    $forever = '9999-12-31';
    $refundStands = static function (string $k, string $date) use (&$D, $voidOf): bool {
        return $D['credit_refunds'][$k]['date'] <= $date && $voidOf($k, $date) === null;
    };
    $owedOn = static function (string $bill, string $date) use (&$D, $voidOf): int {
        $q = $D['bills'][$bill];
        if ($q['date'] > $date || $voidOf($bill, $date) !== null) {
            return 0;
        }
        $t = $q['amount'];
        foreach ($D['bill_apps'] as $a) {
            $t -= $a['bill'] === $bill && $a['date'] <= $date ? $a['amount'] : 0;
        }

        return $t;
    };
    $sourceTable = ['payment' => 'bill_payments', 'credit' => 'vendor_credits'];
    $leftOn = static function (string $from, string $document, string $date) use (&$D, $voidOf, $sourceTable, $refundStands): int {
        $q = $D[$sourceTable[$from]][$document];
        if ($q['date'] > $date || $voidOf($document, $date) !== null) {
            return 0;
        }
        $t = $q['amount'];
        foreach ($D['bill_apps'] as $a) {
            $t -= $a['document'] === $document && $a['date'] <= $date ? $a['amount'] : 0;
        }
        foreach ($D['draws'] as $r) {
            $t -= $r['document'] === $document && $refundStands($r['refund'], $date) ? $r['amount'] : 0;
        }

        return $t;
    };
    // Every date on which any of it can move, from a date on.
    $datesFrom = static function (string $date) use (&$D): array {
        $out = [$date];
        foreach (['bills', 'vendor_credits', 'bill_payments', 'credit_refunds', 'bill_apps', 'voids'] as $t) {
            array_push($out, ...array_column($D[$t], 'date'));
        }

        return array_filter(array_unique($out), static fn (string $d): bool => $d >= $date);
    };
    $lowestOwed = static fn (string $bill, string $date): int => min(array_map(static fn (string $d): int => $owedOn($bill, $d), $datesFrom($date)));
    $lowestLeft = static fn (string $from, string $document, string $date): int => min(array_map(static fn (string $d): int => $leftOn($from, $document, $d), $datesFrom($date)));
    // By vendor: what its bills are owed, what it holds as credit, and the one less the other.
    $vendorsOn = static function (string $date) use (&$D, $contacts, $owedOn, $leftOn, $sourceTable): array {
        $out = [];
        foreach ($contacts as $k => $c) {
            $r = ['owed' => 0, 'credit' => 0];
            foreach ($D['bills'] as $bill => $q) {
                $r['owed'] += $q['vendor'] === $k ? $owedOn($bill, $date) : 0;
            }
            foreach ($sourceTable as $from => $t) {
                foreach ($D[$t] as $document => $q) {
                    $r['credit'] += $q['vendor'] === $k ? $leftOn($from, $document, $date) : 0;
                }
            }
            if ($r !== ['owed' => 0, 'credit' => 0]) {
                $out[$c['name']] = $r + ['balance' => $r['owed'] - $r['credit']];
            }
        }

        return $out;
    };
    $daysLate = static fn (string $due, string $date): int => $date <= $due ? 0 : (new DateTimeImmutable($due, $utc))->diff(new DateTimeImmutable($date, $utc))->days;
    $aging = static function (string $date) use (&$D, $owedOn, $vendorsOn, $daysLate, $docLabel, $cname): array {
        $empty = ['not_due' => 0, 'late_1_to_30' => 0, 'late_31_to_60' => 0, 'late_61_to_90' => 0, 'late_over_90' => 0, 'credits' => 0, 'total' => 0];
        $rows = [];
        $bills = [];
        foreach ($D['bills'] as $k => $q) {
            $owed = $owedOn($k, $date);
            if ($owed === 0) {
                continue;
            }
            $late = $daysLate($q['due_date'], $date);
            $column = match (true) {
                $late === 0 => 'not_due', $late <= 30 => 'late_1_to_30', $late <= 60 => 'late_31_to_60', $late <= 90 => 'late_61_to_90', default => 'late_over_90'
            };
            $rows[$cname($q['vendor'])] ??= $empty;
            $rows[$cname($q['vendor'])][$column] += $owed;
            $rows[$cname($q['vendor'])]['total'] += $owed;
            $bills[] = ['bill' => $docLabel($k), 'vendor' => $cname($q['vendor']), 'due_date' => $q['due_date'], 'days_late' => $late, 'owed' => $owed];
        }
        foreach ($vendorsOn($date) as $name => $r) {
            if ($r['credit'] !== 0) {
                $rows[$name] ??= $empty;
                $rows[$name]['credits'] -= $r['credit'];
                $rows[$name]['total'] -= $r['credit'];
            }
        }
        ksort($rows);
        usort($bills, static fn (array $p, array $q): int => [$p['due_date'], (int) substr($p['bill'], 5)] <=> [$q['due_date'], (int) substr($q['bill'], 5)]);
        $total = $empty;
        foreach ($rows as $r) {
            foreach ($r as $column => $a) {
                $total[$column] += $a;
            }
        }

        return ['by_vendor' => $rows, 'total' => $total, 'open_bills' => $bills];
    };
    // Payables in the ledger, by vendor, above zero when owed.
    $payablesBy = static function (string $date) use ($ledgerBy, $cname, $AP): array {
        $out = [];
        foreach ($ledgerBy($AP, $date) as $k => $a) {
            $out[$cname($k)] = -$a;
        }
        ksort($out);

        return $out;
    };
    $balancesOn = static function (string $date) use ($vendorsOn): array {
        $out = array_filter(array_column(array_map(static fn (string $n, array $r): array => [$n, $r['balance']], array_keys($vendorsOn($date)), $vendorsOn($date)), 1, 0));
        ksort($out);

        return $out;
    };

    // ---------------------------------------------------------------- the check numbers suggested
    // Every check from the account, of any kind and void or not, by date and then number; a vendor's refund puts money in.
    $checksFrom = static function (string $account) use (&$D): array {
        $out = [];
        foreach (['expenses', 'bill_payments', 'refunds'] as $t) {
            foreach ($D[$t] as $q) {
                if ((string) $q['account'] === $account && $q['method'] === 'check' && ($q['kind'] ?? null) !== 'vendor_refund' && ctype_digit((string) $q['reference'])) {
                    $out[] = [$q['date'], (int) $q['reference']];
                }
            }
        }
        sort($out);

        return $out;
    };
    // One more than the check dated latest; of several on that date, the largest number.
    $nextCheck = static function (string $account) use ($checksFrom): int {
        $all = $checksFrom($account);

        return $all === [] ? 1 : end($all)[1] + 1;
    };

    // ---------------------------------------------------------------- the rules each form must keep, and what it writes
    $startDate = static function () use (&$D): ?string {
        return $D['start_changes'] === [] ? null : end($D['start_changes'])['start_date'];
    };
    $terms = array_column($w['setup']['vendor_terms'], 'days', 'vendor');
    $sameNumber = static fn (?string $n): string => mb_strtolower(trim((string) $n), 'UTF-8');
    // Why a line's account is refused on a bill, or null (V1).
    $accountReason = static function (string $code, string $on) use (&$D, $accounts, $isBank): ?string {
        return match (true) {
            $isBank($code) => 'bank_or_card',
            in_array($accounts[$code]['role'], ['payables', 'receivables', 'sales_tax_payable', 'undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity'], true) => $accounts[$code]['role'],
            ($D['retired_accounts'][$code] ?? $on.'+') <= $on => 'retired',
            default => null,
        };
    };
    $why = [];
    $act = [];
    $dated = static function (string $date) use (&$lock, $startDate): array {
        return [$date <= $lock ? 'date_in_closed_books' : null, $startDate() === null || $date < $startDate() ? 'before_payables_start' : null];
    };
    $lineRefusals = static function (array $p, string $on) use ($accountReason): array {
        return [
            array_sum(array_column($p['lines'], 'amount')) !== $p['amount'] || $p['lines'] === [] ? 'lines_not_equal_amount' : null,
            $p['amount'] <= 0 || in_array(0, array_column($p['lines'], 'amount'), true) ? 'amount_not_above_zero' : null,
            array_filter($p['lines'], static fn (array $l): bool => $accountReason($l['account'], $on) !== null) !== [] ? 'account_not_allowed_on_bill' : null,
        ];
    };
    $why['payables_start'] = static function (array $p) use (&$D, &$entries, &$lock, $AP): array {
        if ($D['bills'] !== [] || $D['vendor_credits'] !== [] || $D['bill_payments'] !== [] || $D['credit_refunds'] !== []) {
            return ['start_date_fixed'];
        }
        $latest = '';
        foreach ($entries as $e) {
            $latest = $e['kind'] !== 'opening' && in_array($AP, array_column($e['lines'], 'account'), true) ? max($latest, $e['date']) : $latest;
        }

        return [$p['start_date'] <= $lock ? 'date_in_closed_books' : null, $p['start_date'] <= $latest ? 'start_date_before_payables' : null];
    };
    $act['payables_start'] = static function (array $p, string $key, string $on) use (&$D): void {
        $D['start_changes'][] = ['key' => $key, 'start_date' => $p['start_date'], 'done_on' => $on, 'documents_then' => count($D['bills'])];
        $D['done'][$key] = 'payables start '.$p['start_date'];
    };
    foreach (['journal', 'expense', 'vendor_refund'] as $kind) {
        $why[$kind] = static function (array $p) use (&$lock, $startDate, $AP): array {
            return [
                $startDate() !== null && $p['date'] >= $startDate() && in_array($AP, array_column($p['lines'], 'account'), true) ? 'payables_only_through_bills' : null,
                $p['date'] <= $lock ? 'date_in_closed_books' : null,
            ];
        };
        $act[$kind] = static function (array $p, string $key, string $on) use (&$D, &$entries, $kind, $record): void {
            $record[$kind](['key' => $key, 'done_on' => $on] + $p);
            $D['done'][$key] = ($D['expenses'][$key]['label'] ?? 'Journal entry').' ('.end($entries)['number'].')';
        };
    }
    $why['payment'] = static function (array $p) use (&$lock): array {
        return [$p['date'] <= $lock ? 'date_in_closed_books' : null]; // Its own rules are checked where it is recorded.
    };
    $act['payment'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $record): void {
        $record['payment'](['key' => $key, 'done_on' => $on] + $p);
        $D['done'][$key] = 'customer payment '.$D['payments'][$key]['id'].' ('.end($entries)['number'].')';
    };
    $sameBill = static function (array $p) use (&$D, $voidOf, $sameNumber): array {
        return array_keys(array_filter($D['bills'], static fn (array $q, string $k): bool => $q['vendor'] === $p['vendor'] && $sameNumber($p['number']) !== '' && $sameNumber($q['number']) === $sameNumber($p['number']) && $voidOf($k) === null, ARRAY_FILTER_USE_BOTH));
    };
    $why['carried_in_bill'] = static fn (array $p): array => [$startDate() === null || $p['date'] >= $startDate() ? 'carried_in_not_before_start' : null, $p['amount'] <= 0 ? 'amount_not_above_zero' : null, $sameBill($p) !== [] ? 'duplicate_bill_number' : null];
    $why['bill'] = static fn (array $p, string $on): array => [...$dated($p['date']), ...$lineRefusals($p, $on), $p['due_date'] < $p['date'] ? 'due_before_bill' : null, $sameBill($p) !== [] && ! $p['another_bill'] ? 'duplicate_bill_number' : null];
    $creditsOn = static function (string $bill) use (&$D, $voidOf): int {
        $t = 0;
        foreach ($D['vendor_credits'] as $k => $q) {
            $t += $q['bill'] === $bill && $voidOf($k) === null ? $q['amount'] : 0;
        }

        return $t;
    };
    $why['vendor_credit'] = static function (array $p, string $on) use (&$D, $dated, $lineRefusals, $creditsOn): array {
        $bill = $p['bill'] === null ? null : $D['bills'][$p['bill']];

        return [...$dated($p['date']), ...$lineRefusals($p, $on), $bill !== null && $bill['vendor'] !== $p['vendor'] ? 'bill_other_vendor' : null, $bill !== null && $creditsOn($p['bill']) + $p['amount'] > $bill['amount'] ? 'credit_over_bill' : null];
    };
    // Lines on payables: the total first, then each form line, the vendor on every one (section H).
    $billLines = static function (array $p, int $sign) use ($AP): array {
        $lines = [['account' => $AP, 'amount' => -$sign * $p['amount'], 'contact' => $p['vendor']]];
        foreach ($p['lines'] as $l) {
            $lines[] = ['account' => $l['account'], 'amount' => $sign * $l['amount'], 'contact' => $p['vendor'], 'memo' => $l['memo']];
        }

        return $lines;
    };
    $use = static function (string $bill, string $from, string $document, int $amount, string $date, string $requestKey) use (&$D, $nextId): void {
        $id = $nextId('bill_applications');
        $D['bill_apps'][$id] = ['id' => $id, 'bill' => $bill, 'from' => $from, 'document' => $document, 'amount' => $amount, 'date' => $date, 'reason' => null, 'releases' => null, 'request_key' => $requestKey];
    };
    $act['carried_in_bill'] = static function (array $p, string $key, string $on) use (&$D, $nextId, $docLabel): void {
        $D['bills'][$key] = ['id' => $nextId('vendor_bills'), 'kind' => 'carried_in', 'vendor' => $p['vendor'], 'number' => $p['number'], 'date' => $p['date'], 'due_date' => $p['due_date'], 'due_typed' => $p['due_typed'], 'amount' => $p['amount'], 'memo' => $p['memo'], 'lines' => [], 'another_bill' => false, 'entry' => null, 'done_on' => $on, 'request_key' => $key];
        $D['done'][$key] = $docLabel($key);
    };
    $act['bill'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $billLines, $wm, $cname, $docLabel): void {
        $id = $nextId('vendor_bills');
        $entry = $post('vendor_bill', $p['date'], $on, ['type' => 'vendor_bill', 'id' => $id, 'event' => 'recorded'], strtr($wm['vendor_bill'], ['{id}' => (string) $id, '{vendor}' => $cname($p['vendor'])]), $billLines($p, 1), null, $key);
        foreach ($p['lines'] as $i => $l) {
            $p['lines'][$i] = ['id' => $nextId('vendor_bill_lines')] + $l;
        }
        $D['bills'][$key] = ['id' => $id, 'kind' => 'bill', 'vendor' => $p['vendor'], 'number' => $p['number'], 'date' => $p['date'], 'due_date' => $p['due_date'], 'due_typed' => $p['due_typed'] ?? false, 'amount' => $p['amount'], 'memo' => $p['memo'], 'lines' => $p['lines'], 'another_bill' => $p['another_bill'], 'entry' => $entry, 'done_on' => $on, 'request_key' => $key];
        $D['done'][$key] = $docLabel($key).' ('.$entries[$entry]['number'].')';
    };
    $act['vendor_credit'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $billLines, $wm, $cname, $docLabel, $lowestOwed, $use): void {
        $id = $nextId('vendor_credits');
        $entry = $post('vendor_credit', $p['date'], $on, ['type' => 'vendor_credit', 'id' => $id, 'event' => 'recorded'], strtr($wm['vendor_credit'], ['{id}' => (string) $id, '{vendor}' => $cname($p['vendor'])]), $billLines($p, -1), null, $key);
        foreach ($p['lines'] as $i => $l) {
            $p['lines'][$i] = ['id' => $nextId('vendor_credit_lines')] + $l;
        }
        $D['vendor_credits'][$key] = ['id' => $id, 'vendor' => $p['vendor'], 'number' => $p['number'], 'date' => $p['date'], 'bill' => $p['bill'], 'amount' => $p['amount'], 'memo' => $p['memo'], 'lines' => $p['lines'], 'entry' => $entry, 'done_on' => $on, 'request_key' => $key];
        if ($p['bill'] !== null && ($amount = min($p['amount'], $lowestOwed($p['bill'], $p['date']))) > 0) {
            $use($p['bill'], 'credit', $key, $amount, $p['date'], $key);
        }
        $D['done'][$key] = $docLabel($key).' ('.$entries[$entry]['number'].')';
    };
    $why['bill_payment'] = static function (array $p) use (&$D, $dated, $isBank, $lowestOwed): array {
        $sum = array_sum(array_column($p['applications'], 'amount'));
        $out = [...$dated($p['date']), $isBank($p['account']) ? null : 'account_not_money', $p['amount'] <= 0 ? 'amount_not_above_zero' : null, $sum > $p['amount'] ? 'applications_over_payment' : null, $sum < $p['amount'] && ! $p['keep_credit'] ? 'leftover_not_kept_as_credit' : null];
        foreach ($p['applications'] as $a) {
            $out[] = $D['bills'][$a['bill']]['vendor'] !== $p['vendor'] ? 'bill_other_vendor' : null;
            $out[] = $a['amount'] <= 0 || $a['amount'] > $lowestOwed($a['bill'], $p['date']) ? 'application_over_owed' : null;
        }

        return $out;
    };
    $act['bill_payment'] = static function (array $p, string $key, string $on, ?string $requestKey = null, ?string $run = null) use (&$D, &$entries, $nextId, $post, $use, $wm, $ref, $cname, $docLabel, $AP): void {
        $id = $nextId('bill_payments');
        $entry = $post('bill_payment', $p['date'], $on, ['type' => 'bill_payment', 'id' => $id, 'event' => 'paid'], strtr($wm['bill_payment'], ['{id}' => (string) $id, '{vendor}' => $cname($p['vendor']), '{ref}' => $ref($p['method'], $p['reference'])]), [
            ['account' => $p['account'], 'amount' => -$p['amount'], 'contact' => $p['vendor']],
            ['account' => $AP, 'amount' => $p['amount'], 'contact' => $p['vendor']],
        ], null, $key);
        $D['bill_payments'][$key] = ['id' => $id, 'vendor' => $p['vendor'], 'date' => $p['date'], 'account' => $p['account'], 'amount' => $p['amount'], 'method' => $p['method'], 'reference' => $p['reference'], 'memo' => $p['memo'], 'keep_credit' => $p['keep_credit'], 'run' => $run, 'copied_from' => $p['copied_from'] ?? null, 'entry' => $entry, 'done_on' => $on, 'request_key' => $requestKey ?? $key];
        foreach ($p['applications'] as $a) {
            $use($a['bill'], 'payment', $key, $a['amount'], $p['date'], $requestKey ?? $key);
        }
        $D['done'][$key] = $docLabel($key).' ('.$entries[$entry]['number'].')';
    };
    $ofRun = static fn (array $p, array $q): array => $q + ['date' => $p['date'], 'account' => $p['account'], 'method' => $p['method'], 'memo' => null, 'keep_credit' => false];
    $why['payment_run'] = static fn (array $p): array => array_merge(...array_map(static fn (array $q): array => $why['bill_payment']($ofRun($p, $q)), $p['payments']));
    $act['payment_run'] = static function (array $p, string $key, string $on) use (&$D, $act, $ofRun): void {
        $made = [];
        foreach ($p['payments'] as $q) {
            $act['bill_payment']($ofRun($p, $q), $q['key'], $on, $key.'|'.$q['vendor'], $key);
            $made[] = $D['done'][$q['key']];
        }
        $D['done'][$key] = implode(' and ', $made);
    };
    $why['use_credit'] = static function (array $p) use (&$D, $dated, $sourceTable, $lowestOwed, $lowestLeft): array {
        $out = $dated($p['date']);
        foreach ($p['uses'] as $u) {
            $out[] = $D['bills'][$u['bill']]['vendor'] !== $p['vendor'] || $D[$sourceTable[$u['from']]][$u['document']]['vendor'] !== $p['vendor'] ? 'bill_other_vendor' : null;
            $out[] = $u['amount'] > $lowestLeft($u['from'], $u['document'], $p['date']) ? 'application_over_credit' : null;
            $out[] = $u['amount'] <= 0 || $u['amount'] > $lowestOwed($u['bill'], $p['date']) ? 'application_over_owed' : null;
        }

        return $out;
    };
    $act['use_credit'] = static function (array $p, string $key, string $on) use (&$D, $use): void {
        $made = [];
        foreach ($p['uses'] as $u) {
            $use($u['bill'], $u['from'], $u['document'], $u['amount'], $p['date'], $key);
            $made[] = 'application '.$D['ids']['bill_applications'];
        }
        $D['done'][$key] = implode(' and ', $made);
    };
    $why['vendor_credit_refund'] = static function (array $p) use (&$D, $dated, $isBank, $sourceTable, $lowestLeft): array {
        $out = [...$dated($p['date']), $isBank($p['account']) ? null : 'account_not_money', array_sum(array_column($p['draws'], 'amount')) !== $p['amount'] || $p['amount'] <= 0 ? 'draws_not_equal_amount' : null];
        foreach ($p['draws'] as $r) {
            $out[] = $D[$sourceTable[$r['from']]][$r['document']]['vendor'] !== $p['vendor'] ? 'bill_other_vendor' : null;
            $out[] = $r['amount'] <= 0 || $r['amount'] > $lowestLeft($r['from'], $r['document'], $p['date']) ? 'application_over_credit' : null;
        }

        return $out;
    };
    $act['vendor_credit_refund'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $wm, $ref, $cname, $docLabel, $AP): void {
        $id = $nextId('vendor_credit_refunds');
        $entry = $post('vendor_credit_refund', $p['date'], $on, ['type' => 'vendor_credit_refund', 'id' => $id, 'event' => 'refunded'], strtr($wm['vendor_credit_refund'], ['{id}' => (string) $id, '{vendor}' => $cname($p['vendor']), '{ref}' => $ref($p['method'], $p['reference'])]), [
            ['account' => $p['account'], 'amount' => $p['amount'], 'contact' => $p['vendor']],
            ['account' => $AP, 'amount' => -$p['amount'], 'contact' => $p['vendor']],
        ], null, $key);
        $D['credit_refunds'][$key] = ['id' => $id, 'vendor' => $p['vendor'], 'date' => $p['date'], 'account' => $p['account'], 'amount' => $p['amount'], 'method' => $p['method'], 'reference' => $p['reference'], 'memo' => $p['memo'], 'entry' => $entry, 'done_on' => $on, 'request_key' => $key];
        foreach ($p['draws'] as $r) {
            $D['draws'][] = ['id' => $nextId('vendor_credit_draws'), 'refund' => $key, 'from' => $r['from'], 'document' => $r['document'], 'amount' => $r['amount']];
        }
        $D['done'][$key] = $docLabel($key).' ('.$entries[$entry]['number'].')';
    };
    // What is applied to a bill and not released: the documents a refused void names.
    $appliedTo = static function (string $bill) use (&$D): array {
        $released = array_column($D['bill_apps'], 'releases');

        return array_values(array_unique(array_column(array_filter($D['bill_apps'], static fn (array $a): bool => $a['bill'] === $bill && $a['amount'] > 0 && ! in_array($a['id'], $released, true)), 'document')));
    };
    $matchedEntry = static function (int $entry) use (&$D): bool {
        return array_filter($D['matches'], static fn (array $m): bool => $m['money_line']['entry'] === $entry) !== [];
    };
    $why['void'] = static function (array $p) use (&$D, &$lock, $tableOf, $voidOf, $appliedTo, $matchedEntry, $lastStatement): array {
        $t = $tableOf($p['document']);
        $doc = $D[$t][$p['document']];
        $line = $matchedEntry((int) $doc['entry']) ? array_values(array_filter($D['matches'], static fn (array $m): bool => $m['money_line']['entry'] === $doc['entry']))[0]['bank_line'] : null;

        return [
            $voidOf($p['document']) !== null ? 'already_void' : null,
            $p['date'] <= $lock ? 'date_in_closed_books' : null,
            $p['date'] < $doc['date'] ? 'void_before_document_date' : null,
            $t === 'bills' && $appliedTo($p['document']) !== [] ? 'bill_has_applications' : null,
            $line === null ? null : ($D['lines'][$line]['date'] <= ($lastStatement[$D['lines'][$line]['account']] ?? '') ? 'entry_reconciled' : 'entry_matched'),
        ];
    };
    $act['void'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $record): void {
        $record['void'](['key' => $key, 'done_on' => $on] + $p);
        $D['done'][$key] = 'void '.$D['voids'][$key]['id'].' ('.end($entries)['number'].')';
    };
    $why['typed_lines'] = static fn (array $p): array => array_map(static fn (array $l): ?string => $l['date'] <= ($lastStatement[$p['account']] ?? '') ? 'date_in_reconciled_statement' : null, $p['lines']);
    $act['typed_lines'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $D['imports'][$key] = ['id' => $nextId('bank_imports'), 'account' => $p['account'], 'format' => 'typed', 'lines' => [], 'done_on' => $on];
        foreach ($p['lines'] as $i => $l) {
            $id = $nextId('bank_lines');
            $D['lines'][$id] = ['id' => $id, 'import' => $key, 'line' => $i + 1, 'account' => $p['account']] + $l;
            $D['imports'][$key]['lines'][$i + 1] = $id;
        }
        $D['done'][$key] = 'import '.$D['imports'][$key]['id'];
    };
    $why['retire_vendor'] = static function (array $p) use ($vendorsOn, $cname): array {
        return isset($vendorsOn($p['date'])[$cname($p['vendor'])]) ? ['vendor_has_balance'] : [];
    };
    $act['retire_vendor'] = static function (array $p, string $key, string $on) use (&$D): void {
        $D['retired'][] = $p['vendor'];
    };

    // ---------------------------------------------------------------- October and November 2027, posted again
    foreach ($w['events'] as $ev) {
        $key = $ev['key'];
        if (isset($ev['from_line'])) {
            $lineId = $D['imports'][$ev['from_line']['import']]['lines'][$ev['from_line']['line']];
            $requestKey = substr(hash('sha256', 'bank-line|'.$lineId.'|bill_payment|'.$ev['attempt']), 0, 32);
            $act['bill_payment']($ev, $key, $ev['done_on'], $requestKey);
            $D['matches'][$key] = ['id' => $nextId('bank_matches'), 'account' => $ev['account'], 'made' => 'recorded', 'bank_line' => $lineId, 'entry' => $D['bill_payments'][$key]['entry'], 'money_line' => ['entry' => $D['bill_payments'][$key]['entry'], 'line_no' => 1], 'request_key' => $requestKey, 'done_on' => $ev['done_on']];
        } else {
            $act[$ev['type']]($ev, $key, $ev['done_on']);
        }
        foreach ($locksAfter($w['lock_changes'], 'after_event')[$key] ?? [] as $through) {
            $lock = $through;
        }
    }
    $recurringStart = count($entries);
    $same('bills', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($oldCount, null)), $old['bills']['entries']);
    $ids = $D['ids'];
    ksort($ids);
    $same('bills', 'the last id of every table', $ids, $old['bills']['last_ids']);

    // ---------------------------------------------------------------- a schedule's dates (W1)
    $D += ['schedules' => [], 'occurrences' => [], 'drafts' => ['invoice_draft' => [], 'journal_draft' => []], 'schedule_changes' => [], 'retired_accounts' => [], 'closes' => []];
    // The n-th date, from 0, worked from the first one.
    $nth = static function (array $s, int $n) use ($addDays): string {
        if ($s['unit'] === 'week') {
            return $addDays($s['first_date'], 7 * $s['every'] * $n);
        }
        [$year, $month, $day] = array_map(intval(...), explode('-', $s['first_date']));
        $m = $month - 1 + $s['every'] * $n;
        [$year, $month] = [$year + intdiv($m, 12), $m % 12 + 1];
        $length = [31, $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1];

        return sprintf('%04d-%02d-%02d', $year, $month, min($day, $length));
    };
    $datesOf = static function (array $s, string $through) use ($nth): array {
        $out = [];
        for ($n = 0; ($s['times'] === null || $n < $s['times']) && ($d = $nth($s, $n)) <= $through && ($s['last_date'] === null || $d <= $s['last_date']); $n++) {
            $out[] = $d;
        }

        return $out;
    };
    // A second way, asked of one day at a time and with PHP's own calendar.
    $isDate = static function (array $s, string $d) use ($utc): bool {
        $first = new DateTimeImmutable($s['first_date'], $utc);
        $day = new DateTimeImmutable($d, $utc);
        if ($day < $first || ($s['last_date'] !== null && $d > $s['last_date'])) {
            return false;
        }
        if ($s['unit'] === 'week') {
            $apart = $first->diff($day)->days;

            return $apart % (7 * $s['every']) === 0 && ($s['times'] === null || intdiv($apart, 7 * $s['every']) < $s['times']);
        }
        $months = 12 * ((int) $day->format('Y') - (int) $first->format('Y')) + (int) $day->format('n') - (int) $first->format('n');
        $wanted = (int) $first->format('j') > (int) $day->format('t') ? $day->format('t') : $first->format('j');

        return $months % $s['every'] === 0 && $day->format('j') === $wanted && ($s['times'] === null || intdiv($months, $s['every']) < $s['times']);
    };

    // ---------------------------------------------------------------- answers, and the due list (W2, W3, W4)
    $stillStands = static function (array $o) use (&$D, $voidOf): bool {
        return match (true) {
            $o['answer'] === 'skipped' => true,
            isset($D['drafts'][$o['document_type']]) => $D['drafts'][$o['document_type']][$o['document_id']]['status'] !== 'discarded' && $voidOf((string) $D['drafts'][$o['document_type']][$o['document_id']]['became']) === null,
            default => $voidOf($o['document_key']) === null,
        };
    };
    $lastAnswer = static function (string $schedule, string $due) use (&$D): ?array {
        $of = array_filter($D['occurrences'], static fn (array $o): bool => $o['schedule'] === $schedule && $o['due_date'] === $due);

        return $of === [] ? null : end($of);
    };
    $firstOpen = static function (string $date) use (&$lock, $addDays): string {
        return $date <= $lock ? $addDays($lock, 1) : $date;
    };
    $amountOf = static function (array $s) use ($lineAmounts): ?int {
        return match ($s['kind']) {
            'invoice' => array_sum(array_column($lineAmounts($s['fill']['lines']), 'amount')),
            'journal' => array_sum(array_map(static fn (array $l): int => max($l['amount'], 0), $s['fill']['lines'])),
            default => $s['fill']['amount'],
        };
    };
    $apart = static fn (string $p, string $q): int => (new DateTimeImmutable($p, $utc))->diff(new DateTimeImmutable($q, $utc))->days;
    $mayBe = static function (array $s, string $due) use (&$D, $voidOf, $apart): array {
        if (! in_array($s['kind'], ['expense', 'bill'], true) || $s['contact'] === null || $s['fill']['amount'] === null) {
            return [];
        }
        $named = array_column(array_filter($D['occurrences'], static fn (array $o): bool => $o['document_type'] === 'expense'), 'document_key');

        return array_keys(array_filter($D['expenses'], static fn (array $q, string $k): bool => $q['kind'] === 'expense' && $q['vendor'] === $s['contact'] && $q['amount'] === $s['fill']['amount'] && $apart($q['date'], $due) <= 7 && $voidOf($k) === null && ! in_array($k, $named, true), ARRAY_FILTER_USE_BOTH));
    };
    $retiredOf = static function (array $s) use (&$D, $acctLabel): array {
        $used = array_unique([...array_column($s['fill']['lines'], 'account'), ...(isset($s['fill']['paid_from']) ? [$s['fill']['paid_from']] : [])]);

        return array_values(array_map($acctLabel, array_filter($used, static fn (string $a): bool => isset($D['retired_accounts'][$a]))));
    };
    $dueLine = static function (string $k, string $due) use (&$D, $lastAnswer, $firstOpen, $amountOf, $mayBe, $retiredOf): array {
        $s = $D['schedules'][$k];

        return ['schedule' => $s['name'], 'schedule_id' => $s['id'], 'due_date' => $due, 'attempt' => ($lastAnswer($k, $due)['attempt'] ?? 0) + 1, 'offered_date' => $firstOpen($due), 'date_moved' => $firstOpen($due) !== $due, 'amount' => $amountOf($s), 'may_be' => array_map(static fn (string $e): string => $D['expenses'][$e]['label'], $mayBe($s, $due)), 'to_repair' => $retiredOf($s)];
    };
    $dueList = static function (string $day) use (&$D, $datesOf, $lastAnswer, $stillStands, $dueLine): array {
        $out = [];
        foreach ($D['schedules'] as $k => $s) {
            foreach ($s['retired_on'] === null ? $datesOf($s, $day) : [] as $due) {
                $last = $lastAnswer($k, $due);
                if ($last === null || ! $stillStands($last)) {
                    $out[] = $dueLine($k, $due);
                }
            }
        }
        usort($out, static fn (array $p, array $q): int => [$p['due_date'], $p['schedule_id']] <=> [$q['due_date'], $q['schedule_id']]);

        return $out;
    };

    // ---------------------------------------------------------------- what the new forms must keep, and what they write
    $customerTerms = static fn (string $c): int => $customers[$c]['terms_days'] ?? $v['setup']['default_terms_days'];
    // The form a schedule fills in for a date, with what is typed over it.
    $form = static function (array $p) use (&$D, $firstOpen, $addDays, $terms): array {
        $s = $D['schedules'][$p['schedule']];
        $f = $s['fill'];
        $f['date'] = $p['typed']['date'] ?? $firstOpen($p['due_date']);
        if (in_array($s['kind'], ['bill', 'expense'], true)) {
            $f['vendor'] = $s['contact'];
            $f['amount'] = (int) ($p['typed']['amount'] ?? $f['amount']);
            if (count($f['lines']) === 1) {
                $f['lines'][0]['amount'] = $f['amount'];
            }
        }
        if ($s['kind'] === 'bill') {
            $f += ['number' => $p['typed']['number'] ?? null, 'due_date' => $addDays($f['date'], $terms[$s['contact']] ?? 0), 'due_typed' => false, 'another_bill' => false];
        }
        if ($s['kind'] === 'expense') {
            $f += ['reference' => $p['typed']['reference'] ?? null];
        }

        return $f + ['kind' => $s['kind'], 'contact' => $s['contact']];
    };
    $answerRefusals = static function (array $p, string $on) use (&$D, $datesOf, $lastAnswer, $stillStands): array {
        $last = $lastAnswer($p['schedule'], $p['due_date']);
        $free = $last === null || ! $stillStands($last);

        return [
            ! in_array($p['due_date'], $datesOf($D['schedules'][$p['schedule']], $p['due_date']), true) ? 'not_a_schedule_date' : null,
            $p['due_date'] > $on ? 'date_not_due_yet' : null,
            ! $free ? 'date_answered' : null,
            $free && $p['attempt'] !== ($last['attempt'] ?? 0) + 1 ? 'attempt_is_over' : null,
        ];
    };
    $anyRetired = static function (array $codes) use (&$D): ?string {
        return array_filter($codes, static fn (string $a): bool => isset($D['retired_accounts'][$a])) !== [] ? 'retired_account' : null;
    };
    $answer = static function (array $p, string $key, string $on, string $answer, ?string $type, ?int $id, ?string $document) use (&$D, $nextId): string {
        $o = $nextId('schedule_occurrences');
        $D['occurrences'][$o] = ['id' => $o, 'key' => $key, 'schedule' => $p['schedule'], 'due_date' => $p['due_date'], 'attempt' => $p['attempt'], 'answer' => $answer, 'document_type' => $type, 'document_id' => $id, 'document_key' => $document, 'reason' => $p['reason'] ?? null, 'done_on' => $on];

        return 'occurrence '.$o;
    };
    $why['schedule'] = static fn (array $p): array => [];
    $act['schedule'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $D['schedules'][$key] = ['id' => $nextId('schedules'), 'version' => 1, 'made_on' => $on, 'retired_on' => null] + array_intersect_key($p, array_flip(['kind', 'name', 'contact', 'every', 'unit', 'first_date', 'last_date', 'times', 'fill']));
        $D['done'][$key] = 'schedule '.$D['schedules'][$key]['id'];
    };
    $why['make'] = static function (array $p, string $on) use (&$lock, $answerRefusals, $form, $anyRetired): array {
        $f = $form($p);

        return [
            ...$answerRefusals($p, $on),
            $anyRetired([...array_column($f['lines'], 'account'), ...(isset($f['paid_from']) ? [$f['paid_from']] : [])]),
            isset($f['amount']) && $f['amount'] <= 0 ? 'amount_not_above_zero' : null,
            in_array($f['kind'], ['bill', 'expense'], true) && $f['date'] <= $lock ? 'date_in_closed_books' : null, // A draft is refused when it is issued or posted.
        ];
    };
    $act['make'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $form, $act, $record, $answer): void {
        $f = $form($p);
        $s = $D['schedules'][$p['schedule']];
        $requestKey = substr(hash('sha256', "schedule|{$s['id']}|{$p['due_date']}|{$p['attempt']}"), 0, 32);
        if ($f['kind'] === 'bill') {
            $act['bill']($f, $key, $on);
            $D['bills'][$key]['request_key'] = $requestKey;
            [$type, $id, $made] = ['vendor_bill', $D['bills'][$key]['id'], $D['done'][$key]];
        } elseif ($f['kind'] === 'expense') {
            $record['expense'](['key' => $key, 'done_on' => $on] + $f);
            $D['expenses'][$key]['request_key'] = $requestKey;
            [$type, $id, $made] = ['expense', $D['expenses'][$key]['id'], $D['expenses'][$key]['label'].' ('.end($entries)['number'].')'];
        } else {
            $type = $f['kind'].'_draft';
            $id = $nextId($type.'s');
            $D['drafts'][$type][$id] = ['id' => $id, 'key' => $key, 'date' => $f['date'], 'contact' => $f['contact'], 'memo' => $f['memo'], 'lines' => $f['lines'], 'reverse_on' => null, 'form_key' => $requestKey, 'made_on' => $on, 'status' => 'open', 'became' => null];
            $made = str_replace('_', ' ', $type).' '.$id;
        }
        $D['done'][$key] = $made.' and '.$answer($p, $key, $on, 'made', $type, $id, $key);
    };
    $why['link'] = $answerRefusals;
    $act['link'] = static function (array $p, string $key, string $on) use (&$D, $answer): void {
        $D['done'][$key] = $answer($p, $key, $on, 'linked', 'expense', $D['expenses'][$p['document']]['id'], $p['document']);
    };
    $why['skip'] = $answerRefusals;
    $act['skip'] = static function (array $p, string $key, string $on) use (&$D, $answer): void {
        $D['done'][$key] = $answer($p, $key, $on, 'skipped', null, null, null);
    };
    $draftOf = static function (string $made) use (&$D): array {
        foreach ($D['drafts'] as $type => $list) {
            foreach ($list as $id => $q) {
                if ($q['key'] === $made) {
                    return [$type, $id];
                }
            }
        }

        throw new RuntimeException("no draft $made");
    };
    $why['discard_draft'] = static fn (array $p): array => [];
    $act['discard_draft'] = static function (array $p, string $key, string $on) use (&$D, $draftOf): void {
        [$type, $id] = $draftOf($p['draft_of']);
        $D['drafts'][$type][$id]['status'] = 'discarded';
        $D['done'][$key] = str_replace('_', ' ', $type).' '.$id.' discarded';
    };
    $why['issue_invoice'] = $why['post_draft'] = static function (array $p) use (&$D, &$lock, $draftOf, $anyRetired): array {
        [$type, $id] = $draftOf($p['draft_of']);
        $q = $D['drafts'][$type][$id];

        return [$q['date'] <= $lock ? 'date_in_closed_books' : null, $anyRetired(array_column($q['lines'], 'account'))];
    };
    $act['issue_invoice'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $draftOf, $record): void {
        [$type, $id] = $draftOf($p['draft_of']);
        $q = $D['drafts'][$type][$id];
        $record['invoice'](['key' => $key, 'done_on' => $on, 'date' => $q['date'], 'draft' => $id, 'contact' => $q['contact'], 'lines' => $q['lines']]);
        $D['drafts'][$type][$id] = ['status' => 'issued', 'became' => $key] + $q;
        $D['done'][$key] = $D['invoices'][$key]['number'].' ('.end($entries)['number'].')';
    };
    $act['post_draft'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $draftOf, $post): void {
        [$type, $id] = $draftOf($p['draft_of']);
        $q = $D['drafts'][$type][$id];
        $post('journal', $q['date'], $on, ['type' => $type, 'id' => $id, 'event' => 'posted'], $q['memo'], $q['lines'], null, $key);
        $D['drafts'][$type][$id] = ['status' => 'posted', 'became' => $key] + $q;
        $D['done'][$key] = 'journal draft '.$id.' ('.end($entries)['number'].')';
    };
    $why['reversing_entry'] = static function (array $p) use (&$lock, $anyRetired): array {
        return [$p['reverse_on'] <= $p['date'] ? 'reverse_on_not_after_entry' : null, $p['date'] <= $lock || $p['reverse_on'] <= $lock ? 'date_in_closed_books' : null, $anyRetired(array_column($p['lines'], 'account'))];
    };
    $reversing = $r12['conventions']['memos']['reversing'];
    $act['reversing_entry'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $nextId, $post, $reversing): void {
        $id = $nextId('journal_drafts');
        $first = $post('journal', $p['date'], $on, ['type' => 'journal_draft', 'id' => $id, 'event' => 'posted'], $p['memo'], $p['lines'], null, $key);
        $second = $post('reversal', $p['reverse_on'], $on, ['type' => 'ledger_entry', 'id' => $first, 'event' => 'reversed'], strtr($reversing, ['{number}' => $entries[$first]['number']]), null, $first, $key.'/reversal');
        $D['drafts']['journal_draft'][$id] = ['id' => $id, 'key' => $key, 'date' => $p['date'], 'contact' => null, 'memo' => $p['memo'], 'lines' => $p['lines'], 'reverse_on' => $p['reverse_on'], 'form_key' => $key, 'made_on' => $on, 'status' => 'posted', 'became' => $key];
        $D['done'][$key] = 'journal draft '.$id.' ('.$entries[$first]['number'].' and '.$entries[$second]['number'].')';
    };
    $idOf = static function (string $key) use (&$entries): int {
        return array_column($entries, 'id', 'key')[$key];
    };
    $why['reverse'] = static function (array $p) use (&$entries, &$lock, $idOf): array {
        $e = $entries[$idOf($p['entry'])];

        return [$e['reversed_by'] !== null ? 'already_reversed' : null, $p['date'] <= $lock ? 'date_in_closed_books' : null];
    };
    $act['reverse'] = static function (array $p, string $key, string $on) use ($post, $idOf): void {
        $post('reversal', $p['date'], $on, ['type' => 'ledger_entry', 'id' => $idOf($p['entry']), 'event' => 'reversed'], $p['memo'], null, $idOf($p['entry']), $key);
    };
    $why['transfer'] = static function (array $p) use (&$lock): array {
        return [$p['date'] <= $lock ? 'date_in_closed_books' : null];
    };
    $act['transfer'] = static function (array $p, string $key, string $on) use (&$D, &$entries, $record): void {
        $record['transfer'](['key' => $key, 'done_on' => $on] + $p);
        $D['done'][$key] = 'Transfer '.$D['transfers'][$key]['id'].' ('.end($entries)['number'].')';
    };
    $why['change_schedule'] = static function (array $p) use (&$D): array {
        return [$p['from_version'] !== $D['schedules'][$p['schedule']]['version'] ? 'schedule_changed_elsewhere' : null];
    };
    $act['change_schedule'] = static function (array $p, string $key, string $on) use (&$D): void {
        $s = &$D['schedules'][$p['schedule']];
        $was = $s['fill']['amount'];
        $s['fill']['amount'] = $s['fill']['lines'][0]['amount'] = $p['changes']['amount'];
        $s['version']++;
        $D['schedule_changes'][] = ['key' => $key, 'schedule' => $p['schedule'], 'from_version' => $p['from_version'], 'amount_was' => $was, 'amount_is' => $p['changes']['amount'], 'done_on' => $on];
        $D['done'][$key] = 'schedule '.$s['id'].', version '.$s['version'];
    };
    $why['retire_schedule'] = static fn (array $p): array => [];
    $act['retire_schedule'] = static function (array $p, string $key, string $on) use (&$D): void {
        $D['schedules'][$p['schedule']]['retired_on'] = $on;
        $D['schedules'][$p['schedule']]['version']++;
        $D['done'][$key] = 'schedule '.$D['schedules'][$p['schedule']]['id'].' retired';
    };
    $why['retire_account'] = static fn (array $p): array => [];
    $act['retire_account'] = static function (array $p, string $key, string $on) use (&$D): void {
        $D['retired_accounts'][$p['account']] = $on;
        $D['done'][$key] = $p['account'].' retired';
    };
    $draftsIn = static function (string $from, string $to) use (&$D): array {
        $out = [];
        foreach ($D['drafts'] as $type => $list) {
            foreach ($list as $id => $q) {
                if ($q['status'] === 'open' && $q['date'] >= $from && $q['date'] <= $to) {
                    $out[] = str_replace('_', ' ', $type).' '.$id;
                }
            }
        }

        return $out;
    };
    $checklist = static function (int $year) use (&$entries, $linesOf, $trialBalance, $draftsIn): array {
        $tb = $trialBalance($linesOf($entries), $year.'-12-31');

        return [
            'trial_balance_balances' => $tb['debit_total'] === $tb['credit_total'],
            'drafts_dated_in_year' => count($draftsIn($year.'-01-01', $year.'-12-31')),
            'opening_entry_exists' => count(array_filter($entries, static fn (array $e): bool => $e['kind'] === 'opening')) === 1,
            'fingerprint_check_passes' => true, // Nothing here changes a posted entry; the engine checks its own fingerprints.
        ];
    };
    $why['year_close'] = static function (array $p) use ($checklist): array {
        return [$checklist($p['fiscal_year']) !== ['trial_balance_balances' => true, 'drafts_dated_in_year' => 0, 'opening_entry_exists' => true, 'fingerprint_check_passes' => true] ? 'checklist_failed' : null];
    };
    $act['year_close'] = static function (array $p, string $key, string $on) use (&$D, &$lock): void {
        $lock = $p['closed_through'];
        $D['closes'][$key] = ['year' => $p['fiscal_year'], 'done_on' => $on, 'open_drafts' => array_map(static fn (array $l): array => array_column(array_filter($l, static fn (array $q): bool => $q['status'] === 'open'), 'date'), $D['drafts'])];
    };
    $reasonsOf = static function (string $action, array $p, string $on) use (&$why): array {
        $out = array_values(array_unique(array_filter($why[$action]($p, $on))));
        sort($out);

        return $out;
    };

    // ---------------------------------------------------------------- December 2027 and January 2028, posted again
    $locksAt = [];
    foreach ($r12['lock_changes'] as $c) {
        $locksAt[$c['after_event']][] = $c;
    }
    foreach ($r12['events'] as $ev) {
        $key = $ev['key'];
        if (isset($ev['from_line'])) {
            $lineId = $D['imports'][$ev['from_line']['import']]['lines'][$ev['from_line']['line']];
            $act['expense']($ev, $key, $ev['done_on']);
            $D['matches'][$key] = ['id' => $nextId('bank_matches'), 'account' => $ev['paid_from'], 'made' => 'recorded', 'bank_line' => $lineId, 'entry' => $D['expenses'][$key]['entry'], 'money_line' => ['entry' => $D['expenses'][$key]['entry'], 'line_no' => 1], 'request_key' => '', 'done_on' => $ev['done_on']];
        } else {
            $act[$ev['type']]($ev, $key, $ev['done_on']);
        }
        foreach ($locksAt[$key] ?? [] as $c) {
            $act['year_close']($c, $c['key'], $c['changed_on']);
        }
    }
    $before = $e13['continues'];
    $storyStart = count($entries);
    $same('recurring', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($recurringStart, null)), $old['recurring']['entries']);
    $ids = $D['ids'];
    ksort($ids);
    $same('recurring', 'the last id of every table', $ids, $old['recurring']['last_ids']);
    $same('recurring', 'the due list at the end of January 31, 2028', $dueList('2028-01-31'), $old['recurring']['due_lists']['2028-01-31']['at_the_end']);
    $check('the recurring fixture ends where estimates.json says this one continues', $storyStart === $before['entries_before'] && end($entries)['number'] === $before['last_entry_number'] && $lock === $before['closed_through']);
    $check('the rows before February 1, 2028 are as estimates.json says', array_intersect_key($ids, $before['rows_before']) == $before['rows_before']);
    $check('the earlier fixtures\' own checks all passed', array_filter($old, static fn (array $o): bool => $o['checks']['failed'] !== []) === []);
    $entriesOfJanuary = $entries;
    $oldKeys = [];
    foreach (['bills', 'bill_payments', 'bill_apps', 'expenses', 'payments', 'transfers', 'invoices', 'voids', 'occurrences'] as $t) {
        $oldKeys[$t] = array_keys($D[$t]);
    }
    foreach ($D['drafts'] as $type => $list) {
        $oldKeys[$type] = array_keys($list);
    }
    $redraw('before February is posted', array_keys($old));
    $compared1 = $compared;

    // ---------------------------------------------------------------- estimates: the state, and what is read from it (X1 to X7)
    // "step" counts what is done, so that what stood at a moment can be asked for again later.
    $D += ['step' => 0, 'estimate_drafts' => [], 'estimate_saves' => [], 'estimates' => [], 'answers' => [], 'invoicings' => [], 'copies' => [], 'discarded_at' => [], 'voided_at' => [], 'became_customer' => []];
    $sequence = $e13['setup']['estimate_sequence'];
    $D['next_estimate'] = $sequence['next_number'];
    $isCustomer = static function (string $contact) use (&$D, $contacts): bool {
        return $contacts[$contact]['is_customer'] || isset($D['became_customer'][$contact]);
    };
    $rateOn = static function (string $date, string $enteredBy) use (&$D): ?int {
        $in = array_filter($D['rates'], static fn (array $r): bool => $r['starts_on'] <= $date && $r['entered_on'] <= $enteredBy);
        usort($in, static fn (array $p, array $q): int => $p['starts_on'] <=> $q['starts_on']);

        return $in === [] ? null : end($in)['rate_millionths'];
    };
    // The figures of lines for a contact on a date, as an invoice's (X3); a line with no price has no amount yet.
    $figuresOf = static function (array $lines, string $contact, string $date, string $enteredBy) use ($lineAmounts, $totals, $customers, $rateOn): array {
        $priced = $lineAmounts(array_map(static fn (array $l): array => ['unit_price' => $l['unit_price'] ?? 0] + $l, $lines));
        $exempt = $customers[$contact]['tax_exempt'];
        $rate = $rateOn($date, $enteredBy);
        [, $sub, $tax, $total] = $totals($priced, $exempt, $rate);
        $marked = array_sum(array_map(static fn (array $l): int => $l['taxable'] ? $l['amount'] : 0, $priced));

        return ['rate_millionths' => $rate, 'subtotal' => $sub, 'taxable' => $exempt ? 0 : $marked, 'exempt' => $exempt ? $marked : 0, 'non_taxable' => $sub - $marked, 'tax' => $tax, 'total' => $total, 'amounts' => array_column($priced, 'amount')];
    };
    $replacedBy = static function (string $estimate) use (&$D): ?string {
        foreach ($D['estimates'] as $k => $q) {
            if ($q['replaces'] === $estimate) {
                return $k;
            }
        }

        return null;
    };
    $latestAnswer = static function (string $estimate) use (&$D): ?array {
        $of = array_filter($D['answers'], static fn (array $a): bool => $a['estimate'] === $estimate);

        return $of === [] ? null : end($of);
    };
    $reads = static function (string $estimate, string $day) use (&$D, $replacedBy, $latestAnswer): string {
        $by = $replacedBy($estimate);

        return match (true) {
            $by !== null => 'replaced by '.$D['estimates'][$by]['number'],
            $latestAnswer($estimate) !== null => $latestAnswer($estimate)['answer'],
            $day > $D['estimates'][$estimate]['good_until'] => 'out of date',
            default => 'open',
        };
    };
    // Where a line is now: each invoice draft not discarded, or the invoice it became when that is not void.
    $lineIsOn = static function (string $estimate, int $lineNo) use (&$D, $voidOf): array {
        $out = [];
        foreach ($D['invoicings'] as $r) {
            $draft = $D['drafts']['invoice_draft'][$r['invoice_draft_id']];
            if ($r['estimate'] === $estimate && $r['line_no'] === $lineNo && $draft['status'] !== 'discarded' && ($draft['became'] === null || $voidOf($draft['became']) === null)) {
                $out[] = ['issued' => $draft['became'] !== null, 'name' => $draft['became'] === null ? 'invoice draft '.$draft['id'] : $D['invoices'][$draft['became']]['number'], 'invoice' => $draft['became'], 'place' => $r['draft_line_no']];
            }
        }

        return $out;
    };
    $whatIsLeft = static function (string $estimate) use (&$D, $lineIsOn): array {
        $q = $D['estimates'][$estimate];
        $lines = [];
        $far = $drafts = 0;
        foreach ($q['lines'] as $l) {
            $on = $lineIsOn($estimate, $l['line_no']);
            $far += $on === [] ? 0 : $l['amount'];
            $drafts += $on !== [] && ! in_array(true, array_column($on, 'issued'), true) ? $l['amount'] : 0;
            $lines[] = ['line_no' => $l['line_no'], 'amount' => $l['amount'], 'on' => array_column($on, 'name')];
        }

        return ['before_tax' => $q['subtotal'], 'invoiced_so_far' => $far, 'of_it_on_drafts' => $drafts, 'rest' => $q['subtotal'] - $far, 'lines' => $lines];
    };
    $estimatesNow = static function (string $day) use (&$D, $reads, $whatIsLeft): array {
        $out = [];
        foreach ($D['estimates'] as $k => $q) {
            $out[$q['number']] = ['reads' => $reads($k, $day)] + $whatIsLeft($k);
        }

        return $out;
    };

    // ---------------------------------------------------------------- estimates: what each form must keep, and what it writes
    $draftKeys = ['contact', 'date', 'good_until', 'introduction', 'notes', 'terms', 'replaces', 'lines'];
    $mayReplace = static function (?string $estimate) use (&$D, $replacedBy, $lineIsOn): array {
        return $estimate === null ? [] : [
            $replacedBy($estimate) !== null ? 'estimate_replaced' : null,
            array_filter($D['estimates'][$estimate]['lines'], static fn (array $l): bool => $lineIsOn($estimate, $l['line_no']) !== []) !== [] ? 'estimate_has_invoiced_lines' : null,
        ];
    };
    $why['estimate_draft'] = static fn (array $p): array => $mayReplace($p['replaces']);
    $act['estimate_draft'] = static function (array $p, string $key, string $on) use (&$D, $nextId, $draftKeys): void {
        $D['estimate_drafts'][$key] = ['id' => $nextId('estimate_drafts'), 'version' => 1, 'form_key' => $key, 'made_on' => $on, 'step' => $D['step'], 'status' => 'open', 'became' => null] + array_intersect_key($p, array_flip($draftKeys));
        $D['done'][$key] = 'estimate draft '.$D['estimate_drafts'][$key]['id'];
    };
    $why['change_estimate_draft'] = static function (array $p) use (&$D): array {
        $q = $D['estimate_drafts'][$p['draft_of']];

        return [$q['status'] === 'issued' ? 'draft_issued' : null, $q['status'] !== 'issued' && $p['from_version'] !== $q['version'] ? 'draft_changed_elsewhere' : null];
    };
    $act['change_estimate_draft'] = static function (array $p, string $key, string $on) use (&$D): void {
        $q = &$D['estimate_drafts'][$p['draft_of']];
        $D['estimate_saves'][] = ['draft_of' => $p['draft_of'], 'from_version' => $p['from_version'], 'step' => $D['step']];
        $q = ['version' => $q['version'] + 1] + $p['changes'] + $q;
        $D['done'][$key] = 'estimate draft '.$q['id'].', version '.$q['version'];
    };
    $issueRefusals = static function (array $q, string $on) use (&$D, $figuresOf, $accounts, $mayReplace): array {
        $f = $figuresOf($q['lines'], $q['contact'], $q['date'], $on);

        return [
            ...$mayReplace($q['replaces']),
            $q['lines'] === [] ? 'no_lines' : null,
            in_array(0, $f['amounts'], true) ? 'zero_line' : null,
            $q['lines'] !== [] && $f['total'] <= 0 ? 'total_not_above_zero' : null,
            $f['taxable'] !== 0 && $f['rate_millionths'] === null ? 'no_tax_rate' : null,
            array_filter($q['lines'], static fn (array $l): bool => $accounts[$l['account']]['type'] !== 'income' || isset($D['retired_accounts'][$l['account']])) !== [] ? 'account_not_income' : null,
            $q['good_until'] !== null && $q['good_until'] < $q['date'] ? 'good_until_before_date' : null,
        ];
    };
    $why['issue_estimate'] = static function (array $p, string $on) use (&$D, $issueRefusals): array {
        return $issueRefusals($D['estimate_drafts'][$p['draft_of']], $on);
    };
    $business = $v['setup']['business'];
    $addresses = array_column([...$v['setup']['contact_details'], ...array_map(static fn (array $c): array => ['contact' => $c['key']] + $c, $e13['setup']['new_contacts'])], null, 'contact');
    $act['issue_estimate'] = static function (array $p, string $key, string $on) use (&$D, $nextId, $figuresOf, $lineAmounts, $sequence, $contacts, $addresses, $customers, $business): void {
        $q = &$D['estimate_drafts'][$p['draft_of']];
        $f = $figuresOf($q['lines'], $q['contact'], $q['date'], $on);
        $c = $q['contact'];
        $lines = [];
        foreach ($lineAmounts($q['lines']) as $i => $l) {
            $lines[] = ['line_no' => $l['line_no'], 'item' => $q['lines'][$i]['item']] + $l;
        }
        $D['estimates'][$key] = [
            'id' => $nextId('estimates'), 'number' => $sequence['prefix'].str_pad((string) $D['next_estimate']++, $sequence['padding'], '0', STR_PAD_LEFT), 'draft' => $q['id'], 'contact' => $c,
            'date' => $q['date'], 'good_until' => $q['good_until'], 'replaces' => $q['replaces'], 'issued_on' => $on, 'step' => $D['step'],
            'to_name' => $contacts[$c]['name'], 'to_address' => $addresses[$c]['address'], 'to_email' => $addresses[$c]['email'], 'seller_name' => $business['name'], 'seller_address' => $business['address'],
            'tax_exempt' => $customers[$c]['tax_exempt'], 'tax_exempt_note' => $customers[$c]['tax_exempt'] ? $customers[$c]['tax_exempt_note'] : null,
            'introduction' => $q['introduction'], 'notes' => $q['notes'], 'terms' => $q['terms'], 'lines' => $lines,
        ] + array_diff_key($f, ['amounts' => 1]);
        $q['status'] = 'issued';
        $q['became'] = $key;
        $q['version']++;
        $D['done'][$key] = $D['estimates'][$key]['number'];
    };
    // An estimate written and issued in one attempt.
    $why['estimate'] = static fn (array $p, string $on): array => $issueRefusals($p, $on);
    $act['estimate'] = static function (array $p, string $key, string $on) use (&$act): void {
        $act['estimate_draft']($p, $key.'/draft', $on);
        $act['issue_estimate'](['draft_of' => $key.'/draft'], $key, $on);
    };
    $why['answer'] = static function (array $p) use (&$D, $replacedBy): array {
        return [$replacedBy($p['estimate']) !== null ? 'estimate_replaced' : null, $p['date'] < $D['estimates'][$p['estimate']]['date'] ? 'answer_before_estimate' : null];
    };
    $act['answer'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $id = $nextId('estimate_answers');
        $D['answers'][$id] = ['id' => $id, 'key' => $key, 'estimate' => $p['estimate'], 'answer' => $p['answer'], 'date' => $p['date'], 'note' => $p['note'], 'request_key' => $key, 'recorded_on' => $on, 'step' => $D['step']];
        $D['done'][$key] = 'answer '.$id.' to '.$D['estimates'][$p['estimate']]['number'];
    };
    $why['copy_to_invoice'] = static function (array $p) use ($replacedBy, $latestAnswer, $lineIsOn): array {
        return [
            $p['lines'] === [] ? 'no_lines_chosen' : null,
            $replacedBy($p['estimate']) !== null ? 'estimate_replaced' : null,
            in_array($latestAnswer($p['estimate'])['answer'] ?? null, ['declined', 'withdrawn'], true) ? 'estimate_declined_or_withdrawn' : null,
            ! $p['ticked'] && array_filter($p['lines'], static fn (int $n): bool => $lineIsOn($p['estimate'], $n) !== []) !== [] ? 'line_taken' : null,
        ];
    };
    $act['copy_to_invoice'] = static function (array $p, string $key, string $on) use (&$D, $nextId): void {
        $q = $D['estimates'][$p['estimate']];
        $id = $nextId('invoice_drafts');
        $lines = [];
        $made = [];
        foreach ($p['lines'] as $n) {
            $lines[] = array_intersect_key($q['lines'][$n - 1], array_flip(['item', 'description', 'quantity', 'unit_price', 'account', 'taxable']));
            $r = $nextId('estimate_invoicings');
            $D['invoicings'][$r] = ['id' => $r, 'key' => $key, 'estimate' => $p['estimate'], 'line_no' => $n, 'invoice_draft_id' => $id, 'draft_line_no' => count($lines), 'recorded_on' => $on, 'step' => $D['step']];
            $made[] = $r;
        }
        $D['drafts']['invoice_draft'][$id] = ['id' => $id, 'key' => $key, 'date' => $on, 'contact' => $q['contact'], 'memo' => null, 'lines' => $lines, 'reverse_on' => null, 'form_key' => $key, 'made_on' => $on, 'status' => 'open', 'became' => null, 'estimate' => $p['estimate']];
        $D['copies'][$key] = ['estimate' => $p['estimate'], 'lines' => $p['lines'], 'ticked' => $p['ticked'], 'draft' => $id, 'on' => $on, 'copied' => $lines, 'step' => $D['step']];
        $D['done'][$key] = 'invoice draft '.$id.' and '.(count($made) === 1 ? 'invoicing ' : 'invoicings ').implode(', ', $made);
    };
    $why['change_invoice_draft'] = static fn (array $p): array => [];
    $act['change_invoice_draft'] = static function (array $p, string $key, string $on) use (&$D, $draftOf): void {
        [$type, $id] = $draftOf($p['draft_of']);
        $D['drafts'][$type][$id] = $p['changes'] + $D['drafts'][$type][$id];
        $D['done'][$key] = 'invoice draft '.$id;
    };
    $discard = $act['discard_draft'];
    $act['discard_draft'] = static function (array $p, string $key, string $on) use (&$D, $discard, $draftOf): void {
        $discard($p, $key, $on);
        $D['discarded_at'][$draftOf($p['draft_of'])[1]] = $D['step'];
    };
    // Issuing as before, with two things more: an attempt may type the date over, and a first invoice from an estimate makes a customer.
    $issueInvoice = $act['issue_invoice'];
    $why['issue_invoice'] = static function (array $p) use (&$D, &$lock, $draftOf, $anyRetired, $isCustomer): array {
        [$type, $id] = $draftOf($p['draft_of']);
        $q = $D['drafts'][$type][$id];

        return [($p['date'] ?? $q['date']) <= $lock ? 'date_in_closed_books' : null, $anyRetired(array_column($q['lines'], 'account')), ! isset($q['estimate']) && ! $isCustomer($q['contact']) ? 'not_a_customer' : null];
    };
    $act['issue_invoice'] = static function (array $p, string $key, string $on) use (&$D, $issueInvoice, $draftOf, $isCustomer): void {
        [$type, $id] = $draftOf($p['draft_of']);
        $D['drafts'][$type][$id]['date'] = $p['date'] ?? $D['drafts'][$type][$id]['date'];
        $contact = $D['drafts'][$type][$id]['contact'];
        if (! $isCustomer($contact)) {
            $D['became_customer'][$contact] = ['by' => $key, 'on' => $on];
        }
        $issueInvoice($p, $key, $on);
    };
    $voidAny = $act['void'];
    $act['void'] = static function (array $p, string $key, string $on) use (&$D, $voidAny): void {
        $voidAny($p, $key, $on);
        $D['voided_at'][$p['document']] = $D['step'];
    };
    $why['tax_rate'] = static fn (array $p): array => [];
    $act['tax_rate'] = static function (array $p, string $key, string $on) use (&$D, $record): void {
        $record['tax_rate']($p);
        $D['done'][$key] = 'sales tax rate '.$p['rate']['id'];
    };

    // ---------------------------------------------------------------- what must be true of the whole state, whoever wrote it
    // Read from the rows with code of its own: the second way for each attempt, and the check after every event.
    $broken = static function () use (&$D, &$entries, &$lockAt, $oldCount, $accounts, $isDate, $AP, $sameNumber): array {
        $out = [];
        $voidedOn = array_column($D['voids'], 'date', 'document');
        $gone = static fn (string $k): bool => isset($voidedOn[$k]);
        // The ledger: every entry open when it posted, and from the start date none on payables but these documents'.
        $start = $D['start_changes'] === [] ? null : $D['start_changes'][count($D['start_changes']) - 1]['start_date'];
        foreach ($entries as $e) {
            if ($e['id'] <= $oldCount) {
                continue;
            }
            $out[] = $lockAt[$e['id']] !== null && strcmp($e['date'], $lockAt[$e['id']]) <= 0 ? 'date_in_closed_books' : null;
            foreach ($e['lines'] as $l) {
                $out[] = $l['account'] === $AP && $start !== null && strcmp($e['date'], $start) >= 0 && in_array($e['source']['type'], ['journal_draft', 'expense', 'vendor_refund', 'sales_tax_payment', 'deposit', 'transfer'], true) ? 'payables_only_through_bills' : null;
            }
        }
        foreach ($D['start_changes'] as $c) {
            $out[] = $c['documents_then'] > 0 ? 'start_date_fixed' : null;
        }
        // Bills and credits: lines and totals, accounts, numbers.
        $numbers = [];
        foreach ([...$D['bills'], ...$D['vendor_credits']] as $q) {
            $t = 0;
            foreach ($q['lines'] as $l) {
                $t += $l['amount'];
                $a = $accounts[$l['account']];
                $out[] = $a['subtype'] === 'bank' || $a['subtype'] === 'credit_card' || ! in_array($a['role'], [null, 'bad_debts'], true) ? 'account_not_allowed_on_bill' : null;
            }
            $out[] = $q['lines'] !== [] && $t !== $q['amount'] ? 'lines_not_equal_amount' : null;
        }
        foreach ($D['bills'] as $k => $q) {
            if (! $gone($k) && ! $q['another_bill']) {
                $n = $q['vendor'].'|'.$sameNumber($q['number']);
                $out[] = isset($numbers[$n]) ? 'duplicate_bill_number' : null;
                $numbers[$n] = true;
            }
        }
        // What is applied, summed over the rows by date: a running balance for each bill and each source, never below zero.
        $moves = [];
        foreach ($D['bills'] as $k => $q) {
            $moves['bill '.$k][$q['date']] = $q['amount'];
        }
        foreach ([...$D['bill_payments'], ...$D['vendor_credits']] as $k => $q) {
            $moves['from '.$k][$q['date']] = $q['amount'];
        }
        $net = [];
        $first = [];
        foreach ($D['bill_apps'] as $a) {
            foreach (['bill '.$a['bill'], 'from '.$a['document']] as $side) {
                $moves[$side][$a['date']] = ($moves[$side][$a['date']] ?? 0) - $a['amount'];
            }
            $net[$a['bill']] = ($net[$a['bill']] ?? 0) + $a['amount'];
            $source = $D['bill_payments'][$a['document']] ?? $D['vendor_credits'][$a['document']];
            $out[] = $source['vendor'] !== $D['bills'][$a['bill']]['vendor'] ? 'bill_other_vendor' : null;
            $first[$a['document']] = ($first[$a['document']] ?? 0) + ($a['amount'] > 0 && $a['request_key'] === $source['request_key'] ? $a['amount'] : 0);
        }
        foreach ($D['draws'] as $r) {
            $moves['from '.$r['document']][$D['credit_refunds'][$r['refund']]['date']] = ($moves['from '.$r['document']][$D['credit_refunds'][$r['refund']]['date']] ?? 0) - $r['amount'];
        }
        foreach ($moves as $side => $byDate) {
            ksort($byDate);
            $run = 0;
            foreach ($byDate as $a) {
                $run += $a;
                $out[] = $run < 0 ? (str_starts_with($side, 'bill ') ? 'application_over_owed' : 'application_over_credit') : null;
            }
        }
        foreach ($D['bill_payments'] as $k => $q) {
            $out[] = ! $q['keep_credit'] && ($first[$k] ?? 0) !== $q['amount'] ? 'leftover_not_kept_as_credit' : null;
        }
        // Credits on one bill, and a void bill with something still applied to it.
        foreach ($D['bills'] as $k => $q) {
            $t = 0;
            foreach ($D['vendor_credits'] as $c => $r) {
                $t += $r['bill'] === $k && ! $gone($c) ? $r['amount'] : 0;
            }
            $out[] = $t > $q['amount'] ? 'credit_over_bill' : null;
            $out[] = $gone($k) && ($net[$k] ?? 0) !== 0 ? 'bill_has_applications' : null;
        }
        // Voids: not before the document, and never of what the bank has.
        $byEntry = array_column($D['matches'], 'bank_line', 'entry');
        foreach ($D['voids'] as $q) {
            $e = $entries[$q['entry']];
            if ($e['id'] > $oldCount) {
                $out[] = strcmp($e['date'], $entries[$e['reverses']]['date']) < 0 ? 'void_before_document_date' : null;
                $out[] = isset($byEntry[$e['reverses']]) ? 'entry_matched' : null;
            }
        }
        foreach ($D['retired'] as $vendor) {
            $t = 0;
            foreach ($entries as $e) {
                foreach ($e['lines'] as $l) {
                    $t += $l['account'] === $AP && $l['contact'] === $vendor ? $l['amount'] : 0;
                }
            }
            $out[] = $t !== 0 ? 'vendor_has_balance' : null;
        }
        // The schedules: every answer on a date of its schedule, not before the date came, one that stands for each date, attempts from 1.
        $answers = [];
        foreach ($D['occurrences'] as $o) {
            $answers[$o['schedule'].'|'.$o['due_date']][] = $o;
            $out[] = ! $isDate($D['schedules'][$o['schedule']], $o['due_date']) ? 'not_a_schedule_date' : null;
            $out[] = strcmp($o['due_date'], $o['done_on']) > 0 ? 'date_not_due_yet' : null;
            $out[] = $o['answer'] === 'made' && ($D['expenses'][$o['document_key']]['amount'] ?? 1) <= 0 ? 'amount_not_above_zero' : null;
        }
        foreach ($answers as $of) {
            $standing = array_filter($of, static fn (array $o): bool => $o['answer'] === 'skipped' || (! $gone((string) $o['document_key']) && ($D['drafts'][$o['document_type']][$o['document_id']]['status'] ?? '') !== 'discarded'));
            $out[] = count($standing) > 1 ? 'date_answered' : null;
            $out[] = array_column($of, 'attempt') !== range(1, count($of)) ? 'attempt_is_over' : null;
        }
        // Entries on an account after it was retired; a second reversal; a reversing entry's two dates.
        $turned = array_count_values(array_filter(array_column($entries, 'reverses')));
        $out[] = $turned !== [] && max($turned) > 1 ? 'already_reversed' : null;
        foreach ($entries as $e) {
            foreach ($e['id'] > $oldCount && $e['reverses'] === null ? $e['lines'] : [] as $l) {
                $out[] = isset($D['retired_accounts'][$l['account']]) && strcmp($e['posted_on'], $D['retired_accounts'][$l['account']]) >= 0 ? 'retired_account' : null;
            }
        }
        foreach ($D['drafts']['journal_draft'] as $q) {
            $out[] = $q['reverse_on'] !== null && strcmp($q['reverse_on'], $q['date']) <= 0 ? 'reverse_on_not_after_entry' : null;
        }
        $versions = [];
        foreach ($D['schedule_changes'] as $c) {
            $out[] = $c['from_version'] !== ($versions[$c['schedule']] ?? 1) ? 'schedule_changed_elsewhere' : null;
            $versions[$c['schedule']] = $c['from_version'] + 1;
        }
        foreach ($D['closes'] as $c) {
            $out[] = array_filter(array_merge(...array_values($c['open_drafts'])), static fn (string $d): bool => str_starts_with($d, $c['year'].'-')) !== [] ? 'checklist_failed' : null;
        }
        // The estimates, read from the rows with code of its own: what stood at each step.
        $standing = static function (string $estimate, int $line, int $at) use (&$D): int {
            $n = 0;
            foreach ($D['copies'] as $c) {
                $gone = $D['discarded_at'][$c['draft']] ?? $D['voided_at'][(string) $D['drafts']['invoice_draft'][$c['draft']]['became']] ?? PHP_INT_MAX;
                $n += $c['estimate'] === $estimate && in_array($line, $c['lines'], true) && $c['step'] < $at && $gone > $at ? 1 : 0;
            }

            return $n;
        };
        $supersededAt = array_filter(array_column($D['estimates'], 'step', 'replaces'), static fn ($s, $k): bool => (string) $k !== '', ARRAY_FILTER_USE_BOTH);
        foreach ($D['estimates'] as $q) {
            $out[] = count($q['lines']) === 0 ? 'no_lines' : null;
            $out[] = $q['good_until'] !== null && strcmp($q['date'], $q['good_until']) > 0 ? 'good_until_before_date' : null;
        }
        $saved = [];
        foreach ($D['estimate_saves'] as $s) {
            $issuedAt = $D['estimates'][(string) $D['estimate_drafts'][$s['draft_of']]['became']]['step'] ?? PHP_INT_MAX;
            $late = $issuedAt < $s['step'];
            $out[] = $late ? 'draft_issued' : ($s['from_version'] !== ($saved[$s['draft_of']] ?? 1) ? 'draft_changed_elsewhere' : null);
            $saved[$s['draft_of']] = $s['from_version'] + 1;
        }
        foreach ($D['estimate_drafts'] as $q) {
            $of = $q['replaces'];
            $out[] = $of !== null && ($supersededAt[$of] ?? PHP_INT_MAX) < $q['step'] ? 'estimate_replaced' : null;
            foreach ($of === null ? [] : $D['estimates'][$of]['lines'] as $l) {
                $out[] = $standing($of, $l['line_no'], $q['step']) > 0 ? 'estimate_has_invoiced_lines' : null;
            }
        }
        foreach ($D['answers'] as $a) {
            $out[] = strcmp($a['date'], $D['estimates'][$a['estimate']]['date']) < 0 ? 'answer_before_estimate' : null;
            $out[] = ($supersededAt[$a['estimate']] ?? PHP_INT_MAX) < $a['step'] ? 'estimate_replaced' : null;
        }
        foreach ($D['copies'] as $c) {
            $said = array_filter($D['answers'], static fn (array $a): bool => $a['estimate'] === $c['estimate'] && $a['step'] < $c['step']);
            $out[] = $c['lines'] === [] ? 'no_lines_chosen' : null;
            $out[] = ($supersededAt[$c['estimate']] ?? PHP_INT_MAX) < $c['step'] ? 'estimate_replaced' : null;
            $out[] = $said !== [] && end($said)['answer'] !== 'accepted' ? 'estimate_declined_or_withdrawn' : null;
            foreach ($c['ticked'] ? [] : $c['lines'] as $n) {
                $out[] = $standing($c['estimate'], $n, $c['step']) > 0 ? 'line_taken' : null;
            }
        }
        $out = array_values(array_unique(array_filter($out)));
        sort($out);

        return $out;
    };

    // ---------------------------------------------------------------- the attempts
    $state = static function () use (&$D, &$entries, &$lock, &$numbers, &$lockAt): string {
        return hash('sha256', serialize([$D, $entries, $lock, $numbers, $lockAt]));
    };
    $attemptsAfter = [];
    foreach ($e13['not_posted'] as $np) {
        $attemptsAfter[$np['after']][] = $np;
    }
    $notPosted = [];
    $attempt = static function (array $np) use (&$D, &$entries, &$lock, &$numbers, &$lockAt, &$checks, &$notPosted, $reasonsOf, $act, $state, $broken, $check, $e13): void {
        $beforeIt = $state();
        $returns = null;
        $breaks = $reasons = [];
        if ($np['action'] === 'repeat') {
            // The key of the form sent again was used by the event it repeats: what that made is returned.
            $returns = $D['done'][$np['of']] ?? null;
            $check('repeat '.$np['key'].': the form it repeats was sent', $returns !== null);
        } else {
            $p = $np[$np['action']];
            $reasons = $reasonsOf($np['action'], $p, $np['attempted_on']);
            $check('attempt '.$np['key'].': each reason it is refused for is explained in estimates.json', array_diff($reasons, array_keys($e13['conventions']['refusal_reasons'])) === []);
            // Applying it anyway, in the head: the state it would leave breaks the rule named.
            $kept = [$D, $entries, $lock, $numbers, $lockAt, $checks];
            $act[$np['action']]($p, $np['key'], $np['attempted_on']);
            $breaks = $broken();
            [$D, $entries, $lock, $numbers, $lockAt, $checks] = $kept;
            $check('attempt '.$np['key'].': applying it anyway would break exactly what is named', $breaks === $reasons);
        }
        $outcome = $returns !== null ? 'returns_existing' : ($reasons !== [] ? 'refused' : 'would_post');
        $check('attempt '.$np['key'].' ends as estimates.json says', $outcome === $np['outcome'] && $reasons === $np['refused_because']);
        $check('attempt '.$np['key'].' changes nothing', $state() === $beforeIt);
        $notPosted[] = ['key' => $np['key'], 'after' => $np['after'], 'action' => $np['action'], 'attempted_on' => $np['attempted_on'], 'outcome' => $outcome, 'refused_because' => $reasons, 'rule' => $np['rule'], 'returns' => $returns, 'applying_it_would_break' => $breaks, 'wrote_nothing' => $state() === $beforeIt];
    };

    // ---------------------------------------------------------------- receivables by age, and the sales tax summary
    $customerAging = static function (string $date) use (&$D, $contacts, $openOn, $arFromDocuments, $daysLate): array {
        $columns = ['current', '1-30', '31-60', '61-90', 'over-90'];
        $rows = $list = [];
        $held = $arFromDocuments($date);
        foreach ($contacts as $c => $contact) {
            $row = array_fill_keys([...$columns, 'credit', 'total'], 0);
            $any = false;
            foreach ($D['invoices'] as $k => $i) {
                $open = $i['contact'] === $c && $i['date'] <= $date ? $openOn($k, $date) : 0;
                if ($open === 0) {
                    continue;
                }
                $any = true;
                $late = $daysLate($i['due_date'], $date);
                $column = $columns[$late === 0 ? 0 : min(4, intdiv($late - 1, 30) + 1)];
                $row[$column] += $open;
                $row['total'] += $open;
                $list[$i['id']] = ['number' => $i['number'], 'kind' => $i['entry'] === null ? 'carried_in' : 'invoice', 'customer' => $contact['name'], 'due_date' => $i['due_date'], 'days_past_due' => $late, 'bucket' => $column, 'open' => $open];
            }
            $row['credit'] = ($held[$c] ?? 0) - $row['total'];
            $row['total'] = $held[$c] ?? 0;
            if ($any || $row['credit'] !== 0) {
                $rows[$contact['name']] = $row;
            }
        }
        ksort($list);
        $totals = array_fill_keys([...$columns, 'credit', 'total'], 0);
        foreach ($rows as $row) {
            foreach ($row as $column => $a) {
                $totals[$column] += $a;
            }
        }

        return ['buckets' => $columns, 'by_customer' => $rows, 'totals' => $totals, 'invoices' => array_values($list)];
    };
    foreach ($old['recurring']['receivables_by_age'] as $d => $theirs) {
        $same('recurring', "receivables by age on $d", $customerAging($d), $theirs);
    }
    foreach ($old['recurring']['what_you_owe'] as $d => $theirs) {
        $same('recurring', "what you owe on $d", $aging($d) + ['payables_on_the_trial_balance' => array_sum($payablesBy($d))], $theirs);
    }
    $check('no credit note is dated in 2028, so the summary here leaves them out', array_filter($D['credit_notes'], static fn (array $q): bool => $q['date'] >= '2028-01-01') === []);
    $salesTax = static function (string $from, string $to) use (&$D, &$entries, $voidOf, $customers, $TAX): array {
        $in = static fn (string $d): bool => $d >= $from && $d <= $to;
        $zero = ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0];
        $rows = [];
        foreach ($D['invoices'] as $k => $q) {
            if ($q['entry'] === null) {
                continue; // Carried in: it charged nothing here.
            }
            $marked = array_sum(array_map(static fn (array $l): int => $l['taxable'] ? $l['amount'] : 0, $q['lines']));
            $exempt = $customers[$q['contact']]['tax_exempt'];
            $of = ['taxable' => $exempt ? 0 : $marked, 'exempt' => $exempt ? $marked : 0, 'non_taxable' => $q['subtotal'] - $marked, 'tax' => $q['tax']];
            foreach (['invoices' => $q['date'], 'voids' => $voidOf($k)['date'] ?? null] as $what => $date) {
                if ($date !== null && $in($date)) {
                    $rows[$q['rate']] ??= ['rate_millionths' => $q['rate'], 'invoices' => $zero, 'credit_notes' => $zero, 'voids' => $zero];
                    foreach ($zero as $f => $z) {
                        $rows[$q['rate']][$what][$f] += $of[$f];
                    }
                }
            }
        }
        ksort($rows);
        $net = $zero;
        foreach ($rows as $rate => $r) {
            foreach ($zero as $f => $z) {
                $rows[$rate]['net'][$f] = $r['invoices'][$f] - $r['voids'][$f];
                $net[$f] += $rows[$rate]['net'][$f];
            }
        }
        $moved = ['documents' => 0, 'others' => 0];
        $others = [];
        foreach ($entries as $e) {
            foreach ($in($e['date']) ? $e['lines'] : [] as $l) {
                if ($l['account'] === $TAX) {
                    $fromInvoice = ($e['reverses'] === null ? $e : $entries[$e['reverses']])['kind'] === 'invoice';
                    $moved[$fromInvoice ? 'documents' : 'others'] -= $l['amount'];
                    if (! $fromInvoice) {
                        $others[] = ['entry' => $e['number'], 'date' => $e['date'], 'memo' => $e['memo'], 'amount' => -$l['amount']];
                    }
                }
            }
        }

        return ['from' => $from, 'to' => $to, 'by_rate' => array_values($rows), 'net' => $net, 'account_moved_by_documents' => $moved['documents'], 'account_moved_by_other_entries' => $moved['others'], 'other_entries' => $others, 'account_moved' => $moved['documents'] + $moved['others']];
    };

    // ---------------------------------------------------------------- every report of the books, on a day and at the end (X1)
    $quarter = $e13['report_dates']['quarter'];
    $books = static function (string $day) use (&$entries, $quarter, $linesOf, $trialBalance, $balanceSheet, $retained, $incomeStatement, $byContact, $customerAging, $aging, $salesTax, $ledgers, $AR, $AP): array {
        $lines = $linesOf($entries);
        $out = [];
        foreach (array_unique([$day, $quarter['to']]) as $d) {
            $out += [$d => [
                'trial_balance' => $trialBalance($lines, $d),
                'balance_sheet' => $balanceSheet($lines, $d),
                'retained_earnings' => $retained($lines, $d),
                'income_statement' => $incomeStatement($lines, $quarter['from'], $d),
                'receivables' => $byContact($lines, $d, $AR, 1),
                'payables' => $byContact($lines, $d, $AP, -1),
                'receivables_by_age' => $customerAging($d),
                'what_you_owe' => $aging($d),
                'sales_tax' => $salesTax($quarter['from'], $d),
                'general_ledger' => $ledgers($lines, $quarter['from'], $d),
            ]];
        }

        return $out;
    };
    // The figures of a day that a page shows first.
    $headline = static function (array $b): array {
        return [
            $b['trial_balance']['debit_total'], $b['trial_balance']['credit_total'], $b['balance_sheet']['total_assets'], $b['balance_sheet']['total_liabilities'], $b['balance_sheet']['total_equity'],
            $b['income_statement']['net_income'], $b['receivables']['total'], $b['receivables_by_age']['totals']['total'], $b['payables']['total'], $b['sales_tax']['net']['tax'],
        ];
    };
    $changedIn = static function (array $was, array $is): array {
        $out = [];
        foreach ($is as $d => $reports) {
            foreach ($reports as $name => $r) {
                if ($r !== $was[$d][$name]) {
                    $out[$name] = true;
                }
            }
        }

        return array_keys($out);
    };

    // ---------------------------------------------------------------- no key is used twice
    $keysIn = static function (array $list) use (&$keysIn): array {
        $out = [];
        foreach ($list as $k => $of) {
            $out = [...$out, ...($k === 'key' && is_string($of) ? [$of] : (is_array($of) ? $keysIn($of) : []))];
        }

        return $out;
    };
    $newKeys = $keysIn([$e13['setup']['new_contacts'], $e13['events'], $e13['lock_changes'], $e13['not_posted']]);
    $check('no key here is used twice, or by an earlier fixture', count($newKeys) === count(array_unique($newKeys)) && array_intersect($newKeys, $keysIn([$y, $v, $x, $b, $w, $r12])) === []);

    // ---------------------------------------------------------------- the two months, event by event
    $ofAnEstimate = ['estimate_draft', 'change_estimate_draft', 'issue_estimate', 'answer', 'copy_to_invoice', 'change_invoice_draft', 'discard_draft'];
    $locksAt = [];
    foreach ($e13['lock_changes'] as $c) {
        $locksAt[$c['after_event']][] = $c;
    }
    $previous = $e13['setup']['date'];
    $done = $afterEach = $around = $suggested = $estimatesOn = $tiesInRounding = $dueLists = [];
    $lookUntil = static function (string $day) use (&$estimatesOn, &$dueLists, $e13, $estimatesNow, $dueList): void {
        // Each day a reading is asked for, once every event of it is done.
        foreach ($e13['report_dates']['estimates_on'] as $d) {
            if ($d < $day && ! isset($estimatesOn[$d])) {
                $estimatesOn[$d] = $estimatesNow($d);
            }
        }
        foreach ($e13['report_dates']['due_list_on'] as $d) {
            if ($d < $day && ! isset($dueLists[$d])) {
                $dueLists[$d] = $dueList($d);
            }
        }
    };
    foreach ($e13['events'] as $ev) {
        $key = $ev['key'];
        $on = $ev['done_on'];
        $lookUntil($on);
        $check('event '.$key.' is done on or after the one before, and on the date it carries unless it is an estimate\'s own', $on >= $previous && (in_array($ev['type'], ['estimate_draft', 'answer'], true) ? $ev['date'] <= $on : ($ev['date'] ?? $on) === $on));
        $previous = $on;
        $D['step']++;
        $ledgerBefore = $entries;
        $numbersBefore = $numbers;
        $booksBefore = $books($on);
        $customersBefore = array_keys($D['became_customer']);
        $check('event '.$key.' breaks no rule', $reasonsOf($ev['type'], $ev, $on) === []);
        if ($ev['type'] === 'bill_payment') {
            $suggested[$key] = ['account' => $ev['account'], 'suggested' => (string) $nextCheck($ev['account']), 'used' => $ev['reference']];
            $check('check '.$ev['reference'].' of '.$key.' is the number suggested', $suggested[$key]['suggested'] === $ev['reference']);
        }
        if ($ev['type'] === 'payment') {
            $oldest = array_filter(array_keys($D['invoices']), static fn (string $k): bool => $D['invoices'][$k]['contact'] === $ev['contact'] && $openOn($k) > 0);
            usort($oldest, static fn (string $p, string $q): int => $D['invoices'][$p]['due_date'] <=> $D['invoices'][$q]['due_date']);
            $check('event '.$key.' pays the customer\'s oldest invoices first, each in full', array_column($ev['applications'], 'invoice') === array_slice($oldest, 0, count($ev['applications'])) && array_filter($ev['applications'], static fn (array $a): bool => $a['amount'] !== $openOn($a['invoice'])) === []);
        }
        if ($ev['type'] === 'make') {
            $line = $dueLine($ev['schedule'], $ev['due_date']);
            $check('event '.$key.' answers a line that is on the due list, on the day it is due', in_array($line, $dueList($on), true) && $line['attempt'] === $ev['attempt'] && $ev['due_date'] === $on);
        }
        $act[$ev['type']]($ev, $key, $on);
        if (isset($ev['draft'])) {
            $check('event '.$key.' has the draft number estimates.json says', $draftOf($key)[1] === $ev['draft']);
        }
        $done[$key] = $on;
        $broke = $broken();
        $check('after '.$key.': the whole state is sound', $broke === []);
        $booksAfter = $books($on);
        $changed = $changedIn($booksBefore, $booksAfter);
        $posted = array_values(array_slice($entries, count($ledgerBefore), null, true));
        $wanted = match (true) {
            in_array($ev['type'], [...$ofAnEstimate, 'tax_rate'], true) => 0,
            $ev['type'] === 'make' => $D['schedules'][$ev['schedule']]['kind'] === 'bill' ? 1 : 0,
            default => 1,
        };
        $check('after '.$key.': it posted '.$wanted.', and no earlier entry changed but to name its reversal', count($posted) === $wanted && array_map(static fn (array $e): array => ['reversed_by' => null] + $e, array_slice($entries, 0, count($ledgerBefore), true)) === array_map(static fn (array $e): array => ['reversed_by' => null] + $e, $ledgerBefore));
        if (in_array($ev['type'], $ofAnEstimate, true)) {
            $check('after '.$key.': an estimate\'s event, and every report of the books is as before it', $changed === [] && $booksAfter === $booksBefore);
            $check('after '.$key.': no entry, no number of the ledger and no lock date moved', $entries === $ledgerBefore && $numbers === $numbersBefore);
            $check('after '.$key.': it made nobody a customer', array_keys($D['became_customer']) === $customersBefore);
        } else {
            $check('after '.$key.': the reports changed exactly when it posted', ($changed !== []) === ($wanted === 1));
        }
        $check('after '.$key.': receivables by customer in the ledger are the documents\'', $ledgerBy($AR, $forever) === $arFromDocuments($forever));
        $check('after '.$key.': payables by vendor in the ledger are what the bills are owed less the credits held', $payablesBy($forever) === $balancesOn($forever));
        foreach ($D['estimates'] as $k => $q) {
            // What is left, a second way: from the copies, not the links.
            $taken = [];
            foreach ($D['copies'] as $c) {
                $draft = $D['drafts']['invoice_draft'][$c['draft']];
                if ($c['estimate'] === $k && $draft['status'] !== 'discarded' && ($draft['became'] === null || $voidOf($draft['became']) === null)) {
                    $taken += array_fill_keys($c['lines'], true);
                }
            }
            $w = $whatIsLeft($k);
            $check('after '.$key.': '.$q['number'].' is invoiced so far and the rest, each line once', $w['invoiced_so_far'] === array_sum(array_map(static fn (array $l): int => isset($taken[$l['line_no']]) ? $l['amount'] : 0, $q['lines'])) && $w['before_tax'] === $w['invoiced_so_far'] + $w['rest'] && $w['rest'] >= 0 && $w['of_it_on_drafts'] <= $w['invoiced_so_far']);
        }
        $around[] = ['event' => $key, 'type' => $ev['type'], 'on' => $on, 'of_an_estimate' => in_array($ev['type'], $ofAnEstimate, true), 'reports_changed' => $changed, 'before' => $headline($booksBefore[$on]), 'after' => $headline($booksAfter[$on])];
        $afterEach[] = ['event' => $key, 'on' => $on, 'made' => $D['done'][$key], 'entries' => array_column($posted, 'number'), 'estimates' => array_map(static fn (array $q): array => [$q['reads'], $q['invoiced_so_far'], $q['of_it_on_drafts'], $q['rest']], $estimatesNow($on))];
        foreach ($attemptsAfter[$key] ?? [] as $np) {
            $D['step']++;
            $attempt($np);
        }
        foreach ($locksAt[$key] ?? [] as $c) {
            $lookUntil($c['changed_on']);
            $was = $books($c['changed_on']);
            $check('the close '.$c['key'].' is of a month past, later than the lock, with no entry left to date in it', $c['kind'] === 'close' && $c['closed_through'] > $lock && $c['closed_through'] < $c['changed_on'] && $c['changed_on'] >= $on && str_ends_with($addDays($c['closed_through'], 1), '-01'));
            $lock = $c['closed_through'];
            $check('the close '.$c['key'].' changes no report', $books($c['changed_on']) === $was);
            $check('the close '.$c['key'].' is taken with an estimate draft dated in the month still open', array_filter($D['estimate_drafts'], static fn (array $q): bool => $q['status'] === 'open' && $q['date'] <= $c['closed_through']) !== []);
            $done[$c['key']] = $previous = $c['changed_on'];
            foreach ($attemptsAfter[$c['key']] ?? [] as $np) {
                $D['step']++;
                $attempt($np);
            }
        }
    }
    $lookUntil($forever);
    ksort($estimatesOn);
    $check('every attempt was made', count($notPosted) === count($e13['not_posted']));
    foreach ($e13['not_posted'] as $np) {
        $check($np['key'].' is tried no earlier than what it follows', $np['attempted_on'] >= $done[$np['after']]);
    }

    // ---------------------------------------------------------------- the estimates as they finally stand
    $end = $quarter['to'];
    $check('the estimate numbers have no gap, in the order of issue', array_column($D['estimates'], 'number') === array_map(static fn (int $n): string => 'EST-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(1, count($D['estimates']))));
    $plain = static function (int $minor): string {
        $whole = (string) intdiv(abs($minor), 100);
        $out = '';
        while (strlen($whole) > 3) {
            $out = ','.substr($whole, -3).$out;
            $whole = substr($whole, 0, -3);
        }

        return ($minor < 0 ? "\u{2212}" : '').$whole.$out.'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    };
    $percent = static fn (int $millionths): string => rtrim(rtrim(intdiv($millionths, 10000).'.'.str_pad((string) ($millionths % 10000), 4, '0', STR_PAD_LEFT), '0'), '.');
    $pdfs = [];
    foreach ($D['estimates'] as $k => $q) {
        $n = $q['number'];
        // The figures a second way: each rounding is right when the whole cents are the nearest to the exact amount, a half going up.
        $right = true;
        foreach ($q['lines'] as $l) {
            $off = 2 * ($l['amount'] * 10000 - (int) str_replace('.', '', $l['quantity']) * $l['unit_price']);
            $right = $right && $off > -10000 && $off <= 10000;
        }
        $off = 2 * ($q['tax'] * 1000000 - $q['taxable'] * $q['rate_millionths']);
        $check($n.': every line and the tax are rounded to the nearest cent, a half up', $right && $off > -1000000 && $off <= 1000000);
        $check($n.': the subtotal is the lines, the three kinds of sale are the subtotal, and the total is the subtotal and the tax', array_sum(array_column($q['lines'], 'amount')) === $q['subtotal'] && $q['subtotal'] === $q['taxable'] + $q['exempt'] + $q['non_taxable'] && $q['total'] === $q['subtotal'] + $q['tax']);
        // The rate of the estimate's own date, whatever day it is issued: the last rate of the inputs that starts on or before it.
        $itsRate = 0;
        foreach ([...$v['setup']['tax_rates'], ...array_column($v['events'], 'rate'), ...array_column($e13['events'], 'rate')] as $r) {
            $itsRate = $r['starts_on'] <= $q['date'] ? $r['rate_millionths'] : $itsRate;
        }
        $check($n.': it has the rate in force on its own date', $q['rate_millionths'] === $itsRate);
        if ($off === 1000000) {
            $tiesInRounding[] = $n;
        }
        $shown = $q['taxable'] !== 0;
        $pdfs[$n] = [
            'title' => 'Estimate '.$n, 'heading' => 'Estimate', 'number' => $n,
            'from' => ['name' => $q['seller_name'], 'address' => $q['seller_address']],
            'to' => ['name' => $q['to_name'], 'address' => $q['to_address'], 'email' => $q['to_email']],
            'date' => $longDate($q['date']), 'good_until' => $longDate($q['good_until']),
            'introduction' => $q['introduction'],
            'lines' => array_map(static fn (array $l): array => ['description' => $l['description'], 'taxable' => $l['taxable'], 'quantity' => rtrim(rtrim($l['quantity'], '0'), '.'), 'unit_price' => $plain($l['unit_price']), 'amount' => $plain($l['amount'])], $q['lines']),
            'subtotal' => $plain($q['subtotal']),
            'tax' => $q['tax_exempt'] ? ['label' => 'Sales tax: exempt', 'amount' => '0.00'] : ($shown ? ['label' => 'Sales tax '.$percent($q['rate_millionths']).'% on $'.$plain($q['taxable']), 'amount' => $plain($q['tax'])] : null),
            'tax_sentence' => $shown ? $e13['conventions']['tax_sentence'] : null,
            'total' => '$'.$plain($q['total']),
            'exempt_note' => $q['tax_exempt_note'], 'notes' => $q['notes'], 'terms' => $q['terms'],
            'does_not_say' => ['Amount due', 'Due date'],
        ];
    }

    // Each copy: the invoice draft's figures as it was copied, and the invoice's as issued.
    $copies = [];
    foreach ($D['copies'] as $k => $c) {
        $q = $D['estimates'][$c['estimate']];
        $draft = $D['drafts']['invoice_draft'][$c['draft']];
        $f = $figuresOf($c['copied'], $q['contact'], $c['on'], $c['on']);
        $invoice = $draft['became'] === null ? null : $D['invoices'][$draft['became']];
        $copies[] = ['key' => $k, 'estimate' => $q['number'], 'lines' => $c['lines'], 'ticked' => $c['ticked'], 'copied_on' => $c['on'], 'invoice_draft' => $c['draft'], 'as_copied' => ['rate_millionths' => $f['rate_millionths'], 'subtotal' => $f['subtotal'], 'tax' => $f['tax'], 'total' => $f['total']], 'ends_as' => $draft['status'], 'invoice' => $invoice['number'] ?? null, 'invoice_total' => $invoice['total'] ?? null, 'invoice_is_void' => $invoice !== null && $voidOf($draft['became']) !== null];
        if (count($c['lines']) === count($q['lines']) && $f['rate_millionths'] === $q['rate_millionths']) {
            $check($k.': the whole estimate copied at the estimate\'s rate is the estimate to the cent', [$f['subtotal'], $f['taxable'], $f['exempt'], $f['tax'], $f['total'], $f['amounts']] === [$q['subtotal'], $q['taxable'], $q['exempt'], $q['tax'], $q['total'], array_column($q['lines'], 'amount')]);
        }
        foreach ($c['lines'] as $i => $n) {
            $from = $q['lines'][$n - 1];
            $check($k.': line '.$n.' is copied as it stands, to place '.($i + 1), $c['copied'][$i] === array_intersect_key($from, $c['copied'][$i]) && array_filter($D['invoicings'], static fn (array $r): bool => [$r['key'], $r['line_no'], $r['draft_line_no'], $r['invoice_draft_id']] === [$k, $n, $i + 1, $c['draft']]) !== []);
        }
    }
    $sameDay = $D['estimates']['est-0007'];
    $itsInvoice = $D['invoices']['inv-lindqvist'];
    $check('the estimate and the invoice of the same lines on the same day agree to the cent', [$sameDay['date'], $sameDay['subtotal'], $sameDay['tax'], $sameDay['total'], array_column($sameDay['lines'], 'amount')] === [$itsInvoice['date'], $itsInvoice['subtotal'], $itsInvoice['tax'], $itsInvoice['total'], array_column($itsInvoice['lines'], 'amount')]);
    // Taxable lines invoiced apart are rounded apart, so the invoices' tax may differ from the estimate's by a cent.
    $apartTax = array_map(static fn (array $l): int => $halfUp(($l['taxable'] ? $l['amount'] : 0) * $sameDay['rate_millionths'], 1000000), $sameDay['lines']);
    $firstOf = $D['became_customer']['fennimore'];
    $check('the dance studio is a customer from its first invoice, and the village hall is none', $firstOf === ['by' => 'inv-fennimore', 'on' => '2028-03-10'] && ! $isCustomer('oxbrindle') && count($D['became_customer']) === 1);
    $check('the draws of these months are still due and nothing is recorded for them', array_map(static fn (array $l): string => $l['schedule'].' '.$l['due_date'], $dueLists[$end]) === array_map(static fn (string $d): string => "Owner's draw ".$d, ['2028-02-11', '2028-02-25', '2028-03-10', '2028-03-24']));

    // ---------------------------------------------------------------- nothing earlier changed
    $check('the first 241 entries are January\'s, unchanged', array_slice($entries, 0, $storyStart, true) === $entriesOfJanuary);
    $redraw('after March is posted', array_keys($old));
    $check('no figure of the earlier fixtures was left out the second time', array_filter(array_map(static fn (int $a, int $c): bool => $a > $c, $compared, $compared1)) === array_fill(0, 6, true));

    // ---------------------------------------------------------------- day by day, and the reports
    $allLines = $linesOf($entries);
    $newEntries = array_slice($entries, $storyStart, null, true);
    $check('the whole ledger sums to zero', array_sum(array_column($allLines, 'amount')) === 0);
    $balancesByDay = [];
    $perDay = $days($e13['report_dates']['daily']['from'], $e13['report_dates']['daily']['to']);
    $eq = $equation($allLines, $perDay);
    foreach ($perDay as $d) {
        $s = $sumBy($allLines, '0000-01-01', $d);
        $check("on $d assets equal liabilities and equity, and checking and savings are not below zero", $eq[$d][0] === $eq[$d][1] + $eq[$d][2] && $s['1010'] >= 0 && $s['1020'] >= 0);
        $check("on $d receivables by customer, by age and in the ledger agree, and payables too", $ledgerBy($AR, $d) === $arFromDocuments($d) && $customerAging($d)['totals']['total'] === ($s[$AR] ?? 0) && $aging($d)['total']['total'] === -($s[$AP] ?? 0) && $payablesBy($d) === $balancesOn($d));
        $balancesByDay[$d] = [$s['1010'], $s['1020'], -$s['2010'], $s[$AR] ?? 0, $s['1300'] ?? 0, -($s[$AP] ?? 0), -($s[$TAX] ?? 0)];
    }
    foreach ($newEntries as $e) {
        $check('entry '.$e['number'].' is dated and recorded in the two months, on one day, after the lock', $e['date'] >= '2028-02-01' && $e['date'] <= $end && $e['date'] === $e['posted_on']);
        $check('entry '.$e['number'].' names no estimate', ! str_contains(json_encode($e, JSON_THROW_ON_ERROR), 'estimate') && ! str_contains($e['memo'], 'EST-'));
    }
    $gapless = true;
    foreach (array_values(array_filter(array_column($entries, 'number'), static fn (string $q): bool => str_starts_with($q, 'J-'))) as $i => $q) {
        $gapless = $gapless && $q === 'J-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
    }
    $check('entry numbers J-0001 onwards have no gap', $gapless);
    $tb = $bs = $re = $ar = $ap = $is = $tax = $whatYouOwe = $receivablesByAge = [];
    foreach ($e13['report_dates']['month_ends'] as $d) {
        $tb[$d] = $trialBalance($allLines, $d);
        $bs[$d] = $balanceSheet($allLines, $d);
        $re[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, $AR, 1);
        $ap[$d] = $byContact($allLines, $d, $AP, -1);
        $check("the trial balance and the balance sheet on $d balance", $tb[$d]['debit_total'] === $tb[$d]['credit_total'] && $bs[$d]['total_assets'] === $bs[$d]['total_liabilities_and_equity']);
    }
    foreach ($e13['report_dates']['periods'] as $p) {
        $is[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
        $tax[$p['label']] = $salesTax($p['from'], $p['to']);
        $check('the income statement '.$p['label'].' agrees with the entries', $is[$p['label']]['net_income'] === $netIncome($allLines, $p['from'], $p['to']));
        $check('sales tax '.$p['label'].': the net tax is what the invoices and their voids moved '.$TAX.' by, and nothing else moved it', $tax[$p['label']]['net']['tax'] === $tax[$p['label']]['account_moved_by_documents'] && $tax[$p['label']]['other_entries'] === []);
    }
    $check('net income of the three months is all the year has', $re[$end]['net_income_this_year'] === $is['2028-Q1']['net_income']);
    foreach ($e13['report_dates']['owed_on'] as $d) {
        $whatYouOwe[$d] = $aging($d) + ['payables_on_the_trial_balance' => $ap[$d]['total']];
    }
    foreach ($e13['report_dates']['receivables_on'] as $d) {
        $receivablesByAge[$d] = $customerAging($d);
    }
    // Every sale once: the invoices that stand, against the income accounts; an estimate is in neither.
    $sales = [];
    foreach (array_diff_key($D['invoices'], array_flip($oldKeys['invoices'])) as $k => $q) {
        foreach ($voidOf($k) === null ? $q['lines'] : [] as $l) {
            $sales[$l['account']] = ($sales[$l['account']] ?? 0) + $l['amount'];
        }
    }
    ksort($sales, SORT_STRING);
    $income = [];
    foreach ($sumBy($allLines, '2028-02-01', $end) as $code => $a) {
        if ($accounts[$code]['type'] === 'income' && $a !== 0) {
            $income[$code] = -$a;
        }
    }
    ksort($income, SORT_STRING);
    $check('over the two months each income account holds the lines of the invoices that stand, once', $sales === $income);
    $yearList = $checklist(2028);

    // ---------------------------------------------------------------- the plan's own figures, compared
    $agrees = [];
    $compare = static function (string $what, $mine, $plan) use (&$agrees): void {
        $agrees[] = ['what' => $what, 'worked' => $mine, 'plan' => $plan, 'agrees' => $mine === $plan];
    };
    $says = $e13['plan_says'];
    $E = $D['estimates'];
    $last = $estimatesNow($end);
    foreach (['number', 'rate_millionths', 'tax', 'total'] as $f) {
        $compare("EST-0001's $f", $E['est-0001'][$f], $says['est-0001'][$f]);
    }
    $compare('EST-0001\'s labor, not taxable', [$E['est-0001']['lines'][0]['amount'], $E['est-0001']['non_taxable']], [$says['est-0001']['labor'], $says['est-0001']['labor']]);
    $compare('EST-0001\'s parts, taxable', [$E['est-0001']['lines'][1]['amount'], $E['est-0001']['taxable']], [$says['est-0001']['parts'], $says['est-0001']['parts']]);
    $compare('what EST-0001 reads', $last['EST-0001']['reads'], 'replaced by '.$says['est-0002']['number']);
    $compare('EST-0002\'s parts', $E['est-0002']['lines'][1]['amount'], $says['est-0002']['parts']);
    foreach (['number', 'tax', 'total'] as $f) {
        $compare("EST-0002's $f", $E['est-0002'][$f], $says['est-0002'][$f]);
    }
    $compare('EST-0002\'s answer', [$last['EST-0002']['reads'], $latestAnswer('est-0002')['note']], [$says['est-0002']['reads'], $says['est-0002']['note']]);
    $compare('the parts\' invoice, with tax', $D['invoices']['inv-parts']['total'], $says['invoices']['parts']);
    $compare('the labor\'s invoice', $D['invoices']['inv-labor']['total'], $says['invoices']['labor']);
    $compare('the two invoices together', $D['invoices']['inv-parts']['total'] + $D['invoices']['inv-labor']['total'], $says['invoices']['together']);
    $compare('the two invoices are EST-0002\'s total', $D['invoices']['inv-parts']['total'] + $D['invoices']['inv-labor']['total'], $E['est-0002']['total']);
    foreach (['est-0003', 'est-0004'] as $k) {
        $compare($says[$k]['number'].' reads', [$E[$k]['number'], $last[$E[$k]['number']]['reads']], [$says[$k]['number'], $says[$k]['reads']]);
    }
    $check('the parts are invoiced before the labor', $D['invoices']['inv-parts']['id'] < $D['invoices']['inv-labor']['id'] && $D['invoices']['inv-parts']['date'] < $D['invoices']['inv-labor']['date']);
    $check('every figure of section Q agrees with what is worked here', array_filter($agrees, static fn (array $q): bool => ! $q['agrees']) === []);
    $events = array_filter($around, static fn (array $q): bool => $q['of_an_estimate']);
    $check('every estimate event leaves every report of the books as it was', $events !== [] && array_filter($events, static fn (array $q): bool => $q['reports_changed'] !== [] || $q['before'] !== $q['after']) === []);

    // ---------------------------------------------------------------- the figures as they are stored
    $num = static fn (?int $id): ?string => $id === null ? null : $entries[$id]['number'];
    $keyed = static fn (array $list, callable $out): array => array_values(array_map(static fn (string $k, array $r): array => ['id' => $r['id'], 'key' => $k] + $out($r, $k), array_keys($list), $list));
    $new = static fn (string $table): array => array_diff_key($D[$table], array_flip($oldKeys[$table]));
    $idOfDraft = array_column($D['estimate_drafts'], 'id');
    $check('the estimate drafts are numbered in the order they were made', $idOfDraft === range(1, count($idOfDraft)));
    $draftsOut = static function (string $type) use (&$D, $oldKeys, $idOf, $num, $cname): array {
        return array_values(array_map(static fn (array $q): array => ['id' => $q['id'], 'key' => $q['key'], 'date' => $q['date'], 'contact' => $cname($q['contact']), 'from_estimate' => isset($q['estimate']) ? $D['estimates'][$q['estimate']]['number'] : null, 'form_key' => $q['form_key'], 'made_on' => $q['made_on'], 'ends_as' => $q['status'], 'entry' => $q['became'] === null ? null : $num($idOf($q['became']))], array_diff_key($D['drafts'][$type], array_flip($oldKeys[$type]))));
    };
    $numberOf = static fn (?string $k): ?string => $k === null ? null : $D['estimates'][$k]['number'];
    $byKind = array_count_values(array_column($newEntries, 'kind'));
    ksort($byKind);
    ksort($D['ids']);
    $range = $e13['report_dates']['ledger_range'];

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from estimates.json and the six earlier fixtures\' inputs (../LarkspurRecurring/recurring.json, ../LarkspurBills/bills.json, ../LarkspurBank/bank.json, ../LarkspurExpenses/expenses.json, ../LarkspurInvoicing/invoicing.json and ../LarkspurYear/year.json): Larkspur Piano Service\'s estimates, February and March 2028. Amounts in cents. Not edited by hand.',
        'counts' => [
            'entries_before' => $storyStart, 'entries_posted' => count($newEntries), 'entries' => count($entries), 'first_new_entry' => reset($newEntries)['number'], 'last_new_entry' => end($newEntries)['number'], 'by_kind' => $byKind,
            'events' => count($e13['events']), 'estimate_events' => count($events), 'estimate_drafts' => count($D['estimate_drafts']), 'estimates' => count($D['estimates']), 'estimate_answers' => count($D['answers']), 'estimate_invoicings' => count($D['invoicings']),
            'not_posted' => count($notPosted), 'not_posted_by_outcome' => array_count_values(array_column($notPosted, 'outcome')), 'earlier_figures_compared' => $compared,
        ],
        'last_ids' => $D['ids'],
        'plan_figures' => $agrees,
        'earlier_figures' => ['everything_through' => '2028-01-31', 'unchanged' => array_filter($checks, static fn (array $c): bool => str_contains($c['name'], 'fixture is untouched') && ! $c['ok']) === [], 'compared' => $compared],
        'numbering' => ['estimate' => ['last_given' => end($E)['number'], 'next_number' => $D['next_estimate']], 'invoice' => ['last_given' => end($D['invoices'])['number'], 'next_number' => $D['next_invoice']]],
        'estimate_drafts' => $keyed($D['estimate_drafts'], static fn (array $q): array => ['contact' => $cname($q['contact']), 'estimate_date' => $q['date'], 'good_until' => $q['good_until'], 'introduction' => $q['introduction'], 'notes' => $q['notes'], 'terms' => $q['terms'], 'replaces' => $numberOf($q['replaces']), 'version' => $q['version'], 'form_key' => $q['form_key'], 'made_on' => $q['made_on'], 'ends_as' => $q['status'], 'estimate' => $numberOf($q['became']), 'lines' => array_map(static fn (array $l, int $i): array => ['line_no' => $i + 1] + $l, $q['lines'], array_keys($q['lines']))]),
        'estimates' => $keyed($E, static fn (array $q, string $k): array => ['number' => $q['number'], 'draft' => $q['draft'], 'contact' => $cname($q['contact']), 'estimate_date' => $q['date'], 'good_until' => $q['good_until'], 'issued_on' => $q['issued_on'], 'replaces' => $numberOf($q['replaces'])] + array_intersect_key($q, array_flip(['to_name', 'to_address', 'to_email', 'seller_name', 'seller_address', 'tax_exempt', 'tax_exempt_note', 'introduction', 'notes', 'terms', 'rate_millionths', 'subtotal', 'taxable', 'exempt', 'non_taxable', 'tax', 'total', 'lines'])) + ['pdfs_made' => 1, 'at_the_end' => $last[$q['number']], 'invoiced_in_fact_before_tax' => array_sum(array_map(static fn (array $l): int => array_sum(array_map(static fn (array $o): int => $o['issued'] ? $D['invoices'][$o['invoice']]['lines'][$o['place'] - 1]['amount'] : 0, $lineIsOn($k, $l['line_no']))), $q['lines']))]),
        'estimate_answers' => array_values(array_map(static fn (array $a): array => ['estimate' => $numberOf($a['estimate'])] + array_diff_key($a, ['step' => 1]), $D['answers'])),
        'estimate_invoicings' => array_values(array_map(static fn (array $r): array => ['id' => $r['id'], 'key' => $r['key'], 'estimate' => $numberOf($r['estimate']), 'estimate_line_no' => $r['line_no'], 'invoice_draft' => $r['invoice_draft_id'], 'draft_line_no' => $r['draft_line_no'], 'recorded_on' => $r['recorded_on']], $D['invoicings'])),
        'copies' => $copies,
        'estimates_by_day' => $estimatesOn,
        'pdfs' => $pdfs,
        'rounding' => ['tax_at_exactly_half_a_cent' => $tiesInRounding, 'EST-0007_tax_on_one_invoice' => $sameDay['tax'], 'EST-0007_tax_if_each_line_had_its_own' => $apartTax],
        'contacts' => array_map(static fn (array $c): array => ['name' => $c['name'], 'is_customer' => $isCustomer($c['key']), 'customer_since' => $D['became_customer'][$c['key']]['on'] ?? null, 'made_so_by' => isset($D['became_customer'][$c['key']]) ? $D['invoices'][$D['became_customer'][$c['key']]['by']]['number'] : null], $e13['setup']['new_contacts']),
        'invoice_drafts' => $draftsOut('invoice_draft'),
        'journal_drafts' => $draftsOut('journal_draft'),
        'invoices' => $keyed($new('invoices'), static fn (array $q, string $k): array => ['number' => $q['number'], 'customer' => $cname($q['contact']), 'draft' => $q['draft'], 'issue_date' => $q['date'], 'due_date' => $q['due_date'], 'rate_millionths' => $q['rate'], 'subtotal' => $q['subtotal'], 'tax' => $q['tax'], 'total' => $q['total'], 'entry' => $num($q['entry']), 'lines' => $q['lines'], 'void' => $voidOf($k) === null ? null : ['id' => $voidOf($k)['id'], 'date' => $voidOf($k)['date'], 'entry' => $num($voidOf($k)['entry'])], 'open_at_the_end' => $openOn($k)]),
        'customer_payments' => $keyed($new('payments'), static fn (array $q): array => ['customer' => $cname($q['contact']), 'date' => $q['date'], 'amount' => $q['amount'], 'method' => $q['method'], 'reference' => $q['reference'], 'account' => $q['account'], 'entry' => $num($q['entry'])]),
        'vendor_bills' => $keyed($new('bills'), static fn (array $q, string $k): array => ['label' => $docLabel($k), 'vendor' => $cname($q['vendor']), 'number' => $q['number'], 'bill_date' => $q['date'], 'due_date' => $q['due_date'], 'total' => $q['amount'], 'entry' => $num($q['entry']), 'request_key' => $q['request_key'], 'owed_at_the_end' => $owedOn($k, $forever)]),
        'bill_payments' => $keyed($new('bill_payments'), static fn (array $q, string $k): array => ['label' => $docLabel($k), 'vendor' => $cname($q['vendor']), 'payment_date' => $q['date'], 'account' => $q['account'], 'amount' => $q['amount'], 'reference' => $q['reference'], 'entry' => $num($q['entry'])]),
        'transfers' => $keyed($new('transfers'), static fn (array $q): array => ['date' => $q['date'], 'from' => $q['from'], 'to' => $q['to'], 'amount' => $q['amount'], 'entry' => $num($q['entry'])]),
        'voids' => $keyed($new('voids'), static fn (array $q): array => ['document_type' => $q['document_type'], 'document' => $docLabel($q['document']), 'date' => $q['date'], 'reason' => $q['reason'], 'reversal_entry' => $num($q['entry']), 'reverses' => $num($entries[$q['entry']]['reverses'])]),
        'schedule_occurrences' => array_values(array_map(static fn (array $o): array => ['id' => $o['id'], 'key' => $o['key'], 'schedule' => $D['schedules'][$o['schedule']]['name'], 'due_date' => $o['due_date'], 'attempt' => $o['attempt'], 'answer' => $o['answer'], 'document_type' => $o['document_type'], 'document_id' => $o['document_id'], 'recorded_on' => $o['done_on']], $new('occurrences'))),
        'due_lists' => $dueLists,
        'check_numbers' => $suggested,
        'entries' => array_values(array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $newEntries)),
        'not_posted' => $notPosted,
        'after_each_event' => ['columns' => ['reads', 'invoiced_so_far', 'of_it_on_drafts', 'rest'], 'events' => $afterEach],
        'reports_around_each_event' => ['compared' => array_keys($books($end)[$end]), 'columns' => ['trial_balance_debits', 'trial_balance_credits', 'assets', 'liabilities', 'equity', 'net_income_of_the_year', 'receivables', 'receivables_by_age', 'payables', 'sales_tax_of_the_quarter'], 'events' => $around],
        'year_2028_checklist_on_march_31' => ['checklist' => $yearList, 'not_counted' => ['estimates_with_no_answer' => count(array_filter($last, static fn (array $q): bool => in_array($q['reads'], ['open', 'out of date'], true))), 'estimate_drafts_open' => count(array_filter($D['estimate_drafts'], static fn (array $q): bool => $q['status'] === 'open'))]],
        'sales_tax' => $tax,
        'what_you_owe' => $whatYouOwe,
        'receivables_by_age' => $receivablesByAge,
        'balances_by_day' => ['columns' => ['checking', 'savings', 'card_owed', 'receivables', 'prepaid', 'payables', 'sales_tax_owed'], 'days' => $balancesByDay],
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
})($larkspurEstimatesSupportDir);

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspurEstimates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspurEstimates['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspurEstimates['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspurEstimates['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspurEstimates['checks']['total'].' checks, '.count($larkspurEstimates['checks']['failed'])." failed.\n";
}

return $larkspurEstimates;
