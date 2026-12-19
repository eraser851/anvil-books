<?php

/*
 * Larkspur Piano Service, February to April 2027: the invoicing fixture's
 * expected figures, worked out from invoicing.json and the ledger fixture
 * beside it (../LarkspurYear/year.json, whose expected.json is only compared
 * with, never used to work a figure). BOOKS_0.7_INVOICING_PLAN.md, section L.
 * The business and every figure are SYNTHETIC.
 *
 * Like the year's script, this one uses none of Books' classes and no
 * framework, so it cannot share a mistake with the engine it checks. Money is
 * whole cents in PHP integers and quantities are whole ten-thousandths; the
 * only divisions are the written roundings (a line, the tax, a split), each
 * done in integers, and no float appears.
 *
 *     php tests/Support/LarkspurInvoicing/expectations.php                  writes expected.json
 *     php tests/Support/LarkspurInvoicing/expectations.php --check          fails if expected.json is stale or a check fails
 *     php tests/Support/LarkspurInvoicing/expectations.php --year=DIR ...   reads the year's fixture from DIR
 *
 * Required from PHP, it returns the figures as an array.
 *
 * The rules (the invoicing plan's sections C to J on Tony's approval of V1 to
 * V24, on top of the framework plan's ledger rules, B1 to B8 of the year's
 * script, which this script works again for itself):
 *
 * - D1 A line's amount is quantity x unit price rounded to a whole cent, half
 *   away from zero; the subtotal adds the lines; the taxable amount adds the
 *   taxable lines (zero for an exempt customer, whose taxable lines are exempt
 *   sales); the tax is the taxable amount x the rate in millionths, rounded
 *   once per invoice, half up; the total is subtotal plus tax (section E).
 * - D2 An invoice uses the rate in force on its issue date; a credit note its
 *   invoice's rate, capped by the invoice's tax not yet credited (section D).
 * - D3 What each document posts, with its source, kind and date (section G);
 *   applications and carried-in items post nothing; a void is the reversal of
 *   the document's entry, dated in open books (section C).
 * - D4 Payments apply to the invoices chosen; a leftover is credit only when
 *   ticked; credit is applied later and refunded oldest first (by date, then
 *   the order recorded); a void releases what the document applied, on the
 *   void's date (section D). Over the open balance, over the credit and credit
 *   below zero are measured on the date of the change and on every later date.
 * - D5 An invoice's open balance on a date is its total less its applications
 *   dated on or before it; a customer's receivables are its open invoices,
 *   carried-in ones included, less its unapplied credit, carried-in credits
 *   included, and equal the receivables lines that name it (V9, section J).
 * - D6 Nothing is dated on or before the lock date; after the invoicing start
 *   date no journal entry posts to receivables (section G).
 * - D7 Aging, statements, the sales tax summary and the cash basis are worked
 *   from the documents and the applications (sections I, F; V17).
 *
 * Every invariant is checked here, not assumed; a failed check is listed in
 * expected.json under "checks".
 */

$larkspurInvoicingYearDir = __DIR__.'/../LarkspurYear'; // The one place that says where the year's fixture is.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--year=')) {
            $larkspurInvoicingYearDir = substr($arg, 7);
        }
    }
}

