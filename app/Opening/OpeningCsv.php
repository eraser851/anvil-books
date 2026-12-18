<?php

namespace App\Opening;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Csv\CsvException;
use App\Csv\CsvTable;
use App\Csv\ImportPreview;
use App\Csv\ImportRow;
use App\Ledger\Chart;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * Opening balances from a CSV trial balance (the framework plan's section G):
 * a first row naming the columns, then one row per account balance, with the
 * account (its code, or its name exactly), a debit or a credit, and for
 * receivables and payables the contact (by name); a line memo may be given.
 * One row per customer or vendor splits receivables and payables.
 *
 * preview() matches every row to the chart and the contacts, writing nothing:
 * a row is matched (by code, or "matched by name"), or refused with every
 * reason (unknown_account, account_ambiguous, retired_account,
 * amount_invalid, debit_and_credit, zero_amount, unknown_contact,
 * contact_ambiguous, contact_required, too_long). It also gives the file's
 * totals and the opening balance equity line on offer.
 *
 * enter() posts only when every row is matched ("Nothing posts until every
 * row is matched"), through OpeningBalances::enter(), with the start date and
 * the difference the person chose for opening balance equity, if any.
 * Entering the same file again returns the opening entry it posted.
 */
final class OpeningCsv
{
    public const COLUMNS = [
        'account' => ['account', 'account code', 'code', 'account name', 'name'],
        'debit' => ['debit', 'debits', 'dr'],
        'credit' => ['credit', 'credits', 'cr'],
        'contact' => ['contact', 'customer or vendor', 'customer', 'vendor'],
        'memo' => ['memo', 'line memo'],
    ];

    public const REQUIRED = ['account', 'debit', 'credit'];

    public function __construct(private readonly OpeningBalances $balances) {}

    /**
     * What the file would post, writing nothing: the rows, the lines of the
     * rows matched, and the totals of every amount the file gives.
     *
     * @return array{preview: ImportPreview, lines: list<LineInput>, totals: OpeningTotals}
     *
     * @throws Refused file_unreadable
     */
    public function preview(string $bytes): array
    {
        try {
            $table = CsvTable::read($bytes, self::COLUMNS, self::REQUIRED);
        } catch (CsvException $unreadable) {
            throw Refused::because(Reasons::FILE_UNREADABLE, $unreadable->getMessage());
        }

        $accounts = LedgerAccount::query()->orderBy('code')->get();
        $contacts = Contact::query()->orderBy('id')->get();
        $today = Clock::date();
        $rows = [];
        $lines = [];
        $readable = [];

        foreach ($table->rows as $number => $cells) {
            $refusals = [];
            $values = ['account_id' => null, 'account' => null, 'matched_by' => null, 'contact_id' => null, 'contact' => null, 'amount' => null];

            // The account: by code first, then by name.
            $written = trim($cells['account']);
            $account = null;

            if ($written === '') {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, "Row {$number} names no account.");
            } else {
                $byCode = Chart::isCode($written) ? $accounts->firstWhere('code', $written) : null;
                $byName = $byCode === null ? $accounts->filter(static fn (LedgerAccount $a): bool => mb_strtolower($a->name) === mb_strtolower($written))->values() : collect();

                if ($byCode !== null) {
                    [$account, $values['matched_by']] = [$byCode, 'code'];
                } elseif ($byName->count() === 1) {
                    [$account, $values['matched_by']] = [$byName->first(), 'name'];
                } elseif ($byName->count() > 1) {
                    $refusals[] = Refusal::of(Reasons::ACCOUNT_AMBIGUOUS, sprintf('"%s" is the name of %d accounts (%s). Give the code instead.', $written, $byName->count(), $byName->pluck('code')->implode(', ')));
                } else {
                    $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, sprintf('Row %d names account %s, which isn\'t in the chart of accounts.', $number, $written));
                }
            }

            if ($account !== null) {
                $values['account_id'] = $account->id;
                $values['account'] = "{$account->code} {$account->name}";

                if ($account->retired_at !== null && Clock::local($account->retired_at)->format('Y-m-d') <= $today) {
                    $retiredOn = Clock::local($account->retired_at)->format('Y-m-d');
                    $refusals[] = Refusal::of(Reasons::RETIRED_ACCOUNT, "{$account->code} {$account->name} was retired on ".Dates::words($retiredOn).'. Choose another account.');
                }
            }

            // The amount: a debit or a credit, not both, not below zero.
            $debit = $this->amount($cells['debit'], 'debit', $refusals);
            $credit = $this->amount($cells['credit'], 'credit', $refusals);

            if ($debit !== null && $credit !== null) {
                if (! $debit->isZero() && ! $credit->isZero()) {
                    $refusals[] = Refusal::of(Reasons::DEBIT_AND_CREDIT, 'The row gives both a debit and a credit. Give one of them.');
                } elseif ($debit->isZero() && $credit->isZero()) {
                    $refusals[] = Refusal::of(Reasons::ZERO_AMOUNT, 'The row has no amount. Give a debit or a credit, or leave the row out.');
                } else {
                    $values['amount'] = $debit->minus($credit);
                    $readable[] = $values['amount'];
                }
            }

            // The contact, by name; needed on receivables and payables.
            $contactName = trim($cells['contact'] ?? '');

            if ($contactName !== '') {
                $matches = $contacts->filter(static fn (Contact $c): bool => mb_strtolower($c->name) === mb_strtolower($contactName))->values();

                if ($matches->count() === 1) {
                    $values['contact_id'] = $matches->first()->id;
                    $values['contact'] = $matches->first()->name;
                } elseif ($matches->count() > 1) {
                    $refusals[] = Refusal::of(Reasons::CONTACT_AMBIGUOUS, sprintf('"%s" is the name of %d contacts. Rename one of them first.', $contactName, $matches->count()));
                } else {
                    $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, sprintf('No contact is named "%s". Add the contact first, or correct the name.', $contactName));
                }
            } elseif ($account !== null && in_array($account->role, Chart::ROLES_THAT_NEED_A_CONTACT, true)) {
                $who = $account->role === 'receivables' ? 'customer' : 'vendor';
                $refusals[] = Refusal::of(Reasons::CONTACT_REQUIRED, "Row {$number} is on {$account->code} {$account->name} and names no {$who}. Add the {$who} in the file's contact column and upload it again.");
            }

            $memo = trim($cells['memo'] ?? '');

            if (mb_strlen($memo) > 255) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, 'A line memo is at most 255 characters.');
            }

            $values['memo'] = $memo === '' ? null : $memo;
            $row = new ImportRow($number, $cells, $values, $refusals);
            $rows[] = $row;

            if (! $row->isRefused()) {
                $lines[] = new LineInput($values['account_id'], $values['amount'], $values['contact_id'], $values['memo']);
            }
        }

        $totals = $this->balances->totals(array_map(static fn (Money $amount): LineInput => new LineInput(0, $amount), $readable));

        return ['preview' => new ImportPreview($rows), 'lines' => $lines, 'totals' => $totals];
    }

    /**
     * Post the opening entry from the file, dated $date, once every row is
     * matched. $equityDifference as OpeningBalances::enter() takes it.
     *
     * @throws Refused file_unreadable, the refused rows (each sentence with its row), or what posting refuses
     */
    public function enter(string $bytes, string $date, string $memo = 'Opening balances', ?Money $equityDifference = null): LedgerEntry
    {
        return DB::transaction(function () use ($bytes, $date, $memo, $equityDifference): LedgerEntry {
            $read = $this->preview($bytes);
            $read['preview']->requireReady();

            return $this->balances->enter($date, $read['lines'], $memo, $equityDifference);
        });
    }

    /**
     * An amount cell: null when it cannot be read (with the reason added),
     * zero when empty.
     *
     * @param  list<Refusal>  $refusals
     */
    private function amount(string $cell, string $column, array &$refusals): ?Money
    {
        if (trim($cell) === '') {
            return Money::zero();
        }

        try {
            $amount = AmountParser::parse($cell);
        } catch (AmountException $unreadable) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_INVALID, "The {$column} \"{$cell}\" can't be read: {$unreadable->getMessage()}");

            return null;
        }

        if ($amount->isNegative()) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_INVALID, "The {$column} {$cell} is below zero. Put the amount in the other column instead.");

            return null;
        }

        return $amount;
    }
}
