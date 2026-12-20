<?php

/*
 * Larkspur Piano Service, May to July 2027: the expenses fixture's expected
 * figures, worked out from expenses.json and the two fixtures it continues
 * (../LarkspurYear/year.json and ../LarkspurInvoicing/invoicing.json; their
 * expected.json files are only compared with, never used to work a figure).
 * BOOKS_0.8_EXPENSES_PLAN.md, section M. The business and every figure are
 * SYNTHETIC.
 *
 * Like the scripts beside it, this one uses none of Books' classes, no
 * framework and no Composer autoload, so it cannot share a mistake with the
 * engine it checks. It does not load the other two scripts: it posts the year
 * and the invoicing period again with its own code. Money is whole cents in
 * PHP integers and invoice quantities whole ten-thousandths; the only divisions
 * are the written roundings (an invoice line, the tax), each done in integers,
 * and no float appears.
 *
 *     php tests/Support/LarkspurExpenses/expectations.php                      writes expected.json
 *     php tests/Support/LarkspurExpenses/expectations.php --check              fails if expected.json is stale or a check fails
 *     php tests/Support/LarkspurExpenses/expectations.php --year=DIR           reads the year's fixture from DIR
 *     php tests/Support/LarkspurExpenses/expectations.php --invoicing=DIR      reads the invoicing fixture from DIR
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules: the ledger's (each entry balances, has two lines or more and none
 * of zero; numbers taken at posting without gaps; nothing dated on or before
 * the lock date; a retired account takes no line from the day it is retired;
 * receivables and payables lines name a contact; retained earnings worked out,
 * never posted), the invoicing fixture's D1 to D7 for the invoices and
 * payments, and the expenses plan's sections B to L and N on Tony's approval
 * of X1 to X24:
 *
 * - E1 An expense, refund or tax payment has an amount above zero and one line
 *   or more (at most 100); no line is zero, a line may be below zero; the
 *   lines add up to the amount exactly; no amount reaches a million million
 *   dollars (section C).
 * - E2 Paid from (or into) is a bank or credit_card account, not retired;
 *   every line's account exists, is not retired and is allowed: not a bank or
 *   card account, not receivables, not sales tax payable (except a tax
 *   payment's tax collected paid over), not a role account; a payables line
 *   needs a vendor; a refund and a tax payment need one (sections B, C).
 * - E3 What each document posts (section I): the money line first, then one
 *   ledger line per form line in the form's order, never netted; the vendor on
 *   every line; its source, kind and date. A transfer: from down, then to up.
 * - E4 A transfer moves money between two different bank or card accounts
 *   (section E).
 * - E5 A tax payment's tax collected paid over is not above the balance of
 *   sales tax payable on its date; the summary lists it under "Paid over" by
 *   its own date, and the account check reads charged by documents, less paid
 *   over, plus other entries, each named (section F).
 * - E6 A refund linked to an expense is not above that expense's amount less
 *   the refunds already linked to it; the expense must be the vendor's and not
 *   void (section G).
 * - E7 A void is the reversal of the document's entry, dated on or after the
 *   document and after the lock date, so a document in closed books is voided
 *   in open books; one void a document; an expense with a refund that is not
 *   void linked to it is not voided; "void and copy" keeps the date when open
 *   and takes the day of the copy when closed (section G).
 * - E8 The same form sent twice gives one document, one void, one receipt
 *   (section D); the same file twice to one document gives one receipt.
 * - E9 A receipt's kind is read from its bytes (PDF, JPEG, PNG, WebP) and
 *   agrees with its name; at most 10 MB and 10 a document; a picture is drawn
 *   again so its location data is gone; nothing posts (section H).
 * - E10 The reading pages (section J): the expenses list and its totals, the
 *   vendor's page, Home's money out, the year's totals paid to each vendor, as
 *   the conventions in expenses.json say where the plan is silent.
 *
 * Every invariant is checked here, not assumed; a failed check is listed in
 * expected.json under "checks".
 */

$larkspurExpensesYearDir = __DIR__.'/../LarkspurYear'; // Where the year's fixture is.
$larkspurExpensesInvoicingDir = __DIR__.'/../LarkspurInvoicing'; // Where the invoicing fixture is.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--year=')) {
            $larkspurExpensesYearDir = substr($arg, 7);
        }
        if (str_starts_with($arg, '--invoicing=')) {
            $larkspurExpensesInvoicingDir = substr($arg, 12);
        }
    }
}