$larkspurInvoicing = (static function (string $yearDir): array {
    $read = static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $y = $read($yearDir.'/year.json');
    $old = $read($yearDir.'/expected.json'); // Compared with at the end; never used to work a figure.
    $v = $read(__DIR__.'/invoicing.json');
    $conv = $v['conventions'];
    $setup = $v['setup'];

    $checks = [];
    $check = static function (string $name, bool $ok) use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok];
    };

    // ---------------------------------------------------------------- arithmetic
    $roundDiv = static function (int $n, int $d): int {
        // n / d rounded to a whole number, half away from zero (d > 0).
        $a = intdiv(abs($n) * 2 + $d, 2 * $d);

        return $n < 0 ? -$a : $a;
    };
    $qty = static function (string $q): ?int {
        // A quantity "2.2500" as whole ten-thousandths, or null if it is not written with four places.
        if (preg_match('/^(-?)([0-9]{1,10})\.([0-9]{4})$/', $q, $m) !== 1) {
            return null;
        }
        $n = (int) $m[2] * 10000 + (int) $m[3];

        return $m[1] === '-' ? -$n : $n;
    };
    $utc = new DateTimeZone('UTC');
    $day = static fn (string $d): DateTimeImmutable => new DateTimeImmutable($d, $utc);
    $addDays = static fn (string $d, int $n): string => $day($d)->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d');
    $daysBetween = static fn (string $from, string $to): int => (int) $day($from)->diff($day($to))->format('%r%a');
    $isMonthEnd = static fn (string $d): bool => $day($d)->format('t') === substr($d, 8, 2);
    $days = static function (string $from, string $to) use ($addDays): array {
        $out = [];
        for ($d = $from; $d <= $to; $d = $addDays($d, 1)) {
            $out[] = $d;
        }

        return $out;
    };

    // ---------------------------------------------------------------- the chart and contacts
    $accounts = [];
    foreach ($y['accounts'] as $a) {
        $accounts[$a['code']] = $a;
    }
    foreach ($setup['new_accounts'] as $a) {
        $check('new account '.$a['code'].' is not in the year\'s chart', ! isset($accounts[$a['code']]));
        $accounts[$a['code']] = $a;
    }
    ksort($accounts, SORT_STRING);
    $roleAccount = [];
    foreach ($accounts as $code => $a) {
        if (($a['role'] ?? null) !== null) {
            $check('one account for the role '.$a['role'], ! isset($roleAccount[$a['role']]));
            $roleAccount[$a['role']] = (string) $code;
        }
    }
    $AR = $roleAccount['receivables'];
    $TAX = $roleAccount['sales_tax_payable'];
    $typeOf = static fn (string $code): string => $accounts[$code]['type'];
    $isPl = static fn (string $code): bool => in_array($accounts[$code]['type'], ['income', 'expense'], true);
    $contacts = [];
    foreach ($y['contacts'] as $c) {
        $contacts[$c['key']] = $c;
    }
    $cname = static fn (?string $k): ?string => $k === null ? null : $contacts[$k]['name'];
    $customers = [];
    foreach ($setup['customers'] as $c) {
        $check('customer '.$c['contact'].' is a contact marked as a customer', ($contacts[$c['contact']]['is_customer'] ?? false) === true);
        $check('customer '.$c['contact'].' has an exemption note only when exempt, of at most 200 characters', ($c['tax_exempt_note'] !== null) === $c['tax_exempt'] && strlen((string) $c['tax_exempt_note']) <= 200);
        $customers[$c['contact']] = $c;
    }
    // The business's address and the customers' addresses and emails, entered at setup and kept by every document.
    $business = $setup['business'];
    $check('the business keeps the year\'s name and has an address', $business['name'] === $y['business']['name'] && trim($business['address']) !== '' && strlen($business['name']) <= 150 && strlen($business['address']) <= 500);
    $details = [];
    foreach ($setup['contact_details'] as $cd) {
        $check('contact details for '.$cd['contact'].': a customer, an address, an email ending in .test', isset($customers[$cd['contact']]) && ! isset($details[$cd['contact']]) && trim($cd['address']) !== '' && preg_match('/^[a-z0-9.\-]+@[a-z0-9\-]+(\.[a-z0-9\-]+)*\.test$/', $cd['email']) === 1);
        $details[$cd['contact']] = $cd;
    }
    $check('every customer has contact details', count($details) === count($customers));
    $copies = static function (string $contact) use ($cname, $details, $business, $customers): array {
        return [
            'bill_to_name' => $cname($contact), 'bill_to_address' => $details[$contact]['address'], 'bill_to_email' => $details[$contact]['email'],
            'seller_name' => $business['name'], 'seller_address' => $business['address'],
            'tax_exempt_note' => $customers[$contact]['tax_exempt'] ? $customers[$contact]['tax_exempt_note'] : null,
        ];
    };
    $items = array_column($setup['items'], null, 'key');
    foreach ($items as $it) {
        $check('item '.$it['key'].' posts to an income account', ($accounts[$it['account']]['type'] ?? null) === 'income');
    }
    $start = $setup['invoicing_start_date'];
    $booksStart = $y['business']['books_start'];
    $fyStartMonth = $y['business']['fiscal_year_start_month'];
    $fyStart = static function (string $date) use ($fyStartMonth): string {
        $yr = (int) substr($date, 0, 4);
        if ((int) substr($date, 5, 2) < $fyStartMonth) {
            $yr--;
        }

        return sprintf('%04d-%02d-01', $yr, $fyStartMonth);
    };

    // ---------------------------------------------------------------- the ledger: posting and reversal
    $entries = [];
    $bySource = [];
    $seqNext = [];
    $seqDefs = $y['conventions']['sequences'];
    $seqForKind = $y['conventions']['sequence_for_kind'] + $conv['sequence_for_kind'];
    $lock = null;
    $contactRequired = array_map(static fn (string $r): string => $roleAccount[$r], $y['conventions']['contact_required_on_role_accounts']);

    // The rules a posting breaks (the framework's section E), from the state it is posted in.
    $ledgerWhy = static function (string $kind, string $date, string $postedOn, ?array $lines, ?array $reversed, ?string $lock) use ($accounts, $booksStart, $contactRequired, $AR, $start): array {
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
            if (array_sum(array_column($lines, 'amount')) !== 0) {
                $why[] = 'unbalanced';
            }
            foreach ($lines as $l) {
                if ($l['amount'] === 0) {
                    $why[] = 'zero_amount';
                }
                if (! isset($accounts[$l['account']])) {
                    $why[] = 'unknown_account';
                } elseif (($accounts[$l['account']]['retired_on'] ?? null) !== null && $accounts[$l['account']]['retired_on'] <= $postedOn) {
                    $why[] = 'retired_account';
                } elseif (($accounts[$l['account']]['added_on'] ?? null) !== null && $accounts[$l['account']]['added_on'] > $postedOn) {
                    $why[] = 'unknown_account';
                }
                if (in_array($l['account'], $contactRequired, true) && ($l['contact'] ?? null) === null) {
                    $why[] = 'contact_required';
                }
                if ($kind === 'journal' && $l['account'] === $AR && $date >= $start) {
                    $why[] = 'journal_to_receivables';
                }
            }
            if ($kind !== 'opening' && $date < $booksStart) {
                $why[] = 'before_books_start';
            }
        }
        if ($lock !== null && $date <= $lock) {
            $why[] = 'date_in_closed_books';
        }

        return array_values(array_unique($why));
    };

    $post = static function (string $kind, string $date, string $postedOn, array $source, string $memo, ?array $lines, ?int $reverses, ?string $key, ?string $document) use (&$entries, &$bySource, &$seqNext, &$lock, $seqDefs, $seqForKind, $ledgerWhy, $check): int {
        $reversed = $reverses === null ? null : $entries[$reverses];
        $why = $ledgerWhy($kind, $date, $postedOn, $lines, $reversed, $lock);
        $check('entry '.($key ?? $kind).' breaks no ledger rule when posted', $why === []);
        if ($kind === 'reversal') {
            $lines = array_map(static fn (array $l): array => ['account' => $l['account'], 'amount' => -$l['amount'], 'contact' => $l['contact']], $reversed['lines']);
        }
        $id = count($entries) + 1;
        $seq = $seqForKind[$kind];
        $s = $seqDefs[$seq];
        $check('sequence '.$seq.' does not restart each year', $s['yearly_reset'] === false);
        $n = $seqNext[$seq] = ($seqNext[$seq] ?? 0) + 1;
        $srcKey = $source['type'].'#'.$source['id'].'#'.$source['event'];
        $check('entry '.($key ?? $id).' has a source event not posted before', ! isset($bySource[$srcKey]));
        $bySource[$srcKey] = $id;
        $out = [];
        foreach (array_values($lines) as $i => $l) {
            $out[] = ['line_no' => $i + 1, 'account' => (string) $l['account'], 'amount' => $l['amount'], 'contact' => $l['contact'] ?? null];
        }
        $entries[$id] = [
            'id' => $id, 'key' => $key, 'number' => $s['prefix'].str_pad((string) $n, $s['padding'], '0', STR_PAD_LEFT), 'sequence' => $seq,
            'kind' => $kind, 'date' => $date, 'posted_on' => $postedOn, 'source' => $source, 'memo' => $memo,
            'reverses' => $reverses, 'reversed_by' => null, 'lines' => $out, 'document' => $document,
        ];
        if ($reverses !== null) {
            $entries[$reverses]['reversed_by'] = $id;
        }

        return $id;
    };

    // ---------------------------------------------------------------- the year, posted again from year.json
    $yearLockAfter = [];
    foreach ($y['lock_changes'] as $lc) {
        $yearLockAfter[$lc['after_entry']][] = $lc;
    }
    $yearByKey = [];
    $lockLog = [];
    foreach ($y['entries'] as $e) {
        $rev = isset($e['reverses']) ? $yearByKey[$e['reverses']] : null;
        $id = $post($e['kind'], $e['date'], $e['posted_on'], $e['source'], $e['memo'], $e['lines'] ?? null, $rev, $e['key'], null);
        $yearByKey[$e['key']] = $id;
        foreach ($yearLockAfter[$e['key']] ?? [] as $lc) {
            $lockLog[] = ['key' => $lc['key'], 'after_entry' => $entries[$id]['number'], 'changed_on' => $lc['changed_on'], 'kind' => $lc['kind'], 'closed_through_before' => $lock, 'closed_through' => $lc['closed_through'], 'fiscal_year' => $lc['fiscal_year'], 'reason' => $lc['reason']];
            $lock = $lc['closed_through'];
        }
    }
    $yearEntryCount = count($entries);
    $check('the year\'s fixture has the entries invoicing.json says it continues', $yearEntryCount === $v['continues']['entries_before'] && $entries[$yearEntryCount]['number'] === $v['continues']['last_entry_number']);
    $check('the books are closed through the date invoicing.json says when invoicing starts', $lock === $v['continues']['closed_through']);
    $journalDrafts = 0;
    foreach ($entries as $e) {
        if ($e['source']['type'] === 'journal_draft') {
            $journalDrafts = max($journalDrafts, $e['source']['id']);
        }
    }
    $check('the year used journal drafts 1 to '.$v['continues']['journal_drafts_before'], $journalDrafts === $v['continues']['journal_drafts_before']);

    // Receivables by contact from the ledger, on a date (null: everything posted so far).
    $arByContact = static function (?string $date, ?array $skip = null) use (&$entries, $AR): array {
        $out = [];
        foreach ($entries as $e) {
            if (($date !== null && $e['date'] > $date) || ($skip !== null && in_array($e['id'], $skip, true))) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] === $AR) {
                    $out[$l['contact']] = ($out[$l['contact']] ?? 0) + $l['amount'];
                }
            }
        }

        return array_filter($out, static fn (int $a): bool => $a !== 0);
    };

    // ---------------------------------------------------------------- the documents: state
    $S = [
        'invoices' => [], 'credit_notes' => [], 'payments' => [], 'refunds' => [], 'write_offs' => [], 'voids' => [],
        'carried_in_credits' => [], 'apps' => [], 'draws' => [], 'rates' => [], 'activity' => [], 'drafts' => [], 'request_keys' => [], 'ties' => [],
        'ids' => ['invoices' => 0, 'credit_notes' => 0, 'customer_payments' => 0, 'customer_refunds' => 0, 'write_offs' => 0, 'voids' => 0, 'applications' => 0],
        'recorded' => 0, // The order in which credit sources are recorded, across payments, credit notes and carried-in credits (oldest_first).
        'seq' => ['invoice' => $setup['sequences']['invoice']['next_number'], 'credit_note' => $setup['sequences']['credit_note']['next_number']],
        'issued_numbers' => ['invoice' => [], 'credit_note' => []],
    ];
    $docNumber = static function (string $seq, int $n) use ($setup): string {
        $s = $setup['sequences'][$seq];

        return $s['prefix'].str_pad((string) $n, $s['padding'], '0', STR_PAD_LEFT);
    };
    foreach ($setup['tax_rates'] as $r) {
        $S['rates'][] = $r;
    }
    foreach ($setup['carried_in'] as $ci) {
        $id = ++$S['ids']['invoices'];
        $S['invoices'][$ci['key']] = [
            'id' => $id, 'key' => $ci['key'], 'kind' => 'carried_in', 'number' => $ci['old_number'], 'contact' => $ci['contact'],
            'issue_date' => $ci['issue_date'], 'due_date' => $ci['due_date'], 'terms_days' => null, 'draft' => null, 'copied_from' => null,
            'tax_rate_name' => null, 'tax_rate_millionths' => null, 'tax_exempt' => $customers[$ci['contact']]['tax_exempt'], 'lines' => [],
            'subtotal' => $ci['amount'], 'taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0, 'total' => $ci['amount'], 'by_account' => [],
            'entry' => null, 'issued_on' => $setup['date'],
        ] + $copies($ci['contact']);
        $check('carried-in '.$ci['old_number'].' is dated before the invoicing start date', $ci['issue_date'] < $start && $ci['due_date'] >= $ci['issue_date'] && $ci['amount'] > 0);
    }
    // Carried-in credits: rows of the credit notes table of kind carried_in, numbered CI-0001 onwards (carried_in).
    $ciSeq = $setup['carried_in_credit_sequence'];
    $ciNext = $ciSeq['next_number'];
    foreach ($setup['carried_in_credits'] as $cc) {
        $id = ++$S['ids']['credit_notes'];
        $number = $ciSeq['prefix'].str_pad((string) $ciNext++, $ciSeq['padding'], '0', STR_PAD_LEFT);
        $S['carried_in_credits'][$cc['key']] = [
            'id' => $id, 'key' => $cc['key'], 'kind' => 'carried_in', 'number' => $number, 'contact' => $cc['contact'], 'date' => $cc['date'],
            'amount' => $cc['amount'], 'reason' => $cc['reason'], 'recorded' => ++$S['recorded'], 'tax_exempt' => $customers[$cc['contact']]['tax_exempt'],
            'entry' => null, 'issued_on' => $setup['date'],
        ] + $copies($cc['contact']);
        $check('carried-in credit '.$number.' is a customer\'s, dated before the invoicing start date, above zero', isset($customers[$cc['contact']]) && $cc['date'] < $start && $cc['amount'] > 0);
    }
    $check('the carried-in credits\' sequence does not restart each year and starts at 1', $ciSeq['yearly_reset'] === false && $ciSeq['next_number'] === 1);

    // Queries on the documents (D5). A date of null means everything recorded so far.
    $on = static fn (?string $limit, string $d): bool => $limit === null || $d <= $limit;
    $voidOf = static function (string $key, ?string $date) use (&$S, $on): ?array {
        foreach ($S['voids'] as $vd) {
            if ($vd['document'] === $key && $on($date, $vd['date'])) {
                return $vd;
            }
        }

        return null;
    };
    $applied = static function (string $inv, ?string $date) use (&$S, $on): int {
        $t = 0;
        foreach ($S['apps'] as $a) {
            if ($a['invoice'] === $inv && $on($date, $a['date'])) {
                $t += $a['amount'];
            }
        }

        return $t;
    };
    $openBalance = static function (string $inv, ?string $date) use (&$S, $voidOf, $applied): int {
        if ($voidOf($inv, $date) !== null) {
            return 0;
        }

        return $S['invoices'][$inv]['total'] - $applied($inv, $date);
    };
    $writeOffStands = static function (string $inv, ?string $date) use (&$S, $voidOf, $on): ?array {
        foreach ($S['write_offs'] as $k => $w) {
            if ($w['invoice'] === $inv && $on($date, $w['date']) && $voidOf($k, $date) === null) {
                return $w;
            }
        }

        return null;
    };
    // The customer's credit sources, oldest first (oldest_first: by date, then the order recorded), each with what is
    // unapplied on the date. $otherOrder turns the order around among sources of the same date, to show what the tie rule decides.
    $sources = static function (string $contact, ?string $date, bool $otherOrder = false) use (&$S, $on, $voidOf): array {
        $out = [];
        foreach (['payments' => 'payment', 'credit_notes' => 'credit_note', 'carried_in_credits' => 'carried_in_credit'] as $table => $type) {
            foreach ($S[$table] as $k => $doc) {
                $d = $doc['date'];
                if ($doc['contact'] !== $contact || ! $on($date, $d) || $voidOf($k, $date) !== null) {
                    continue;
                }
                $amount = $doc[$type === 'credit_note' ? 'total' : 'amount'];
                $used = 0;
                foreach ($S['apps'] as $a) {
                    if ($a['from_type'] === $type && $a['from'] === $k && $on($date, $a['date'])) {
                        $used += $a['amount'];
                    }
                }
                foreach ($S['draws'] as $dr) {
                    if ($dr['from'] === $k && $on($date, $dr['date'])) {
                        $used += $dr['amount'];
                    }
                }
                $out[] = ['type' => $type, 'key' => $k, 'date' => $d, 'id' => $doc['id'], 'recorded' => $doc['recorded'], 'amount' => $amount, 'unapplied' => $amount - $used];
            }
        }
        $sign = $otherOrder ? -1 : 1;
        usort($out, static fn (array $a, array $b): int => [$a['date'], $sign * $a['recorded']] <=> [$b['date'], $sign * $b['recorded']]);

        return $out;
    };
    $credit = static fn (string $contact, ?string $date): int => array_sum(array_column($sources($contact, $date), 'unapplied'));
    // The date of a change and every later date on which something is already recorded (measured_on_later_dates).
    $fromDate = static function (string $date, bool $laterToo) use (&$S): array {
        $ds = [$date => true];
        if ($laterToo) {
            foreach (['apps', 'draws', 'payments', 'credit_notes', 'refunds', 'write_offs', 'voids'] as $t) {
                foreach ($S[$t] as $x) {
                    if ($x['date'] > $date) {
                        $ds[$x['date']] = true;
                    }
                }
            }
            foreach ($S['invoices'] as $x) {
                if ($x['issue_date'] > $date) {
                    $ds[$x['issue_date']] = true;
                }
            }
        }
        $ds = array_keys($ds);
        sort($ds);

        return $ds;
    };
    $creditFrom = static fn (string $contact, string $date, bool $laterToo): int => min(array_map(static fn (string $d): int => $credit($contact, $d), $fromDate($date, $laterToo)));
    $openFrom = static fn (string $inv, string $date, bool $laterToo): int => min(array_map(static fn (string $d): int => $openBalance($inv, $d), $fromDate($date, $laterToo)));
    $arFromDocuments = static function (?string $date) use (&$S, $openBalance, $credit, $customers, $on): array {
        $out = [];
        foreach ($customers as $k => $c) {
            $t = 0;
            foreach ($S['invoices'] as $ik => $inv) {
                if ($inv['contact'] === $k && $on($date, $inv['issue_date'])) {
                    $t += $openBalance($ik, $date);
                }
            }
            $t -= $credit($k, $date);
            if ($t !== 0) {
                $out[$k] = $t;
            }
        }

        return $out;
    };
    $rateOn = static function (string $date, string $doneOn) use (&$S): ?array {
        $best = null;
        foreach ($S['rates'] as $r) {
            if ($r['starts_on'] <= $date && $r['entered_on'] <= $doneOn && ($best === null || $r['starts_on'] > $best['starts_on'])) {
                $best = $r;
            }
        }

        return $best;
    };

    // ---------------------------------------------------------------- the arithmetic (D1, D2)
    $workLines = static function (array $lines) use ($qty, $roundDiv, $accounts, $items, $check): array {
        $why = [];
        $out = [];
        foreach ($lines as $i => $l) {
            $q = $qty($l['quantity']);
            if ($q === null) {
                $why[] = 'quantity_not_above_zero';

                continue;
            }
            if ($q <= 0) {
                $why[] = 'quantity_not_above_zero';
            }
            if (($accounts[$l['account']]['type'] ?? null) !== 'income') {
                $why[] = 'account_not_income';
            }
            $amount = $roundDiv($q * $l['unit_price'], 10000);
            // The same amount a second way: whole units exactly, then only the fraction rounded.
            $second = intdiv($q, 10000) * $l['unit_price'] + $roundDiv(($q % 10000) * $l['unit_price'], 10000);
            $check('line amount '.$l['quantity'].' x '.$l['unit_price'].' is the same worked two ways', $amount === $second);
            if ($amount === 0) {
                $why[] = 'zero_line';
            }
            if ($l['item'] !== null) {
                $it = $items[$l['item']] ?? null;
                $check('line "'.$l['description'].'" keeps its item\'s account and taxable choice, and its price unless priced each time', $it !== null && $it['account'] === $l['account'] && $it['taxable'] === $l['taxable'] && ($it['unit_price'] === 0 || $it['unit_price'] === $l['unit_price']));
            }
            $out[] = ['line_no' => $i + 1, 'item' => $l['item'], 'description' => $l['description'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'amount' => $amount, 'account' => $l['account'], 'taxable' => $l['taxable']];
        }
        if ($lines === []) {
            $why[] = 'no_lines';
        }

        return [$out, $why];
    };
    $taxOf = static function (int $taxable, int $millionths) use ($roundDiv, $check): int {
        $tax = $roundDiv($taxable * $millionths, 1000000);
        // A second way: the tax is the exact product to within half a cent, and a tie went up.
        $diff = $tax * 1000000 - $taxable * $millionths;
        $check('tax on '.$taxable.' at '.$millionths.' millionths is within half a cent of the exact figure, ties up', ($diff > -500000 && $diff < 500000) || $diff === 500000);

        return $tax;
    };
    $totals = static function (array $lines, bool $exempt, ?int $millionths, ?int $taxCap = null, ?int $taxableLeft = null) use ($taxOf): array {
        $sub = $taxableLines = 0;
        $byAccount = [];
        foreach ($lines as $l) {
            $sub += $l['amount'];
            if ($l['taxable']) {
                $taxableLines += $l['amount'];
            }
            $byAccount[$l['account']] = ($byAccount[$l['account']] ?? 0) + $l['amount'];
        }
        ksort($byAccount, SORT_STRING);
        $taxable = $exempt ? 0 : $taxableLines;
        $tax = 0;
        if ($taxable !== 0 && $millionths !== null) {
            $tax = $taxOf($taxable, $millionths);
            if ($taxCap !== null) {
                $tax = $taxable === $taxableLeft ? $taxCap : min($tax, $taxCap);
            }
        }

        return ['subtotal' => $sub, 'taxable' => $taxable, 'exempt' => $exempt ? $taxableLines : 0, 'non_taxable' => $sub - $taxableLines, 'tax' => $tax, 'total' => $sub + $tax, 'by_account' => array_map('intval', $byAccount)];
    };

    // ---------------------------------------------------------------- the rules each action must keep (D4, D6)
    $whyDate = static function (string $date) use (&$lock, $start): array {
        $why = [];
        if ($lock !== null && $date <= $lock) {
            $why[] = 'date_in_closed_books';
        }
        if ($date < $start) {
            $why[] = 'before_invoicing_start';
        }

        return $why;
    };
    $whyInvoice = static function (array $ev) use ($whyDate, $workLines, $totals, $rateOn, $customers, $contacts, $setup): array {
        $why = $whyDate($ev['date']);
        if (! isset($customers[$ev['contact']]) || ! $contacts[$ev['contact']]['is_customer']) {
            $why[] = 'not_a_customer';
        }
        [$lines, $lw] = $workLines($ev['lines']);
        $why = array_merge($why, $lw);
        $exempt = $customers[$ev['contact']]['tax_exempt'];
        $rate = $rateOn($ev['date'], $ev['done_on'] ?? $ev['date']);
        $t = $totals($lines, $exempt, $rate['rate_millionths'] ?? null);
        if ($t['taxable'] > 0 && $rate === null) {
            $why[] = 'no_tax_rate';
        }
        if ($t['total'] <= 0) {
            $why[] = 'total_not_above_zero';
        }
        if ($t['taxable'] < 0) {
            $why[] = 'taxable_below_zero';
        }
        $terms = $customers[$ev['contact']]['terms_days'] ?? $setup['default_terms_days'];
        $due = $ev['due_date'] ?? null;
        if ($due !== null && $due < $ev['date']) {
            $why[] = 'due_before_issue';
        }

        return [array_values(array_unique($why)), $lines, $t, $rate, $terms, $exempt];
    };
    // $laterToo: measured on the date of the change and every later date (measured_on_later_dates); false: on its date alone.
    $whyApplications = static function (string $contact, string $date, array $apps, ?string $fromDate, bool $laterToo = true) use (&$S, $openFrom, $voidOf, $writeOffStands): array {
        $why = [];
        $want = [];
        foreach ($apps as $a) {
            $inv = $S['invoices'][$a['invoice']] ?? null;
            if ($inv === null || $inv['contact'] !== $contact) {
                $why[] = 'invoice_other_customer';

                continue;
            }
            if ($a['amount'] <= 0) {
                $why[] = 'amount_not_above_zero';
            }
            if ($voidOf($a['invoice'], null) !== null) {
                $why[] = 'invoice_void';
            }
            if ($writeOffStands($a['invoice'], null) !== null) {
                $why[] = 'write_off_stands';
            }
            $want[$a['invoice']] = ($want[$a['invoice']] ?? 0) + $a['amount'];
            if ($want[$a['invoice']] > $openFrom($a['invoice'], $date, $laterToo)) {
                $why[] = 'application_over_open_balance';
            }
            if ($date < $inv['issue_date'] || ($fromDate !== null && $date < $fromDate)) {
                $why[] = 'application_before_document_date';
            }
        }

        return $why;
    };
    $whyPayment = static function (array $p, bool $laterToo = true) use ($whyDate, $whyApplications, $accounts): array {
        $why = $whyDate($p['date']);
        if ($p['amount'] <= 0) {
            $why[] = 'amount_not_above_zero';
        }
        if (($accounts[$p['account']]['subtype'] ?? null) !== 'bank') {
            $why[] = 'account_not_bank';
        }
        $why = array_merge($why, $whyApplications($p['contact'], $p['date'], $p['applications'], $p['date'], $laterToo));
        $sum = array_sum(array_column($p['applications'], 'amount'));
        if ($sum > $p['amount']) {
            $why[] = 'applications_over_payment';
        } elseif ($sum < $p['amount'] && ! $p['keep_credit']) {
            $why[] = 'leftover_not_kept_as_credit';
        }

        return array_values(array_unique($why));
    };
    $whyApplyCredit = static function (array $ac, bool $laterToo = true) use ($whyDate, $whyApplications, $creditFrom, $sources): array {
        $why = $whyDate($ac['date']);
        $oldest = null;
        foreach ($sources($ac['contact'], $ac['date']) as $s) {
            if ($s['unapplied'] > 0) {
                $oldest ??= $s['date'];
            }
        }
        $why = array_merge($why, $whyApplications($ac['contact'], $ac['date'], $ac['applications'], $oldest, $laterToo));
        $sum = array_sum(array_column($ac['applications'], 'amount'));
        if ($sum > $creditFrom($ac['contact'], $ac['date'], $laterToo)) {
            $why[] = 'application_over_credit';
        }

        return array_values(array_unique($why));
    };
    $whyRefund = static function (array $r, bool $laterToo = true) use ($whyDate, $creditFrom, $accounts): array {
        $why = $whyDate($r['date']);
        if ($r['amount'] <= 0) {
            $why[] = 'amount_not_above_zero';
        }
        if (($accounts[$r['account']]['subtype'] ?? null) !== 'bank') {
            $why[] = 'account_not_bank';
        }
        if ($r['amount'] > $creditFrom($r['contact'], $r['date'], $laterToo)) {
            $why[] = 'refund_over_credit';
        }

        return array_values(array_unique($why));
    };
    $whyCreditNote = static function (array $cn) use (&$S, $whyDate, $workLines, $totals, $voidOf, $writeOffStands): array {
        $why = $whyDate($cn['date']);
        $inv = $S['invoices'][$cn['invoice']];
        if ($inv['kind'] !== 'invoice' || $voidOf($cn['invoice'], null) !== null) {
            $why[] = 'invoice_void';
        }
        if ($writeOffStands($cn['invoice'], null) !== null) {
            $why[] = 'write_off_stands';
        }
        if ($cn['date'] < $inv['issue_date']) {
            $why[] = 'application_before_document_date';
        }
        [$lines, $lw] = $workLines($cn['lines']);
        $why = array_merge($why, $lw);
        $earlier = ['total' => 0, 'tax' => 0, 'taxable' => 0];
        foreach ($S['credit_notes'] as $k => $c) {
            if ($c['invoice'] === $cn['invoice'] && $voidOf($k, null) === null) {
                $earlier['total'] += $c['total'];
                $earlier['tax'] += $c['tax'];
                $earlier['taxable'] += $c['taxable'];
            }
        }
        $t = $totals($lines, $inv['tax_exempt'], $inv['tax_rate_millionths'], $inv['tax'] - $earlier['tax'], $inv['taxable'] - $earlier['taxable']);
        if ($t['total'] <= 0) {
            $why[] = 'total_not_above_zero';
        }
        if ($inv['total'] < $t['total'] + $earlier['total']) {
            $why[] = 'credit_note_over_invoice';
        }

        return [array_values(array_unique($why)), $lines, $t];
    };
    $docOf = static function (string $key) use (&$S): array {
        foreach (['invoices' => 'invoice', 'credit_notes' => 'credit_note', 'payments' => 'payment', 'refunds' => 'refund', 'write_offs' => 'write_off'] as $table => $type) {
            if (isset($S[$table][$key])) {
                return [$type, $S[$table][$key]];
            }
        }
        throw new RuntimeException('No document '.$key);
    };
    $whyVoid = static function (string $key, string $date, bool $laterToo = true) use (&$S, $whyDate, $docOf, $voidOf, $writeOffStands, $credit, $fromDate): array {
        [$type, $doc] = $docOf($key);
        $why = $whyDate($date);
        $docDate = $type === 'invoice' ? $doc['issue_date'] : $doc['date'];
        if ($date < $docDate) {
            $why[] = 'void_before_document_date';
        }
        if ($voidOf($key, null) !== null) {
            $why[] = 'already_void';
        }
        if ($type === 'invoice') {
            foreach ($S['credit_notes'] as $k => $c) {
                if ($c['invoice'] === $key && $voidOf($k, null) === null) {
                    $why[] = 'credit_note_names_invoice';
                }
            }
            if ($writeOffStands($key, null) !== null) {
                $why[] = 'write_off_stands';
            }
        }
        if ($type === 'payment') {
            // The customer's credit with the payment gone and what it applied released: on the void's date and every later date.
            foreach ($fromDate($date, $laterToo) as $d) {
                $appliedFrom = 0;
                foreach ($S['apps'] as $a) {
                    if ($a['from_type'] === 'payment' && $a['from'] === $key && $a['date'] <= $d) {
                        $appliedFrom += $a['amount'];
                    }
                }
                if ($credit($doc['contact'], $d) - ($doc['amount'] - $appliedFrom) < 0) {
                    $why[] = 'credit_below_zero';
                }
            }
        }

        return array_values(array_unique($why));
    };
    $whyWriteOff = static function (array $w) use (&$S, $whyDate, $voidOf, $writeOffStands, $openBalance, $accounts): array {
        $why = $whyDate($w['date']);
        $inv = $S['invoices'][$w['invoice']];
        if ($voidOf($w['invoice'], null) !== null) {
            $why[] = 'invoice_void';
        }
        if ($writeOffStands($w['invoice'], null) !== null) {
            $why[] = 'write_off_stands';
        }
        if ($openBalance($w['invoice'], null) <= 0) {
            $why[] = 'amount_not_above_zero';
        }
        $last = $inv['issue_date'];
        foreach ($S['apps'] as $a) {
            if ($a['invoice'] === $w['invoice']) {
                $last = max($last, $a['date']);
            }
        }
        if ($w['date'] < $last) {
            $why[] = 'write_off_date_too_early';
        }
        if (($accounts[$w['account']]['type'] ?? null) !== 'expense') {
            $why[] = 'account_not_expense';
        }

        return array_values(array_unique($why));
    };
    $whyJournal = static function (array $j) use ($ledgerWhy, &$lock): array {
        return $ledgerWhy('journal', $j['date'], $j['done_on'] ?? $j['date'], $j['lines'], null, $lock);
    };

    // ---------------------------------------------------------------- doing each action (D3, D4)
    $memo = static function (string $kind, array $vars) use ($conv): string {
        return strtr($conv['memos'][$kind], array_combine(array_map(static fn (string $k): string => '{'.$k.'}', array_keys($vars)), array_values($vars)));
    };
    $ref = static fn (array $p): string => ', '.$conv['method_labels'][$p['method']].($p['reference'] === null ? '' : ' '.$p['reference']);
    $addApp = static function (string $inv, string $fromType, string $from, int $amount, string $date, ?string $reason, ?int $releases = null) use (&$S): void {
        $S['apps'][] = ['id' => ++$S['ids']['applications'], 'invoice' => $inv, 'from_type' => $fromType, 'from' => $from, 'amount' => $amount, 'date' => $date, 'reason' => $reason, 'releases' => $releases];
    };
    $activity = static function (string $contact, string $date, ?int $entry, string $what, string $document, int $amount) use (&$S): void {
        $S['activity'][] = ['contact' => $contact, 'date' => $date, 'entry' => $entry, 'what' => $what, 'document' => $document, 'amount' => $amount];
    };
    $docLabel = static function (string $key) use (&$S, $docOf, $memo, $cname): string {
        [$type, $doc] = $docOf($key);

        return match ($type) {
            'invoice', 'credit_note' => $doc['number'],
            'payment' => $memo('payment_label', ['id' => (string) $doc['id'], 'customer' => $cname($doc['contact'])]),
            default => $type.' '.$doc['id'],
        };
    };

    $doInvoice = static function (array $ev, array $lines, array $t, ?array $rate, int $terms, bool $exempt) use (&$S, $post, $docNumber, $memo, $cname, $addDays, $AR, $TAX, $activity, $copies): void {
        $id = ++$S['ids']['invoices'];
        $n = $S['seq']['invoice']++;
        $number = $docNumber('invoice', $n);
        $S['issued_numbers']['invoice'][] = $n;
        $el = [['account' => $AR, 'amount' => $t['total'], 'contact' => $ev['contact']]];
        foreach ($t['by_account'] as $code => $amt) {
            if ($amt !== 0) {
                $el[] = ['account' => (string) $code, 'amount' => -$amt];
            }
        }
        if ($t['tax'] !== 0) {
            $el[] = ['account' => $TAX, 'amount' => -$t['tax']];
        }
        $entry = $post('invoice', $ev['date'], $ev['done_on'], ['type' => 'invoice', 'id' => $id, 'event' => 'issued'], $memo('invoice', ['number' => $number, 'customer' => $cname($ev['contact'])]), $el, null, $ev['key'], $number);
        $S['invoices'][$ev['key']] = [
            'id' => $id, 'key' => $ev['key'], 'kind' => 'invoice', 'number' => $number, 'contact' => $ev['contact'],
            'issue_date' => $ev['date'], 'due_date' => $ev['due_date'] ?? $addDays($ev['date'], $terms), 'terms_days' => $terms, 'draft' => $ev['draft'],
            'drafted_on' => $ev['drafted_on'] ?? $ev['date'], 'copied_from' => $ev['copied_from'] ?? null,
            'tax_rate_name' => $rate['name'] ?? null, 'tax_rate_millionths' => $rate['rate_millionths'] ?? null, 'tax_exempt' => $exempt, 'lines' => $lines,
            'entry' => $entry, 'issued_on' => $ev['done_on'],
        ] + $copies($ev['contact']) + $t;
        $S['drafts'][$ev['draft']] = $ev['key'];
        $activity($ev['contact'], $ev['date'], $entry, 'Invoice', $number, $t['total']);
    };
    $doPayment = static function (array $ev) use (&$S, $post, $memo, $cname, $ref, $AR, $addApp, $activity): void {
        $id = ++$S['ids']['customer_payments'];
        $entry = $post('customer_payment', $ev['date'], $ev['done_on'], ['type' => 'customer_payment', 'id' => $id, 'event' => 'received'], $memo('customer_payment', ['customer' => $cname($ev['contact']), 'ref' => $ref($ev)]), [
            ['account' => $ev['account'], 'amount' => $ev['amount']],
            ['account' => $AR, 'amount' => -$ev['amount'], 'contact' => $ev['contact']],
        ], null, $ev['key'], null);
        $S['payments'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'contact' => $ev['contact'], 'date' => $ev['date'], 'amount' => $ev['amount'], 'method' => $ev['method'], 'reference' => $ev['reference'], 'account' => $ev['account'], 'keep_credit' => $ev['keep_credit'], 'entry' => $entry, 'request_key' => $ev['key'], 'recorded' => ++$S['recorded']];
        $S['request_keys'][$ev['key']] = $ev['key'];
        foreach ($ev['applications'] as $a) {
            $addApp($a['invoice'], 'payment', $ev['key'], $a['amount'], $ev['date'], null);
        }
        $activity($ev['contact'], $ev['date'], $entry, 'Payment', 'Payment '.$id.$ref($ev), -$ev['amount']);
    };
    // Which credit each amount is drawn from, oldest first (customer_credit, oldest_first), worked without writing anything.
    // $amounts is a list of [what it is for, amount]; $otherOrder turns ties of the same date around.
    $planDraws = static function (string $contact, string $date, array $amounts, bool $otherOrder) use ($sources): array {
        $pool = $sources($contact, $date, $otherOrder);
        $plan = [];
        foreach ($amounts as [$for, $amount]) {
            foreach ($pool as $i => $s) {
                $use = min($pool[$i]['unapplied'], $amount);
                if ($use > 0) {
                    $plan[] = ['for' => $for, 'type' => $s['type'], 'key' => $s['key'], 'date' => $s['date'], 'amount' => $use];
                    $pool[$i]['unapplied'] -= $use;
                    $amount -= $use;
                }
            }
            $plan[] = ['for' => $for, 'type' => null, 'key' => null, 'date' => null, 'amount' => $amount]; // what no credit covered
        }

        return $plan;
    };
    $drawCredit = static function (array $ev, array $amounts) use (&$S, $planDraws, $check): array {
        $plan = $planDraws($ev['contact'], $ev['date'], $amounts, false);
        $other = $planDraws($ev['contact'], $ev['date'], $amounts, true);
        foreach ($plan as $p) {
            if ($p['key'] === null) {
                $check('event '.$ev['key'].' found enough credit, oldest first', $p['amount'] === 0);
            }
        }
        if ($plan !== $other) {
            // A tie: two credits of the same date, and the order recorded decides which is drawn.
            $S['ties'][] = ['event' => $ev['key'], 'type' => $ev['type'], 'date' => $ev['date'], 'contact' => $ev['contact'], 'by_the_rule' => $plan, 'in_the_other_order' => $other];
        }

        return array_values(array_filter($plan, static fn (array $p): bool => $p['key'] !== null));
    };
    $doApplyCredit = static function (array $ev) use ($addApp, $drawCredit): void {
        foreach ($drawCredit($ev, array_map(static fn (array $a): array => [$a['invoice'], $a['amount']], $ev['applications'])) as $p) {
            $addApp($p['for'], $p['type'], $p['key'], $p['amount'], $ev['date'], null);
        }
    };
    $doRefund = static function (array $ev) use (&$S, $post, $memo, $cname, $ref, $AR, $drawCredit, $activity): void {
        $id = ++$S['ids']['customer_refunds'];
        $entry = $post('customer_refund', $ev['date'], $ev['done_on'], ['type' => 'customer_refund', 'id' => $id, 'event' => 'paid'], $memo('customer_refund', ['customer' => $cname($ev['contact']), 'ref' => $ref($ev)]), [
            ['account' => $AR, 'amount' => $ev['amount'], 'contact' => $ev['contact']],
            ['account' => $ev['account'], 'amount' => -$ev['amount']],
        ], null, $ev['key'], null);
        foreach ($drawCredit($ev, [[$ev['key'], $ev['amount']]]) as $p) {
            $S['draws'][] = ['refund' => $ev['key'], 'from' => $p['key'], 'from_type' => $p['type'], 'amount' => $p['amount'], 'date' => $ev['date']];
        }
        $S['refunds'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'contact' => $ev['contact'], 'date' => $ev['date'], 'amount' => $ev['amount'], 'method' => $ev['method'], 'reference' => $ev['reference'], 'account' => $ev['account'], 'entry' => $entry];
        $activity($ev['contact'], $ev['date'], $entry, 'Refund', 'Refund '.$id.$ref($ev), $ev['amount']);
    };
    $doCreditNote = static function (array $ev, array $lines, array $t) use (&$S, $post, $docNumber, $memo, $cname, $AR, $TAX, $openBalance, $addApp, $activity, $copies): void {
        $inv = $S['invoices'][$ev['invoice']];
        $id = ++$S['ids']['credit_notes'];
        $n = $S['seq']['credit_note']++;
        $number = $docNumber('credit_note', $n);
        $S['issued_numbers']['credit_note'][] = $n;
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
        $entry = $post('credit_note', $ev['date'], $ev['done_on'], ['type' => 'credit_note', 'id' => $id, 'event' => 'issued'], $memo('credit_note', ['number' => $number, 'invoice' => $inv['number'], 'customer' => $cname($inv['contact'])]), $el, null, $ev['key'], $number);
        $toInvoice = min($t['total'], $openBalance($ev['invoice'], null));
        $S['credit_notes'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'number' => $number, 'contact' => $inv['contact'], 'invoice' => $ev['invoice'], 'date' => $ev['date'], 'reason' => $ev['reason'], 'tax_rate_name' => $inv['tax_rate_name'], 'tax_rate_millionths' => $inv['tax_rate_millionths'], 'tax_exempt' => $inv['tax_exempt'], 'lines' => $lines, 'entry' => $entry, 'recorded' => ++$S['recorded']] + $copies($inv['contact']) + $t;
        if ($toInvoice > 0) {
            $addApp($ev['invoice'], 'credit_note', $ev['key'], $toInvoice, $ev['date'], null);
        }
        $activity($inv['contact'], $ev['date'], $entry, 'Credit note', $number.' on '.$inv['number'], -$t['total']);
    };
    $doWriteOff = static function (array $ev) use (&$S, $post, $memo, $cname, $AR, $openBalance, $addApp, $activity): void {
        $inv = $S['invoices'][$ev['invoice']];
        $amount = $openBalance($ev['invoice'], null);
        $id = ++$S['ids']['write_offs'];
        $entry = $post('write_off', $ev['date'], $ev['done_on'], ['type' => 'write_off', 'id' => $id, 'event' => 'written_off'], $memo('write_off', ['invoice' => $inv['number'], 'customer' => $cname($inv['contact'])]), [
            ['account' => $ev['account'], 'amount' => $amount],
            ['account' => $AR, 'amount' => -$amount, 'contact' => $inv['contact']],
        ], null, $ev['key'], null);
        $S['write_offs'][$ev['key']] = ['id' => $id, 'key' => $ev['key'], 'invoice' => $ev['invoice'], 'contact' => $inv['contact'], 'date' => $ev['date'], 'amount' => $amount, 'account' => $ev['account'], 'reason' => $ev['reason'], 'entry' => $entry];
        $addApp($ev['invoice'], 'write_off', $ev['key'], $amount, $ev['date'], null);
        $activity($inv['contact'], $ev['date'], $entry, 'Write-off', 'Write-off of '.$inv['number'], -$amount);
    };
    $doVoid = static function (array $ev) use (&$S, &$entries, $post, $docOf, $docLabel, $memo, $addApp, $activity, $AR): void {
        [$type, $doc] = $docOf($ev['document']);
        $label = $docLabel($ev['document']);
        $entry = $post('reversal', $ev['date'], $ev['done_on'], ['type' => 'ledger_entry', 'id' => $doc['entry'], 'event' => 'reversed'], $memo('void', ['document' => $label, 'reason' => $ev['reason']]), null, $doc['entry'], $ev['key'], null);
        // The voids table's name for the document's type: a payment's void is a customer_payment's, a refund's a customer_refund's.
        $S['voids'][$ev['key']] = ['id' => ++$S['ids']['voids'], 'key' => $ev['key'], 'document_type' => ['payment' => 'customer_payment', 'refund' => 'customer_refund'][$type] ?? $type, 'document' => $ev['document'], 'date' => $ev['date'], 'reason' => $ev['reason'], 'reversal_entry' => $entry];
        // Release what it applied, or what was applied to it, on the void's date.
        $released = [];
        foreach ($S['apps'] as $a) {
            if ($a['releases'] !== null) {
                $released[$a['releases']] = true;
            }
        }
        foreach ($S['apps'] as $a) {
            $hit = ($type === 'invoice' && $a['invoice'] === $ev['document']) || ($type === 'payment' && $a['from_type'] === 'payment' && $a['from'] === $ev['document']);
            if ($hit && $a['releases'] === null && ! isset($released[$a['id']])) {
                $addApp($a['invoice'], $a['from_type'], $a['from'], -$a['amount'], $ev['date'], $type === 'invoice' ? 'invoice voided' : 'payment voided', $a['id']);
            }
        }
        $amount = 0;
        foreach ($entries[$entry]['lines'] as $l) {
            if ($l['account'] === $AR && $l['contact'] === $doc['contact']) {
                $amount += $l['amount'];
            }
        }
        $activity($doc['contact'], $ev['date'], $entry, 'Void', 'Void of '.$label, $amount);
    };

    // ---------------------------------------------------------------- the period, event by event
    $lockAfter = [];
    foreach ($v['lock_changes'] as $lc) {
        $lockAfter[$lc['after_event']][] = $lc;
    }
    $attemptsAfter = [];
    foreach ($v['not_posted'] as $np) {
        $attemptsAfter[$np['after']][] = $np;
    }
    $notPosted = [];
    $afterEach = [];
    $state = static function () use (&$S, &$entries, &$lock): string {
        return md5(serialize([$S, $entries, $lock]));
    };
    $attempt = static function (array $np) use (&$S, &$lock, &$notPosted, &$entries, $check, $state, $whyInvoice, $whyPayment, $whyApplyCredit, $whyRefund, $whyCreditNote, $whyVoid, $whyJournal): void {
        $before = $state();
        $returns = null;
        $why = [];
        $whyOnItsDate = null; // The rules broken if the change were measured on its own date alone (measured_on_later_dates).
        switch ($np['action']) {
            case 'invoice':
                $why = $whyInvoice($np['invoice'] + ['done_on' => $np['attempted_on']])[0];
                $check('attempt '.$np['key'].': its draft has not been issued yet', ! isset($S['drafts'][$np['invoice']['draft']]));
                break;
            case 'payment':
                $why = $whyPayment($np['payment']);
                $whyOnItsDate = $whyPayment($np['payment'], false);
                break;
            case 'apply_credit':
                $why = $whyApplyCredit($np['apply_credit']);
                $whyOnItsDate = $whyApplyCredit($np['apply_credit'], false);
                break;
            case 'refund':
                $why = $whyRefund($np['refund']);
                $whyOnItsDate = $whyRefund($np['refund'], false);
                break;
            case 'credit_note':
                $why = $whyCreditNote($np['credit_note'])[0];
                break;
            case 'void':
                $why = $whyVoid($np['document'], $np['date']);
                $whyOnItsDate = $whyVoid($np['document'], $np['date'], false);
                break;
            case 'journal':
                $why = $whyJournal($np['journal'] + ['done_on' => $np['attempted_on']]);
                break;
            case 'repeat_issue':
                $returns = isset($S['drafts'][$np['draft']]) ? $S['invoices'][$S['drafts'][$np['draft']]]['number'] : null;
                break;
            case 'repeat_payment':
                $k = $S['request_keys'][$np['request_key']] ?? null;
                $returns = $k === null ? null : 'payment '.$S['payments'][$k]['id'].' ('.$entries[$S['payments'][$k]['entry']]['number'].')';
                break;
        }
        sort($why);
        $whyOnItsDate ??= $why;
        sort($whyOnItsDate);
        $expected = $np['refused_because'];
        sort($expected);
        $outcome = $returns !== null ? 'returns_existing' : ($why === [] ? 'would_post' : 'refused');
        $check('not posted: '.$np['key'].' breaks exactly the rules it names', $why === $expected && $outcome === $np['outcome']);
        $check('not posted: '.$np['key'].' changes nothing', $state() === $before);
        $onlyLater = $why !== [] && $whyOnItsDate === [];
        $check('not posted: '.$np['key'].' is refused only when later dates count exactly when it says so', $onlyLater === ($np['refused_only_on_later_dates'] ?? false));
        $notPosted[] = ['key' => $np['key'], 'action' => $np['action'], 'attempted_on' => $np['attempted_on'], 'closed_through_then' => $lock, 'outcome' => $outcome, 'refused_because' => $why, 'refused_on_its_date_alone' => $returns !== null ? [] : $whyOnItsDate, 'returns' => $returns];
    };
    $runAttempts = static function (string $after) use ($attemptsAfter, $attempt): void {
        foreach ($attemptsAfter[$after] ?? [] as $np) {
            $attempt($np);
        }
    };

    $lastDone = $setup['date'];
    $firstNewEntry = count($entries) + 1;
    foreach ($v['events'] as $ev) {
        $check('event '.$ev['key'].' is done on or after the one before', $ev['done_on'] >= $lastDone);
        $lastDone = $ev['done_on'];
        switch ($ev['type']) {
            case 'invoice':
                [$why, $lines, $t, $rate, $terms, $exempt] = $whyInvoice($ev);
                $check('event '.$ev['key'].' breaks no rule', $why === []);
                $check('event '.$ev['key'].': draft '.$ev['draft'].' was not issued before', ! isset($S['drafts'][$ev['draft']]));
                if (isset($ev['copied_from'])) {
                    $check('event '.$ev['key'].' is the copy of an invoice voided that day', ($S['voids']['void-'.$ev['copied_from']]['date'] ?? null) === $ev['date']);
                }
                $doInvoice($ev, $lines, $t, $rate, $terms, $exempt);
                break;
            case 'payment':
                $check('event '.$ev['key'].' breaks no rule', $whyPayment($ev) === []);
                $doPayment($ev);
                break;
            case 'apply_credit':
                $check('event '.$ev['key'].' breaks no rule', $whyApplyCredit($ev) === []);
                $doApplyCredit($ev);
                break;
            case 'refund':
                $check('event '.$ev['key'].' breaks no rule', $whyRefund($ev) === []);
                $doRefund($ev);
                break;
            case 'credit_note':
                [$why, $lines, $t] = $whyCreditNote($ev);
                $check('event '.$ev['key'].' breaks no rule', $why === []);
                $doCreditNote($ev, $lines, $t);
                break;
            case 'void':
                $check('event '.$ev['key'].' breaks no rule', $whyVoid($ev['document'], $ev['date']) === []);
                $doVoid($ev);
                break;
            case 'write_off':
                $check('event '.$ev['key'].' breaks no rule', $whyWriteOff($ev) === []);
                $doWriteOff($ev);
                break;
            case 'journal':
                $check('event '.$ev['key'].' breaks no rule', $whyJournal($ev) === []);
                $post('journal', $ev['date'], $ev['done_on'], ['type' => 'journal_draft', 'id' => $ev['draft'], 'event' => 'posted'], $ev['memo'], $ev['lines'], null, $ev['key'], null);
                break;
            case 'tax_rate':
                $check('rate '.$ev['rate']['id'].' starts on a date no other rate starts on, after the rate before it', ! in_array($ev['rate']['starts_on'], array_column($S['rates'], 'starts_on'), true) && $ev['rate']['starts_on'] > max(array_column($S['rates'], 'starts_on')) && $ev['rate']['rate_millionths'] >= 1 && $ev['rate']['rate_millionths'] <= 999999);
                $S['rates'][] = $ev['rate'] + ['entered_on' => $ev['date']];
                break;
            default:
                throw new RuntimeException('Unknown event type '.$ev['type']);
        }
        // After every event: receivables by customer from the ledger equal open invoices less credit (D5).
        $ledgerNow = $arByContact(null);
        $docsNow = $arFromDocuments(null);
        ksort($ledgerNow);
        ksort($docsNow);
        $check('after '.$ev['key'].': receivables by customer from the ledger equal open invoices less credit', $ledgerNow === $docsNow);
        $named = [];
        foreach ($ledgerNow as $k => $a) {
            $named[$cname($k)] = $a;
        }
        $afterEach[] = ['event' => $ev['key'], 'done_on' => $ev['done_on'], 'by_customer' => $named, 'total' => array_sum($ledgerNow)];
        foreach ($S['invoices'] as $ik => $inv) {
            $ob = $openBalance($ik, null);
            $check('after '.$ev['key'].': '.$inv['number'].'\'s applied amount stays between zero and its total', $ob >= 0 && $ob <= $inv['total']);
        }
        foreach ($customers as $ck => $c) {
            foreach ($sources($ck, null) as $s) {
                $check('after '.$ev['key'].': each credit source of '.$ck.' is applied between zero and its amount', $s['unapplied'] >= 0 && $s['unapplied'] <= $s['amount']);
            }
        }
        $runAttempts($ev['key']);
        foreach ($lockAfter[$ev['key']] ?? [] as $lc) {
            $check('lock change '.$lc['key'].' is at a month end and raises the lock', $isMonthEnd($lc['closed_through']) && $lc['closed_through'] > $lock && $lc['changed_on'] >= $ev['done_on']);
            $lockLog[] = ['key' => $lc['key'], 'after_entry' => $entries[count($entries)]['number'], 'after_event' => $ev['key'], 'changed_on' => $lc['changed_on'], 'kind' => $lc['kind'], 'closed_through_before' => $lock, 'closed_through' => $lc['closed_through'], 'fiscal_year' => null, 'reason' => $lc['reason']];
            $lock = $lc['closed_through'];
            $runAttempts($lc['key']);
        }
    }
    $check('every attempt that must not post was tried', count($notPosted) === count($v['not_posted']));
    $check('every lock change was made', count($lockLog) === count($y['lock_changes']) + count($v['lock_changes']));

    // ---------------------------------------------------------------- lines and reports (the ledger, B5 to B8)
    $allLines = [];
    foreach ($entries as $e) {
        foreach ($e['lines'] as $l) {
            $allLines[] = $l + ['entry' => $e['id'], 'date' => $e['date']];
        }
    }
    usort($allLines, static fn (array $a, array $b): int => [$a['date'], $a['entry'], $a['line_no']] <=> [$b['date'], $b['entry'], $b['line_no']]);
    $sumLines = static function (array $lines, ?string $from, string $to): array {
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
    $retained = static function (array $lines, string $date) use ($fyStart, $netIncome, $roleAccount, $booksStart, $sumLines, $addDays): array {
        $fy = $fyStart($date);
        $posted = -($sumLines($lines, null, $date)[$roleAccount['retained_earnings']] ?? 0);
        $earlier = $fy > $booksStart ? $netIncome($lines, '0000-01-01', $addDays($fy, -1)) : 0;

        return ['posted' => $posted, 'earlier_years_net_income' => $earlier, 'retained_earnings' => $posted + $earlier, 'net_income_this_year' => $netIncome($lines, $fy, $date)];
    };
    $reportBalances = static function (array $lines, string $date) use ($accounts, $isPl, $fyStart, $sumLines, $retained, $roleAccount): array {
        $all = $sumLines($lines, null, $date);
        $year = $sumLines($lines, $fyStart($date), $date);
        $out = [];
        foreach ($accounts as $code => $a) {
            $out[(string) $code] = $isPl((string) $code) ? ($year[$code] ?? 0) : ($all[$code] ?? 0);
        }
        $out[$roleAccount['retained_earnings']] = -$retained($lines, $date)['retained_earnings'];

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
    $balanceSheet = static function (array $lines, string $date) use ($accounts, $sumLines, $retained, $subtypeOrder, $roleAccount): array {
        $all = $sumLines($lines, null, $date);
        $sec = ['asset' => [], 'liability' => [], 'equity' => []];
        $tot = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        foreach ($subtypeOrder as $st) {
            foreach ($accounts as $code => $a) {
                $b = $all[$code] ?? 0;
                if ($a['subtype'] !== $st || ! isset($sec[$a['type']]) || (string) $code === $roleAccount['retained_earnings'] || $b === 0) {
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
    $incomeStatement = static function (array $lines, string $from, string $to) use ($accounts, $sumLines): array {
        $p = $sumLines($lines, $from, $to);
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
    $byContact = static function (array $lines, string $date, string $role) use ($roleAccount, $contacts): array {
        $code = $roleAccount[$role];
        $out = [];
        foreach ($lines as $l) {
            if ($l['account'] === $code && $l['date'] <= $date) {
                $out[$l['contact']] = ($out[$l['contact']] ?? 0) + ($role === 'receivables' ? $l['amount'] : -$l['amount']);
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
    $ledgerOf = static function (array $lines, string $from, string $to) use ($accounts, $isPl, $fyStart, $entries, $cname): array {
        $out = [];
        foreach ($accounts as $code => $a) {
            $code = (string) $code;
            $before = 0;
            foreach ($lines as $l) {
                if ($l['account'] === $code && $l['date'] < $from && (! $isPl($code) || $l['date'] >= $fyStart($from))) {
                    $before += $l['amount'];
                }
            }
            $run = $before;
            $rows = [];
            foreach ($lines as $l) {
                if ($l['account'] !== $code || $l['date'] < $from || $l['date'] > $to) {
                    continue;
                }
                $run += $l['amount'];
                $e = $entries[$l['entry']];
                $rows[] = ['date' => $l['date'], 'number' => $e['number'], 'memo' => $e['memo'], 'contact' => $cname($l['contact']), 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'balance' => $run];
            }
            if ($rows !== [] || $before !== 0) {
                $out[$code] = ['name' => $a['name'], 'balance_before' => $before, 'lines' => $rows, 'balance_after' => $run];
            }
        }

        return $out;
    };
    $money = static fn (array $e): array => [
        'id' => $e['id'], 'key' => $e['key'], 'number' => $e['number'], 'kind' => $e['kind'], 'date' => $e['date'], 'posted_on' => $e['posted_on'],
        'source' => $e['source'], 'memo' => $e['memo'],
        'reverses' => $e['reverses'] === null ? null : $entries[$e['reverses']]['number'],
        'reversed_by' => $e['reversed_by'] === null ? null : $entries[$e['reversed_by']]['number'],
        'debits' => array_sum(array_filter(array_column($e['lines'], 'amount'), static fn (int $a): bool => $a > 0)),
        'lines' => array_map(static fn (array $l): array => ['line_no' => $l['line_no'], 'account' => $l['account'], 'debit' => max($l['amount'], 0), 'credit' => max(-$l['amount'], 0), 'contact' => $cname($l['contact'])], $e['lines']),
    ];
    $equationOn = static function (array $lines, array $dayList) use ($accounts, $retained): array {
        $out = [];
        $running = [];
        $i = 0;
        $n = count($lines);
        foreach ($dayList as $d) {
            while ($i < $n && $lines[$i]['date'] <= $d) {
                $running[$lines[$i]['account']] = ($running[$lines[$i]['account']] ?? 0) + $lines[$i]['amount'];
                $i++;
            }
            $A = $L = $E = $ni = 0;
            foreach ($running as $code => $b) {
                match ($accounts[$code]['type']) {
                    'asset' => $A += $b,
                    'liability' => $L -= $b,
                    'equity' => $E -= $b,
                    default => $ni -= $b,
                };
            }
            $re = $retained($lines, $d);
            $out[$d] = ['figures' => [$A, $L, $E - $re['posted'] + $re['retained_earnings'] + $re['net_income_this_year']], 'ni_ok' => $ni === $re['retained_earnings'] - $re['posted'] + $re['net_income_this_year']];
        }

        return $out;
    };
    $countLeaves = static function ($x) use (&$countLeaves): int {
        if (! is_array($x)) {
            return 1;
        }
        $n = 0;
        foreach ($x as $v) {
            $n += $countLeaves($v);
        }

        return $n;
    };

    // ---------------------------------------------------------------- the year is untouched
    $compared = 0;
    $same = static function (string $what, $mine, $theirs) use ($check, &$compared, $countLeaves): void {
        $compared += $countLeaves($theirs);
        $check('the year is untouched: '.$what.' equals LarkspurYear/expected.json', $mine === $theirs);
    };
    $same('the 112 entries', array_values(array_map($money, array_slice($entries, 0, $yearEntryCount, true))), $old['entries']);
    foreach ($old['entries'] as $i => $e) {
        // Nothing of the new period reverses an entry of the year.
        $check('the year\'s entry '.$e['number'].' is not reversed by the new period', $entries[$i + 1]['reversed_by'] === null || $entries[$i + 1]['reversed_by'] <= $yearEntryCount);
    }
    $same('the lock changes', array_slice($lockLog, 0, count($y['lock_changes'])), $old['lock_changes']);
    foreach ($y['report_dates']['as_of'] as $d) {
        $same("the trial balance on $d", $trialBalance($allLines, $d), $old['trial_balances'][$d]);
        $same("the balance sheet on $d", $balanceSheet($allLines, $d), $old['balance_sheets'][$d]);
        $same("retained earnings on $d", $retained($allLines, $d), $old['retained_earnings'][$d]);
        $same("receivables on $d", $byContact($allLines, $d, 'receivables'), $old['receivables'][$d]);
        $same("payables on $d", $byContact($allLines, $d, 'payables'), $old['payables'][$d]);
    }
    foreach ($y['report_dates']['periods'] as $p) {
        $same('the income statement '.$p['label'], $incomeStatement($allLines, $p['from'], $p['to']), $old['income_statements'][$p['label']]);
    }
    foreach ($y['report_dates']['ledger_ranges'] as $r) {
        $same('the ledgers '.$r['from'].' to '.$r['to'], $ledgerOf($allLines, $r['from'], $r['to']), $old['ledgers'][$r['from'].' to '.$r['to']]);
    }
    $yearDays = $days($y['report_dates']['equation_days']['from'], $y['report_dates']['equation_days']['to']);
    $same('the accounting equation on each of '.count($yearDays).' days', array_map(static fn (array $x): array => $x['figures'], $equationOn($allLines, $yearDays)), $old['equation_by_day']['days']);
    $yearCloses = [];
    foreach ($lockLog as $i => $lc) {
        if ($lc['kind'] !== 'year_close') {
            continue;
        }
        $through = 0;
        foreach ($entries as $e) {
            if ($e['number'] === $lc['after_entry']) {
                $through = $e['id'];
            }
        }
        $ls = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] <= $through));
        $tb = $trialBalance($ls, $lc['closed_through']);
        $yearCloses[$lc['key']] = ['closed_through' => $lc['closed_through'], 'entries_posted' => $through, 'last_number' => $entries[$through]['number'], 'trial_balance_totals' => [$tb['debit_total'], $tb['credit_total']], 'net_income_of_the_year' => $netIncome($ls, $fyStart($lc['closed_through']), $lc['closed_through'])];
    }
    $same('the year closes', $yearCloses, $old['year_closes']);
    $same('the numbering', ['opening' => ['count' => 1, 'first' => 'OB-0001', 'last' => 'OB-0001'], 'journal' => ['count' => $yearEntryCount - 1, 'first' => $entries[2]['number'], 'last' => $entries[$yearEntryCount]['number']]], $old['numbering']);
    $check('the year\'s fixture still says SYNTHETIC and has 112 entries', str_starts_with($y['about'], 'SYNTHETIC.') && $old['counts']['entries'] === 112 && $old['checks']['failed'] === []);

    // ---------------------------------------------------------------- moving in: carried-in items (section J)
    $dayBefore = $addDays($start, -1);
    $carriedCheck = [];
    $ledgerJan = $arByContact($dayBefore);
    foreach ($customers as $k => $c) {
        $ci = 0;
        foreach ($setup['carried_in'] as $x) {
            if ($x['contact'] === $k) {
                $ci += $x['amount'];
            }
        }
        $cc = 0;
        foreach ($setup['carried_in_credits'] as $x) {
            if ($x['contact'] === $k) {
                $cc += $x['amount'];
            }
        }
        $carriedCheck[$cname($k)] = ['carried_in_invoices' => $ci, 'carried_in_credits' => $cc, 'net' => $ci - $cc, 'receivables' => $ledgerJan[$k] ?? 0, 'difference' => $ci - $cc - ($ledgerJan[$k] ?? 0)];
        $check("carried-in invoices less carried-in credits of $k equal its receivables on $dayBefore", $ci - $cc === ($ledgerJan[$k] ?? 0));
        $check("carried-in invoices less carried-in credits of $k equal the year's expected receivables on $dayBefore", $ci - $cc === ($old['receivables'][$dayBefore]['by_contact'][$cname($k)] ?? 0));
    }

    // ---------------------------------------------------------------- the new period: entries, numbers, invariants
    $newEntries = array_slice($entries, $yearEntryCount, null, true);
    $grand = $debits = 0;
    foreach ($entries as $e) {
        $s = array_sum(array_column($e['lines'], 'amount'));
        if ($e['id'] > $yearEntryCount) {
            $check('entry '.$e['number'].' sums to zero, with two lines or more and none of zero', $s === 0 && count($e['lines']) >= 2 && ! in_array(0, array_column($e['lines'], 'amount'), true));
        }
        foreach ($e['lines'] as $l) {
            $grand += $l['amount'];
            $debits += max($l['amount'], 0);
        }
    }
    $check('the whole ledger, year and period, sums to zero', $grand === 0);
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
    $check('entry numbers J-0001 onwards are gapless and unique across the year and the period', $gapless && count(array_unique($jNums)) === count($jNums));
    foreach (['invoice', 'credit_note'] as $seq) {
        $nums = $S['issued_numbers'][$seq];
        $check("$seq numbers are gapless from where they were set, in issue order", $nums === range($setup['sequences'][$seq]['next_number'], $setup['sequences'][$seq]['next_number'] + count($nums) - 1));
    }
    foreach ($newEntries as $e) {
        $check('entry '.$e['number'].' is dated on or after the invoicing start date', $e['date'] >= $start);
        $check('entry '.$e['number'].': every receivables line names a customer', array_reduce($e['lines'], static fn (bool $ok, array $l): bool => $ok && ($l['account'] !== $AR || isset($customers[$l['contact']])), true));
    }
    // Each document's entry carries exactly its totals: a second way, from the entry's lines back to the document.
    foreach ($S['invoices'] as $inv) {
        if ($inv['kind'] !== 'invoice') {
            $check('carried-in '.$inv['number'].' posts nothing', $inv['entry'] === null);

            continue;
        }
        $e = $entries[$inv['entry']];
        $ar = $tax = 0;
        $inc = [];
        foreach ($e['lines'] as $l) {
            if ($l['account'] === $AR) {
                $ar += $l['amount'];
            } elseif ($l['account'] === $TAX) {
                $tax -= $l['amount'];
            } else {
                $inc[$l['account']] = ($inc[$l['account']] ?? 0) - $l['amount'];
            }
        }
        $sumLinesAmt = array_sum(array_column($inv['lines'], 'amount'));
        $check($inv['number'].': subtotal is its lines, total is subtotal plus tax, and its entry carries exactly them', $inv['subtotal'] === $sumLinesAmt && $inv['total'] === $inv['subtotal'] + $inv['tax'] && $ar === $inv['total'] && $tax === $inv['tax'] && array_sum($inc) === $inv['subtotal'] && $inc === array_filter($inv['by_account'], static fn (int $a): bool => $a !== 0));
        $check($inv['number'].': taxable, exempt and non-taxable add up to the subtotal', $inv['subtotal'] === $inv['taxable'] + $inv['exempt'] + $inv['non_taxable'] && ($inv['tax_exempt'] ? $inv['taxable'] === 0 : $inv['exempt'] === 0));
        $check($inv['number'].': the source is (invoice, its id, issued) and the date its issue date', $e['source'] === ['type' => 'invoice', 'id' => $inv['id'], 'event' => 'issued'] && $e['date'] === $inv['issue_date'] && $e['kind'] === 'invoice');
    }
    foreach ($S['credit_notes'] as $cn) {
        $e = $entries[$cn['entry']];
        $check($cn['number'].': its entry turns around part of its invoice\'s, exactly its totals', array_sum(array_column($e['lines'], 'amount')) === 0 && $e['lines'][count($e['lines']) - 1]['amount'] === -$cn['total'] && $cn['total'] === $cn['subtotal'] + $cn['tax']);
    }

    // Lines of the documents' entries in date order, for the daily figures.
    $perDay = $days($v['report_dates']['daily']['from'], $v['report_dates']['daily']['to']);
    $periodDays = $days($start, end($perDay));
    $dailyBalances = static function (array $lines, array $dayList) use ($AR): array {
        $out = [];
        foreach ($dayList as $d) {
            $b = [];
            $c = [];
            foreach ($lines as $l) {
                if ($l['date'] <= $d) {
                    $b[$l['account']] = ($b[$l['account']] ?? 0) + $l['amount'];
                    if ($l['account'] === $AR) {
                        $c[$l['contact']] = ($c[$l['contact']] ?? 0) + $l['amount'];
                    }
                }
            }
            $b = array_filter($b, static fn (int $x): bool => $x !== 0);
            $c = array_filter($c, static fn (int $x): bool => $x !== 0);
            ksort($b, SORT_STRING);
            ksort($c);
            $out[$d] = [$b, $c];
        }

        return $out;
    };
    // Every void restores every balance: the ledger with the document and its void equals the ledger with neither.
    $withAll = $dailyBalances($allLines, $periodDays);
    foreach ($S['voids'] as $vd) {
        [, $doc] = $docOf($vd['document']);
        $pair = [$doc['entry'], $vd['reversal_entry']];
        $without = array_values(array_filter($allLines, static fn (array $l): bool => ! in_array($l['entry'], $pair, true)));
        $from = $vd['date'];
        $a = array_filter($withAll, static fn (string $d): bool => $d >= $from, ARRAY_FILTER_USE_KEY);
        $b = $dailyBalances($without, array_keys($a));
        $check('void '.$vd['key'].' ('.$entries[$vd['reversal_entry']]['number'].' of '.$entries[$doc['entry']]['number'].') restores every account and every customer\'s receivables on every day from '.$from, $a === $b);
        $check('void '.$vd['key'].' is dated after the lock in force when it was made and on or after its document', $entries[$vd['reversal_entry']]['date'] >= $entries[$doc['entry']]['date']);
    }
    // And for every new entry: reversing it on its own date leaves every later day as if it were never posted.
    $allRestore = true;
    foreach ($newEntries as $e) {
        $with = $allLines;
        foreach ($e['lines'] as $l) {
            $with[] = ['account' => $l['account'], 'amount' => -$l['amount'], 'contact' => $l['contact'], 'date' => $e['date'], 'entry' => 0, 'line_no' => 0];
        }
        $without = array_values(array_filter($allLines, static fn (array $l): bool => $l['entry'] !== $e['id']));
        foreach (['2027-02-28', '2027-03-31', '2027-04-30'] as $d) {
            if ($d >= $e['date']) {
                $allRestore = $allRestore && $dailyBalances($with, [$d]) === $dailyBalances($without, [$d]);
            }
        }
    }
    $check('reversing any entry of the period on its own date leaves every later month end as if it were never posted', $allRestore);

    // Receivables by customer on every day, from the ledger and from the documents (D5).
    $dailyAr = [];
    $dailyOk = true;
    foreach ($perDay as $d) {
        $l = $arByContact($d);
        $docs = $arFromDocuments($d);
        ksort($l);
        ksort($docs);
        $dailyOk = $dailyOk && $l === $docs;
        $named = [];
        foreach ($l as $k => $a) {
            $named[$cname($k)] = $a;
        }
        $dailyAr[$d] = ['by_customer' => $named, 'total' => array_sum($l)];
    }
    $check('on each of the '.count($perDay).' days from '.$perDay[0].' to '.end($perDay).', receivables by customer from the ledger equal open invoices less credit', $dailyOk);
    $eq = $equationOn($allLines, $periodDays);
    $check('the accounting equation holds on each of the '.count($periodDays).' days from '.$start.' to '.end($periodDays), array_reduce($eq, static fn (bool $ok, array $x): bool => $ok && $x['figures'][0] === $x['figures'][1] + $x['figures'][2] && $x['ni_ok'], true));
    // No document posts into closed books: each new entry dated after the lock in force when it was posted.
    $lockAt = $v['continues']['closed_through'];
    $lockOk = true;
    $nextLock = 0;
    $newLocks = array_slice($lockLog, count($y['lock_changes']));
    foreach ($newEntries as $e) {
        while (isset($newLocks[$nextLock]) && $newLocks[$nextLock]['after_entry'] < $e['number']) {
            $lockAt = $newLocks[$nextLock++]['closed_through'];
        }
        $lockOk = $lockOk && $e['date'] > $lockAt;
    }
    $check('no entry of the period is dated on or before the lock in force when it was posted', $lockOk);
    $appsLockOk = true;
    foreach ($S['apps'] as $a) {
        $appsLockOk = $appsLockOk && $a['date'] >= $start;
    }
    $check('every application is dated on or after the invoicing start date', $appsLockOk);

    // ---------------------------------------------------------------- reports at each month end
    $monthEnds = $v['report_dates']['month_ends'];
    $status = static function (string $ik, string $d) use (&$S, $voidOf, $writeOffStands, $openBalance, $applied): string {
        $inv = $S['invoices'][$ik];
        if ($voidOf($ik, $d) !== null) {
            return 'void';
        }
        if ($writeOffStands($ik, $d) !== null) {
            return 'written_off';
        }
        if ($openBalance($ik, $d) === 0) {
            return 'paid';
        }
        if ($d > $inv['due_date']) {
            return 'overdue';
        }

        return $applied($ik, $d) > 0 ? 'part_paid' : 'open';
    };
    $buckets = $v['report_dates']['aging_buckets'];
    $bucketOf = static function (int $past) use ($buckets): string {
        foreach ($buckets as $b) {
            if (($b['from'] === null || $past >= $b['from']) && ($b['to'] === null || $past <= $b['to'])) {
                return $b['label'];
            }
        }
        throw new RuntimeException('No bucket for '.$past);
    };
    $tbs = $bss = $res = $ar = $ap = $aging = $creditAt = $statusAt = [];
    foreach ($monthEnds as $d) {
        $tbs[$d] = $trialBalance($allLines, $d);
        $bss[$d] = $balanceSheet($allLines, $d);
        $res[$d] = $retained($allLines, $d);
        $ar[$d] = $byContact($allLines, $d, 'receivables');
        $ap[$d] = $byContact($allLines, $d, 'payables');
        $check("trial balance $d: debits equal credits", $tbs[$d]['debit_total'] === $tbs[$d]['credit_total']);
        $check("balance sheet $d: assets equal liabilities plus equity", $bss[$d]['total_assets'] === $bss[$d]['total_liabilities_and_equity']);
        $check("receivables by customer $d add up to the account", $ar[$d]['total'] === ($sumLines($allLines, null, $d)[$AR] ?? 0));
        // Aging: open invoices by days past due, credits apart (D7).
        $rows = [];
        $totalsB = array_fill_keys(array_column($buckets, 'label'), 0) + ['credit' => 0, 'total' => 0];
        $invoicesOpen = [];
        foreach ($customers as $ck => $c) {
            $row = array_fill_keys(array_column($buckets, 'label'), 0);
            foreach ($S['invoices'] as $ik => $inv) {
                if ($inv['contact'] !== $ck || $inv['issue_date'] > $d) {
                    continue;
                }
                $ob = $openBalance($ik, $d);
                if ($ob !== 0) {
                    $past = $daysBetween($inv['due_date'], $d);
                    $row[$bucketOf($past)] += $ob;
                    $invoicesOpen[] = ['number' => $inv['number'], 'kind' => $inv['kind'], 'customer' => $cname($ck), 'due_date' => $inv['due_date'], 'days_past_due' => max($past, 0), 'bucket' => $bucketOf($past), 'open' => $ob];
                }
            }
            $row['credit'] = -$credit($ck, $d);
            $row['total'] = array_sum($row);
            if ($row['total'] !== 0 || $row['credit'] !== 0) {
                $rows[$cname($ck)] = $row;
                foreach ($row as $k => $a) {
                    $totalsB[$k] += $a;
                }
            }
            $check("aging $d: $ck's row adds up to its receivables", $row['total'] === ($ar[$d]['by_contact'][$cname($ck)] ?? 0));
        }
        $aging[$d] = ['buckets' => array_column($buckets, 'label'), 'by_customer' => $rows, 'totals' => $totalsB, 'invoices' => $invoicesOpen];
        $check("aging $d: its total equals receivables", $totalsB['total'] === $ar[$d]['total']);
        foreach ($customers as $ck => $c) {
            $cr = $credit($ck, $d);
            if ($cr !== 0) {
                $creditAt[$d][$cname($ck)] = $cr;
            }
        }
        foreach ($S['invoices'] as $ik => $inv) {
            if ($inv['issue_date'] <= $d) {
                $statusAt[$d][$inv['number']] = ['status' => $status($ik, $d), 'open' => $openBalance($ik, $d)];
            }
        }
    }
    $iss = [];
    foreach ($v['report_dates']['periods'] as $p) {
        $iss[$p['label']] = $incomeStatement($allLines, $p['from'], $p['to']);
    }
    // A second path, as the year's: walking the entries by type, and net income as the change in net assets.
    foreach ($monthEnds as $d) {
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
    $netAssets = static function (string $d) use ($allLines, $accounts): int {
        $t = 0;
        foreach ($allLines as $l) {
            if ($l['date'] <= $d && in_array($accounts[$l['account']]['type'], ['asset', 'liability', 'equity'], true)) {
                $t += $l['amount'];
            }
        }

        return $t;
    };
    foreach ($v['report_dates']['periods'] as $p) {
        $check('income statement '.$p['label'].': net income equals the change in net assets', $iss[$p['label']]['net_income'] === $netAssets($p['to']) - $netAssets($addDays($p['from'], -1)));
    }
    $check('February, March and April add up to February to April', $iss['2027-02']['net_income'] + $iss['2027-03']['net_income'] + $iss['2027-04']['net_income'] === $iss['2027-02-to-04']['net_income']);
    $check('January (from the year) and February and March add up to the first quarter', $old['income_statements']['2027-01']['net_income'] + $iss['2027-02']['net_income'] + $iss['2027-03']['net_income'] === $iss['2027-Q1']['net_income']);
    $ledgers = $ledgerOf($allLines, $v['report_dates']['ledger_range']['from'], $v['report_dates']['ledger_range']['to']);
    $tbEnd = $reportBalances($allLines, $v['report_dates']['ledger_range']['to']);
    $tbEnd[$roleAccount['retained_earnings']] = 0;
    $okL = true;
    foreach ($tbEnd as $code => $b) {
        $okL = $okL && ($ledgers[(string) $code]['balance_after'] ?? 0) === $b;
    }
    $check('the period\'s ledgers end at the trial balance\'s figures', $okL);

    // ---------------------------------------------------------------- statements (D7)
    $statements = [];
    $sf = $v['report_dates']['statements']['from'];
    $st = $v['report_dates']['statements']['to'];
    foreach ($customers as $ck => $c) {
        $before = array_sum(array_intersect_key($arFromDocuments($addDays($sf, -1)), [$ck => 1]));
        $acts = array_values(array_filter($S['activity'], static fn (array $a): bool => $a['contact'] === $ck && $a['date'] >= $sf && $a['date'] <= $st));
        usort($acts, static fn (array $a, array $b): int => [$a['date'], $a['entry']] <=> [$b['date'], $b['entry']]);
        $run = $before;
        $lines = [];
        foreach ($acts as $a) {
            $run += $a['amount'];
            $lines[] = ['date' => $a['date'], 'what' => $a['what'], 'document' => $a['document'], 'entry' => $entries[$a['entry']]['number'], 'charges' => max($a['amount'], 0), 'credits' => max(-$a['amount'], 0), 'balance' => $run];
        }
        $statements[$cname($ck)] = ['from' => $sf, 'to' => $st, 'balance_before' => $before, 'lines' => $lines, 'balance_after' => $run];
        $check("statement of $ck: the balance before is receivables on the day before, from the ledger", $before === ($arByContact($addDays($sf, -1))[$ck] ?? 0));
        $check("statement of $ck: the balance after is receivables on $st, from the ledger", $run === ($arByContact($st)[$ck] ?? 0));
        $check("statement of $ck: each line is an entry's receivables line for the customer", array_sum(array_map(static fn (array $a): int => array_sum(array_map(static fn (array $l): int => $l['account'] === $AR && $l['contact'] === $ck ? $l['amount'] : 0, $entries[$a['entry']]['lines'])) - $a['amount'], $acts)) === 0);
    }

    // ---------------------------------------------------------------- the sales tax summary (section F)
    $salesTax = [];
    foreach ($v['report_dates']['tax_periods'] as $p) {
        $in = static fn (string $d): bool => $d >= $p['from'] && $d <= $p['to'];
        $rows = [];
        $add = static function (?int $rate, string $what, array $doc, int $sign) use (&$rows): void {
            $k = $rate === null ? 'none' : (string) $rate;
            $rows[$k] ??= ['rate_millionths' => $rate, 'invoices' => ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0], 'credit_notes' => ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0], 'voids' => ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0]];
            foreach (['taxable', 'exempt', 'non_taxable', 'tax'] as $f) {
                $rows[$k][$what][$f] += $sign * $doc[$f];
            }
        };
        foreach ($S['invoices'] as $ik => $inv) {
            if ($inv['kind'] === 'invoice' && $in($inv['issue_date'])) {
                $add($inv['tax_rate_millionths'], 'invoices', $inv, 1);
            }
            $vd = $voidOf($ik, null);
            if ($vd !== null && $in($vd['date'])) {
                $add($inv['tax_rate_millionths'], 'voids', $inv, 1);
            }
        }
        foreach ($S['credit_notes'] as $cn) {
            if ($in($cn['date'])) {
                $add($cn['tax_rate_millionths'], 'credit_notes', $cn, 1);
            }
        }
        ksort($rows, SORT_STRING);
        $net = ['taxable' => 0, 'exempt' => 0, 'non_taxable' => 0, 'tax' => 0];
        foreach ($rows as $k => $r) {
            foreach ($net as $f => $x) {
                $rows[$k]['net'][$f] = $r['invoices'][$f] - $r['credit_notes'][$f] - $r['voids'][$f];
                $net[$f] += $rows[$k]['net'][$f];
            }
        }
        $docMove = $otherMove = 0;
        $others = [];
        foreach ($entries as $e) {
            if (! $in($e['date'])) {
                continue;
            }
            foreach ($e['lines'] as $l) {
                if ($l['account'] !== $TAX) {
                    continue;
                }
                $fromDoc = $e['kind'] !== 'journal' && ($e['kind'] !== 'reversal' || $entries[$e['reverses']]['kind'] !== 'journal');
                if ($fromDoc) {
                    $docMove -= $l['amount'];
                } else {
                    $otherMove -= $l['amount'];
                    $others[] = ['entry' => $e['number'], 'date' => $e['date'], 'memo' => $e['memo'], 'amount' => -$l['amount']];
                }
            }
        }
        $salesTax[$p['label']] = ['from' => $p['from'], 'to' => $p['to'], 'by_rate' => array_values($rows), 'net' => $net, 'account_moved_by_documents' => $docMove, 'account_moved_by_other_entries' => $otherMove, 'other_entries' => $others, 'account_moved' => $docMove + $otherMove];
        $check('sales tax '.$p['label'].': the net tax charged equals the movement of '.$TAX.' from document entries', $net['tax'] === $docMove);
        $check('sales tax '.$p['label'].': the account\'s whole movement is the documents\' plus the entries named', $docMove + $otherMove === -(($sumLines($allLines, $p['from'], $p['to'])[$TAX]) ?? 0));
    }
    $check('the journal of April 20 pays over exactly the first quarter\'s net tax', $salesTax['2027-Q1']['net']['tax'] === -array_sum(array_column($salesTax['2027-04']['other_entries'], 'amount')));

    // ---------------------------------------------------------------- the cash basis (V17, section I)
    $splitOf = [];
    $components = static function (string $ik, string $date) use (&$S, &$entries, $voidOf, $AR): array {
        // The invoice's posted income and tax, less its credit notes dated on or before the date.
        $out = [];
        foreach ($entries[$S['invoices'][$ik]['entry']]['lines'] as $l) {
            if ($l['account'] !== $AR) {
                $out[$l['account']] = ($out[$l['account']] ?? 0) - $l['amount'];
            }
        }
        foreach ($S['credit_notes'] as $ck => $cn) {
            if ($cn['invoice'] === $ik && $cn['date'] <= $date && $voidOf($ck, $date) === null) {
                foreach ($entries[$cn['entry']]['lines'] as $l) {
                    if ($l['account'] !== $AR) {
                        $out[$l['account']] = ($out[$l['account']] ?? 0) - $l['amount'];
                    }
                }
            }
        }
        ksort($out, SORT_STRING);

        return array_filter($out, static fn (int $a): bool => $a !== 0);
    };
    $split = static function (int $amount, array $comp): array {
        // Largest remainder, ties to the earlier account in code order (section E, F26).
        $base = array_sum($comp);
        $abs = abs($amount);
        $out = $rem = [];
        foreach ($comp as $code => $c) {
            $out[$code] = intdiv($abs * $c, $base);
            $rem[$code] = ($abs * $c) % $base;
        }
        $left = $abs - array_sum($out);
        $order = array_keys($comp);
        usort($order, static fn ($a, $b): int => [$rem[$b], (string) $a] <=> [$rem[$a], (string) $b]);
        foreach (array_slice($order, 0, $left) as $code) {
            $out[$code]++;
        }

        return array_map(static fn (int $x): int => $amount < 0 ? -$x : $x, $out);
    };
    $fromLabel = static function (string $type, string $key) use (&$S): string {
        return match ($type) {
            'payment' => 'payment '.$S['payments'][$key]['id'],
            'credit_note' => $S['credit_notes'][$key]['number'],
            'carried_in_credit' => $S['carried_in_credits'][$key]['number'],
            'write_off' => 'write-off '.$S['write_offs'][$key]['id'],
        };
    };
    // Money counts on a cash basis: applications from payments and from carried-in credits (cash_basis).
    $isCash = static fn (string $type): bool => in_array($type, ['payment', 'carried_in_credit'], true);
    $cashApps = [];
    foreach ($S['apps'] as $a) {
        if (! $isCash($a['from_type'])) {
            continue;
        }
        $inv = $S['invoices'][$a['invoice']];
        if ($inv['kind'] === 'carried_in') {
            $splitOf[$a['id']] = ['carried_in' => $a['amount']];
        } elseif ($a['releases'] !== null) {
            $splitOf[$a['id']] = array_map(static fn (int $x): int => -$x, $splitOf[$a['releases']]);
        } else {
            $comp = $components($a['invoice'], $a['date']);
            $splitOf[$a['id']] = $split($a['amount'], $comp);
            $check('cash basis: application '.$a['id'].'\'s split adds up to its amount', array_sum($splitOf[$a['id']]) === $a['amount']);
        }
        $cashApps[] = ['application' => $a['id'], 'date' => $a['date'], 'invoice' => $inv['number'], 'from' => $fromLabel($a['from_type'], $a['from']), 'amount' => $a['amount'], 'split' => array_map('intval', $splitOf[$a['id']])];
    }
    // The tie case (oldest_first): what the rule draws, and what the other order of the same-date credits would have drawn.
    $tieCases = [];
    foreach ($S['ties'] as $t) {
        $out = ['event' => $t['event'], 'date' => $t['date'], 'customer' => $cname($t['contact'])];
        foreach (['by_the_rule', 'in_the_other_order'] as $which) {
            $rows = [];
            $byAccount = [];
            foreach ($t[$which] as $pl) {
                if ($pl['key'] === null) {
                    continue;
                }
                $row = ['from' => $fromLabel($pl['type'], $pl['key']), 'from_date' => $pl['date'], 'for' => $t['type'] === 'refund' ? 'refund' : $S['invoices'][$pl['for']]['number'], 'amount' => $pl['amount']];
                if ($t['type'] === 'apply_credit' && $isCash($pl['type'])) {
                    $row['split'] = array_map('intval', $split($pl['amount'], $components($pl['for'], $t['date'])));
                    foreach ($row['split'] as $code => $x) {
                        $byAccount[(string) $code] = ($byAccount[(string) $code] ?? 0) + $x;
                    }
                }
                $rows[] = $row;
            }
            ksort($byAccount, SORT_STRING);
            $out[$which] = ['drawn' => $rows, 'cash_basis_by_account' => $byAccount];
        }
        $out['the_split_differs'] = $out['by_the_rule']['cash_basis_by_account'] !== $out['in_the_other_order']['cash_basis_by_account'];
        $tieCases[] = $out;
    }
    $check('the tie rule is exercised: some credit is drawn differently in the other order of credits of the same date', $tieCases !== []);
    $check('the tie rule is exercised on the cash basis: in the other order an account would receive a different amount', in_array(true, array_column($tieCases, 'the_split_differs'), true));
    $cash = [];
    foreach ($v['report_dates']['cash_periods'] as $p) {
        $in = static fn (string $d): bool => $d >= $p['from'] && $d <= $p['to'];
        $income = [];
        $taxReceived = $carried = 0;
        foreach ($cashApps as $ca) {
            if (! $in($ca['date'])) {
                continue;
            }
            foreach ($ca['split'] as $code => $x) {
                if ($code === 'carried_in') {
                    $carried += $x;
                } elseif ((string) $code === $TAX) {
                    $taxReceived += $x;
                } else {
                    $income[(string) $code] = ($income[(string) $code] ?? 0) + $x;
                }
            }
        }
        ksort($income, SORT_STRING);
        // Customer deposits: payments and their voids, less what payments applied, less refunds, less what carried-in credits applied.
        $received = $voided = $appliedFromPayments = $refunded = $appliedFromCarriedIn = 0;
        foreach ($S['payments'] as $pk => $pm) {
            if ($in($pm['date'])) {
                $received += $pm['amount'];
            }
            $vd = $voidOf($pk, null);
            if ($vd !== null && $in($vd['date'])) {
                $voided += $pm['amount'];
            }
        }
        foreach ($S['apps'] as $a) {
            if ($a['from_type'] === 'payment' && $in($a['date'])) {
                $appliedFromPayments += $a['amount'];
            }
            if ($a['from_type'] === 'carried_in_credit' && $in($a['date'])) {
                $appliedFromCarriedIn += $a['amount'];
            }
        }
        foreach ($S['refunds'] as $r) {
            if ($in($r['date'])) {
                $refunded += $r['amount'];
            }
        }
        $deposits = $received - $voided - $appliedFromPayments - $refunded - $appliedFromCarriedIn;
        // A second path: the bank lines of the customers' documents and their voids.
        $bank = 0;
        foreach ($entries as $e) {
            $k = $e['kind'] === 'reversal' ? $entries[$e['reverses']]['kind'] : $e['kind'];
            if ($in($e['date']) && in_array($k, ['customer_payment', 'customer_refund'], true)) {
                foreach ($e['lines'] as $l) {
                    if ($l['account'] !== $AR) {
                        $bank += $l['amount'];
                    }
                }
            }
        }
        $cash[$p['label']] = ['from' => $p['from'], 'to' => $p['to'], 'income' => $income, 'total_income' => array_sum($income), 'sales_tax_received' => $taxReceived, 'received_on_carried_in' => $carried, 'customer_deposits_change' => $deposits, 'of_which_carried_in_credit_used' => -$appliedFromCarriedIn, 'cash_from_customers' => $bank];
        $check('cash basis '.$p['label'].': income, tax, carried-in receipts and the change in deposits add up to the bank lines of payments and refunds', array_sum($income) + $taxReceived + $carried + $deposits === $bank);
    }
    $check('cash basis: the months add up to February to April', $cash['2027-02']['total_income'] + $cash['2027-03']['total_income'] + $cash['2027-04']['total_income'] === $cash['2027-02-to-04']['total_income']);
    // Every invoice settled by payments alone (after its credit notes) has its whole income and tax received.
    foreach ($S['invoices'] as $ik => $inv) {
        if ($inv['kind'] !== 'invoice' || $voidOf($ik, null) !== null || $writeOffStands($ik, null) !== null || $openBalance($ik, null) !== 0) {
            continue;
        }
        $got = [];
        foreach ($cashApps as $ca) {
            if ($ca['invoice'] === $inv['number']) {
                foreach ($ca['split'] as $code => $x) {
                    $got[(string) $code] = ($got[(string) $code] ?? 0) + $x;
                }
            }
        }
        $got = array_filter($got, static fn (int $x): bool => $x !== 0);
        ksort($got, SORT_STRING);
        $check('cash basis: paid invoice '.$inv['number'].' has received exactly its income and tax, less its credit notes', $got === array_map('intval', $components($ik, '9999-12-31')));
    }

    // ---------------------------------------------------------------- out
    $invOut = [];
    foreach ($S['invoices'] as $ik => $inv) {
        $vd = $voidOf($ik, null);
        $changes = [];
        $prev = null;
        foreach ($perDay as $d) {
            if ($inv['issue_date'] > $d) {
                continue;
            }
            $ob = $openBalance($ik, $d);
            if ($ob !== $prev) {
                $changes[$d] = $ob;
                $prev = $ob;
            }
        }
        $invOut[] = [
            'id' => $inv['id'], 'key' => $ik, 'kind' => $inv['kind'], 'number' => $inv['number'], 'customer' => $cname($inv['contact']),
            'issue_date' => $inv['issue_date'], 'due_date' => $inv['due_date'], 'terms_days' => $inv['terms_days'], 'draft' => $inv['draft'],
            'copied_from' => $inv['copied_from'] === null ? null : $S['invoices'][$inv['copied_from']]['number'],
            'bill_to_name' => $inv['bill_to_name'], 'bill_to_address' => $inv['bill_to_address'], 'bill_to_email' => $inv['bill_to_email'],
            'seller_name' => $inv['seller_name'], 'seller_address' => $inv['seller_address'],
            'tax_rate_name' => $inv['tax_rate_name'], 'tax_rate_millionths' => $inv['tax_rate_millionths'], 'tax_exempt' => $inv['tax_exempt'], 'tax_exempt_note' => $inv['tax_exempt_note'],
            'lines' => $inv['lines'], 'subtotal' => $inv['subtotal'], 'taxable' => $inv['taxable'], 'exempt' => $inv['exempt'], 'non_taxable' => $inv['non_taxable'], 'tax' => $inv['tax'], 'total' => $inv['total'],
            'entry' => $inv['entry'] === null ? null : $entries[$inv['entry']]['number'],
            'void' => $vd === null ? null : ['date' => $vd['date'], 'entry' => $entries[$vd['reversal_entry']]['number'], 'reason' => $vd['reason']],
            'open_balance_from' => $changes,
            'status_at_month_ends' => array_filter(array_map(static fn (string $d): ?string => $statusAt[$d][$inv['number']]['status'] ?? null, array_combine($monthEnds, $monthEnds))),
        ];
    }
    $appOut = array_map(static fn (array $a): array => ['id' => $a['id'], 'date' => $a['date'], 'invoice' => $S['invoices'][$a['invoice']]['number'], 'from_type' => $a['from_type'] === 'carried_in_credit' ? 'credit_note' : $a['from_type'], 'from' => $fromLabel($a['from_type'], $a['from']), 'amount' => $a['amount'], 'reason' => $a['reason'], 'releases' => $a['releases']], $S['apps']);
    $payOut = array_values(array_map(static fn (array $p): array => ['id' => $p['id'], 'key' => $p['key'], 'customer' => $cname($p['contact']), 'date' => $p['date'], 'amount' => $p['amount'], 'method' => $p['method'], 'reference' => $p['reference'], 'account' => $p['account'], 'kept_as_credit' => $p['keep_credit'], 'entry' => $entries[$p['entry']]['number'], 'void' => ($vd = $voidOf($p['key'], null)) === null ? null : ['date' => $vd['date'], 'entry' => $entries[$vd['reversal_entry']]['number'], 'reason' => $vd['reason']]], $S['payments']));
    $cnOut = array_values(array_map(static fn (array $c): array => ['id' => $c['id'], 'key' => $c['key'], 'number' => $c['number'], 'customer' => $cname($c['contact']), 'invoice' => $S['invoices'][$c['invoice']]['number'], 'date' => $c['date'], 'reason' => $c['reason'], 'bill_to_name' => $c['bill_to_name'], 'bill_to_address' => $c['bill_to_address'], 'bill_to_email' => $c['bill_to_email'], 'seller_name' => $c['seller_name'], 'seller_address' => $c['seller_address'], 'tax_rate_name' => $c['tax_rate_name'], 'tax_rate_millionths' => $c['tax_rate_millionths'], 'tax_exempt' => $c['tax_exempt'], 'tax_exempt_note' => $c['tax_exempt_note'], 'lines' => $c['lines'], 'subtotal' => $c['subtotal'], 'taxable' => $c['taxable'], 'exempt' => $c['exempt'], 'non_taxable' => $c['non_taxable'], 'tax' => $c['tax'], 'total' => $c['total'], 'entry' => $entries[$c['entry']]['number']], $S['credit_notes']));
    $refOut = array_values(array_map(static fn (array $r): array => ['id' => $r['id'], 'key' => $r['key'], 'customer' => $cname($r['contact']), 'date' => $r['date'], 'amount' => $r['amount'], 'method' => $r['method'], 'reference' => $r['reference'], 'account' => $r['account'], 'entry' => $entries[$r['entry']]['number'], 'drawn_from' => array_values(array_map(static fn (array $d): array => ['from' => $fromLabel($d['from_type'], $d['from']), 'amount' => $d['amount']], array_filter($S['draws'], static fn (array $d): bool => $d['refund'] === $r['key'])))], $S['refunds']));
    $woOut = array_values(array_map(static fn (array $w): array => ['id' => $w['id'], 'key' => $w['key'], 'invoice' => $S['invoices'][$w['invoice']]['number'], 'customer' => $cname($w['contact']), 'date' => $w['date'], 'amount' => $w['amount'], 'account' => $w['account'], 'reason' => $w['reason'], 'entry' => $entries[$w['entry']]['number']], $S['write_offs']));
    $voidOut = array_values(array_map(static fn (array $x): array => ['id' => $x['id'], 'key' => $x['key'], 'document_type' => $x['document_type'], 'document' => $docLabel($x['document']), 'date' => $x['date'], 'reason' => $x['reason'], 'reversal_entry' => $entries[$x['reversal_entry']]['number']], $S['voids']));
    $ciOut = array_values(array_map(static function (array $c) use (&$S, $perDay, $sources): array {
        $changes = [];
        $prev = null;
        foreach ($perDay as $d) {
            $left = 0;
            foreach ($sources($c['contact'], $d) as $src) {
                if ($src['key'] === $c['key']) {
                    $left = $src['unapplied'];
                }
            }
            if ($left !== $prev) {
                $changes[$d] = $left;
                $prev = $left;
            }
        }

        return [
            'id' => $c['id'], 'key' => $c['key'], 'kind' => $c['kind'], 'number' => $c['number'], 'customer' => $c['bill_to_name'], 'date' => $c['date'], 'amount' => $c['amount'], 'reason' => $c['reason'],
            'bill_to_name' => $c['bill_to_name'], 'bill_to_address' => $c['bill_to_address'], 'bill_to_email' => $c['bill_to_email'], 'seller_name' => $c['seller_name'], 'seller_address' => $c['seller_address'],
            'tax_exempt' => $c['tax_exempt'], 'tax_exempt_note' => $c['tax_exempt_note'], 'entry' => null,
            'unapplied_from' => $changes,
        ];
    }, $S['carried_in_credits']));
    $newOut = array_values(array_map(static fn (array $e): array => $money($e) + ['document' => $e['document']], $newEntries));
    $first = reset($newEntries);
    $last = end($newEntries);

    return [
        'about' => 'SYNTHETIC. What expectations.php works out from invoicing.json and ../LarkspurYear/year.json: Larkspur Piano Service\'s invoicing, February to April 2027, continuing the ledger fixture. Amounts in cents. Statements show an amount on its account\'s normal side; a negative amount is shown in brackets. Not edited by hand.',
        'counts' => [
            'invoices_issued' => count(array_filter($S['invoices'], static fn (array $i): bool => $i['kind'] === 'invoice')),
            'carried_in' => count($setup['carried_in']),
            'carried_in_credits' => count($setup['carried_in_credits']),
            'credit_notes' => count($S['credit_notes']),
            'payments' => count($S['payments']),
            'refunds' => count($S['refunds']),
            'write_offs' => count($S['write_offs']),
            'voids' => count($S['voids']),
            'applications' => count($S['apps']),
            'entries_before' => $yearEntryCount,
            'entries_posted' => count($newEntries),
            'entries' => count($entries),
            'first_new_entry' => $first['number'],
            'last_new_entry' => $last['number'],
            'by_kind' => array_count_values(array_column($newEntries, 'kind')),
            'lock_changes' => count($v['lock_changes']),
            'not_posted' => count($notPosted),
            'ledger_debits' => $debits,
            'year_figures_compared' => $compared,
        ],
        'carried_in_check' => ['on' => $dayBefore, 'by_customer' => $carriedCheck],
        'numbering' => [
            'journal' => ['count' => count($jNums), 'first' => $jNums[0], 'last' => end($jNums), 'this_period' => [$first['number'], $last['number']]],
            'invoice' => ['count' => count($S['issued_numbers']['invoice']), 'first' => $docNumber('invoice', $S['issued_numbers']['invoice'][0]), 'last' => $docNumber('invoice', end($S['issued_numbers']['invoice']))],
            'credit_note' => ['count' => count($S['issued_numbers']['credit_note']), 'first' => $docNumber('credit_note', $S['issued_numbers']['credit_note'][0]), 'last' => $docNumber('credit_note', end($S['issued_numbers']['credit_note']))],
        ],
        'invoices' => $invOut,
        'carried_in_credits' => $ciOut,
        'credit_notes' => $cnOut,
        'payments' => $payOut,
        'refunds' => $refOut,
        'write_offs' => $woOut,
        'voids' => $voidOut,
        'applications' => $appOut,
        'entries' => $newOut,
        'lock_changes' => array_slice($lockLog, count($y['lock_changes'])),
        'not_posted' => $notPosted,
        'receivables_after_each_event' => $afterEach,
        'receivables_by_day' => $dailyAr,
        'customer_credit' => $creditAt,
        'invoice_status' => $statusAt,
        'aging' => $aging,
        'statements' => $statements,
        'sales_tax' => $salesTax,
        'cash_basis' => ['applications' => $cashApps, 'periods' => $cash],
        'tie_cases' => $tieCases,
        'trial_balances' => $tbs,
        'balance_sheets' => $bss,
        'retained_earnings' => $res,
        'income_statements' => $iss,
        'receivables' => $ar,
        'payables' => $ap,
        'ledgers' => [$v['report_dates']['ledger_range']['from'].' to '.$v['report_dates']['ledger_range']['to'] => $ledgers],
        'equation_by_day' => ['columns' => ['assets', 'liabilities', 'equity'], 'days' => array_map(static fn (array $x): array => $x['figures'], $eq)],
        'checks' => ['total' => count($checks), 'failed' => array_values(array_filter($checks, static fn (array $c): bool => ! $c['ok']))],
    ];
})($larkspurInvoicingYearDir);

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $json = json_encode($larkspurInvoicing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    $target = __DIR__.'/expected.json';
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $json) {
            fwrite(STDERR, "FAIL: expected.json is not what expectations.php works out. Run it without --check.\n");
            exit(1);
        }
        if ($larkspurInvoicing['checks']['failed'] !== []) {
            fwrite(STDERR, 'FAIL: '.count($larkspurInvoicing['checks']['failed'])." checks failed (see expected.json, checks).\n");
            exit(1);
        }
        echo 'PASS: expected.json is current; '.$larkspurInvoicing['checks']['total']." checks pass.\n";
        exit(0);
    }
    file_put_contents($target, $json);
    echo 'Wrote '.$target.'; '.$larkspurInvoicing['checks']['total'].' checks, '.count($larkspurInvoicing['checks']['failed'])." failed.\n";
}

return $larkspurInvoicing;
