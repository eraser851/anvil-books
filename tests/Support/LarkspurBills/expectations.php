<?php

/*
 * Larkspur Piano Service, October and November 2027: the bills fixture's
 * expected figures, worked out from bills.json and the four fixtures it
 * continues (../LarkspurYear/year.json, ../LarkspurInvoicing/invoicing.json,
 * ../LarkspurExpenses/expenses.json and ../LarkspurBank/bank.json with two of
 * its statement files; their expected.json files are only compared with,
 * never used to work a figure). BOOKS_ROAD_AFTER_0.9_PLAN.md, Part 2, section
 * K. The business, the bank and every figure are SYNTHETIC.
 *
 * Like the scripts beside it, this one uses none of Books' classes, no
 * framework and no Composer autoload, so it cannot share a mistake with the
 * engine it checks. It does not load the other four scripts: it posts the
 * year, the invoicing period, the expenses period and the bank's two months
 * again with its own code. Money is whole cents in PHP integers and no float
 * appears.
 *
 *     php tests/Support/LarkspurBills/expectations.php                      writes expected.json
 *     php tests/Support/LarkspurBills/expectations.php --check              fails if expected.json is stale or a check fails
 *     php tests/Support/LarkspurBills/expectations.php --support=DIR        reads the four earlier fixtures' folders from DIR
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules: the earlier fixtures' for what they record; and the plan's
 * sections A to J with decisions G4 to G17 and the six rulings of December 26,
 * 2026:
 *
 * - V1 A bill puts its total on payables and each line on its account, on the
 *   bill's date; its lines add up to it and none is on payables, a bank or card
 *   account or a role account (A, G7). A vendor credit is the same turned
 *   around (C).
 * - V2 A bill's due date is its date and the vendor's terms, or typed (A).
 * - V3 The same number twice from one vendor is refused until ticked (G12).
 * - V4 A payment is to one vendor from one bank or card account, over one bill
 *   or several; what it leaves over is kept as the vendor's credit, only when
 *   ticked (B, G8, G9). A run makes one payment a vendor (G10), in the order
 *   of the vendors' names (ruling 2). A corrected copy names the payment it
 *   copies (ruling 4). The check number suggested is one more than that of the
 *   check dated latest from the account, of any kind (ruling 6).
 * - V5 Applying, releasing and using a credit post nothing. No bill is owed
 *   less than nothing and no payment or credit has less than nothing left, on
 *   any day (section I).
 * - V6 A void is the ledger's reversal and releases what a payment or a credit
 *   settled; a bill with something applied to it is not voided (D, G13).
 * - V7 From the start date payables move only through these documents; what
 *   was owed the day before is carried in and posts nothing (E, G4).
 * - V8 So on every day what each vendor is owed by its bills, less what it
 *   holds as credit, is its balance on payables.
 *
 * Every invariant is checked here, not assumed; a failed check is listed in
 * expected.json under "checks".
 */

$larkspurBillsSupportDir = __DIR__.'/..'; // Where the four earlier fixtures' folders are.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--support=')) {
            $larkspurBillsSupportDir = substr($arg, 10);
        }
    }
}