$larkspurExpenses = (static function (string $yearDir, string $invoicingDir): array {
    $read = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $y = $read($yearDir.'/year.json');
    $v = $read($invoicingDir.'/invoicing.json');
    $x = $read(__DIR__.'/expenses.json');
    $oldYear = $read($yearDir.'/expected.json'); // Compared with at the end; never used to work a figure.
    $oldInv = $read($invoicingDir.'/expected.json'); // The same.
    $vc = $v['conventions'];
    $xc = $x['conventions'];

    $checks = [];
    $check = static function (string $name, bool $ok) use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok];
    };

    // ---------------------------------------------------------------- arithmetic and dates
    $roundHalfAway = static function (int $n, int $d): int {
        // n / d to a whole number, half away from zero (d > 0): the whole part, and one more when the rest is half or more.
        $q = intdiv(abs($n), $d);
        if (2 * (abs($n) % $d) >= $d) {
            $q++;
        }

        return $n < 0 ? -$q : $q;
    };
    $tenThousandths = static function (string $q): ?int {
        if (preg_match('/^([0-9]{1,10})\.([0-9]{4})$/', $q, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 10000 + (int) $m[2];
    };
    $utc = new DateTimeZone('UTC');
    $addDays = static fn (string $d, int $n): string => (new DateTimeImmutable($d, $utc))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $days = static function (string $from, string $to) use ($addDays): array {
        $out = [];
        for ($d = $from; $d <= $to; $d = $addDays($d, 1)) {
            $out[] = $d;
        }

        return $out;
    };
    $isMonthEnd = static fn (string $d): bool => (new DateTimeImmutable($d, $utc))->format('Y-m-t') === $d;
    $longDate = static fn (string $d): string => (new DateTimeImmutable($d, $utc))->format('F j, Y');
    $million2 = 100000000000000; // A million million dollars in cents: no amount reaches it.

    // ---------------------------------------------------------------- the chart and the contacts
    $accounts = [];
    $addAccount = static function (array $a, string $from) use (&$accounts, $check): void {
        $check('account '.$a['code'].' ('.$from.') is new to the chart', ! isset($accounts[(string) $a['code']]));
        $accounts[(string) $a['code']] = ['code' => (string) $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'subtype' => $a['subtype'], 'role' => $a['role'] ?? null, 'added_on' => $a['added_on'] ?? null, 'retired_on' => $a['retired_on'] ?? null];
    };
    foreach ($y['accounts'] as $a) {
        $addAccount($a, 'the year');
    }
    foreach ($v['setup']['new_accounts'] as $a) {
        $addAccount($a, 'invoicing');
    }
    foreach ($x['setup']['new_accounts'] as $a) {
        $addAccount($a, 'expenses');
        $check('new account '.$a['code'].' is an expense account added on the setup day', $a['type'] === 'expense' && $a['added_on'] === $x['setup']['date'] && preg_match('/^[0-9]{4}$/', $a['code']) === 1);
    }
    ksort($accounts, SORT_STRING);
    $role = [];
    foreach ($accounts as $code => $a) {
        if ($a['role'] !== null) {
            $check('one account for the role '.$a['role'], ! isset($role[$a['role']]));
            $role[$a['role']] = (string) $code;
        }
    }
    $AR = $role['receivables'];
    $AP = $role['payables'];
    $TAX = $role['sales_tax_payable'];
    $RE = $role['retained_earnings'];
    $typeOf = static fn (string $code): string => $accounts[$code]['type'];
    $isPl = static fn (string $code): bool => in_array($accounts[$code]['type'], ['income', 'expense'], true);
    $isMoneySubtype = static fn (string $code): bool => isset($accounts[$code]) && in_array($accounts[$code]['subtype'], ['bank', 'credit_card'], true);
    $acctLabel = static fn (string $code): string => $code.' '.$accounts[$code]['name'];
    $inChartOn = static fn (string $code, string $on): bool => isset($accounts[$code]) && ($accounts[$code]['added_on'] === null || $accounts[$code]['added_on'] <= $on);
    $retiredOn = static fn (string $code, string $on): bool => isset($accounts[$code]) && $accounts[$code]['retired_on'] !== null && $accounts[$code]['retired_on'] <= $on;

    $contacts = [];
    foreach ($y['contacts'] as $c) {
        $contacts[$c['key']] = $c;
    }
    foreach ($x['setup']['new_vendors'] as $c) {
        $check('new vendor '.$c['key'].' is a new contact, a vendor and not a customer', ! isset($contacts[$c['key']]) && $c['is_vendor'] === true && $c['is_customer'] === false);
        $contacts[$c['key']] = $c;
    }
    $cname = static fn (?string $k): ?string => $k === null ? null : $contacts[$k]['name'];
    $defaultAccount = [];
    foreach ($x['setup']['default_accounts'] as $da) {
        $check('default account of '.$da['vendor'].': a vendor, and an account a line may use', ($contacts[$da['vendor']]['is_vendor'] ?? false) === true && isset($accounts[$da['account']]) && ! $isMoneySubtype($da['account']));
        $defaultAccount[$da['vendor']] = $da['account'];
    }
    $customers = array_column($v['setup']['customers'], null, 'contact');
    $details = array_column($v['setup']['contact_details'], null, 'contact');
    $business = $v['setup']['business'];
    $booksStart = $y['business']['books_start'];
    $fyMonth = $y['business']['fiscal_year_start_month'];
    $fyStart = static function (string $d) use ($fyMonth): string {
        $yr = (int) substr($d, 0, 4) - ((int) substr($d, 5, 2) < $fyMonth ? 1 : 0);

        return sprintf('%04d-%02d-01', $yr, $fyMonth);
    };
    $invoicingStart = $v['setup']['invoicing_start_date'];

    // ---------------------------------------------------------------- the ledger: posting and reversal
    $entries = [];
    $bySource = [];
    $seqNext = [];
    $lock = null;
    $seqDefs = $y['conventions']['sequences'];
    $seqFor = $y['conventions']['sequence_for_kind'] + $vc['sequence_for_kind'] + $xc['sequence_for_kind'];
    $contactRequired = array_map(static fn (string $r): string => $role[$r], $y['conventions']['contact_required_on_role_accounts']);

    // The ledger's own refusals, from the state a posting is made in.
    $ledgerWhy = static function (string $kind, string $date, string $postedOn, ?array $lines, ?array $reversed) use (&$lock, $inChartOn, $retiredOn, $contactRequired, $AR, $invoicingStart, $booksStart): array {
        $why = [];
        if ($kind === 'reversal') {
            if ($reversed['reversed_by'] !== null) {
                $why[] = 'already_reversed';
            }
            if ($date < $reversed['date']) {
                $why[] = 'reversal_before_original';
            }
            if ($reversed['kind'] === 'opening' && $lock !== null && $reversed['date'] <= $lock) {
                $why[] = 'opening_entry_locked';
            }
        } else {
            if (count($lines) < 2) {
                $why[] = 'fewer_than_two_lines';
            }
            $sum = 0;
            foreach ($lines as $l) {
                $sum += $l['amount'];
                if ($l['amount'] === 0) {
                    $why[] = 'zero_amount';
                }
                if (! $inChartOn($l['account'], $postedOn)) {
                    $why[] = 'unknown_account';
                } elseif ($retiredOn($l['account'], $postedOn)) {
                    $why[] = 'retired_account';
                }
                if (in_array($l['account'], $contactRequired, true) && ($l['contact'] ?? null) === null) {
                    $why[] = 'contact_required';
                }
                if ($kind === 'journal' && $l['account'] === $AR && $date >= $invoicingStart) {
                    $why[] = 'journal_to_receivables';
                }
            }
            if ($sum !== 0) {
                $why[] = 'unbalanced';
            }
            if ($kind !== 'opening' && $date < $booksStart) {
                $why[] = 'before_books_start';
            }
        }
        if ($lock !== null && $date <= $lock) {
            $why[] = 'date_in_closed_books';
        }
        $why = array_values(array_unique($why));
        sort($why);

        return $why;
    };
    $post = static function (string $kind, string $date, string $postedOn, array $source, string $memo, ?array $lines, ?int $reverses, string $key, ?string $document) use (&$entries, &$bySource, &$seqNext, $seqDefs, $seqFor, $ledgerWhy, $check): int {
        $reversed = $reverses === null ? null : $entries[$reverses];
        $check('entry '.$key.' breaks no ledger rule', $ledgerWhy($kind, $date, $postedOn, $lines, $reversed) === []);
        if ($kind === 'reversal') {
            $lines = [];
            foreach ($reversed['lines'] as $l) {
                $lines[] = ['account' => $l['account'], 'amount' => -$l['amount'], 'contact' => $l['contact'], 'memo' => $l['memo']];
            }
        }
        $id = count($entries) + 1;
        $seq = $seqFor[$kind];
        $n = $seqNext[$seq] = ($seqNext[$seq] ?? 0) + 1;
        $check('sequence '.$seq.' does not restart each year', $seqDefs[$seq]['yearly_reset'] === false);
        $sk = $source['type'].'|'.$source['id'].'|'.$source['event'];
        $check('entry '.$key.': its source event was not posted before', ! isset($bySource[$sk]));
        $bySource[$sk] = $id;
        $out = [];
        foreach (array_values($lines) as $i => $l) {
            $out[] = ['line_no' => $i + 1, 'account' => (string) $l['account'], 'amount' => $l['amount'], 'contact' => $l['contact'] ?? null, 'memo' => $l['memo'] ?? null];
        }
        $entries[$id] = [
            'id' => $id, 'key' => $key, 'number' => $seqDefs[$seq]['prefix'].str_pad((string) $n, $seqDefs[$seq]['padding'], '0', STR_PAD_LEFT), 'sequence' => $seq,
            'kind' => $kind, 'date' => $date, 'posted_on' => $postedOn, 'source' => $source, 'memo' => $memo,
            'reverses' => $reverses, 'reversed_by' => null, 'lines' => $out, 'document' => $document,
        ];
        if ($reverses !== null) {
            $entries[$reverses]['reversed_by'] = $id;
        }

        return $id;
    };
    $lockLog = [];
    $setLock = static function (array $lc, ?string $afterEvent) use (&$lock, &$lockLog, &$entries): void {
        $lockLog[] = ['key' => $lc['key'], 'after_entry' => $entries[count($entries)]['number']] + ($afterEvent === null ? [] : ['after_event' => $afterEvent]) + [
            'changed_on' => $lc['changed_on'], 'kind' => $lc['kind'], 'closed_through_before' => $lock, 'closed_through' => $lc['closed_through'], 'fiscal_year' => $lc['fiscal_year'] ?? null, 'reason' => $lc['reason'],
        ];
        $lock = $lc['closed_through'];
    };

    // ---------------------------------------------------------------- the year, posted again from year.json
    $yearLocks = [];
    foreach ($y['lock_changes'] as $lc) {
        $yearLocks[$lc['after_entry']][] = $lc;
    }
    $yearIds = [];
    foreach ($y['entries'] as $e) {
        $yearIds[$e['key']] = $post($e['kind'], $e['date'], $e['posted_on'], $e['source'], $e['memo'], $e['lines'] ?? null, isset($e['reverses']) ? $yearIds[$e['reverses']] : null, $e['key'], null);
        foreach ($yearLocks[$e['key']] ?? [] as $lc) {
            $setLock($lc, null);
        }
    }
    $yearCount = count($entries);

    // ---------------------------------------------------------------- the documents: one state for both periods
    $D = [
        'invoices' => [], 'credit_notes' => [], 'payments' => [], 'refunds' => [], 'write_offs' => [], 'voids' => [], 'apps' => [],
        'expenses' => [], 'transfers' => [], 'receipts' => [], 'rates' => [], 'drafts' => [], 'request_keys' => [],
        'ids' => ['invoices' => 0, 'credit_notes' => 0, 'customer_payments' => 0, 'customer_refunds' => 0, 'write_offs' => 0, 'voids' => 0, 'expenses' => 0, 'transfers' => 0, 'receipts' => 0],
        'next_invoice' => $v['setup']['sequences']['invoice']['next_number'], 'next_credit_note' => $v['setup']['sequences']['credit_note']['next_number'],
        'issued' => ['invoice' => [], 'credit_note' => []],
    ];
    $invNumber = static fn (int $n): string => $v['setup']['sequences']['invoice']['prefix'].str_pad((string) $n, $v['setup']['sequences']['invoice']['padding'], '0', STR_PAD_LEFT);
    $cnNumber = static fn (int $n): string => $v['setup']['sequences']['credit_note']['prefix'].str_pad((string) $n, $v['setup']['sequences']['credit_note']['padding'], '0', STR_PAD_LEFT);
    foreach ($v['setup']['tax_rates'] as $r) {
        $D['rates'][] = $r;
    }
    foreach ($v['setup']['carried_in'] as $ci) {
        $D['invoices'][$ci['key']] = ['id' => ++$D['ids']['invoices'], 'key' => $ci['key'], 'kind' => 'carried_in', 'number' => $ci['old_number'], 'contact' => $ci['contact'], 'issue_date' => $ci['issue_date'], 'due_date' => $ci['due_date'], 'total' => $ci['amount'], 'entry' => null];
    }
    $carriedCredits = [];
    foreach ($v['setup']['carried_in_credits'] as $cc) {
        // A carried-in credit is a row of the credit notes table, posting nothing.
        $carriedCredits[$cc['key']] = ['id' => ++$D['ids']['credit_notes'], 'contact' => $cc['contact'], 'date' => $cc['date'], 'amount' => $cc['amount']];
    }
    $kept = static fn (string $contact): array => [
        'bill_to_name' => $contacts[$contact]['name'], 'bill_to_address' => $details[$contact]['address'], 'bill_to_email' => $details[$contact]['email'],
        'seller_name' => $business['name'], 'seller_address' => $business['address'],
    ];

    // Which table a document key is in.
    $tableOf = static function (string $key) use (&$D): ?string {
        foreach (['invoices', 'credit_notes', 'payments', 'refunds', 'write_offs', 'expenses', 'transfers'] as $t) {
            if (isset($D[$t][$key])) {
                return $t;
            }
        }

        return null;
    };
    $voidOf = static function (string $key, ?string $date) use (&$D): ?array {
        foreach ($D['voids'] as $vd) {
            if ($vd['document'] === $key && ($date === null || $vd['date'] <= $date)) {
                return $vd;
            }
        }

        return null;
    };
    // An invoice's open balance on a date (null: as everything stands): its total less its applications, zero once void.
    $openBalance = static function (string $inv, ?string $date) use (&$D, $voidOf): int {
        if ($voidOf($inv, $date) !== null) {
            return 0;
        }
        $t = $D['invoices'][$inv]['total'];
        foreach ($D['apps'] as $a) {
            if ($a['invoice'] === $inv && ($date === null || $a['date'] <= $date)) {
                $t -= $a['amount'];
            }
        }

        return $t;
    };
    // A customer's unapplied credit: payments and credit notes not void, and carried-in credits, less what was applied
    // from them (releases included) and less refunds. Write-offs are not credit.
    $creditOf = static function (string $contact, ?string $date) use (&$D, $voidOf, $carriedCredits): int {
        $on = static fn (string $d): bool => $date === null || $d <= $date;
        $t = 0;
        foreach ($D['payments'] as $k => $p) {
            if ($p['contact'] === $contact && $on($p['date']) && $voidOf($k, $date) === null) {
                $t += $p['amount'];
            }
        }
        foreach ($D['credit_notes'] as $k => $c) {
            if ($c['contact'] === $contact && $on($c['date']) && $voidOf($k, $date) === null) {
                $t += $c['total'];
            }
        }
        foreach ($carriedCredits as $c) {
            if ($c['contact'] === $contact && $on($c['date'])) {
                $t += $c['amount'];
            }
        }
        foreach ($D['apps'] as $a) {
            if ($a['from_type'] !== 'write_off' && $D['invoices'][$a['invoice']]['contact'] === $contact && $on($a['date'])) {
                $t -= $a['amount'];
            }
        }
        foreach ($D['refunds'] as $r) {
            if ($r['contact'] === $contact && $on($r['date'])) {
                $t -= $r['amount'];
            }
        }

        return $t;
    };
    $arFromDocuments = static function (?string $date) use (&$D, $customers, $openBalance, $creditOf): array {
        $out = [];
        foreach ($customers as $k => $c) {
            $t = -$creditOf($k, $date);
            foreach ($D['invoices'] as $ik => $inv) {
                if ($inv['contact'] === $k && ($date === null || $inv['issue_date'] <= $date)) {
                    $t += $openBalance($ik, $date);
                }
            }
            if ($t !== 0) {
                $out[$k] = $t;
            }
        }
        ksort($out);

        return $out;
    };
    $arFromLedger = static function (?string $date) use (&$entries, $AR): array {
        $out = [];
        foreach ($entries as $e) {
            if ($date !== null && $e['date'] > $date) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] === $AR) {
                    $out[$l['contact']] = ($out[$l['contact']] ?? 0) + $l['amount'];
                }
            }
        }
        $out = array_filter($out, static fn (int $a): bool => $a !== 0);
        ksort($out);

        return $out;
    };

    // ---------------------------------------------------------------- invoicing's documents (D1 to D7 of its script, worked again)
    $rateOn = static function (string $date, string $doneOn) use (&$D): ?array {
        $best = null;
        foreach ($D['rates'] as $r) {
            if ($r['starts_on'] <= $date && $r['entered_on'] <= $doneOn && ($best === null || $r['starts_on'] > $best['starts_on'])) {
                $best = $r;
            }
        }

        return $best;
    };
    $invoiceLines = static function (array $lines) use ($tenThousandths, $roundHalfAway, $check): array {
        $out = [];
        foreach ($lines as $i => $l) {
            $q = $tenThousandths($l['quantity']);
            $check('invoice line "'.$l['description'].'" has a quantity above zero with four places', $q !== null && $q > 0);
            $amount = $roundHalfAway($q * $l['unit_price'], 10000);
            $check('invoice line "'.$l['description'].'" is not zero', $amount !== 0);
            $out[] = ['line_no' => $i + 1, 'item' => $l['item'], 'description' => $l['description'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'amount' => $amount, 'account' => $l['account'], 'taxable' => $l['taxable']];
        }

        return $out;
    };
    $taxOn = static function (int $taxable, int $millionths) use ($roundHalfAway, $check): int {
        $tax = $roundHalfAway($taxable * $millionths, 1000000);
        // A second way: within half a cent of the exact product, a tie going up.
        $diff = $tax * 1000000 - $taxable * $millionths;
        $check('tax on '.$taxable.' at '.$millionths.' millionths is within half a cent, a tie up', ($diff > -500000 && $diff < 500000) || $diff === 500000);

        return $tax;
    };
    $sumUp = static function (array $lines, bool $exempt, ?int $millionths, ?int $taxLeft = null, ?int $taxableLeft = null) use ($taxOn): array {
        $sub = $taxableLines = 0;
        $byAccount = [];
        foreach ($lines as $l) {
            $sub += $l['amount'];
            $taxableLines += $l['taxable'] ? $l['amount'] : 0;
            $byAccount[$l['account']] = ($byAccount[$l['account']] ?? 0) + $l['amount'];
        }
        ksort($byAccount, SORT_STRING);
        $taxable = $exempt ? 0 : $taxableLines;
        $tax = ($taxable !== 0 && $millionths !== null) ? $taxOn($taxable, $millionths) : 0;
        if ($taxLeft !== null && $taxable !== 0) {
            $tax = $taxable === $taxableLeft ? $taxLeft : min($tax, $taxLeft);
        }

        return ['subtotal' => $sub, 'taxable' => $taxable, 'exempt' => $exempt ? $taxableLines : 0, 'non_taxable' => $sub - $taxableLines, 'tax' => $tax, 'total' => $sub + $tax, 'by_account' => $byAccount];
    };
    // A memo from its pattern; $vars is keyed by the placeholders themselves ('{number}' => 'INV-1055').
    $vmemo = static fn (string $kind, array $vars): string => strtr($vc['memos'][$kind], $vars);
    $xmemo = static fn (string $kind, array $vars): string => strtr($xc['memos'][$kind], $vars);
    $vref = static fn (array $p): string => ', '.$vc['method_labels'][$p['method']].($p['reference'] === null ? '' : ' '.$p['reference']);
    $xref = static fn (?string $method, ?string $reference): string => $method === null ? ($reference === null ? '' : ', '.$reference) : ', '.$xc['method_labels'][$method].($reference === null ? '' : ' '.$reference);
    $addApp = static function (string $inv, string $fromType, string $from, int $amount, string $date, ?int $releases = null) use (&$D): void {
        $D['apps'][] = ['id' => count($D['apps']) + 1, 'invoice' => $inv, 'from_type' => $fromType, 'from' => $from, 'amount' => $amount, 'date' => $date, 'releases' => $releases];
    };

    $doInvoice = static function (array $ev) use (&$D, $post, $invoiceLines, $sumUp, $rateOn, $customers, $v, $invNumber, $vmemo, $cname, $addDays, $AR, $TAX, $kept, $check): void {
        $lines = $invoiceLines($ev['lines']);
        $exempt = $customers[$ev['contact']]['tax_exempt'];
        $rate = $rateOn($ev['date'], $ev['done_on']);
        $t = $sumUp($lines, $exempt, $rate['rate_millionths'] ?? null);
        $check('invoice '.$ev['key'].': total above zero, for a customer, draft not issued before', $t['total'] > 0 && isset($customers[$ev['contact']]) && ! isset($D['drafts'][$ev['draft']]));
        $id = ++$D['ids']['invoices'];
        $n = $D['next_invoice']++;
        $D['issued']['invoice'][] = $n;
        $number = $invNumber($n);
        $el = [['account' => $AR, 'amount' => $t['total'], 'contact' => $ev['contact']]];
        foreach ($t['by_account'] as $code => $amt) {
            if ($amt !== 0) {
                $el[] = ['account' => (string) $code, 'amount' => -$amt];
            }
        }
        if ($t['tax'] !== 0) {
            $el[] = ['account' => $TAX, 'amount' => -$t['tax']];
        }
        $entry = $post('invoice', $ev['date'], $ev['done_on'], ['type' => 'invoice', 'id' => $id, 'event' => 'issued'], $vmemo('invoice', ['{number}' => $number, '{customer}' => $cname($ev['contact'])]), $el, null, $ev['key'], $number);
        $terms = $customers[$ev['contact']]['terms_days'] ?? $v['setup']['default_terms_days'];
        $D['invoices'][$ev['key']] = [
            'id' => $id, 'key' => $ev['key'], 'kind' => 'invoice', 'number' => $number, 'contact' => $ev['contact'], 'issue_date' => $ev['date'],
            'due_date' => $addDays($ev['date'], $terms), 'terms_days' => $terms, 'draft' => $ev['draft'], 'copied_from' => $ev['copied_from'] ?? null,
            'tax_rate_name' => $rate['name'] ?? null, 'tax_rate_millionths' => $rate['rate_millionths'] ?? null, 'tax_exempt' => $exempt,
            'tax_exempt_note' => $exempt ? $customers[$ev['contact']]['tax_exempt_note'] : null, 'lines' => $lines, 'entry' => $entry,
        ] + $kept($ev['contact']) + $t;
        $D['drafts'][$ev['draft']] = $ev['key'];
    };
    $doPayment = static function (array $ev) use (&$D, $post, $vmemo, $vref, $cname, $AR, $addApp, $openBalance, $check, $accounts): void {
        $sum = 0;
        foreach ($ev['applications'] as $a) {
            $check('payment '.$ev['key'].': each application within the invoice\'s open balance, the customer\'s', $a['amount'] > 0 && $a['amount'] <= $openBalance($a['invoice'], null) && $D['invoices'][$a['invoice']]['contact'] === $ev['contact']);
            $sum += $a['amount'];
        }
        $check('payment '.$ev['key'].': into a bank account, applications within it, any rest kept as credit only when ticked', $accounts[$ev['account']]['subtype'] === 'bank' && $sum <= $ev['amount'] && ($sum === $ev['amount'] || $ev['keep_credit']));
        $id = ++$D['ids']['customer_payments'];
        $entry = $post('customer_payment', $ev['date'], $ev['done_on'], ['type' => 'customer_payment', 'id' => $id, 'event' => 'received'], $vmemo('customer_payment', ['{customer}' => $cname($ev['contact']), '{ref}' => $vref($ev)]), [
            ['account' => $ev['account'], 'amount' => $ev['amount']],
            ['account' => $AR, 'amount' => -$ev['amount'], 'contact' => $ev['contact']],
        ], null, $ev['key'], null);
        $D['payments'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'contact' => $ev['contact'], 'date' => $ev['date'], 'amount' => $ev['amount'], 'method' => $ev['method'], 'reference' => $ev['reference'], 'account' => $ev['account'], 'keep_credit' => $ev['keep_credit'], 'entry' => $entry];
        $D['request_keys'][$ev['key']] = ['payments', $ev['key']];
        foreach ($ev['applications'] as $a) {
            $addApp($a['invoice'], 'payment', $ev['key'], $a['amount'], $ev['date']);
        }
    };
    $doCustomerRefund = static function (array $ev) use (&$D, $post, $vmemo, $vref, $cname, $AR, $creditOf, $check): void {
        $check('refund '.$ev['key'].' is within the customer\'s credit', $ev['amount'] > 0 && $ev['amount'] <= $creditOf($ev['contact'], null));
        $id = ++$D['ids']['customer_refunds'];
        $entry = $post('customer_refund', $ev['date'], $ev['done_on'], ['type' => 'customer_refund', 'id' => $id, 'event' => 'paid'], $vmemo('customer_refund', ['{customer}' => $cname($ev['contact']), '{ref}' => $vref($ev)]), [
            ['account' => $AR, 'amount' => $ev['amount'], 'contact' => $ev['contact']],
            ['account' => $ev['account'], 'amount' => -$ev['amount']],
        ], null, $ev['key'], null);
        $D['refunds'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'contact' => $ev['contact'], 'date' => $ev['date'], 'amount' => $ev['amount'], 'account' => $ev['account'], 'entry' => $entry];
    };
    $doCreditNote = static function (array $ev) use (&$D, $post, $invoiceLines, $sumUp, $cnNumber, $vmemo, $cname, $AR, $TAX, $openBalance, $addApp, $voidOf, $check): void {
        $inv = $D['invoices'][$ev['invoice']];
        $earlierTax = $earlierTaxable = $earlierTotal = 0;
        foreach ($D['credit_notes'] as $k => $c) {
            if ($c['invoice'] === $ev['invoice'] && $voidOf($k, null) === null) {
                $earlierTax += $c['tax'];
                $earlierTaxable += $c['taxable'];
                $earlierTotal += $c['total'];
            }
        }
        $lines = $invoiceLines($ev['lines']);
        $t = $sumUp($lines, $inv['tax_exempt'], $inv['tax_rate_millionths'], $inv['tax'] - $earlierTax, $inv['taxable'] - $earlierTaxable);
        $check('credit note '.$ev['key'].' is not more than its invoice', $t['total'] > 0 && $inv['total'] >= $t['total'] + $earlierTotal);
        $id = ++$D['ids']['credit_notes'];
        $n = $D['next_credit_note']++;
        $D['issued']['credit_note'][] = $n;
        $number = $cnNumber($n);
        $el = [];
        foreach ($t['by_account'] as $code => $amt) {
            if ($amt !== 0) {
                $el[] = ['account' => (string) $code, 'amount' => $amt];
            }
        }
        if ($t['tax'] !== 0) {
            $el[] = ['account' => $TAX, 'amount' => $t['tax']];
        }
        $el[] = ['account' => $AR, 'amount' => -$t['total'], 'contact' => $inv['contact']];
        $entry = $post('credit_note', $ev['date'], $ev['done_on'], ['type' => 'credit_note', 'id' => $id, 'event' => 'issued'], $vmemo('credit_note', ['{number}' => $number, '{invoice}' => $inv['number'], '{customer}' => $cname($inv['contact'])]), $el, null, $ev['key'], $number);
        $toInvoice = min($t['total'], $openBalance($ev['invoice'], null));
        $D['credit_notes'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'number' => $number, 'contact' => $inv['contact'], 'invoice' => $ev['invoice'], 'date' => $ev['date'], 'entry' => $entry, 'tax_rate_millionths' => $inv['tax_rate_millionths']] + $t;
        if ($toInvoice > 0) {
            $addApp($ev['invoice'], 'credit_note', $ev['key'], $toInvoice, $ev['date']);
        }
    };
    $doWriteOff = static function (array $ev) use (&$D, $post, $vmemo, $cname, $AR, $openBalance, $addApp): void {
        $inv = $D['invoices'][$ev['invoice']];
        $amount = $openBalance($ev['invoice'], null);
        $id = ++$D['ids']['write_offs'];
        $entry = $post('write_off', $ev['date'], $ev['done_on'], ['type' => 'write_off', 'id' => $id, 'event' => 'written_off'], $vmemo('write_off', ['{invoice}' => $inv['number'], '{customer}' => $cname($inv['contact'])]), [
            ['account' => $ev['account'], 'amount' => $amount],
            ['account' => $AR, 'amount' => -$amount, 'contact' => $inv['contact']],
        ], null, $ev['key'], null);
        $D['write_offs'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'invoice' => $ev['invoice'], 'contact' => $inv['contact'], 'date' => $ev['date'], 'amount' => $amount, 'account' => $ev['account'], 'entry' => $entry];
        $addApp($ev['invoice'], 'write_off', $ev['key'], $amount, $ev['date']);
    };
    $applyCredit = static function (array $ev) use (&$D, $addApp, $creditOf, $openBalance, $check): void {
        $sum = 0;
        foreach ($ev['applications'] as $a) {
            $check('credit applied by '.$ev['key'].' is within the invoice\'s open balance', $a['amount'] > 0 && $a['amount'] <= $openBalance($a['invoice'], null));
            $sum += $a['amount'];
        }
        $check('credit applied by '.$ev['key'].' is within the customer\'s credit', $sum <= $creditOf($ev['contact'], null));
        foreach ($ev['applications'] as $a) {
            $addApp($a['invoice'], 'credit', $ev['key'], $a['amount'], $ev['date']);
        }
    };

    // ---------------------------------------------------------------- the expenses plan's documents (E1 to E9)
    // Why an account may not take a document line: its own reason, or null.
    $lineAccountReason = static function (string $code) use ($accounts): ?string {
        $a = $accounts[$code];
        if (in_array($a['subtype'], ['bank', 'credit_card'], true)) {
            return 'transfer';
        }

        return match ($a['role']) {
            'receivables' => 'receivables',
            'sales_tax_payable' => 'tax_form',
            'undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity' => 'role_account',
            default => null,
        };
    };
    $moneyAccountOk = static fn (string $code, string $on): bool => $isMoneySubtype($code) && $inChartOn($code, $on) && ! $retiredOn($code, $on);
    $taxOwedOn = static function (string $date) use (&$entries, $TAX): int {
        $t = 0;
        foreach ($entries as $e) {
            if ($e['date'] <= $date) {
                foreach ($e['lines'] as $l) {
                    if ($l['account'] === $TAX) {
                        $t -= $l['amount'];
                    }
                }
            }
        }

        return $t;
    };
    $refundedFrom = static function (string $expenseKey) use (&$D, $voidOf): int {
        $t = 0;
        foreach ($D['expenses'] as $k => $e) {
            if ($e['kind'] === 'vendor_refund' && $e['refunds'] === $expenseKey && $voidOf($k, null) === null) {
                $t += $e['amount'];
            }
        }

        return $t;
    };
    $whyDate = static function (string $date) use (&$lock, $booksStart): array {
        $why = [];
        if ($lock !== null && $date <= $lock) {
            $why[] = 'date_in_closed_books';
        }
        if ($date < $booksStart) {
            $why[] = 'before_books_start';
        }

        return $why;
    };
    // A document's form lines, the tax collected paid over first for a tax payment.
    $formLines = static function (string $kind, array $d) use ($TAX): array {
        $lines = [];
        if ($kind === 'sales_tax_payment' && $d['tax_paid_over'] !== 0) {
            $lines[] = ['account' => $TAX, 'amount' => $d['tax_paid_over'], 'memo' => null, 'paid_over' => true];
        }
        foreach ($d['lines'] as $l) {
            $lines[] = $l + ['paid_over' => false];
        }

        return $lines;
    };
    // E1, E2, E5, E6: the rules a document breaks, with each refused account's own reason.
    $whyDocument = static function (string $kind, array $d, string $doneOn) use (&$D, $whyDate, $formLines, $moneyAccountOk, $inChartOn, $retiredOn, $lineAccountReason, $contacts, $AP, $taxOwedOn, $refundedFrom, $voidOf, $million2): array {
        $why = $whyDate($d['date']);
        $accountReasons = [];
        $vendor = $d['vendor'];
        if ($d['amount'] <= 0) {
            $why[] = 'amount_not_above_zero';
        }
        if (abs($d['amount']) >= $million2) {
            $why[] = 'amount_too_large';
        }
        $money = $kind === 'vendor_refund' ? $d['paid_into'] : $d['paid_from'];
        if (! $moneyAccountOk($money, $doneOn)) {
            $why[] = 'account_not_money';
        }
        if ($kind !== 'expense' && $vendor === null) {
            $why[] = 'vendor_required';
        }
        $lines = $formLines($kind, $d);
        if ($lines === []) {
            $why[] = 'no_lines';
        }
        if (count($lines) > 100) {
            $why[] = 'too_many_lines';
        }
        $sum = 0;
        foreach ($lines as $l) {
            $sum += $l['amount'];
            if ($l['amount'] === 0) {
                $why[] = 'zero_line';
            }
            if (abs($l['amount']) >= $million2) {
                $why[] = 'amount_too_large';
            }
            if (! $inChartOn($l['account'], $doneOn)) {
                $why[] = 'unknown_account';

                continue;
            }
            if ($retiredOn($l['account'], $doneOn)) {
                $why[] = 'retired_account';
            }
            $r = $l['paid_over'] ? null : $lineAccountReason($l['account']);
            if ($r !== null) {
                $why[] = 'account_not_allowed_on_expense';
                $accountReasons[] = $r;
            }
            if ($l['account'] === $AP && $vendor === null) {
                $why[] = 'payables_needs_vendor';
            }
        }
        if ($sum !== $d['amount']) {
            $why[] = 'lines_not_equal_amount';
        }
        if ($vendor !== null && ! isset($contacts[$vendor])) {
            $why[] = 'vendor_required';
        }
        if ($kind === 'sales_tax_payment') {
            if ($d['tax_from'] > $d['tax_to']) {
                $why[] = 'tax_period_invalid';
            }
            if ($d['tax_paid_over'] < 0) {
                $why[] = 'amount_not_above_zero';
            }
            // Read with the ledger held: the balance on the payment's date of everything posted so far.
            if ($d['tax_paid_over'] > $taxOwedOn($d['date'])) {
                $why[] = 'tax_payment_over_payable';
            }
        }
        if ($kind === 'vendor_refund' && ($d['refunds'] ?? null) !== null) {
            $linked = $D['expenses'][$d['refunds']] ?? null;
            if ($linked === null || $linked['kind'] !== 'expense' || $linked['contact'] !== $vendor || $voidOf($d['refunds'], null) !== null || $linked['date'] > $d['date']) {
                $why[] = 'refund_link_not_allowed';
            } elseif ($d['amount'] > $linked['amount'] - $refundedFrom($d['refunds'])) {
                $why[] = 'refund_over_expense';
            }
        }
        $why = array_values(array_unique($why));
        sort($why);
        $accountReasons = array_values(array_unique($accountReasons));
        sort($accountReasons);

        return [$why, $accountReasons];
    };
    $whyTransfer = static function (array $t, string $doneOn) use ($whyDate, $moneyAccountOk, $million2): array {
        $why = $whyDate($t['date']);
        if ($t['amount'] <= 0) {
            $why[] = 'amount_not_above_zero';
        }
        if ($t['amount'] >= $million2) {
            $why[] = 'amount_too_large';
        }
        if (! $moneyAccountOk($t['from'], $doneOn) || ! $moneyAccountOk($t['to'], $doneOn)) {
            $why[] = 'account_not_money';
        }
        if ($t['from'] === $t['to']) {
            $why[] = 'transfer_same_account';
        }
        $why = array_values(array_unique($why));
        sort($why);

        return $why;
    };
    $docDate = static function (string $key) use (&$D, $tableOf): string {
        $t = $tableOf($key);

        return $t === 'invoices' ? $D['invoices'][$key]['issue_date'] : $D[$t][$key]['date'];
    };
    // E7: the rules a void breaks, or the void it returns (the same date and reason asked again).
    $whyVoid = static function (string $key, string $date, string $reason) use (&$D, $whyDate, $voidOf, $docDate, $tableOf): array {
        $first = $voidOf($key, null);
        if ($first !== null && $first['date'] === $date && $first['reason'] === $reason) {
            return [[], $first];
        }
        $why = $whyDate($date);
        if ($date < $docDate($key)) {
            $why[] = 'void_before_document_date';
        }
        if ($first !== null) {
            $why[] = 'already_void';
        }
        if ($tableOf($key) === 'expenses') {
            foreach ($D['expenses'] as $k => $e) {
                if ($e['kind'] === 'vendor_refund' && $e['refunds'] === $key && $voidOf($k, null) === null) {
                    $why[] = 'refund_names_expense';
                }
            }
        }
        $why = array_values(array_unique($why));
        sort($why);

        return [$why, null];
    };
    $files = array_column($x['files'], null, 'key');
    $kindOfName = static function (string $name): ?string {
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        return ['pdf' => 'pdf', 'jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'webp' => 'webp'][$ext] ?? null;
    };
    $receiptMax = 10 * 1024 * 1024;
    // E9: the rules a receipt breaks, or the receipt it returns (the same file on the same document).
    $whyReceipt = static function (string $docKey, string $fileKey) use (&$D, $files, $kindOfName, $receiptMax): array {
        $f = $files[$fileKey];
        $on = 0;
        foreach ($D['receipts'] as $r) {
            if ($r['document'] === $docKey) {
                if ($r['file'] === $fileKey) {
                    return [[], $r];
                }
                $on++;
            }
        }
        $why = [];
        if (! in_array($f['kind_in_bytes'], ['pdf', 'jpeg', 'png', 'webp'], true) || $kindOfName($f['name']) !== $f['kind_in_bytes']) {
            $why[] = 'receipt_kind';
        }
        if ($f['size_bytes'] > $receiptMax) {
            $why[] = 'receipt_too_large';
        }
        if ($on >= 10) {
            $why[] = 'receipt_limit';
        }
        sort($why);

        return [$why, null];
    };
    $docLabel = static function (string $key) use (&$D, $tableOf, $vmemo, $cname): string {
        $t = $tableOf($key);
        $d = $D[$t][$key];

        return match ($t) {
            'invoices', 'credit_notes' => $d['number'],
            'payments' => $vmemo('payment_label', ['{id}' => (string) $d['id'], '{customer}' => $cname($d['contact'])]),
            'expenses' => ['expense' => 'Expense ', 'vendor_refund' => 'Refund ', 'sales_tax_payment' => 'Tax payment '][$d['kind']].$d['id'],
            'transfers' => 'Transfer '.$d['id'],
            default => $t.' '.$d['id'],
        };
    };
    $attachReceipt = static function (string $docKey, string $fileKey, string $requestKey, string $on) use (&$D, $files, $tableOf, $whyReceipt, $check): void {
        [$why, $existing] = $whyReceipt($docKey, $fileKey);
        $check('receipt '.$requestKey.' breaks no receipt rule and is new', $why === [] && $existing === null && ! isset($D['request_keys'][$requestKey]));
        $f = $files[$fileKey];
        $picture = $f['kind_in_bytes'] !== 'pdf';
        $D['receipts'][$requestKey] = [
            'id' => ++$D['ids']['receipts'], 'key' => $requestKey, 'document_type' => $tableOf($docKey) === 'transfers' ? 'transfer' : 'expense',
            'document' => $docKey, 'document_id' => $D[$tableOf($docKey)][$docKey]['id'], 'file' => $fileKey, 'name' => $f['name'],
            'media_type' => ['pdf' => 'application/pdf', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$f['kind_in_bytes']],
            'size_offered' => $f['size_bytes'], 'size_stored' => $picture ? null : $f['size_bytes'], 'drawn_again' => $picture, 'location_data_stored' => false, 'attached_on' => $on,
        ];
        $D['request_keys'][$requestKey] = ['receipts', $requestKey];
    };
    // E3: one document recorded, its entry posted.
    $recordDocument = static function (string $kind, array $ev) use (&$D, $post, $formLines, $xmemo, $xref, $cname, $longDate, $attachReceipt): void {
        $id = ++$D['ids']['expenses'];
        $vendor = $ev['vendor'];
        $money = $kind === 'vendor_refund' ? $ev['paid_into'] : $ev['paid_from'];
        $lines = [];
        foreach ($formLines($kind, $ev) as $i => $l) {
            $lines[] = ['line_no' => $i + 1, 'account' => $l['account'], 'amount' => $l['amount'], 'memo' => $l['memo']];
        }
        $sign = $kind === 'vendor_refund' ? -1 : 1;
        $el = [['account' => $money, 'amount' => -$sign * $ev['amount'], 'contact' => $vendor, 'memo' => null]];
        foreach ($lines as $l) {
            $el[] = ['account' => $l['account'], 'amount' => $sign * $l['amount'], 'contact' => $vendor, 'memo' => $l['memo']];
        }
        $ref = $xref($ev['method'], $ev['reference']);
        $memo = match ($kind) {
            'expense' => $xmemo('expense', ['{id}' => (string) $id, '{vendor}' => $vendor === null ? '' : ', '.$cname($vendor), '{ref}' => $ref]),
            'vendor_refund' => $xmemo('vendor_refund', ['{id}' => (string) $id, '{vendor_name}' => $cname($vendor), '{ref}' => $ref]),
            'sales_tax_payment' => $xmemo('sales_tax_payment', ['{id}' => (string) $id, '{vendor_name}' => $cname($vendor), '{from}' => $longDate($ev['tax_from']), '{to}' => $longDate($ev['tax_to']), '{ref}' => $ref]),
        };
        $event = ['expense' => 'paid', 'vendor_refund' => 'refunded', 'sales_tax_payment' => 'paid'][$kind];
        $entry = $post($kind, $ev['date'], $ev['done_on'], ['type' => $kind, 'id' => $id, 'event' => $event], $memo, $el, null, $ev['key'], null);
        $D['expenses'][$ev['key']] = [
            'id' => $id, 'key' => $ev['key'], 'kind' => $kind, 'contact' => $vendor, 'date' => $ev['date'], 'recorded_on' => $ev['done_on'], 'account' => $money,
            'amount' => $ev['amount'], 'method' => $ev['method'], 'reference' => $ev['reference'], 'memo' => $ev['memo'], 'lines' => $lines,
            'refunds' => $ev['refunds'] ?? null, 'tax_from' => $ev['tax_from'] ?? null, 'tax_to' => $ev['tax_to'] ?? null, 'tax_paid_over' => $ev['tax_paid_over'] ?? null,
            'copied_from' => $ev['copied_from'] ?? null, 'entry' => $entry, 'request_key' => $ev['key'],
        ];
        $D['request_keys'][$ev['key']] = ['expenses', $ev['key']];
        foreach ($ev['receipts'] ?? [] as $i => $fileKey) {
            $attachReceipt($ev['key'], $fileKey, $ev['key'].'/receipt-'.($i + 1), $ev['done_on']);
        }
    };
    $recordTransfer = static function (array $ev) use (&$D, $post, $xmemo, $xref, $acctLabel): void {
        $id = ++$D['ids']['transfers'];
        $entry = $post('transfer', $ev['date'], $ev['done_on'], ['type' => 'transfer', 'id' => $id, 'event' => 'made'], $xmemo('transfer', ['{id}' => (string) $id, '{from}' => $acctLabel($ev['from']), '{to}' => $acctLabel($ev['to']), '{ref}' => $xref(null, $ev['reference'])]), [
            ['account' => $ev['from'], 'amount' => -$ev['amount'], 'contact' => null, 'memo' => null],
            ['account' => $ev['to'], 'amount' => $ev['amount'], 'contact' => null, 'memo' => null],
        ], null, $ev['key'], null);
        $D['transfers'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'date' => $ev['date'], 'recorded_on' => $ev['done_on'], 'from' => $ev['from'], 'to' => $ev['to'], 'amount' => $ev['amount'], 'reference' => $ev['reference'], 'memo' => $ev['memo'], 'entry' => $entry, 'request_key' => $ev['key']];
        $D['request_keys'][$ev['key']] = ['transfers', $ev['key']];
    };
    $doVoid = static function (array $ev) use (&$D, $post, $tableOf, $docLabel, $vmemo, $xmemo, $addApp): void {
        $t = $tableOf($ev['document']);
        $doc = $D[$t][$ev['document']];
        $label = $docLabel($ev['document']);
        $memo = in_array($t, ['expenses', 'transfers'], true) ? $xmemo('void', ['{document}' => $label, '{reason}' => $ev['reason']]) : $vmemo('void', ['{document}' => $label, '{reason}' => $ev['reason']]);
        $entry = $post('reversal', $ev['date'], $ev['done_on'], ['type' => 'ledger_entry', 'id' => $doc['entry'], 'event' => 'reversed'], $memo, null, $doc['entry'], $ev['key'], null);
        $type = ['invoices' => 'invoice', 'payments' => 'customer_payment', 'expenses' => 'expense', 'transfers' => 'transfer'][$t];
        $D['voids'][$ev['key']] = ['id' => ++$D['ids']['voids'], 'key' => $ev['key'], 'document_type' => $type, 'document' => $ev['document'], 'date' => $ev['date'], 'reason' => $ev['reason'], 'reversal_entry' => $entry, 'request_key' => $ev['key']];
        $D['request_keys'][$ev['key']] = ['voids', $ev['key']];
        // Release what the document applied, or what was applied to it, on the void's date (invoicing's D4).
        if ($t === 'invoices' || $t === 'payments') {
            $released = array_filter(array_column($D['apps'], 'releases'));
            foreach ($D['apps'] as $a) {
                $hit = ($t === 'invoices' && $a['invoice'] === $ev['document']) || ($t === 'payments' && $a['from_type'] === 'payment' && $a['from'] === $ev['document']);
                if ($hit && $a['releases'] === null && ! in_array($a['id'], $released, true)) {
                    $addApp($a['invoice'], $a['from_type'], $a['from'], -$a['amount'], $ev['date'], $a['id']);
                }
            }
        }
    };

    // ---------------------------------------------------------------- invoicing's period, posted again from invoicing.json
    $check('the year\'s fixture has the entries invoicing.json says it continues', $yearCount === $v['continues']['entries_before'] && $entries[$yearCount]['number'] === $v['continues']['last_entry_number'] && $lock === $v['continues']['closed_through']);
    $invLocks = [];
    foreach ($v['lock_changes'] as $lc) {
        $invLocks[$lc['after_event']][] = $lc;
    }
    // The same dispatcher serves both periods.
    $runEvent = static function (array $ev) use (&$D, $doInvoice, $doPayment, $doCustomerRefund, $doCreditNote, $doWriteOff, $applyCredit, $doVoid, $post, $recordDocument, $recordTransfer, $attachReceipt, $whyDocument, $whyTransfer, $whyVoid, $ledgerWhy, $check, &$lock, $voidOf): void {
        switch ($ev['type']) {
            case 'invoice':
                $doInvoice($ev);
                break;
            case 'payment':
                $doPayment($ev);
                break;
            case 'refund':
                $doCustomerRefund($ev);
                break;
            case 'credit_note':
                $doCreditNote($ev);
                break;
            case 'write_off':
                $doWriteOff($ev);
                break;
            case 'apply_credit':
                $applyCredit($ev);
                break;
            case 'tax_rate':
                $D['rates'][] = $ev['rate'] + ['entered_on' => $ev['date']];
                break;
            case 'journal':
                $check('journal '.$ev['key'].' breaks no ledger rule', $ledgerWhy('journal', $ev['date'], $ev['done_on'], $ev['lines'], null) === []);
                $post('journal', $ev['date'], $ev['done_on'], ['type' => 'journal_draft', 'id' => $ev['draft'], 'event' => 'posted'], $ev['memo'], $ev['lines'], null, $ev['key'], null);
                break;
            case 'void':
                [$why, $returns] = $whyVoid($ev['document'], $ev['date'], $ev['reason']);
                $check('void '.$ev['key'].' breaks no rule and is new', $why === [] && $returns === null);
                $doVoid($ev);
                break;
            case 'expense':
            case 'vendor_refund':
            case 'sales_tax_payment':
                [$why] = $whyDocument($ev['type'], $ev, $ev['done_on']);
                $check('document '.$ev['key'].' breaks no rule', $why === []);
                if (isset($ev['copied_from'])) {
                    // E7: a copy follows the void of the document it copies, the same day; it keeps the date when open, else takes the day.
                    $orig = $D['expenses'][$ev['copied_from']];
                    $vd = $voidOf($ev['copied_from'], null);
                    $keep = $lock === null || $orig['date'] > $lock;
                    $check('copy '.$ev['key'].' follows the void of '.$ev['copied_from'].' done the same day, dated as void and copy says', $vd !== null && $vd['date'] === $ev['done_on'] && $ev['date'] === ($keep ? $orig['date'] : $ev['done_on']));
                }
                $recordDocument($ev['type'], $ev);
                break;
            case 'transfer':
                $check('transfer '.$ev['key'].' breaks no rule', $whyTransfer($ev, $ev['done_on']) === []);
                $recordTransfer($ev);
                break;
            case 'receipt':
                $attachReceipt($ev['document'], $ev['file'], $ev['key'], $ev['done_on']);
                break;
            default:
                throw new RuntimeException('Unknown event type '.$ev['type']);
        }
    };
    $lastDone = $v['setup']['date'];
    foreach ($v['events'] as $ev) {
        $check('invoicing event '.$ev['key'].' is done on or after the one before', $ev['done_on'] >= $lastDone);
        $lastDone = $ev['done_on'];
        $runEvent($ev);
        $check('after '.$ev['key'].': receivables by customer from the ledger equal open invoices less credit', $arFromLedger(null) === $arFromDocuments(null));
        foreach ($invLocks[$ev['key']] ?? [] as $lc) {
            $setLock($lc, $ev['key']);
        }
    }
    $invCount = count($entries);
    $check('the invoicing fixture ends where expenses.json says it continues', $invCount === $x['continues']['entries_before'] && $entries[$invCount]['number'] === $x['continues']['last_entry_number'] && $lock === $x['continues']['closed_through']);
    $journalDrafts = 0;
    foreach ($entries as $e) {
        if ($e['source']['type'] === 'journal_draft') {
            $journalDrafts = max($journalDrafts, $e['source']['id']);
        }
    }
    $check('journal drafts 1 to '.$x['continues']['journal_drafts_before'].' were used before', $journalDrafts === $x['continues']['journal_drafts_before']);
    $check('invoice drafts 1 to '.$x['continues']['invoice_drafts_before'].' were made before (the last discarded)', max(array_keys($D['drafts'])) + 1 === $x['continues']['invoice_drafts_before']);
    $check('the rows before May 1, 2027 are as expenses.json says', ['invoices' => $D['ids']['invoices'], 'customer_payments' => $D['ids']['customer_payments'], 'voids' => $D['ids']['voids']] === $x['continues']['rows_before']);
    $atApril = $D;

    // ---------------------------------------------------------------- the new period, event by event
    $xLocks = [];
    foreach ($x['lock_changes'] as $lc) {
        $xLocks[$lc['after_event']][] = $lc;
    }
    $attemptsAfter = [];
    foreach ($x['not_posted'] as $np) {
        $attemptsAfter[$np['after']][] = $np;
    }
    $state = static function () use (&$D, &$entries, &$lock): string {
        return md5(serialize([$D, $entries, $lock]));
    };

    // The second way for an attempt: what applying it anyway would break, each named by the rule that refuses it.
    $hypothetical = static function (string $kind, array $d) use (&$D, $formLines): array {
        $lines = [];
        $sign = $kind === 'vendor_refund' ? -1 : 1;
        $money = $kind === 'vendor_refund' ? $d['paid_into'] : $d['paid_from'];
        $lines[] = ['account' => $money, 'amount' => -$sign * $d['amount'], 'contact' => $d['vendor'], 'money' => true];
        foreach ($formLines($kind, $d) as $l) {
            $lines[] = ['account' => $l['account'], 'amount' => $sign * $l['amount'], 'contact' => $d['vendor'], 'money' => false, 'paid_over' => $l['paid_over']];
        }

        return $lines;
    };
    $wouldBreak = static function (array $np) use (&$D, &$entries, &$lock, $hypothetical, $ledgerWhy, $isMoneySubtype, $AR, $TAX, $taxOwedOn, $refundedFrom, $voidOf, $files, $kindOfName, $receiptMax, $tableOf, $accounts): array {
        $broken = [];
        switch ($np['action']) {
            case 'expense':
            case 'vendor_refund':
            case 'sales_tax_payment':
                $kind = $np['action'];
                $d = $np[$kind];
                $lines = $hypothetical($kind, $d);
                // The ledger's own rules on the entry it would post.
                foreach ($ledgerWhy($kind, $d['date'], $np['attempted_on'], $lines, null) as $r) {
                    $broken[] = match ($r) {
                        'unbalanced' => 'lines_not_equal_amount',
                        'zero_amount' => 'zero_line',
                        'contact_required' => 'payables_needs_vendor',
                        default => $r,
                    };
                }
                // Section L: one line on the money account, none on another bank or card account.
                $moneyLines = array_filter($lines, static fn (array $l): bool => $isMoneySubtype($l['account']));
                if (! $isMoneySubtype($lines[0]['account'])) {
                    $broken[] = 'account_not_money';
                } elseif (count($moneyLines) !== 1) {
                    $broken[] = 'account_not_allowed_on_expense';
                }
                foreach ($lines as $l) {
                    // Receivables by customer would no longer equal open invoices less credit (invoicing's D5):
                    // a line naming a vendor adds a row no invoice explains, one naming a customer moves a balance no document does.
                    if ($l['account'] === $AR && ! $l['money']) {
                        $broken[] = 'account_not_allowed_on_expense';
                    }
                    // Sales tax payable would move by a document the summary cannot name: not invoicing's, not a payment's paid over.
                    if ($l['account'] === $TAX && ! $l['money'] && ! ($l['paid_over'] ?? false)) {
                        $broken[] = 'account_not_allowed_on_expense';
                    }
                    if (! $l['money'] && in_array($accounts[$l['account']]['role'] ?? null, ['undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity'], true)) {
                        $broken[] = 'account_not_allowed_on_expense';
                    }
                }
                $sumLines = array_sum(array_map(static fn (array $l): int => $l['money'] ? 0 : $l['amount'], $lines));
                if (abs($sumLines) !== $d['amount']) {
                    $broken[] = 'lines_not_equal_amount';
                }
                if ($kind === 'sales_tax_payment') {
                    // Sales tax payable would hold less than nothing (a debit) on the payment's date.
                    if ($taxOwedOn($d['date']) - $d['tax_paid_over'] < 0) {
                        $broken[] = 'tax_payment_over_payable';
                    }
                }
                if ($kind === 'vendor_refund' && $d['refunds'] !== null) {
                    // The refunds linked to the expense would add up to more than it.
                    if ($refundedFrom($d['refunds']) + $d['amount'] > $D['expenses'][$d['refunds']]['amount']) {
                        $broken[] = 'refund_over_expense';
                    }
                }
                break;
            case 'transfer':
                $t = $np['transfer'];
                // The entry's two lines would cancel on one account: the transfer would move nothing between two accounts.
                $net = [];
                $net[$t['from']] = ($net[$t['from']] ?? 0) - $t['amount'];
                $net[$t['to']] = ($net[$t['to']] ?? 0) + $t['amount'];
                if (count(array_filter($net)) !== 2) {
                    $broken[] = 'transfer_same_account';
                }
                if ($lock !== null && $t['date'] <= $lock) {
                    $broken[] = 'date_in_closed_books';
                }
                break;
            case 'void':
                $t = $tableOf($np['document']);
                $doc = $D[$t][$np['document']];
                foreach ($ledgerWhy('reversal', $np['date'], $np['attempted_on'], null, $entries[$doc['entry']]) as $r) {
                    $broken[] = $r === 'already_reversed' ? 'already_void' : $r;
                }
                if ($t === 'expenses') {
                    // A refund not void would stand against an expense that is void: what the vendor kept from it would be below zero.
                    if ($voidOf($np['document'], null) === null && 0 - $refundedFrom($np['document']) < 0) {
                        $broken[] = 'refund_names_expense';
                    }
                }
                break;
            case 'receipt':
                $f = $files[$np['receipt']['file']];
                if ($kindOfName($f['name']) !== $f['kind_in_bytes']) {
                    $broken[] = 'receipt_kind';
                }
                if ($f['size_bytes'] > $receiptMax) {
                    $broken[] = 'receipt_too_large';
                }
                break;
        }
        $broken = array_values(array_unique($broken));
        sort($broken);

        return $broken;
    };

    $notPosted = [];
    $attempt = static function (array $np) use (&$D, &$entries, &$lock, &$notPosted, $state, $check, $whyDocument, $whyTransfer, $whyVoid, $whyReceipt, $wouldBreak): void {
        $before = $state();
        $why = [];
        $accountReasons = [];
        $returns = null;
        switch ($np['action']) {
            case 'expense':
            case 'vendor_refund':
            case 'sales_tax_payment':
                [$why, $accountReasons] = $whyDocument($np['action'], $np[$np['action']], $np['attempted_on']);
                break;
            case 'transfer':
                $why = $whyTransfer($np['transfer'], $np['attempted_on']);
                break;
            case 'void':
                [$why, $first] = $whyVoid($np['document'], $np['date'], $np['reason']);
                $returns = $first === null ? null : 'void '.$first['id'].' ('.$entries[$first['reversal_entry']]['number'].')';
                break;
            case 'receipt':
                [$why, $first] = $whyReceipt($np['receipt']['document'], $np['receipt']['file']);
                $returns = $first === null ? null : 'receipt '.$first['id'];
                break;
            case 'repeat_expense':
                [$t, $k] = $D['request_keys'][$np['request_key']] ?? [null, null];
                $returns = $t === 'expenses' ? 'Expense '.$D['expenses'][$k]['id'].' ('.$entries[$D['expenses'][$k]['entry']]['number'].')' : null;
                break;
            case 'repeat_receipt':
                [$t, $k] = $D['request_keys'][$np['request_key']] ?? [null, null];
                $returns = $t === 'receipts' ? 'receipt '.$D['receipts'][$k]['id'] : null;
                break;
        }
        $outcome = $returns !== null ? 'returns_existing' : ($why === [] ? 'would_post' : 'refused');
        $expected = $np['refused_because'];
        sort($expected);
        $expectedAccounts = $np['account_reasons'] ?? [];
        sort($expectedAccounts);
        $check('not posted: '.$np['key'].' breaks exactly the rules it names', $why === $expected && $outcome === $np['outcome'] && $accountReasons === $expectedAccounts);
        // The second way: applying it anyway would break exactly the rules named, and nothing else.
        $breaks = $returns === null ? $wouldBreak($np) : [];
        $check('not posted: '.$np['key'].': applying it anyway would break exactly the rules named', $breaks === $why);
        $check('not posted: '.$np['key'].' changes nothing', $state() === $before);
        $notPosted[] = [
            'key' => $np['key'], 'action' => $np['action'], 'attempted_on' => $np['attempted_on'], 'closed_through_then' => $lock, 'outcome' => $outcome,
            'refused_because' => $why, 'account_reasons' => $accountReasons, 'returns' => $returns, 'applying_it_would_break' => $breaks,
        ];
    };
    $runAttempts = static function (string $after) use ($attemptsAfter, $attempt): void {
        foreach ($attemptsAfter[$after] ?? [] as $np) {
            $attempt($np);
        }
    };

    $check('the setup is on the day after the invoicing fixture\'s last day', $x['setup']['date'] === $addDays($v['report_dates']['daily']['to'], 1));
    $lastDone = $x['setup']['date'];
    $eventDone = [];
    foreach ($x['events'] as $ev) {
        $check('event '.$ev['key'].' is done on or after the one before', $ev['done_on'] >= $lastDone && $ev['date'] >= $x['setup']['date']);
        $lastDone = $ev['done_on'];
        $eventDone[$ev['key']] = $ev['done_on'];
        $runEvent($ev);
        $check('after '.$ev['key'].': receivables by customer from the ledger equal open invoices less credit', $arFromLedger(null) === $arFromDocuments(null));
        foreach ($D['expenses'] as $k => $e) {
            $check('after '.$ev['key'].': the refunds linked to '.$k.' are not more than it', $e['kind'] !== 'expense' || $refundedFrom($k) <= $e['amount']);
        }
        $check('after '.$ev['key'].': sales tax payable is not below zero', $taxOwedOn('9999-12-31') >= 0);
        $runAttempts($ev['key']);
        foreach ($xLocks[$ev['key']] ?? [] as $lc) {
            $check('lock change '.$lc['key'].' is at a month end, raises the lock, and is made after its event', $isMonthEnd($lc['closed_through']) && $lc['closed_through'] > $lock && $lc['changed_on'] >= $ev['done_on']);
            $setLock($lc, $ev['key']);
            $runAttempts($lc['key']);
        }
    }
    $check('every attempt that must not post was tried', count($notPosted) === count($x['not_posted']));
    $check('every lock change was made', count($lockLog) === count($y['lock_changes']) + count($v['lock_changes']) + count($x['lock_changes']));
    foreach ($x['not_posted'] as $np) {
        $check('attempt '.$np['key'].' is tried no earlier than what it follows', $np['attempted_on'] >= ($eventDone[$np['after']] ?? array_column($x['lock_changes'], 'changed_on', 'key')[$np['after']]));
    }

    // ---------------------------------------------------------------- lines, and the reports' own arithmetic (the ledger's rules)
    $linesOf = static function (array $es): array {
        $out = [];
        foreach ($es as $e) {
            foreach ($e['lines'] as $l) {
                $out[] = $l + ['entry' => $e['id'], 'date' => $e['date']];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['date'], $a['entry'], $a['line_no']] <=> [$b['date'], $b['entry'], $b['line_no']]);

        return $out;
    };
    $allLines = $linesOf($entries);
    $sumBy = static function (array $lines, ?string $from, string $to): array {
        $out = [];
        foreach ($lines as $l) {
            if ($l['date'] <= $to && ($from === null || $l['date'] >= $from)) {
                $out[$l['account']] = ($out[$l['account']] ?? 0) + $l['amount'];
            }
        }

        return $out;
    };
    $netIncome = static function (array $lines, string $from, string $to) use ($isPl): int {
        $t = 0;
        foreach ($lines as $l) {
            if ($l['date'] >= $from && $l['date'] <= $to && $isPl($l['account'])) {
                $t -= $l['amount'];
            }
        }

        return $t;
    };
    $retained = static function (array $lines, string $date) use ($fyStart, $netIncome, $RE, $booksStart, $sumBy, $addDays): array {
        $fy = $fyStart($date);
        $posted = -($sumBy($lines, null, $date)[$RE] ?? 0);
        $earlier = $fy > $booksStart ? $netIncome($lines, '0000-01-01', $addDays($fy, -1)) : 0;

        return ['posted' => $posted, 'earlier_years_net_income' => $earlier, 'retained_earnings' => $posted + $earlier, 'net_income_this_year' => $netIncome($lines, $fy, $date)];
    };
    $reportBalances = static function (array $lines, string $date) use ($accounts, $isPl, $fyStart, $sumBy, $retained, $RE): array {
        $all = $sumBy($lines, null, $date);
        $year = $sumBy($lines, $fyStart($date), $date);
        $out = [];
        foreach ($accounts as $code => $a) {
            $out[(string) $code] = $isPl((string) $code) ? ($year[$code] ?? 0) : ($all[$code] ?? 0);
        }
        $out[$RE] = -$retained($lines, $date)['retained_earnings'];

        return $out;
    };
    $trialBalance = static function (array $lines, string $date) use ($accounts, $reportBalances): array {
        $rows = [];
        $dr = $cr = 0;
        foreach ($reportBalances($lines, $date) as $code => $b) {
            if ($b !== 0) {
                $rows[] = ['code' => (string) $code, 'name' => $accounts[$code]['name'], 'debit' => max($b, 0), 'credit' => max(-$b, 0)];
                $dr += max($b, 0);
                $cr += max(-$b, 0);
            }
        }

        return ['rows' => $rows, 'debit_total' => $dr, 'credit_total' => $cr];
    };
    $subtypeOrder = array_keys($y['subtypes']);
    $balanceSheet = static function (array $lines, string $date) use ($accounts, $sumBy, $retained, $subtypeOrder, $RE): array {
        $all = $sumBy($lines, null, $date);
        $sec = ['asset' => [], 'liability' => [], 'equity' => []];
        $tot = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        foreach ($subtypeOrder as $st) {
            foreach ($accounts as $code => $a) {
                $b = $all[$code] ?? 0;
                if ($a['subtype'] !== $st || ! isset($sec[$a['type']]) || (string) $code === $RE || $b === 0) {
                    continue;
                }
                $shown = $a['type'] === 'asset' ? $b : -$b;
                $sec[$a['type']][$st][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $shown];
                $tot[$a['type']] += $shown;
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
        $sec = ['income' => [], 'cost_of_sales' => [], 'expense' => [], 'other_income' => [], 'other_expense' => []];
        $tot = array_fill_keys(array_keys($sec), 0);
        foreach ($accounts as $code => $a) {
            if (! isset($sec[$a['subtype']]) || ($p[$code] ?? 0) === 0) {
                continue;
            }
            $shown = $a['type'] === 'income' ? -$p[$code] : $p[$code];
            $sec[$a['subtype']][] = ['code' => (string) $code, 'name' => $a['name'], 'amount' => $shown];
            $tot[$a['subtype']] += $shown;
        }
        $gross = $tot['income'] - $tot['cost_of_sales'];

        return [
            'from' => $from, 'to' => $to,
            'income' => $sec['income'], 'total_income' => $tot['income'],
            'cost_of_sales' => $sec['cost_of_sales'], 'total_cost_of_sales' => $tot['cost_of_sales'],
            'gross_profit' => $gross,
            'expenses' => $sec['expense'], 'total_expenses' => $tot['expense'],
            'other_income' => $sec['other_income'], 'total_other_income' => $tot['other_income'],
            'other_expenses' => $sec['other_expense'], 'total_other_expenses' => $tot['other_expense'],
            'net_income' => $gross - $tot['expense'] + $tot['other_income'] - $tot['other_expense'],
        ];
    };
    $byContact = static function (array $lines, string $date, string $code, int $sign) use ($contacts): array {
        $out = [];
        foreach ($lines as $l) {
            if ($l['account'] === $code && $l['date'] <= $date) {
                $out[$l['contact']] = ($out[$l['contact']] ?? 0) + $sign * $l['amount'];
            }
        }
        $rows = [];
        foreach ($contacts as $key => $c) {
            if (($out[$key] ?? 0) !== 0) {
                $rows[$c['name']] = $out[$key];
            }
        }

        return ['by_contact' => $rows, 'total' => array_sum($rows)];
    };
    $ledgerOf = static function (array $lines, string $from, string $to, bool $lineMemos) use ($accounts, $isPl, $fyStart, &$entries, $cname): array {
        $out = [];
        foreach ($accounts as $code => $a) {
            $code = (string) $code;
            $before = 0;
            $rows = [];
            foreach ($lines as $l) {
                if ($l['account'] !== $code) {
                    continue;
                }
                if ($l['date'] < $from) {
                    if (! $isPl($code) || $l['date'] >= $fyStart($from)) {
                        $before += $l['amount'];
                    }

                    continue;
                }
                if ($l['date'] > $to) {
                    continue;
                }
                $e = $entries[$l['entry']];
                $rows[] = ['date' => $l['date'], 'number' => $e['number'], 'memo' => $e['memo']] + ($lineMemos ? ['line_memo' => $l['memo']] : []) + ['contact' => $cname($l['contact']), 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'balance' => 0];
            }
            $run = $before;
            foreach ($rows as $i => $r) {
                $run += $r['debit'] - $r['credit'];
                $rows[$i]['balance'] = $run;
            }
            if ($rows !== [] || $before !== 0) {
                $out[$code] = ['name' => $a['name'], 'balance_before' => $before, 'lines' => $rows, 'balance_after' => $run];
            }
        }

        return $out;
    };
    $equationOn = static function (array $lines, array $dayList) use ($accounts, $retained, $RE): array {
        $out = [];
        $running = [];
        $i = 0;
        $n = count($lines);
        foreach ($dayList as $d) {
            while ($i < $n && $lines[$i]['date'] <= $d) {
                $running[$lines[$i]['account']] = ($running[$lines[$i]['account']] ?? 0) + $lines[$i]['amount'];
                $i++;
            }
            $A = $L = $E = $P = 0;
            foreach ($running as $code => $b) {
                $t = $accounts[$code]['type'];
                if ($t === 'asset') {
                    $A += $b;
                } elseif ($t === 'liability') {
                    $L -= $b;
                } elseif ($t === 'equity' && (string) $code !== $RE) {
                    $E -= $b;
                } elseif ($t !== 'equity') {
                    $P -= $b;
                }
            }
            $re = $retained($lines, $d);
            $out[$d] = ['figures' => [$A, $L, $E + $re['retained_earnings'] + $re['net_income_this_year']], 'pl_ok' => $P === $re['earlier_years_net_income'] + $re['net_income_this_year'] && $re['posted'] === 0];
        }

        return $out;
    };
    $moneyEntry = static fn (array $e, bool $withMemos): array => [
        'id' => $e['id'], 'key' => $e['key'], 'number' => $e['number'], 'kind' => $e['kind'], 'date' => $e['date'], 'posted_on' => $e['posted_on'],
        'source' => $e['source'], 'memo' => $e['memo'],
        'reverses' => $e['reverses'] === null ? null : $entries[$e['reverses']]['number'],
        'reversed_by' => $e['reversed_by'] === null ? null : $entries[$e['reversed_by']]['number'],
        'debits' => array_sum(array_map(static fn (array $l): int => max($l['amount'], 0), $e['lines'])),
        'lines' => array_map(static fn (array $l): array => ['line_no' => $l['line_no'], 'account' => $l['account'], 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'contact' => $cname($l['contact'])] + ($withMemos ? ['memo' => $l['memo']] : []), $e['lines']),
    ];
    $countLeaves = static function ($node) use (&$countLeaves): int {
        if (! is_array($node)) {
            return 1;
        }
        $n = 0;
        foreach ($node as $c) {
            $n += $countLeaves($c);
        }

        return $n;
    };

    // ---------------------------------------------------------------- the sales tax summary (invoicing's, with "Paid over")
    // Each entry that moves 2200 is from a document (invoicing's), a payment's paid over, or other (named).
    $taxClass = static function (array $e) use (&$entries): string {
        $src = $e['kind'] === 'reversal' ? $entries[$e['reverses']] : $e;

        return match ($src['kind']) {
            'invoice', 'credit_note', 'customer_payment', 'customer_refund', 'write_off' => 'document',
            'sales_tax_payment' => 'paid_over',
            'opening', 'journal' => 'other',
            default => 'unexplained',
        };
    };
    $salesTax = static function (string $from, string $to, bool $paidOver) use (&$D, &$entries, $voidOf, $TAX, $taxClass, $cname, $addDays, $sumBy, $allLines): array {
        $in = static fn (string $d): bool => $d >= $from && $d <= $to;
        $rows = [];
        $zero = ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0];
        $add = static function (?int $rate, string $what, array $doc) use (&$rows, $zero): void {
            $k = $rate === null ? 'none' : (string) $rate;
            $rows[$k] ??= ['rate_millionths' => $rate, 'invoices' => $zero, 'credit_notes' => $zero, 'voids' => $zero];
            foreach ($zero as $f => $z) {
                $rows[$k][$what][$f] += $doc[$f];
            }
        };
        foreach ($D['invoices'] as $ik => $inv) {
            if ($inv['kind'] !== 'invoice') {
                continue;
            }
            if ($in($inv['issue_date'])) {
                $add($inv['tax_rate_millionths'], 'invoices', $inv);
            }
            $vd = $voidOf($ik, null);
            if ($vd !== null && $in($vd['date'])) {
                $add($inv['tax_rate_millionths'], 'voids', $inv);
            }
        }
        foreach ($D['credit_notes'] as $cn) {
            if ($in($cn['date'])) {
                $add($cn['tax_rate_millionths'], 'credit_notes', $cn);
            }
        }
        ksort($rows, SORT_STRING);
        $net = $zero;
        foreach ($rows as $k => $r) {
            foreach ($zero as $f => $z) {
                $rows[$k]['net'][$f] = $r['invoices'][$f] - $r['credit_notes'][$f] - $r['voids'][$f];
                $net[$f] += $rows[$k]['net'][$f];
            }
        }
        $moved = ['document' => 0, 'paid_over' => 0, 'other' => 0, 'unexplained' => 0];
        $others = [];
        foreach ($entries as $e) {
            if (! $in($e['date'])) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] === $TAX) {
                    $c = $taxClass($e);
                    $moved[$c] -= $l['amount'];
                    if ($c === 'other') {
                        $others[] = ['entry' => $e['number'], 'date' => $e['date'], 'memo' => $e['memo'], 'amount' => -$l['amount']];
                    }
                }
            }
        }
        $out = ['from' => $from, 'to' => $to, 'by_rate' => array_values($rows), 'net' => $net, 'account_moved_by_documents' => $moved['document']];
        if (! $paidOver) {
            // The invoicing fixture's shape.
            return $out + ['account_moved_by_other_entries' => $moved['other'], 'other_entries' => $others, 'account_moved' => $moved['document'] + $moved['other']];
        }
        $payments = [];
        foreach ($D['expenses'] as $k => $p) {
            if ($p['kind'] !== 'sales_tax_payment') {
                continue;
            }
            $vd = $voidOf($k, null);
            if ($in($p['date'])) {
                $payments[] = ['payment' => 'Tax payment '.$p['id'], 'date' => $p['date'], 'agency' => $cname($p['contact']), 'covers' => [$p['tax_from'], $p['tax_to']], 'paid_over' => $p['tax_paid_over'], 'other_lines' => $p['amount'] - $p['tax_paid_over'], 'total' => $p['amount'], 'entry' => $entries[$p['entry']]['number']];
            }
            if ($vd !== null && $in($vd['date'])) {
                $payments[] = ['payment' => 'Void of Tax payment '.$p['id'], 'date' => $vd['date'], 'agency' => $cname($p['contact']), 'covers' => [$p['tax_from'], $p['tax_to']], 'paid_over' => -$p['tax_paid_over'], 'other_lines' => -($p['amount'] - $p['tax_paid_over']), 'total' => -$p['amount'], 'entry' => $entries[$vd['reversal_entry']]['number']];
            }
        }
        // The account check on the last day, from the books' start: charged by documents, less paid over, plus other entries, each named.
        $cum = ['document' => 0, 'paid_over' => 0, 'other' => 0, 'unexplained' => 0];
        $cumOthers = [];
        foreach ($entries as $e) {
            if ($e['date'] > $to) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] === $TAX) {
                    $c = $taxClass($e);
                    $cum[$c] -= $l['amount'];
                    if ($c === 'other') {
                        $cumOthers[] = ['entry' => $e['number'], 'date' => $e['date'], 'memo' => $e['memo'], 'amount' => -$l['amount']];
                    }
                }
            }
        }
        $balance = -($sumBy($allLines, null, $to)[$TAX] ?? 0);

        return $out + [
            'paid_over' => $payments, 'paid_over_total' => array_sum(array_column($payments, 'paid_over')),
            'account_moved_by_payments' => -$moved['paid_over'], 'account_moved_by_other_entries' => $moved['other'], 'other_entries' => $others,
            'account_moved_by_anything_else' => $moved['unexplained'],
            'account_moved' => $moved['document'] + $moved['paid_over'] + $moved['other'] + $moved['unexplained'],
            'balance_before' => -($sumBy($allLines, null, $addDays($from, -1))[$TAX] ?? 0),
            'account_check' => [
                'on' => $to, 'charged_by_documents' => $cum['document'], 'paid_over' => -$cum['paid_over'], 'other_entries' => $cum['other'],
                'other_entries_named' => $cumOthers, 'anything_else' => $cum['unexplained'], 'balance' => $balance,
                'agrees' => $balance === $cum['document'] - (-$cum['paid_over']) + $cum['other'] && $cum['unexplained'] === 0,
            ],
        ];
    };

    // ---------------------------------------------------------------- the year and invoicing are untouched: compared, never used
    $compared = ['year' => 0, 'invoicing' => 0];
    $same = static function (string $fixture, string $what, $mine, $theirs) use ($check, &$compared, $countLeaves): void {
        $compared[$fixture] += $countLeaves($theirs);
        $check('the '.$fixture.' is untouched: '.$what.' equals its expected.json', $mine === $theirs);
    };
    $yearEntries = array_slice($entries, 0, $yearCount, true);
    $same('year', 'the year\'s 112 entries', array_values(array_map(static fn (array $e): array => $moneyEntry($e, false), $yearEntries)), $oldYear['entries']);
    $same('year', 'the year\'s lock changes', array_map(static fn (array $l): array => array_diff_key($l, ['after_event' => 1]), array_slice($lockLog, 0, count($y['lock_changes']))), $oldYear['lock_changes']);
    $invEntries = array_slice($entries, $yearCount, $invCount - $yearCount, true);
    $same('invoicing', 'its 29 entries', array_values(array_map(static fn (array $e): array => $moneyEntry($e, false) + ['document' => $e['document']], $invEntries)), $oldInv['entries']);
    $same('invoicing', 'its lock changes', array_slice($lockLog, count($y['lock_changes']), count($v['lock_changes'])), $oldInv['lock_changes']);
    $invLines = $linesOf(array_slice($entries, 0, $invCount, true)); // the ledger as it stood on April 30, 2027
    foreach ($v['report_dates']['month_ends'] as $d) {
        $same('invoicing', "the trial balance on $d", $trialBalance($invLines, $d), $oldInv['trial_balances'][$d]);
        $same('invoicing', "the balance sheet on $d", $balanceSheet($invLines, $d), $oldInv['balance_sheets'][$d]);
        $same('invoicing', "retained earnings on $d", $retained($invLines, $d), $oldInv['retained_earnings'][$d]);
        $same('invoicing', "receivables on $d", $byContact($invLines, $d, $AR, 1), $oldInv['receivables'][$d]);
        $same('invoicing', "payables on $d", $byContact($invLines, $d, $AP, -1), $oldInv['payables'][$d]);
        // And the whole ledger as it finally stands agrees on these dates: nothing of May to July is dated before May 1.
        $check("the final ledger's trial balance on $d is the one of April 30's ledger", $trialBalance($allLines, $d) === $trialBalance($invLines, $d));
    }
    foreach ($v['report_dates']['periods'] as $p) {
        $same('invoicing', 'the income statement '.$p['label'], $incomeStatement($invLines, $p['from'], $p['to']), $oldInv['income_statements'][$p['label']]);
    }
    $lr = $v['report_dates']['ledger_range'];
    $same('invoicing', 'the ledgers '.$lr['from'].' to '.$lr['to'], $ledgerOf($invLines, $lr['from'], $lr['to'], false), $oldInv['ledgers'][$lr['from'].' to '.$lr['to']]);
    $invDays = $days($invoicingStart, $v['report_dates']['daily']['to']);
    $same('invoicing', 'the accounting equation on each of '.count($invDays).' days', array_map(static fn (array $q): array => $q['figures'], $equationOn($invLines, $invDays)), $oldInv['equation_by_day']['days']);
    $dailyAr = [];
    foreach ($days($v['report_dates']['daily']['from'], $v['report_dates']['daily']['to']) as $d) {
        $named = [];
        foreach ($arFromLedger($d) as $k => $a) {
            $named[$cname($k)] = $a;
        }
        $dailyAr[$d] = ['by_customer' => $named, 'total' => array_sum($named)];
    }
    $same('invoicing', 'receivables by customer on each of '.count($dailyAr).' days', $dailyAr, $oldInv['receivables_by_day']);
    foreach ($v['report_dates']['tax_periods'] as $p) {
        $same('invoicing', 'the sales tax summary '.$p['label'], $salesTax($p['from'], $p['to'], false), $oldInv['sales_tax'][$p['label']]);
    }
    $voidOut = static fn (?array $vd): ?array => $vd === null ? null : ['date' => $vd['date'], 'entry' => $entries[$vd['reversal_entry']]['number'], 'reason' => $vd['reason']];
    $mineInv = [];
    foreach ($atApril['invoices'] as $ik => $inv) {
        $row = ['id' => $inv['id'], 'key' => $ik, 'kind' => $inv['kind'], 'number' => $inv['number'], 'customer' => $cname($inv['contact']), 'issue_date' => $inv['issue_date'], 'due_date' => $inv['due_date'], 'total' => $inv['total']];
        if ($inv['kind'] === 'invoice') {
            $row += ['subtotal' => $inv['subtotal'], 'taxable' => $inv['taxable'], 'exempt' => $inv['exempt'], 'non_taxable' => $inv['non_taxable'], 'tax' => $inv['tax'], 'tax_rate_millionths' => $inv['tax_rate_millionths'], 'entry' => $entries[$inv['entry']]['number']];
        }
        $vd = null;
        foreach ($atApril['voids'] as $q) {
            if ($q['document'] === $ik) {
                $vd = $q;
            }
        }
        $row['void'] = $voidOut($vd);
        $open = $vd === null ? $inv['total'] : 0;
        foreach ($atApril['apps'] as $a) {
            if ($a['invoice'] === $ik && $vd === null) {
                $open -= $a['amount'];
            }
        }
        $row['open_on_april_30'] = $open;
        $mineInv[] = $row;
    }
    $theirInv = array_map(static function (array $i): array {
        $row = ['id' => $i['id'], 'key' => $i['key'], 'kind' => $i['kind'], 'number' => $i['number'], 'customer' => $i['customer'], 'issue_date' => $i['issue_date'], 'due_date' => $i['due_date'], 'total' => $i['total']];
        if ($i['kind'] === 'invoice') {
            $row += ['subtotal' => $i['subtotal'], 'taxable' => $i['taxable'], 'exempt' => $i['exempt'], 'non_taxable' => $i['non_taxable'], 'tax' => $i['tax'], 'tax_rate_millionths' => $i['tax_rate_millionths'], 'entry' => $i['entry']];
        }

        return $row + ['void' => $i['void'], 'open_on_april_30' => end($i['open_balance_from'])];
    }, $oldInv['invoices']);
    $same('invoicing', 'its invoices\' totals, entries, voids and open balances', $mineInv, $theirInv);
    $aprilVoidOf = static function (string $key) use ($atApril): ?array {
        foreach ($atApril['voids'] as $q) {
            if ($q['document'] === $key) {
                return $q;
            }
        }

        return null;
    };
    $same('invoicing', 'its payments', array_values(array_map(static fn (array $p): array => ['id' => $p['id'], 'key' => $p['key'], 'customer' => $cname($p['contact']), 'date' => $p['date'], 'amount' => $p['amount'], 'method' => $p['method'], 'reference' => $p['reference'], 'account' => $p['account'], 'kept_as_credit' => $p['keep_credit'], 'entry' => $entries[$p['entry']]['number'], 'void' => $voidOut($aprilVoidOf($p['key']))], $atApril['payments'])), array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['id', 'key', 'customer', 'date', 'amount', 'method', 'reference', 'account', 'kept_as_credit', 'entry', 'void'])), $oldInv['payments']));
    $same('invoicing', 'its credit notes', array_values(array_map(static fn (array $c): array => [$c['id'], $c['number'], $atApril['invoices'][$c['invoice']]['number'], $c['date'], $c['subtotal'], $c['tax'], $c['total'], $entries[$c['entry']]['number']], $atApril['credit_notes'])), array_map(static fn (array $c): array => [$c['id'], $c['number'], $c['invoice'], $c['date'], $c['subtotal'], $c['tax'], $c['total'], $c['entry']], $oldInv['credit_notes']));
    $same('invoicing', 'its refunds and write-offs', [array_values(array_map(static fn (array $r): array => [$r['id'], $r['key'], $r['amount'], $entries[$r['entry']]['number']], $atApril['refunds'])), array_values(array_map(static fn (array $w): array => [$w['id'], $w['key'], $atApril['invoices'][$w['invoice']]['number'], $w['amount'], $entries[$w['entry']]['number']], $atApril['write_offs']))], [array_map(static fn (array $r): array => [$r['id'], $r['key'], $r['amount'], $r['entry']], $oldInv['refunds']), array_map(static fn (array $w): array => [$w['id'], $w['key'], $w['invoice'], $w['amount'], $w['entry']], $oldInv['write_offs'])]);
    $same('invoicing', 'its voids', array_values(array_map(static fn (array $q): array => ['id' => $q['id'], 'key' => $q['key'], 'document_type' => $q['document_type'], 'document' => $docLabel($q['document']), 'date' => $q['date'], 'reason' => $q['reason'], 'reversal_entry' => $entries[$q['reversal_entry']]['number']], $atApril['voids'])), $oldInv['voids']);
    $invKinds = array_count_values(array_column($invEntries, 'kind'));
    $same('invoicing', 'its counts', [
        'invoices_issued' => count($atApril['issued']['invoice']), 'credit_notes' => count($atApril['issued']['credit_note']), 'payments' => count($atApril['payments']), 'refunds' => count($atApril['refunds']),
        'write_offs' => count($atApril['write_offs']), 'voids' => count($atApril['voids']), 'entries_before' => $yearCount, 'entries_posted' => count($invEntries), 'entries' => $invCount,
        'first_new_entry' => $entries[$yearCount + 1]['number'], 'last_new_entry' => $entries[$invCount]['number'], 'by_kind' => $invKinds,
    ], array_intersect_key($oldInv['counts'], array_flip(['invoices_issued', 'credit_notes', 'payments', 'refunds', 'write_offs', 'voids', 'entries_before', 'entries_posted', 'entries', 'first_new_entry', 'last_new_entry', 'by_kind'])));
    $check('the invoicing fixture\'s own checks all passed', $oldInv['checks']['failed'] === [] && $oldYear['checks']['failed'] === []);

    // ---------------------------------------------------------------- the new period: entries, numbers, documents posting exactly their lines
    $newEntries = array_slice($entries, $invCount, null, true);
    $grand = 0;
    foreach ($entries as $e) {
        foreach ($e['lines'] as $l) {
            $grand += $l['amount'];
        }
    }
    $check('the whole ledger, year, invoicing and expenses, sums to zero', $grand === 0);
    foreach ($newEntries as $e) {
        $check('entry '.$e['number'].' sums to zero, with two lines or more and none of zero', array_sum(array_column($e['lines'], 'amount')) === 0 && count($e['lines']) >= 2 && ! in_array(0, array_column($e['lines'], 'amount'), true));
        $check('entry '.$e['number'].' is dated on or after May 1, 2027', $e['date'] >= $x['setup']['date']);
    }
    $jNums = [];
    foreach ($entries as $e) {
        if ($e['sequence'] === 'journal') {
            $jNums[] = $e['number'];
        }
    }
    $gapless = true;
    foreach ($jNums as $i => $num) {
        $gapless = $gapless && $num === 'J-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
    }
    $check('entry numbers J-0001 onwards are gapless and unique across the three fixtures', $gapless && count(array_unique($jNums)) === count($jNums));
    $check('invoice numbers are gapless from 1045, in issue order', $D['issued']['invoice'] === range(1045, 1044 + count($D['issued']['invoice'])));
    $lockAt = $x['continues']['closed_through'];
    $newLocks = array_slice($lockLog, count($y['lock_changes']) + count($v['lock_changes']));
    $nl = 0;
    $lockOk = true;
    foreach ($newEntries as $e) {
        while (isset($newLocks[$nl]) && $newLocks[$nl]['after_entry'] < $e['number']) {
            $lockAt = $newLocks[$nl++]['closed_through'];
        }
        $lockOk = $lockOk && $e['date'] > $lockAt;
    }
    $check('no entry of the period is dated on or before the lock in force when it was posted', $lockOk);
    // E3 and section L: each document's entry, worked back from the entry's lines to the document.
    foreach ($D['expenses'] as $k => $d) {
        $e = $entries[$d['entry']];
        $sign = $d['kind'] === 'vendor_refund' ? -1 : 1;
        $first = $e['lines'][0];
        $ok = $first['account'] === $d['account'] && $first['amount'] === -$sign * $d['amount'] && count($e['lines']) === count($d['lines']) + 1;
        foreach ($d['lines'] as $i => $l) {
            $el = $e['lines'][$i + 1];
            $ok = $ok && $el['account'] === $l['account'] && $el['amount'] === $sign * $l['amount'] && $el['memo'] === $l['memo'];
        }
        foreach ($e['lines'] as $el) {
            $ok = $ok && $el['contact'] === $d['contact'];
        }
        $check($k.': its entry posts the money line first, then exactly its lines in order, the vendor on every line', $ok);
        $check($k.': its lines add up to its amount', array_sum(array_column($d['lines'], 'amount')) === $d['amount']);
        $check($k.': its entry has exactly one line on a bank or card account', count(array_filter($e['lines'], static fn (array $l): bool => $isMoneySubtype($l['account']))) === 1);
        $check($k.': source, kind and date are the document\'s', $e['source'] === ['type' => $d['kind'], 'id' => $d['id'], 'event' => $d['kind'] === 'vendor_refund' ? 'refunded' : 'paid'] && $e['kind'] === $d['kind'] && $e['date'] === $d['date'] && $e['posted_on'] === $d['recorded_on']);
        $check($k.': at most one line on sales tax payable, only in a tax payment', count(array_filter($d['lines'], static fn (array $l): bool => $l['account'] === $TAX)) === ($d['kind'] === 'sales_tax_payment' && $d['tax_paid_over'] > 0 ? 1 : 0));
        $check($k.': tax dates only on a tax payment, from no later than to', ($d['kind'] === 'sales_tax_payment') === ($d['tax_from'] !== null) && ($d['tax_from'] === null || $d['tax_from'] <= $d['tax_to']));
    }
    foreach ($D['transfers'] as $k => $t) {
        $e = $entries[$t['entry']];
        $check($k.': from down, then to up, two different bank or card accounts, no contact', count($e['lines']) === 2 && $e['lines'][0]['account'] === $t['from'] && $e['lines'][0]['amount'] === -$t['amount'] && $e['lines'][1]['account'] === $t['to'] && $e['lines'][1]['amount'] === $t['amount'] && $t['from'] !== $t['to'] && $isMoneySubtype($t['from']) && $isMoneySubtype($t['to']) && $e['lines'][0]['contact'] === null && $e['lines'][1]['contact'] === null);
    }
    foreach ($D['voids'] as $k => $vd) {
        if ($vd['id'] <= $x['continues']['rows_before']['voids']) {
            continue;
        }
        $orig = $entries[$entries[$vd['reversal_entry']]['reverses']];
        $check('void '.$k.' turns around every line of its document\'s entry, dated after the lock then and on or after the document', array_map(static fn (array $l): array => [$l['account'], -$l['amount'], $l['contact'], $l['memo']], $orig['lines']) === array_map(static fn (array $l): array => [$l['account'], $l['amount'], $l['contact'], $l['memo']], $entries[$vd['reversal_entry']]['lines']) && $vd['date'] >= $orig['date']);
    }

    // ---------------------------------------------------------------- every void restores every balance (Done when)
    $perDay = $days($x['report_dates']['daily']['from'], $x['report_dates']['daily']['to']);
    $periodDays = $days($x['setup']['date'], end($perDay));
    $dailyBalances = static function (array $lines, array $dayList): array {
        // Each account's balance, and each account's by contact, at the end of each day.
        usort($lines, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
        $out = [];
        $b = [];
        $i = 0;
        $n = count($lines);
        foreach ($dayList as $d) {
            while ($i < $n && $lines[$i]['date'] <= $d) {
                $k = $lines[$i]['account'].'|'.($lines[$i]['contact'] ?? '');
                $b[$k] = ($b[$k] ?? 0) + $lines[$i]['amount'];
                $i++;
            }
            $snap = array_filter($b, static fn (int $q): bool => $q !== 0);
            ksort($snap, SORT_STRING);
            $out[$d] = $snap;
        }

        return $out;
    };
    $withAll = $dailyBalances($allLines, $periodDays);
    foreach ($D['voids'] as $vd) {
        if ($vd['id'] <= $x['continues']['rows_before']['voids']) {
            continue;
        }
        $pair = [$entries[$vd['reversal_entry']]['reverses'], $vd['reversal_entry']];
        $without = array_values(array_filter($allLines, static fn (array $l): bool => ! in_array($l['entry'], $pair, true)));
        $from = $vd['date'];
        $a = array_filter($withAll, static fn (string $d): bool => $d >= $from, ARRAY_FILTER_USE_KEY);
        $check('void '.$vd['key'].' restores every account, by contact, on every day from '.$from.' to July 31', $a === $dailyBalances($without, array_keys($a)));
    }
    // Voiding each document of the period in a copy of the books, on its own date and in open books on July 31.
    $docEntries = array_filter($newEntries, static fn (array $e): bool => ! in_array($e['kind'], ['reversal', 'journal'], true));
    $restoreOwn = $restoreJuly = true;
    foreach ($docEntries as $e) {
        $without = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] !== $e['id']));
        $turned = [];
        foreach ($e['lines'] as $l) {
            $turned[] = ['account' => $l['account'], 'amount' => -$l['amount'], 'contact' => $l['contact'], 'date' => $e['date'], 'entry' => 0, 'line_no' => $l['line_no']];
        }
        $later = array_values(array_filter($periodDays, static fn (string $d): bool => $d >= $e['date']));
        $restoreOwn = $restoreOwn && $dailyBalances(array_merge($allLines, $turned), $later) === $dailyBalances($without, $later);
        $july = array_map(static fn (array $l): array => ['date' => '2027-07-31'] + $l, $turned);
        $restoreJuly = $restoreJuly && $dailyBalances(array_merge($allLines, $july), ['2027-07-31']) === $dailyBalances($without, ['2027-07-31']);
    }
    $check('voiding any of the '.count($docEntries).' documents of the period on its own date leaves every account, by contact, on every later day as the books without it', $restoreOwn);
    $check('voiding any of the '.count($docEntries).' documents of the period by a reversal dated July 31 (open books) leaves July 31 as the books without it', $restoreJuly);

    // ---------------------------------------------------------------- every bank and card account moves by exactly its documents, each day
    $moneyCodes = array_values(array_filter(array_keys($accounts), static fn ($c): bool => $isMoneySubtype((string) $c)));
    $moneyCodes = array_map('strval', $moneyCodes);
    $fromDocs = [];
    $namedJournals = [];
    $addMove = static function (string $date, string $code, int $amount, string $what) use (&$fromDocs): void {
        $fromDocs[$date][$code][] = [$what, $amount];
    };
    foreach ($D['expenses'] as $k => $d) {
        $sign = $d['kind'] === 'vendor_refund' ? 1 : -1;
        $addMove($d['date'], $d['account'], $sign * $d['amount'], $docLabel($k));
        if (($vd = $voidOf($k, null)) !== null) {
            $addMove($vd['date'], $d['account'], -$sign * $d['amount'], 'Void of '.$docLabel($k));
        }
    }
    foreach ($D['transfers'] as $k => $t) {
        $addMove($t['date'], $t['from'], -$t['amount'], $docLabel($k));
        $addMove($t['date'], $t['to'], $t['amount'], $docLabel($k));
    }
    foreach ($D['payments'] as $k => $p) {
        $addMove($p['date'], $p['account'], $p['amount'], 'Payment '.$p['id']);
        if (($vd = $voidOf($k, null)) !== null) {
            $addMove($vd['date'], $p['account'], -$p['amount'], 'Void of payment '.$p['id']);
        }
    }
    foreach ($D['refunds'] as $r) {
        $addMove($r['date'], $r['account'], -$r['amount'], 'Customer refund '.$r['id']);
    }
    foreach ($entries as $e) {
        if ($e['kind'] === 'journal' && $e['date'] >= $x['setup']['date']) {
            foreach ($e['lines'] as $l) {
                if (in_array($l['account'], $moneyCodes, true)) {
                    $addMove($e['date'], $l['account'], $l['amount'], 'Journal entry '.$e['number']);
                    $namedJournals[$e['number']] = true;
                }
            }
        }
    }
    $moneyByDay = [];
    $moneyOk = true;
    foreach ($periodDays as $d) {
        foreach ($moneyCodes as $code) {
            $ledgerMove = 0;
            foreach ($allLines as $l) {
                if ($l['date'] === $d && $l['account'] === $code) {
                    $ledgerMove += $l['amount'];
                }
            }
            $docs = $fromDocs[$d][$code] ?? [];
            $docMove = array_sum(array_column($docs, 1));
            $moneyOk = $moneyOk && $ledgerMove === $docMove;
            if ($ledgerMove !== 0 || $docs !== []) {
                $moneyByDay[$code][$d] = ['ledger' => $ledgerMove, 'documents' => array_map(static fn (array $q): array => ['what' => $q[0], 'amount' => $q[1]], $docs)];
            }
        }
    }
    $check('on each of the '.count($periodDays).' days from May 1 to July 31, every bank and card account moved by exactly its documents and the journal entries named', $moneyOk);
    $check('the journal entries named on the money accounts are J-0172 alone', array_keys($namedJournals) === ['J-0172']);
    $cardCode = array_values(array_filter($moneyCodes, static fn (string $c): bool => $accounts[$c]['subtype'] === 'credit_card'));
    $cardByDay = [];
    foreach ($perDay as $d) {
        foreach ($cardCode as $c) {
            $cardByDay[$c][$d] = -($sumBy($allLines, null, $d)[$c] ?? 0);
        }
    }
    foreach ($x['events'] as $ev) {
        if ($ev['type'] === 'transfer') {
            $of = $ev['pays_card_balance_of'];
            $check('transfer '.$ev['key'].' pays the card\'s balance owed at the end of the day it names, or names none and is not to a card', $of === null ? $accounts[$ev['to']]['subtype'] !== 'credit_card' : ($accounts[$ev['to']]['subtype'] === 'credit_card' && $ev['amount'] === -($sumBy($allLines, null, $of)[$ev['to']] ?? 0) && $isMonthEnd($of)));
        }
    }

    // ---------------------------------------------------------------- reports at each month end and for each period
    $monthEnds = $x['report_dates']['month_ends'];
    $tbs = $bss = $res = $ar = $ap = [];
    foreach ($monthEnds as $d) {
        $tbs[$d] = $trialBalance($allLines, $d);
        $bss[$d] = $balanceSheet($allLines, $d);
        $res[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, $AR, 1);
        $ap[$d] = $byContact($allLines, $d, $AP, -1);
        $check("trial balance $d: debits equal credits", $tbs[$d]['debit_total'] === $tbs[$d]['credit_total']);
        $check("balance sheet $d: assets equal liabilities plus equity", $bss[$d]['total_assets'] === $bss[$d]['total_liabilities_and_equity']);
        $named = [];
        foreach ($arFromDocuments($d) as $k => $a) {
            $named[$cname($k)] = $a;
        }
        $check("receivables by customer on $d from the ledger equal open invoices less credit", $ar[$d]['by_contact'] == $named && $ar[$d]['total'] === array_sum($named));
        // A second path, entry by entry by type.
        $bt = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'income' => 0, 'expense' => 0];
        foreach ($entries as $e) {
            if ($e['date'] <= $d) {
                foreach ($e['lines'] as $l) {
                    $bt[$typeOf($l['account'])] += $l['amount'];
                }
            }
        }
        $check("$d: entry by entry, assets and liabilities equal the balance sheet's", array_sum($bt) === 0 && $bt['asset'] === $bss[$d]['total_assets'] && -$bt['liability'] === $bss[$d]['total_liabilities']);
        $check("$d: entry by entry, all income less all expense equals retained earnings plus net income this year", -($bt['income'] + $bt['expense']) === $res[$d]['earlier_years_net_income'] + $res[$d]['net_income_this_year']);
    }
    $iss = [];
    foreach ($x['report_dates']['periods'] as $p) {
        $iss[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
        $na = static function (string $d) use ($allLines, $accounts): int {
            $t = 0;
            foreach ($allLines as $l) {
                if ($l['date'] <= $d && ! in_array($accounts[$l['account']]['type'], ['income', 'expense'], true)) {
                    $t += $l['amount'];
                }
            }

            return $t;
        };
        $check('income statement '.$p['label'].': net income equals the change in net assets', $iss[$p['label']]['net_income'] === $na($p['to']) - $na($addDays($p['from'], -1)));
    }
    $check('May, June and July add up to May to July', $iss['2027-05']['net_income'] + $iss['2027-06']['net_income'] + $iss['2027-07']['net_income'] === $iss['2027-05-to-07']['net_income']);
    $check('April (from invoicing) with May and June is the second quarter', $oldInv['income_statements']['2027-04']['net_income'] + $iss['2027-05']['net_income'] + $iss['2027-06']['net_income'] === $iss['2027-Q2']['net_income']);
    $lrx = $x['report_dates']['ledger_range'];
    $ledgers = $ledgerOf($allLines, $lrx['from'], $lrx['to'], true);
    $tbEnd = $reportBalances($allLines, $lrx['to']);
    $tbEnd[$RE] = 0;
    $okL = true;
    foreach ($tbEnd as $code => $b) {
        $okL = $okL && ($ledgers[(string) $code]['balance_after'] ?? 0) === $b;
    }
    $check('the period\'s ledgers end at the trial balance\'s figures', $okL);
    $eq = $equationOn($allLines, $periodDays);
    $check('the accounting equation holds on each of the '.count($periodDays).' days from May 1 to July 31', array_reduce($eq, static fn (bool $ok, array $q): bool => $ok && $q['figures'][0] === $q['figures'][1] + $q['figures'][2] && $q['pl_ok'], true));

    // ---------------------------------------------------------------- the sales tax summary and its account check (E5)
    $tax = [];
    foreach ($x['report_dates']['tax_periods'] as $p) {
        $tax[$p['label']] = $salesTax($p['from'], $p['to'], true);
        $t = $tax[$p['label']];
        $check('sales tax '.$p['label'].': the net tax charged equals the movement of 2200 from invoicing\'s documents', $t['net']['tax'] === $t['account_moved_by_documents']);
        $check('sales tax '.$p['label'].': nothing moved 2200 that the summary cannot name', $t['account_moved_by_anything_else'] === 0 && $t['account_check']['anything_else'] === 0);
        $check('sales tax '.$p['label'].': paid over equals the movement of 2200 from tax payments', $t['paid_over_total'] === $t['account_moved_by_payments']);
        $check('sales tax '.$p['label'].': the balance before, plus the movement, is the balance on the last day', $t['account_check']['balance'] === $t['balance_before'] + $t['account_moved']);
        $check('sales tax '.$p['label'].': the account check agrees (charged by documents, less paid over, plus other entries named)', $t['account_check']['agrees']);
    }
    foreach ($monthEnds as $d) {
        $c = $salesTax($d, $d, true)['account_check'];
        $check("sales tax payable on $d equals charged by documents, less paid over, plus other entries named", $c['agrees']);
    }
    $check('sales tax payable is 0.00 on July 31, 2027', $tax['2027-04-to-07']['account_check']['balance'] === 0);
    foreach ($D['expenses'] as $k => $d) {
        if ($d['kind'] === 'sales_tax_payment') {
            // Here the payment pays over all that was owed on its date, which is the net tax charged in the period it covers.
            $check($k.': its tax paid over is the net tax charged in the period it covers and all that 2200 held on its date', $d['tax_paid_over'] === $salesTax($d['tax_from'], $d['tax_to'], true)['net']['tax'] && $d['tax_paid_over'] === -($sumBy(array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] !== $d['entry'])), null, $d['date'])[$TAX] ?? 0));
        }
    }

    // ---------------------------------------------------------------- reading: the list, the CSV, money out, vendors, paid to vendors (E10)
    $listed = static function (?string $from, ?string $to) use (&$D, $voidOf): array {
        // Voids hidden: a document voided at any date is not listed.
        return array_filter($D['expenses'], static fn (array $d): bool => ($from === null || $d['date'] >= $from) && ($to === null || $d['date'] <= $to) && $voidOf($d['key'], null) === null);
    };
    $signed = static fn (array $d): int => $d['kind'] === 'vendor_refund' ? -$d['amount'] : $d['amount'];
    $listTotals = static function (array $docs) use ($signed, $cname, $acctLabel): array {
        $byVendor = $byAccount = $byPaidFrom = [];
        foreach ($docs as $d) {
            $vk = $d['contact'] === null ? 'No vendor' : $cname($d['contact']);
            $byVendor[$vk] = ($byVendor[$vk] ?? 0) + $signed($d);
            $byPaidFrom[$acctLabel($d['account'])] = ($byPaidFrom[$acctLabel($d['account'])] ?? 0) + $signed($d);
            foreach ($d['lines'] as $l) {
                $byAccount[$acctLabel($l['account'])] = ($byAccount[$acctLabel($l['account'])] ?? 0) + ($d['kind'] === 'vendor_refund' ? -$l['amount'] : $l['amount']);
            }
        }
        uksort($byVendor, static fn (string $a, string $b): int => [$a === 'No vendor', $a] <=> [$b === 'No vendor', $b]);
        ksort($byAccount, SORT_STRING);
        ksort($byPaidFrom, SORT_STRING);

        return ['count' => count($docs), 'total' => array_sum(array_map($signed, $docs)), 'by_vendor' => $byVendor, 'by_account' => $byAccount, 'by_paid_from' => $byPaidFrom];
    };
    $list = [];
    foreach ($x['report_dates']['periods'] as $p) {
        if ($p['label'] === '2027-Q2') {
            continue;
        }
        $docs = $listed($p['from'], $p['to']);
        $lt = $listTotals($docs);
        $hidden = array_values(array_map(static fn (array $d): string => $docLabel($d['key']), array_filter($D['expenses'], static fn (array $d): bool => $d['date'] >= $p['from'] && $d['date'] <= $p['to'] && $voidOf($d['key'], null) !== null)));
        $list[$p['label']] = ['from' => $p['from'], 'to' => $p['to']] + $lt + ['voids_hidden' => $hidden];
        $check('expenses list '.$p['label'].': the totals by vendor, by account and by paid from each equal the total', array_sum($lt['by_vendor']) === $lt['total'] && array_sum($lt['by_account']) === $lt['total'] && array_sum($lt['by_paid_from']) === $lt['total']);
    }
    $check('the expenses list: the three months add up to May to July', $list['2027-05']['total'] + $list['2027-06']['total'] + $list['2027-07']['total'] === $list['2027-05-to-07']['total']);
    $csv = [];
    foreach ($D['expenses'] as $k => $d) {
        $vd = $voidOf($k, null);
        $receiptCount = count(array_filter($D['receipts'], static fn (array $r): bool => $r['document'] === $k));
        foreach ($d['lines'] as $l) {
            $csv[] = [
                'date' => $d['date'], 'id' => $docLabel($k), 'kind' => $d['kind'], 'reference' => $d['reference'], 'vendor' => $cname($d['contact']), 'paid_from' => $acctLabel($d['account']),
                'account_code' => $l['account'], 'account_name' => $accounts[$l['account']]['name'], 'line_amount' => $d['kind'] === 'vendor_refund' ? -$l['amount'] : $l['amount'],
                'line_memo' => $l['memo'], 'receipt_count' => $receiptCount, 'void_date' => $vd['date'] ?? null,
            ];
        }
    }
    usort($csv, static fn (array $a, array $b): int => [$a['date'], (int) substr($a['id'], strrpos($a['id'], ' ') + 1)] <=> [$b['date'], (int) substr($b['id'], strrpos($b['id'], ' ') + 1)]);
    $check('the CSV\'s lines not void add up to the list\'s total for May to July', array_sum(array_map(static fn (array $r): int => $r['void_date'] === null ? $r['line_amount'] : 0, $csv)) === $list['2027-05-to-07']['total']);
    $moneyOut = [];
    foreach (['2027-05', '2027-06', '2027-07'] as $m) {
        $moneyOut[$m] = $list[$m]['total'];
    }

    // Paid to vendors in a year, from the documents; a second way from the money lines of their entries.
    $paidToVendors = [];
    foreach ($x['report_dates']['paid_to_vendors_years'] as $yr) {
        $from = $yr.'-01-01';
        $to = $yr.'-12-31';
        $rows = [];
        foreach ($listed($from, $to) as $d) {
            $vk = $d['contact'] === null ? 'No vendor' : $cname($d['contact']);
            $col = $accounts[$d['account']]['subtype'] === 'credit_card' ? 'by_card' : 'by_bank';
            $rows[$vk] ??= ['by_bank' => 0, 'by_card' => 0, 'total' => 0];
            $rows[$vk][$col] += $signed($d);
            $rows[$vk]['total'] += $signed($d);
        }
        uksort($rows, static fn (string $a, string $b): int => [$a === 'No vendor', $a] <=> [$b === 'No vendor', $b]);
        $second = [];
        foreach ($entries as $e) {
            $src = $e['kind'] === 'reversal' ? $entries[$e['reverses']] : $e;
            if (! in_array($src['kind'], ['expense', 'vendor_refund', 'sales_tax_payment'], true) || $e['date'] < $from || $e['date'] > $to) {
                continue;
            }
            // A void cancels its document only when both fall in the year; here every void does.
            $vk = $src['lines'][0]['contact'] === null ? 'No vendor' : $cname($src['lines'][0]['contact']);
            $second[$vk] = ($second[$vk] ?? 0) - $e['lines'][0]['amount'];
        }
        $second = array_filter($second);
        $firstWay = array_filter(array_map(static fn (array $r): int => $r['total'], $rows));
        ksort($second);
        ksort($firstWay);
        $check("paid to vendors in $yr: the documents agree with the money lines of their entries and voids", $firstWay === $second);
        $paidToVendors[(string) $yr] = ['from' => $from, 'as_of' => $yr === 2027 ? '2027-07-31' : $to, 'rows' => $rows, 'totals' => ['by_bank' => array_sum(array_column($rows, 'by_bank')), 'by_card' => array_sum(array_column($rows, 'by_card')), 'total' => array_sum(array_column($rows, 'total'))], 'journal_entries_counted' => false];
    }
    // The vendor's page, May to July; a second way from the ledger lines naming the vendor (money lines left out).
    $vendorPages = [];
    $pf = $lrx['from'];
    $pt = $lrx['to'];
    foreach ($contacts as $ck => $c) {
        if (! ($c['is_vendor'] ?? false)) {
            continue;
        }
        $docs = array_filter($D['expenses'], static fn (array $d): bool => $d['contact'] === $ck && $d['date'] >= $pf && $d['date'] <= $pt);
        $byAccount = [];
        foreach ($docs as $k => $d) {
            if ($voidOf($k, null) !== null) {
                continue;
            }
            foreach ($d['lines'] as $l) {
                $byAccount[$l['account']] = ($byAccount[$l['account']] ?? 0) + ($d['kind'] === 'vendor_refund' ? -$l['amount'] : $l['amount']);
            }
        }
        $fromLedger = [];
        foreach ($allLines as $l) {
            if ($l['contact'] === $ck && $l['date'] >= $pf && $l['date'] <= $pt && ! $isMoneySubtype($l['account']) && $entries[$l['entry']]['kind'] !== 'journal') {
                $fromLedger[$l['account']] = ($fromLedger[$l['account']] ?? 0) + $l['amount'];
            }
        }
        $byAccount = array_filter($byAccount);
        $fromLedger = array_filter($fromLedger);
        ksort($byAccount, SORT_STRING);
        ksort($fromLedger, SORT_STRING);
        $check('vendor page of '.$ck.': totals by account from its documents equal the ledger lines naming it', $byAccount === $fromLedger);
        $payables = $byContact($allLines, $pt, $AP, -1)['by_contact'][$c['name']] ?? 0;
        $page = [
            'name' => $c['name'], 'default_account' => isset($defaultAccount[$ck]) ? $acctLabel($defaultAccount[$ck]) : null,
            'totals_by_account' => array_combine(array_map($acctLabel, array_map('strval', array_keys($byAccount))), array_values($byAccount)),
            'total' => array_sum($byAccount),
            'documents' => array_values(array_map(static fn (array $d): array => ['document' => $docLabel($d['key']), 'date' => $d['date'], 'amount' => $signed($d), 'void' => $voidOf($d['key'], null)['date'] ?? null], $docs)),
            'payables_owed' => $payables,
            'paid_this_year' => $paidToVendors['2027']['rows'][$c['name']]['total'] ?? 0,
            'paid_last_year' => $paidToVendors['2026']['rows'][$c['name']]['total'] ?? 0,
        ];
        $vendorPages[$c['name']] = $page;
    }
    ksort($vendorPages);

    // ---------------------------------------------------------------- out
    $docOut = static function (string $k) use (&$D, &$entries, $voidOf, $docLabel, $cname, $acctLabel, $voidOut): array {
        $d = $D['expenses'][$k];

        return [
            'id' => $d['id'], 'key' => $k, 'label' => $docLabel($k), 'kind' => $d['kind'], 'date' => $d['date'], 'recorded_on' => $d['recorded_on'],
            'vendor' => $cname($d['contact']), ($d['kind'] === 'vendor_refund' ? 'paid_into' : 'paid_from') => $acctLabel($d['account']),
            'method' => $d['method'], 'reference' => $d['reference'], 'memo' => $d['memo'], 'amount' => $d['amount'],
            'lines' => array_map(static fn (array $l): array => ['line_no' => $l['line_no'], 'account' => $l['account'], 'amount' => $l['amount'], 'memo' => $l['memo']], $d['lines']),
            'refunds' => $d['refunds'] === null ? null : $docLabel($d['refunds']),
            'tax_from' => $d['tax_from'], 'tax_to' => $d['tax_to'], 'tax_paid_over' => $d['tax_paid_over'],
            'copied_from' => $d['copied_from'] === null ? null : $docLabel($d['copied_from']),
            'copied_to' => array_values(array_map(static fn (array $q): string => $docLabel($q['key']), array_filter($D['expenses'], static fn (array $q): bool => $q['copied_from'] === $k))),
            'refunded_by' => array_values(array_map(static fn (array $q): string => $docLabel($q['key']), array_filter($D['expenses'], static fn (array $q): bool => $q['refunds'] === $k))),
            'entry' => $entries[$d['entry']]['number'], 'void' => $voidOut($voidOf($k, null)),
            'receipts' => array_values(array_map(static fn (array $r): int => $r['id'], array_filter($D['receipts'], static fn (array $r): bool => $r['document'] === $k))),
            'request_key' => $d['request_key'],
        ];
    };
    $newInvoices = array_filter($D['invoices'], static fn (array $i): bool => $i['kind'] === 'invoice' && $i['id'] > $x['continues']['rows_before']['invoices']);
    $invoicesOut = array_values(array_map(static function (array $inv) use (&$entries, $cname, $voidOf, $openBalance, $perDay, $voidOut): array {
        $changes = [];
        $prev = null;
        foreach ($perDay as $d) {
            if ($inv['issue_date'] > $d) {
                continue;
            }
            $ob = $openBalance($inv['key'], $d);
            if ($ob !== $prev) {
                $changes[$d] = $ob;
                $prev = $ob;
            }
        }

        return [
            'id' => $inv['id'], 'key' => $inv['key'], 'kind' => $inv['kind'], 'number' => $inv['number'], 'customer' => $cname($inv['contact']),
            'issue_date' => $inv['issue_date'], 'due_date' => $inv['due_date'], 'terms_days' => $inv['terms_days'], 'draft' => $inv['draft'], 'copied_from' => null,
            'bill_to_name' => $inv['bill_to_name'], 'bill_to_address' => $inv['bill_to_address'], 'bill_to_email' => $inv['bill_to_email'],
            'seller_name' => $inv['seller_name'], 'seller_address' => $inv['seller_address'],
            'tax_rate_name' => $inv['tax_rate_name'], 'tax_rate_millionths' => $inv['tax_rate_millionths'], 'tax_exempt' => $inv['tax_exempt'], 'tax_exempt_note' => $inv['tax_exempt_note'],
            'lines' => $inv['lines'], 'subtotal' => $inv['subtotal'], 'taxable' => $inv['taxable'], 'exempt' => $inv['exempt'], 'non_taxable' => $inv['non_taxable'], 'tax' => $inv['tax'], 'total' => $inv['total'],
            'entry' => $entries[$inv['entry']]['number'], 'void' => $voidOut($voidOf($inv['key'], null)), 'open_balance_from' => $changes,
        ];
    }, $newInvoices));
    $newPayments = array_filter($D['payments'], static fn (array $p): bool => $p['id'] > $x['continues']['rows_before']['customer_payments']);
    $first = reset($newEntries);
    $last = end($newEntries);
    $kinds = array_count_values(array_column($D['expenses'], 'kind'));
    $newVoids = array_filter($D['voids'], static fn (array $q): bool => $q['id'] > $x['continues']['rows_before']['voids']);

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from expenses.json, ../LarkspurInvoicing/invoicing.json and ../LarkspurYear/year.json: Larkspur Piano Service\'s money out, May to July 2027, continuing the invoicing and ledger fixtures. Amounts in cents. Statements show an amount on its account\'s normal side; a negative amount is shown in brackets. Not edited by hand.',
        'counts' => [
            'entries_before' => $invCount,
            'entries_posted' => count($newEntries),
            'entries' => count($entries),
            'first_new_entry' => $first['number'],
            'last_new_entry' => $last['number'],
            'by_kind' => array_count_values(array_column($newEntries, 'kind')),
            'expense_rows' => count($D['expenses']),
            'expense_rows_by_kind' => ['expense' => $kinds['expense'] ?? 0, 'vendor_refund' => $kinds['vendor_refund'] ?? 0, 'sales_tax_payment' => $kinds['sales_tax_payment'] ?? 0],
            'copies' => count(array_filter($D['expenses'], static fn (array $d): bool => $d['copied_from'] !== null)),
            'transfers' => count($D['transfers']),
            'voids' => count($newVoids),
            'receipts' => count($D['receipts']),
            'invoices_issued' => count($newInvoices),
            'customer_payments' => count($newPayments),
            'lock_changes' => count($x['lock_changes']),
            'not_posted' => count($notPosted),
            'not_posted_refused' => count(array_filter($notPosted, static fn (array $n): bool => $n['outcome'] === 'refused')),
            'earlier_figures_compared' => $compared,
        ],
        'numbering' => [
            'journal' => ['count' => count($jNums), 'first' => $jNums[0], 'last' => end($jNums), 'this_period' => [$first['number'], $last['number']]],
            'invoice' => ['this_period' => [$invNumber($D['issued']['invoice'][count($atApril['issued']['invoice'])]), $invNumber(end($D['issued']['invoice']))], 'last' => $invNumber(end($D['issued']['invoice']))],
            'expense_ids' => [1, $D['ids']['expenses']],
            'transfer_ids' => [1, $D['ids']['transfers']],
            'void_ids' => [min(array_column($newVoids, 'id')), max(array_column($newVoids, 'id'))],
            'receipt_ids' => [1, $D['ids']['receipts']],
            'invoice_ids' => [min(array_column($newInvoices, 'id')), max(array_column($newInvoices, 'id'))],
            'customer_payment_ids' => [min(array_column($newPayments, 'id')), max(array_column($newPayments, 'id'))],
        ],
        'setup' => [
            'date' => $x['setup']['date'],
            'accounts_added' => array_map(static fn (array $a): string => $a['code'].' '.$a['name'], $x['setup']['new_accounts']),
            'vendors_added' => array_column($x['setup']['new_vendors'], 'name'),
            'default_accounts' => array_combine(array_map($cname, array_column($x['setup']['default_accounts'], 'vendor')), array_map($acctLabel, array_column($x['setup']['default_accounts'], 'account'))),
        ],
        'expenses' => array_values(array_map($docOut, array_keys($D['expenses']))),
        'transfers' => array_values(array_map(static fn (array $t): array => ['id' => $t['id'], 'key' => $t['key'], 'label' => 'Transfer '.$t['id'], 'date' => $t['date'], 'recorded_on' => $t['recorded_on'], 'from' => $acctLabel($t['from']), 'to' => $acctLabel($t['to']), 'amount' => $t['amount'], 'reference' => $t['reference'], 'memo' => $t['memo'], 'entry' => $entries[$t['entry']]['number'], 'void' => $voidOut($voidOf($t['key'], null)), 'request_key' => $t['request_key']], $D['transfers'])),
        'receipts' => array_values(array_map(static fn (array $r): array => ['id' => $r['id'], 'key' => $r['key'], 'document_type' => $r['document_type'], 'document_id' => $r['document_id'], 'document' => $docLabel($r['document']), 'name' => $r['name'], 'media_type' => $r['media_type'], 'size_offered' => $r['size_offered'], 'size_stored' => $r['size_stored'], 'drawn_again' => $r['drawn_again'], 'location_data_stored' => $r['location_data_stored'], 'attached_on' => $r['attached_on']], $D['receipts'])),
        'voids' => array_values(array_map(static fn (array $q): array => ['id' => $q['id'], 'key' => $q['key'], 'document_type' => $q['document_type'], 'document' => $docLabel($q['document']), 'date' => $q['date'], 'reason' => $q['reason'], 'reversal_entry' => $entries[$q['reversal_entry']]['number'], 'reverses' => $entries[$entries[$q['reversal_entry']]['reverses']]['number']], $newVoids)),
        'invoices' => $invoicesOut,
        'payments' => array_values(array_map(static fn (array $p): array => ['id' => $p['id'], 'key' => $p['key'], 'customer' => $cname($p['contact']), 'date' => $p['date'], 'amount' => $p['amount'], 'method' => $p['method'], 'reference' => $p['reference'], 'account' => $p['account'], 'kept_as_credit' => $p['keep_credit'], 'entry' => $entries[$p['entry']]['number'], 'void' => $voidOut($voidOf($p['key'], null)), 'applied_to' => array_values(array_map(static fn (array $a): array => ['invoice' => $D['invoices'][$a['invoice']]['number'], 'amount' => $a['amount']], array_filter($D['apps'], static fn (array $a): bool => $a['from'] === $p['key'])))], $newPayments)),
        'entries' => array_values(array_map(static fn (array $e): array => $moneyEntry($e, true) + ['document' => $e['document']], $newEntries)),
        'lock_changes' => array_slice($lockLog, count($y['lock_changes']) + count($v['lock_changes'])),
        'not_posted' => $notPosted,
        'expenses_list' => $list,
        'expenses_csv' => $csv,
        'money_out' => $moneyOut,
        'vendor_pages' => $vendorPages,
        'paid_to_vendors' => $paidToVendors,
        'card_balance_by_day' => $cardByDay,
        'money_accounts_by_day' => $moneyByDay,
        'sales_tax' => $tax,
        'trial_balances' => $tbs,
        'balance_sheets' => $bss,
        'retained_earnings' => $res,
        'income_statements' => $iss,
        'receivables' => $ar,
        'payables' => $ap,
        'ledgers' => [$lrx['from'].' to '.$lrx['to'] => $ledgers],
        'equation_by_day' => ['columns' => ['assets', 'liabilities', 'equity'], 'days' => array_map(static fn (array $q): array => $q['figures'], $eq)],
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})($larkspurExpensesYearDir, $larkspurExpensesInvoicingDir);

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspurExpenses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspurExpenses['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspurExpenses['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspurExpenses['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspurExpenses['checks']['total'].' checks, '.count($larkspurExpenses['checks']['failed'])." failed.\n";
}

return $larkspurExpenses;