$larkspurBills = (static function (string $supportDir): array {
    $read = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $y = $read($supportDir.'/LarkspurYear/year.json');
    $v = $read($supportDir.'/LarkspurInvoicing/invoicing.json');
    $x = $read($supportDir.'/LarkspurExpenses/expenses.json');
    $b = $read($supportDir.'/LarkspurBank/bank.json');
    $w = $read(__DIR__.'/bills.json');
    $oldYear = $read($supportDir.'/LarkspurYear/expected.json'); // These four are compared with; never used to work a figure.
    $oldInv = $read($supportDir.'/LarkspurInvoicing/expected.json');
    $oldExp = $read($supportDir.'/LarkspurExpenses/expected.json');
    $oldBank = $read($supportDir.'/LarkspurBank/expected.json');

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
    $before = $b['continues'];
    $check('the expenses fixture ends where bank.json says it continues', count($entries) === $before['entries_before'] && end($entries)['number'] === $before['last_entry_number'] && $lock === $before['closed_through']);
    $check('the rows before August 1, 2027 are as bank.json says', $before['rows_before'] === ['invoices' => $D['ids']['invoices'], 'customer_payments' => $D['ids']['customer_payments'], 'voids' => $D['ids']['voids'], 'expenses' => $D['ids']['expenses'], 'transfers' => $D['ids']['transfers']]);
    $check('the drafts before August 1, 2027 are as bank.json says', [$before['journal_drafts_before'], $before['invoice_drafts_before']] === [$D['ids']['journal_drafts'], $D['ids']['invoice_drafts']]);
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

    // ---------------------------------------------------------------- July 31, 2027, proved against the first three expected.json files
    $leaves = static function ($node) use (&$leaves): int {
        return is_array($node) ? array_sum(array_map($leaves, $node)) : 1;
    };
    $compared = ['year' => 0, 'invoicing' => 0, 'expenses' => 0, 'bank' => 0];
    $same = static function (string $fixture, string $what, $mine, $theirs) use ($check, &$compared, $leaves): void {
        $compared[$fixture] += $leaves($theirs);
        $check('the '.$fixture.' fixture is untouched: '.$what, $mine === $theirs);
    };
    $slice = static fn (int $from, int $to): array => array_values(array_slice($entries, $from, $to - $from, true));
    $same('year', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false), $slice(0, $yearCount)), $oldYear['entries']);
    $same('invoicing', 'its entries', array_map(static fn (array $e): array => $entryOut($e, false) + ['document' => $e['document']], $slice($yearCount, $ends['invoicing'])), $oldInv['entries']);
    $same('expenses', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $slice($ends['invoicing'], $yearsEnd)), $oldExp['entries']);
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
    $oldCount = count($entries);
    $check('the bank fixture ends where bills.json says this one continues', $oldCount === $before['entries_before'] && end($entries)['number'] === $before['last_entry_number'] && $lock === $before['closed_through']);
    $check('the drafts before October 1, 2027 are as bills.json says', [$before['journal_drafts_before'], $before['invoice_drafts_before']] === [$D['ids']['journal_drafts'], $D['ids']['invoice_drafts']]);
    $sameIds = true;
    foreach ($before['rows_before'] as $table => $n) {
        $sameIds = $sameIds && $n === $oldBank['last_ids'][$table] && (str_starts_with($table, 'bank_') || $n === $D['ids'][$table]);
    }
    $check('the rows before October 1, 2027 are as bills.json says', $sameIds);
    foreach (['bank_imports', 'bank_lines', 'bank_matches'] as $table) {
        $D['ids'][$table] = $before['rows_before'][$table]; // No bank row is made again here, so these ids start from bills.json.
    }
    $lastStatement = [];
    foreach ($b['events'] as $ev) {
        if ($ev['type'] === 'reconcile') {
            $lastStatement[$ev['account']] = max($lastStatement[$ev['account']] ?? '', $ev['end_date']);
        }
    }
    $oldKeys = ['expenses' => array_keys($D['expenses']), 'payments' => array_keys($D['payments'])];
    $oldVoids = count($D['voids']);
    $entriesOfSeptember = $entries;

    $same('bank', 'its entries', array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], array_values(array_slice($entries, $yearsEnd, null, true))), $oldBank['entries']);
    // Its reports, day by day and month by month: drawn once now, and again at the end from the ledger as it finally stands.
    $sameAsBank = static function (string $when) use (&$entries, &$D, $same, $linesOf, $trialBalance, $balanceSheet, $retained, $byContact, $incomeStatement, $ledgers, $equation, $sumBy, $openOn, $oldBank, $b, $AR, $AP): void {
        $all = $linesOf($entries);
        foreach ($b['report_dates']['month_ends'] as $d) {
            $same('bank', "the trial balance on $d, $when", $trialBalance($all, $d), $oldBank['trial_balances'][$d]);
            $same('bank', "the balance sheet on $d, $when", $balanceSheet($all, $d), $oldBank['balance_sheets'][$d]);
            $same('bank', "retained earnings on $d, $when", $retained($all, $d), $oldBank['retained_earnings'][$d]);
            $same('bank', "receivables on $d, $when", $byContact($all, $d, $AR, 1), $oldBank['receivables'][$d]);
            $same('bank', "payables on $d, $when", $byContact($all, $d, $AP, -1), $oldBank['payables'][$d]);
        }
        foreach ($b['report_dates']['periods'] as $p) {
            $same('bank', 'the income statement '.$p['label'].", $when", $incomeStatement($all, $p['from'], $p['to']), $oldBank['income_statements'][$p['label']]);
        }
        $r = $b['report_dates']['ledger_range'];
        $same('bank', "the ledgers, $when", $ledgers($all, $r['from'], $r['to']), $oldBank['ledgers'][$r['from'].' to '.$r['to']]);
        $same('bank', "the accounting equation on each day, $when", $equation($all, array_keys($oldBank['equation_by_day']['days'])), $oldBank['equation_by_day']['days']);
        foreach ($oldBank['bank_and_books_by_day']['accounts'] as $account => $byDay) {
            $same('bank', "the books' balance of $account on each day, $when", array_map(static fn (string $d): int => $sumBy($all, '0000-01-01', $d)[$account] ?? 0, array_keys($byDay)), array_column($byDay, 1));
        }
        $same('bank', "its invoices' open balances, $when", array_map(static fn (array $i): array => array_combine(array_keys($i['open']), array_map(static fn (string $d): int => $openOn($i['key'], $d), array_keys($i['open']))), $oldBank['invoices']), array_column($oldBank['invoices'], 'open'));
    };
    $sameAsBank('before October is posted');
    $check('the bank fixture\'s own checks all passed', $oldBank['checks']['failed'] === []);
    $check('the bank\'s own ids are those its expected file ends with', [$D['ids']['bank_imports'], $D['ids']['bank_lines'], $D['ids']['bank_matches']] === [count($oldBank['imports']), count($oldBank['bank_lines']), count($oldBank['matches'])]);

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
    $accountReason = static function (string $code, string $on) use ($accounts, $isBank): ?string {
        return match (true) {
            $isBank($code) => 'bank_or_card',
            in_array($accounts[$code]['role'], ['payables', 'receivables', 'sales_tax_payable', 'undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity'], true) => $accounts[$code]['role'],
            ($accounts[$code]['retired_on'] ?? $on.'+') <= $on => 'retired',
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
    $reasonsOf = static function (string $action, array $p, string $on) use (&$why): array {
        $out = array_values(array_unique(array_filter($why[$action]($p, $on))));
        sort($out);

        return $out;
    };

    // ---------------------------------------------------------------- what must be true of the whole state, whoever wrote it
    // Read from the rows with code of its own: the second way for each attempt, and the check after every event.
    $broken = static function () use (&$D, &$entries, &$lockAt, $oldCount, $accounts, $AP, $sameNumber): array {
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
        foreach ($entries as $e) {
            if ($e['id'] > $oldCount && $e['reverses'] !== null) {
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
        $out = array_values(array_unique(array_filter($out)));
        sort($out);

        return $out;
    };
    $sound = static fn (): bool => $broken() === [];

    // ---------------------------------------------------------------- the attempts
    $state = static function () use (&$D, &$entries, &$lock, &$numbers, &$lockAt): string {
        return hash('sha256', serialize([$D, $entries, $lock, $numbers, $lockAt]));
    };
    $attemptsAfter = [];
    foreach ($w['not_posted'] as $np) {
        $attemptsAfter[$np['after']][] = $np;
    }
    $notPosted = [];
    $attempt = static function (array $np) use (&$D, &$entries, &$lock, &$numbers, &$lockAt, &$checks, &$notPosted, $reasonsOf, $act, $accountReason, $sameBill, $appliedTo, $docLabel, $state, $broken, $check, $w): void {
        $beforeIt = $state();
        $returns = null;
        $breaks = $reasons = $accountReasons = $names = [];
        if ($np['action'] === 'repeat') {
            // The key of the form sent again was used by the event it repeats: what that made is returned.
            $returns = $D['done'][$np['of']] ?? null;
            $check('repeat '.$np['key'].': the form it repeats was sent', $returns !== null);
        } else {
            $p = $np[$np['action']];
            $reasons = $reasonsOf($np['action'], $p, $np['attempted_on']);
            $check('attempt '.$np['key'].': each reason it is refused for is explained in bills.json', array_diff($reasons, array_keys($w['conventions']['refusal_reasons'])) === []);
            if (in_array($np['action'], ['bill', 'vendor_credit'], true)) {
                $accountReasons = array_values(array_filter(array_map(static fn (array $l): ?string => $accountReason($l['account'], $np['attempted_on']), $p['lines'])));
                $names = $np['action'] === 'bill' ? $sameBill($p) : [];
            }
            $names = $np['action'] === 'void' && in_array('bill_has_applications', $reasons, true) ? $appliedTo($p['document']) : $names;
            // Applying it anyway, in the head: the state it would leave breaks the rule named.
            $kept = [$D, $entries, $lock, $numbers, $lockAt, $checks];
            $act[$np['action']]($p, $np['key'], $np['attempted_on']);
            $breaks = $broken();
            [$D, $entries, $lock, $numbers, $lockAt, $checks] = $kept;
            $check('attempt '.$np['key'].': applying it anyway would break exactly what is named', $breaks === $reasons);
        }
        $outcome = $returns !== null ? 'returns_existing' : ($reasons !== [] ? 'refused' : 'would_post');
        $check('attempt '.$np['key'].' ends as bills.json says', $outcome === $np['outcome'] && $reasons === $np['refused_because'] && $accountReasons === ($np['account_reasons'] ?? []) && $names === ($np['names'] ?? []));
        $check('attempt '.$np['key'].' changes nothing', $state() === $beforeIt);
        $notPosted[] = ['key' => $np['key'], 'after' => $np['after'], 'action' => $np['action'], 'attempted_on' => $np['attempted_on'], 'outcome' => $outcome, 'refused_because' => $reasons, 'account_reasons' => $accountReasons, 'names' => array_map($docLabel, $names), 'returns' => $returns, 'applying_it_would_break' => $breaks, 'wrote_nothing' => $state() === $beforeIt];
    };

    // ---------------------------------------------------------------- the two months, event by event
    $locksAt = [];
    foreach ($w['lock_changes'] as $c) {
        $locksAt[$c['after_event']][] = $c;
    }
    $check('the checks from checking before October are 1302, a customer\'s refund, in March and then 1201 to 1207, the last on August 28', array_column($checksFrom('1010'), 1) === [1302, ...range(1201, 1207)] && $checksFrom('1010')[0][0] === '2027-03-24' && $checksFrom('1010')[7][0] === '2027-08-28');
    $previous = $w['setup']['date'];
    $done = [];
    $postsNothing = ['payables_start', 'carried_in_bill', 'use_credit', 'typed_lines'];
    $newKinds = ['vendor_bill', 'vendor_credit', 'bill_payment', 'vendor_credit_refund'];
    $afterEach = $suggested = $notices = $runs = [];
    $carriedInCheck = null;
    foreach ($w['events'] as $ev) {
        $key = $ev['key'];
        $on = $ev['done_on'];
        $check('event '.$key.' is done on or after the one before, and on the date it carries but for what is carried in', $on >= $previous && ($ev['type'] === 'carried_in_bill' ? $ev['date'] < $on : ($ev['date'] ?? $on) === $on));
        $previous = $on;
        $ledgerBefore = $entries;
        $check('event '.$key.' breaks no rule', $reasonsOf($ev['type'], $ev, $on) === []);
        if (isset($ev['due_date'])) {
            $byTerms = $addDays($ev['date'], $terms[$ev['vendor']] ?? 0);
            $check('event '.$key.': its due date is typed over or its date and the vendor\'s terms', $ev['due_typed'] ? $ev['due_date'] !== $byTerms : $ev['due_date'] === $byTerms);
        }
        // Checks: the number suggested when the form is opened.
        foreach (($ev['method'] ?? null) === 'check' && $ev['type'] !== 'payment' ? ($ev['payments'] ?? [$ev]) : [] as $i => $q) {
            $suggested[$q['key']] = ['account' => $ev['account'], 'suggested' => (string) ($nextCheck($ev['account']) + $i), 'used' => $q['reference']];
        }
        // The notice before an expense or a bank line of a vendor's: its open bills that day.
        $vendor = in_array($ev['type'], ['expense'], true) || isset($ev['from_line']) ? $ev['vendor'] : null;
        if ($vendor !== null) {
            $open = array_filter(array_map(static fn (string $k): int => $D['bills'][$k]['vendor'] === $vendor ? $owedOn($k, $ev['date']) : 0, array_keys($D['bills'])));
            $notices[$key] = ['vendor' => $cname($vendor), 'open_bills' => count($open), 'owed' => array_sum($open)];
        }
        if ($ev['type'] === 'payment_run') {
            $total = array_sum(array_column($ev['payments'], 'amount'));
            $balance = array_sum($ledgerBy($ev['account'], $ev['date']));
            $runs[$key] = ['date' => $ev['date'], 'account' => $ev['account'], 'payments' => count($ev['payments']), 'total' => $total, 'account_balance_before' => $balance, 'account_balance_after' => $balance - $total];
            $order = $byName = array_column($ev['payments'], 'vendor');
            $contactIds = array_flip(array_keys($contacts));
            usort($byName, static fn (string $p, string $q): int => strcmp(mb_strtolower($cname($p), 'UTF-8'), mb_strtolower($cname($q), 'UTF-8')) ?: $contactIds[$p] <=> $contactIds[$q]);
            $check('run '.$key.': one payment a vendor, in the order of the vendors\' names, each of its bills in full', $order === $byName && count(array_unique($order)) === count($order) && array_sum(array_map(static fn (array $a): int => $owedOn($a['bill'], $ev['date']), array_merge(...array_column($ev['payments'], 'applications')))) === $total);
        }
        if ($ev['type'] === 'carried_in_bill') {
            $checkDay = $addDays($startDate(), -1);
            $before1 = $payablesBy($checkDay);
        }
        if (isset($ev['from_line'])) {
            $lineId = $D['imports'][$ev['from_line']['import']]['lines'][$ev['from_line']['line']];
            $line = $D['lines'][$lineId];
            $check('event '.$key.' has the bank line\'s account, amount, date and words', [$ev['account'], -$ev['amount'], $ev['date'], $ev['memo']] === [$line['account'], $line['amount'], $line['date'], $line['description']]);
            $requestKey = substr(hash('sha256', 'bank-line|'.$lineId.'|bill_payment|'.$ev['attempt']), 0, 32);
            $act['bill_payment']($ev, $key, $on, $requestKey);
            $entry = $D['bill_payments'][$key]['entry'];
            $D['matches'][$key] = ['id' => $nextId('bank_matches'), 'account' => $ev['account'], 'made' => 'recorded', 'bank_line' => $lineId, 'entry' => $entry, 'money_line' => ['entry' => $entry, 'line_no' => 1], 'request_key' => $requestKey, 'done_on' => $on];
            $check('event '.$key.': the match\'s two sides are equal', $entries[$entry]['lines'][0]['amount'] === $line['amount'] && $entries[$entry]['lines'][0]['account'] === $line['account']);
            $D['done'][$key] .= ' and match '.$D['matches'][$key]['id'];
        } else {
            $act[$ev['type']]($ev, $key, $on);
        }
        $done[$key] = $on;
        $check('after '.$key.': the whole state is sound', $sound());
        $posts = ! in_array($ev['type'], $postsNothing, true);
        $check('after '.$key.': '.($posts ? 'no earlier entry changed but to name its reversal' : 'nothing was posted'), $posts ? count($entries) - count($ledgerBefore) === count($ev['payments'] ?? [0]) && array_map(static fn (array $e): array => ['reversed_by' => null] + $e, array_slice($entries, 0, count($ledgerBefore), true)) === array_map(static fn (array $e): array => ['reversed_by' => null] + $e, $ledgerBefore) : $entries === $ledgerBefore);
        $check('after '.$key.': receivables by customer in the ledger are the documents\'', $ledgerBy($AR, $forever) === $arFromDocuments($forever));
        if ($D['bills'] !== []) {
            $check('after '.$key.': payables by vendor in the ledger are what the bills are owed less the credits held', $payablesBy($forever) === $balancesOn($forever));
        }
        if ($ev['type'] === 'carried_in_bill') {
            $carriedInCheck = ['on' => $checkDay, 'by_vendor' => []];
            foreach ($contacts as $k => $c) {
                if ($c['is_vendor']) {
                    $carried = array_sum(array_map(static fn (array $q): int => $q['kind'] === 'carried_in' && $q['vendor'] === $k ? $q['amount'] : 0, $D['bills']));
                    $carriedInCheck['by_vendor'][$c['name']] = ['carried_in_bills' => $carried, 'carried_in_credits' => 0, 'payables' => $before1[$c['name']] ?? 0, 'difference' => ($before1[$c['name']] ?? 0) - $carried];
                }
            }
            $carriedInCheck['total_carried_in'] = array_sum(array_column($carriedInCheck['by_vendor'], 'carried_in_bills'));
            $carriedInCheck['total_payables'] = array_sum(array_column($carriedInCheck['by_vendor'], 'payables'));
            $carriedInCheck['agrees'] = array_filter(array_column($carriedInCheck['by_vendor'], 'difference')) === [];
            $check('what is carried in is what payables hold by vendor on the day before the start date', $carriedInCheck['agrees'] && $carriedInCheck['total_payables'] > 0);
        }
        $owedNow = [];
        foreach ($D['bills'] as $k => $q) {
            if (($o = $owedOn($k, $on)) !== 0) {
                $owedNow[$docLabel($k)] = $o;
            }
        }
        $creditNow = array_filter(array_map(static fn (array $r): int => $r['credit'], $vendorsOn($on)));
        $afterEach[] = ['event' => $key, 'on' => $on, 'made' => $D['done'][$key], 'bills_owed' => $owedNow, 'credits_held' => $creditNow, 'payables' => array_sum($payablesBy($on))];
        foreach ($attemptsAfter[$key] ?? [] as $np) {
            $attempt($np);
        }
        foreach ($locksAt[$key] ?? [] as $c) {
            $check('the close '.$c['key'].' is of a month end already past, later than the last, and not a year end', $c['closed_through'] > $lock && $c['closed_through'] < $c['changed_on'] && $addDays($c['closed_through'], 1) === substr($addDays($c['closed_through'], 1), 0, 7).'-01' && ! str_ends_with($c['closed_through'], '-12-31') && $c['changed_on'] >= $on);
            $lock = $c['closed_through'];
            $done[$c['key']] = $previous = $c['changed_on'];
            foreach ($attemptsAfter[$c['key']] ?? [] as $np) {
                $attempt($np);
            }
        }
    }
    $check('every attempt was made', count($notPosted) === count($w['not_posted']));
    foreach ($w['not_posted'] as $np) {
        $check($np['key'].' is tried no earlier than what it follows', $np['attempted_on'] >= $done[$np['after']]);
    }
    foreach ($suggested as $k => $s) {
        $check('check '.$s['used'].' of '.$k.' is the number suggested', $s['suggested'] === $s['used']);
    }
    // A corrected copy names the payment it copies: here the one payment that was voided was made again, so one payment names it.
    foreach ($D['bill_payments'] as $k => $q) {
        $of = $q['copied_from'] === null ? null : $D['bill_payments'][$q['copied_from']];
        $check('payment '.$k.' names no payment it copies, or an earlier one to the same vendor, void by then', $of === null || ($of['id'] < $q['id'] && $of['vendor'] === $q['vendor'] && $voidOf($q['copied_from'], $q['date']) !== null));
        $check('payment '.$k.' is copied once if it is void and never if it stands', count(array_keys(array_column($D['bill_payments'], 'copied_from'), $k, true)) === ($voidOf($k) === null ? 0 : 1));
    }

    // ---------------------------------------------------------------- nothing earlier changed
    $check('the first 197 entries are September\'s, unchanged', array_slice($entries, 0, $oldCount, true) === $entriesOfSeptember);
    $sameAsBank('after November is posted');

    // ---------------------------------------------------------------- what each vendor is owed, day by day (V8)
    $allLines = $linesOf($entries);
    $perDay = $days($w['report_dates']['daily']['from'], $w['report_dates']['daily']['to']);
    $newEntries = array_slice($entries, $oldCount, null, true);
    $moved = array_unique([...array_column($newEntries, 'date'), ...array_column($D['bill_apps'], 'date'), ...array_column($D['bills'], 'date')]);
    $owedByDay = [];
    $tbOn = [];
    foreach ($perDay as $d) {
        $tbOn[$d] = -($sumBy($allLines, '0000-01-01', $d)[$AP] ?? 0);
        $a = $aging($d);
        $check("on $d payables by vendor are what the bills are owed less the credits held", $payablesBy($d) === $balancesOn($d));
        $check("on $d the total of what you owe is payables on the trial balance", $a['total']['total'] === $tbOn[$d] && $a['total']['total'] === array_sum(array_diff_key($a['total'], ['total' => 1])));
        $check("on $d receivables by customer are the documents'", $ledgerBy($AR, $d) === $arFromDocuments($d));
        $check("on $d no bill is owed less than nothing and nothing has less than nothing left", array_filter(array_keys($D['bills']), static fn (string $k): bool => $owedOn($k, $d) < 0) === [] && array_filter(array_keys($D['bill_payments']), static fn (string $k): bool => $leftOn('payment', $k, $d) < 0) === [] && array_filter(array_keys($D['vendor_credits']), static fn (string $k): bool => $leftOn('credit', $k, $d) < 0) === []);
        if (in_array($d, $moved, true)) {
            $owedByDay[$d] = ['bills' => array_column($a['open_bills'], 'owed', 'bill'), 'days_late' => array_filter(array_column($a['open_bills'], 'days_late', 'bill')), 'vendors' => $vendorsOn($d), 'payables' => $tbOn[$d]];
        }
    }
    $whatYouOwe = $home = [];
    foreach ($w['report_dates']['owed_on'] as $d) {
        $whatYouOwe[$d] = $aging($d) + ['payables_on_the_trial_balance' => $tbOn[$d]];
        $late = $soon = [];
        foreach ($whatYouOwe[$d]['open_bills'] as $q) {
            if ($q['days_late'] > 0) {
                $late[] = $q['owed'];
            } elseif ($q['due_date'] <= $addDays($d, 7)) {
                $soon[] = $q['owed'];
            }
            $check("on $d no bill is due exactly seven days later (conventions, home)", $q['due_date'] !== $addDays($d, 7));
        }
        $home[$d] = ['due_in_seven_days' => ['bills' => count($soon), 'owed' => array_sum($soon)], 'late' => ['bills' => count($late), 'owed' => array_sum($late)]];
    }

    // ---------------------------------------------------------------- what vendors were paid, and money out
    $stands = static fn (string $k): bool => $voidOf($k) === null;
    $byVendor = static function (string $from, string $to) use (&$D, $stands, $cname): array {
        $rows = [];
        foreach (['bill_payments' => 'paid', 'credit_refunds' => 'refunded'] as $t => $column) {
            foreach ($D[$t] as $k => $q) {
                if ($stands($k) && $q['date'] >= $from && $q['date'] <= $to) {
                    $rows[$cname($q['vendor'])] ??= ['paid' => 0, 'refunded' => 0, 'net' => 0];
                    $rows[$cname($q['vendor'])][$column] += $q['amount'];
                    $rows[$cname($q['vendor'])]['net'] += $column === 'paid' ? $q['amount'] : -$q['amount'];
                }
            }
        }
        ksort($rows);

        return ['by_vendor' => $rows, 'paid' => array_sum(array_column($rows, 'paid')), 'refunded' => array_sum(array_column($rows, 'refunded')), 'net' => array_sum(array_column($rows, 'net'))];
    };
    $billPayments = [];
    foreach ($w['report_dates']['periods'] as $p) {
        $billPayments[$p['label']] = $byVendor($p['from'], $p['to']);
        // A second way: the money lines of those entries and of their reversals.
        $second = 0;
        foreach ($newEntries as $e) {
            $kind = $e['reverses'] === null ? $e['kind'] : $entries[$e['reverses']]['kind'];
            $second -= in_array($kind, ['bill_payment', 'vendor_credit_refund'], true) && $e['date'] >= $p['from'] && $e['date'] <= $p['to'] ? $e['lines'][0]['amount'] : 0;
        }
        $check('bill payments '.$p['label'].': the documents agree with the money lines of their entries', $second === $billPayments[$p['label']]['net']);
    }
    // Every document that moves money to or from a vendor, void ones left out: expenses' and the bills'.
    $moneyDocs = static function (string $from, string $to) use (&$D, $stands): array {
        $out = [];
        foreach (['expenses', 'bill_payments', 'credit_refunds'] as $t) {
            foreach ($D[$t] as $k => $q) {
                if ($stands($k) && $q['date'] >= $from && $q['date'] <= $to) {
                    $sign = ($q['kind'] ?? '') === 'vendor_refund' || $t === 'credit_refunds' ? -1 : 1;
                    $lines = $t === 'expenses' ? array_map(static fn (array $l): array => [$l['account'], $sign * $l['amount']], $q['lines']) : [[$t === 'bill_payments' ? 'payment of bills' : 'vendor credits refunded', $sign * $q['amount']]];
                    $out[] = ['vendor' => $q['vendor'], 'account' => $q['account'], 'amount' => $sign * $q['amount'], 'lines' => $lines];
                }
            }
        }

        return $out;
    };
    $yearPeriod = $w['report_dates']['paid_to_vendors_year'];
    $rows = [];
    foreach ($moneyDocs($yearPeriod['from'], $yearPeriod['to']) as $q) {
        $name = $cname($q['vendor']) ?? 'No vendor';
        $rows[$name] ??= ['by_bank' => 0, 'by_card' => 0, 'total' => 0];
        $rows[$name][$accounts[$q['account']]['subtype'] === 'credit_card' ? 'by_card' : 'by_bank'] += $q['amount'];
        $rows[$name]['total'] += $q['amount'];
    }
    uksort($rows, static fn (string $a, string $c): int => [$a === 'No vendor', $a] <=> [$c === 'No vendor', $c]);
    $paidToVendors = [$yearPeriod['label'] => ['from' => $yearPeriod['from'], 'as_of' => $yearPeriod['to'], 'rows' => $rows, 'totals' => array_combine(['by_bank', 'by_card', 'total'], array_map(static fn (string $c): int => array_sum(array_column($rows, $c)), ['by_bank', 'by_card', 'total'])), 'journal_entries_counted' => false]];
    $oldPaid = $oldExp['paid_to_vendors']['2027'];
    $rowsThen = [];
    foreach ($moneyDocs($oldPaid['from'], $oldPaid['as_of']) as $q) {
        $rowsThen[$cname($q['vendor']) ?? 'No vendor'] = ($rowsThen[$cname($q['vendor']) ?? 'No vendor'] ?? 0) + $q['amount'];
    }
    ksort($rowsThen);
    $theirs = array_map(static fn (array $r): int => $r['total'], $oldPaid['rows']);
    ksort($theirs);
    $same('expenses', 'what vendors were paid from January to July 2027', $rowsThen, $theirs);
    $moneyOut = [];
    foreach ($w['report_dates']['periods'] as $p) {
        $byAccount = [];
        $total = 0;
        foreach ($moneyDocs($p['from'], $p['to']) as $q) {
            $total += $q['amount'];
            foreach ($q['lines'] as [$account, $a]) {
                $byAccount[$account] = ($byAccount[$account] ?? 0) + $a;
            }
        }
        ksort($byAccount, SORT_STRING);
        $moneyOut[$p['label']] = ['total' => $total, 'by_account' => $byAccount];
        $check('money out '.$p['label'].': the accounts add up to it', array_sum($byAccount) === $total);
        // A second way: what the bank and card accounts lost, but for what customers paid in.
        $second = 0;
        foreach ($newEntries as $e) {
            if ($e['date'] >= $p['from'] && $e['date'] <= $p['to'] && $e['kind'] !== 'customer_payment') {
                $second -= array_sum(array_map(static fn (array $l): int => $isBank($l['account']) ? $l['amount'] : 0, $e['lines']));
            }
        }
        $check('money out '.$p['label'].' is what left the bank and card accounts', $second === $total);
    }

    // ---------------------------------------------------------------- the entries and the reports
    $check('the whole ledger sums to zero', array_sum(array_column($allLines, 'amount')) === 0);
    $gapless = true;
    foreach (array_values(array_filter(array_column($entries, 'number'), static fn (string $q): bool => str_starts_with($q, 'J-'))) as $i => $q) {
        $gapless = $gapless && $q === 'J-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
    }
    $check('entry numbers J-0001 onwards have no gap', $gapless);
    $kindsMax = 0;
    foreach ($newEntries as $e) {
        $kindsMax = max($kindsMax, strlen($e['kind']));
        $check('entry '.$e['number'].' is dated in the two months and on the day it was recorded', $e['date'] === $e['posted_on'] && $e['date'] >= '2027-10-01' && $e['date'] <= '2027-11-30');
        $source = $e['reverses'] === null ? $e : $entries[$e['reverses']];
        if (in_array($source['kind'], $newKinds, true)) {
            $money = in_array($source['kind'], ['bill_payment', 'vendor_credit_refund'], true);
            $check('entry '.$e['number'].': the money or the payables line first, one line on payables, one vendor on every line', ($money ? $isBank($e['lines'][0]['account']) && $e['lines'][1]['account'] === $AP && count($e['lines']) === 2 : $e['lines'][0]['account'] === $AP) && count(array_filter($e['lines'], static fn (array $l): bool => $l['account'] === $AP)) === 1 && count(array_unique(array_column($e['lines'], 'contact'))) === 1 && $e['lines'][0]['contact'] !== null);
        }
    }
    $check('no kind is longer than the 20 characters its column holds', $kindsMax === 20);
    $tb = $bs = $re = $ar = $ap = [];
    foreach ($w['report_dates']['month_ends'] as $d) {
        $tb[$d] = $trialBalance($allLines, $d);
        $bs[$d] = $balanceSheet($allLines, $d);
        $re[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, $AR, 1);
        $ap[$d] = $byContact($allLines, $d, $AP, -1);
        $check("the trial balance on $d balances", $tb[$d]['debit_total'] === $tb[$d]['credit_total']);
        $check("the balance sheet on $d balances", $bs[$d]['total_assets'] === $bs[$d]['total_liabilities_and_equity']);
    }
    $is = [];
    foreach ($w['report_dates']['periods'] as $p) {
        $is[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
        $check('the income statement '.$p['label'].' agrees with the entries', $is[$p['label']]['net_income'] === $netIncome($allLines, $p['from'], $p['to']));
    }
    $check('the two months\' net income is the change in net assets', $is['2027-10-to-11']['net_income'] === $bs['2027-11-30']['total_equity'] - $bs['2027-09-30']['total_equity']);
    // A cost paid by bill is counted once (Done when): what the bills and credits that stand put on the accounts, against the ledger's.
    $costs = [];
    foreach (['bills' => 1, 'vendor_credits' => -1] as $t => $sign) {
        foreach ($D[$t] as $k => $q) {
            foreach ($stands($k) ? $q['lines'] : [] as $l) {
                $costs[$l['account']] = ($costs[$l['account']] ?? 0) + $sign * $l['amount'];
            }
        }
    }
    foreach ($w['events'] as $ev) { // The journal entry of October 1, and the expense of October 29, whose bill is void.
        foreach (in_array($ev['type'], ['journal', 'expense'], true) ? $ev['lines'] : [] as $l) {
            if ($l['account'] !== $AP) {
                $costs[$l['account']] = ($costs[$l['account']] ?? 0) + $l['amount'];
            }
        }
    }
    ksort($costs, SORT_STRING);
    $moves = array_filter($sumBy($allLines, '2027-10-01', '2027-11-30'), static fn (int $a, $code): bool => $a !== 0 && ! $isBank((string) $code) && ! in_array((string) $code, [$AP, $AR], true), ARRAY_FILTER_USE_BOTH);
    ksort($moves, SORT_STRING);
    $check('over the two months each account holds each standing document\'s lines once', $moves === $costs);
    $eq = $equation($allLines, $perDay);
    foreach ($eq as $d => [$a, $l, $q]) {
        $check("assets equal liabilities and equity on $d", $a === $l + $q);
    }
    $balancesByDay = [];
    foreach ($perDay as $d) {
        $s = $sumBy($allLines, '0000-01-01', $d);
        $balancesByDay[$d] = [$s['1010'], $s['1020'], -$s['2010'], $s[$AR] ?? 0, $tbOn[$d]];
    }
    $range = $w['report_dates']['ledger_range'];

    // ---------------------------------------------------------------- the plan's own table, compared
    $agrees = [];
    $compare = static function (string $what, $mine, $plan) use (&$agrees): void {
        $agrees[] = ['what' => $what, 'worked' => $mine, 'plan' => $plan, 'agrees' => $mine === $plan];
    };
    $says = $w['plan_says'];
    foreach (['2027-09-30', '2027-10-31', '2027-11-10', '2027-11-30'] as $d) {
        $upTo = array_filter($entries, static fn (array $e): bool => $e['date'] <= $d);
        $sheet = $balanceSheet($allLines, $d);
        $mine = [
            'checking' => $balancesByDay[$d][0], 'savings' => $balancesByDay[$d][1], 'card_owed' => $balancesByDay[$d][2], 'receivables' => $balancesByDay[$d][3], 'payables' => $balancesByDay[$d][4],
            'payables_by_vendor' => $payablesBy($d), 'days_late' => array_column($aging($d)['open_bills'], 'days_late', 'bill'), 'last_entry' => end($upTo)['number'],
            'net_income' => $netIncome($allLines, substr($d, 0, 7).'-01', $d), 'total_assets' => $sheet['total_assets'], 'total_liabilities' => $sheet['total_liabilities'], 'total_equity' => $sheet['total_equity'],
        ];
        foreach ($says[$d] as $what => $plan) {
            if (is_array($plan)) {
                ksort($plan);
                ksort($mine[$what]);
            }
            $compare(str_replace('_', ' ', $what).", $d", $mine[$what], $plan);
        }
    }
    $both = $billPayments['2027-10-to-11'];
    $compare('bill payments of the two months that stand', $both['paid'], $says['bill_payments']['total']);
    ksort($says['bill_payments']['by_vendor']);
    $compare('the same by vendor', array_map(static fn (array $r): int => $r['paid'], $both['by_vendor']), $says['bill_payments']['by_vendor']);
    $compare('refunded of credits', array_filter(array_map(static fn (array $r): int => $r['refunded'], $both['by_vendor'])), $says['bill_payments']['refunded']);
    $compare('Bill 3 after the credit', $owedOn('bill-3', '2027-10-14'), $says['settled']['bill-3_after_credit-1']);
    $compare('Bill 5 after the part payment', $owedOn('bill-5', '2027-10-25'), $says['settled']['bill-5_after_part_payment']);
    $compare('kept from check 1210', $leftOn('payment', 'pay-keyline-nov', '2027-11-03'), $says['settled']['kept_from_check_1210']);
    $compare('Bill 7 after the credit', $owedOn('bill-7', '2027-11-08'), $says['settled']['bill-7_after_the_credit']);
    $check('every figure of section K agrees with what is worked here', array_filter($agrees, static fn (array $q): bool => ! $q['agrees']) === []);

    // ---------------------------------------------------------------- the figures as they are stored
    $num = static fn (?int $id): ?string => $id === null ? null : $entries[$id]['number'];
    $keyed = static fn (array $list, callable $out): array => array_values(array_map(static fn (string $k, array $r): array => ['id' => $r['id'], 'key' => $k] + $out($r, $k), array_keys($list), $list));
    $new = static fn (string $table): array => array_diff_key($D[$table], array_flip($oldKeys[$table]));
    $voidOut = static function (string $k) use ($voidOf, $num): ?array {
        $q = $voidOf($k);

        return $q === null ? null : ['id' => $q['id'], 'date' => $q['date'], 'entry' => $num($q['entry'])];
    };
    $linesOut = static fn (array $lines): array => array_map(static fn (array $l, int $i): array => ['id' => $l['id'], 'line_no' => $i + 1, 'account' => $l['account'], 'amount' => $l['amount'], 'memo' => $l['memo']], $lines, array_keys($lines));
    $kinds = array_count_values(array_column($newEntries, 'kind'));
    ksort($kinds);
    ksort($D['ids']);
    $owedFrom = static function (string $k) use (&$D, $owedOn): array {
        $on = [$D['bills'][$k]['date']];
        foreach ($D['bill_apps'] as $a) {
            $on[] = $a['bill'] === $k ? $a['date'] : $on[0];
        }
        foreach ($D['voids'] as $q) {
            $on[] = $q['document'] === $k ? $q['date'] : $on[0];
        }
        $on = array_unique($on);
        sort($on);

        return array_combine($on, array_map(static fn (string $d): int => $owedOn($k, $d), $on));
    };

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from bills.json, ../LarkspurBank/bank.json, ../LarkspurExpenses/expenses.json, ../LarkspurInvoicing/invoicing.json and ../LarkspurYear/year.json: Larkspur Piano Service\'s vendor bills, October and November 2027, continuing the four earlier fixtures. Amounts in cents. Not edited by hand.',
        'counts' => [
            'entries_before' => $oldCount, 'entries_posted' => count($newEntries), 'entries' => count($entries), 'first_new_entry' => reset($newEntries)['number'], 'last_new_entry' => end($newEntries)['number'], 'by_kind' => $kinds,
            'events' => count($w['events']), 'bills' => count($D['bills']), 'bill_payments' => count($D['bill_payments']), 'vendor_credits' => count($D['vendor_credits']), 'bill_applications' => count($D['bill_apps']),
            'not_posted' => count($notPosted), 'not_posted_by_outcome' => array_count_values(array_column($notPosted, 'outcome')), 'earlier_figures_compared' => $compared,
        ],
        'last_ids' => $D['ids'],
        'plan_figures' => $agrees,
        'earlier_figures' => ['everything_through' => '2027-09-30', 'unchanged' => array_filter($checks, static fn (array $c): bool => str_contains($c['name'], 'fixture is untouched') && ! $c['ok']) === [], 'compared' => $compared],
        'payables_settings' => ['id' => 1, 'start_date' => $startDate()],
        'vendor_terms_days' => array_combine(array_map($cname, array_keys($terms)), array_values($terms)),
        'carried_in_check' => $carriedInCheck,
        'vendor_bills' => $keyed($D['bills'], static fn (array $q, string $k): array => ['label' => $docLabel($k), 'kind' => $q['kind'], 'vendor' => $cname($q['vendor']), 'number' => $q['number'], 'bill_date' => $q['date'], 'due_date' => $q['due_date'], 'total' => $q['amount'], 'memo' => $q['memo'], 'copied_from' => null, 'entry' => $num($q['entry']), 'request_key' => $q['request_key'], 'recorded_on' => $q['done_on'], 'lines' => $linesOut($q['lines']), 'void' => $voidOut($k), 'owed_from' => $owedFrom($k)]),
        'vendor_credits' => $keyed($D['vendor_credits'], static fn (array $q, string $k): array => ['label' => $docLabel($k), 'kind' => 'vendor_credit', 'vendor' => $cname($q['vendor']), 'number' => $q['number'], 'credit_date' => $q['date'], 'bill' => $q['bill'] === null ? null : $docLabel($q['bill']), 'total' => $q['amount'], 'memo' => $q['memo'], 'entry' => $num($q['entry']), 'request_key' => $q['request_key'], 'recorded_on' => $q['done_on'], 'lines' => $linesOut($q['lines']), 'void' => $voidOut($k), 'left_at_the_end' => $leftOn('credit', $k, $forever)]),
        'bill_payments' => $keyed($D['bill_payments'], static fn (array $q, string $k): array => ['label' => $docLabel($k), 'vendor' => $cname($q['vendor']), 'payment_date' => $q['date'], 'account' => $q['account'], 'amount' => $q['amount'], 'method' => $q['method'], 'reference' => $q['reference'], 'memo' => $q['memo'], 'copied_from' => $q['copied_from'] === null ? null : $docLabel($q['copied_from']), 'entry' => $num($q['entry']), 'request_key' => $q['request_key'], 'recorded_on' => $q['done_on'], 'kept_as_credit' => $leftOn('payment', $k, $q['date']), 'void' => $voidOut($k), 'left_at_the_end' => $leftOn('payment', $k, $forever)]),
        'bill_applications' => array_values(array_map(static fn (array $a): array => ['id' => $a['id'], 'bill' => $docLabel($a['bill']), 'from' => $a['from'], 'from_document' => $docLabel($a['document']), 'amount' => $a['amount'], 'date' => $a['date'], 'reason' => $a['reason'], 'releases' => $a['releases'], 'request_key' => $a['request_key']], $D['bill_apps'])),
        'vendor_credit_refunds' => $keyed($D['credit_refunds'], static fn (array $q, string $k): array => ['label' => $docLabel($k), 'vendor' => $cname($q['vendor']), 'refund_date' => $q['date'], 'account' => $q['account'], 'amount' => $q['amount'], 'method' => $q['method'], 'reference' => $q['reference'], 'memo' => $q['memo'], 'entry' => $num($q['entry']), 'request_key' => $q['request_key'], 'recorded_on' => $q['done_on'], 'void' => $voidOut($k)]),
        'vendor_credit_draws' => array_map(static fn (array $r): array => ['id' => $r['id'], 'refund' => $docLabel($r['refund']), 'from' => $r['from'], 'from_document' => $docLabel($r['document']), 'amount' => $r['amount']], $D['draws']),
        'voids' => $keyed(array_slice($D['voids'], $oldVoids), static fn (array $q): array => ['document_type' => $q['document_type'], 'document' => $docLabel($q['document']), 'date' => $q['date'], 'reason' => $q['reason'], 'reversal_entry' => $num($q['entry']), 'reverses' => $num($entries[$q['entry']]['reverses'])]),
        'expenses' => $keyed($new('expenses'), static fn (array $q): array => ['label' => $q['label'], 'date' => $q['date'], 'vendor' => $cname($q['vendor']), 'account' => $q['account'], 'method' => $q['method'], 'amount' => $q['amount'], 'entry' => $num($q['entry'])]),
        'customer_payments' => $keyed($new('payments'), static fn (array $q): array => ['customer' => $cname($q['contact']), 'date' => $q['date'], 'amount' => $q['amount'], 'method' => $q['method'], 'reference' => $q['reference'], 'account' => $q['account'], 'entry' => $num($q['entry'])]),
        'hollis_after_it_pays' => ['invoices_open' => array_filter(array_combine(['1042', 'INV-1046', 'INV-1056'], array_map(static fn (string $k): int => $openOn($k, '2027-10-08'), ['ci-1042', 'inv-1046', 'inv-1056']))), 'credit' => array_sum(array_map(static fn (string $k): int => $openOn($k, '2027-10-08'), ['ci-1042', 'inv-1046', 'inv-1056'])) - ($arFromDocuments('2027-10-08')['hollis'] ?? 0), 'receivables' => $arFromDocuments('2027-10-08')['hollis'] ?? 0],
        'bank' => [
            'imports' => $keyed($D['imports'], static fn (array $i): array => ['account' => $i['account'], 'format' => $i['format'], 'lines' => count($i['lines']), 'done_on' => $i['done_on']]),
            'bank_lines' => array_values($D['lines']),
            'matches' => $keyed($D['matches'], static fn (array $m): array => ['account' => $m['account'], 'made' => $m['made'], 'bank_lines' => [$m['bank_line']], 'money_lines' => [$num($m['money_line']['entry']).' line '.$m['money_line']['line_no']], 'request_key' => $m['request_key'], 'done_on' => $m['done_on']]),
        ],
        'payment_runs' => $runs,
        'check_numbers' => $suggested,
        'open_bill_notices' => $notices,
        'entries' => array_values(array_map(static fn (array $e): array => $entryOut($e, true) + ['document' => $e['document']], $newEntries)),
        'not_posted' => $notPosted,
        'after_each_event' => $afterEach,
        'owed_by_day' => $owedByDay,
        'what_you_owe' => $whatYouOwe,
        'home' => $home,
        'bill_payments_by_vendor' => $billPayments,
        'paid_to_vendors' => $paidToVendors,
        'money_out' => $moneyOut,
        'balances_by_day' => ['columns' => ['checking', 'savings', 'card_owed', 'receivables', 'payables'], 'days' => $balancesByDay],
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
})($larkspurBillsSupportDir);

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspurBills, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspurBills['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspurBills['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspurBills['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspurBills['checks']['total'].' checks, '.count($larkspurBills['checks']['failed'])." failed.\n";
}

return $larkspurBills;
