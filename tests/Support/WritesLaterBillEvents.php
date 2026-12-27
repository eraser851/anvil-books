<?php

namespace Tests\Support;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\ImportTicks;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\LedgerLine;

/**
 * STAND-IN, NOT A REPLAY. What is left of the bills fixture that no service
 * does yet: "Record as" a bill payment on a bank line (the bills plan's order
 * step 7). The line is typed through App\Banking\BankImports, as the bank's
 * own replay types one, and the payment is recorded by ReplaysLarkspurBills
 * through App\Bills\BillPayments; here the two are only matched, by hand
 * (App\Banking\BankMatches), so that the bank has the payment. The fixture's
 * match says it was recorded from the line, with the form's key; this one does
 * not, and nothing compares it.
 *
 * When step 7 records from the line, this file goes.
 */
trait WritesLaterBillEvents
{
    private ?int $laterLine = null;

    /** @param array<string, mixed> $event of type typed_lines, with one line */
    protected function typeTheBanksLine(array $event): void
    {
        $lines = array_map(static fn (array $line): array => ['amount_minor' => $line['amount']] + $line, $event['lines']);
        $import = app(BankImports::class)->type($this->accountId($event['account']), $lines, new ImportTicks, md5($event['key']))->import;
        $this->laterLine = (int) $import?->lines()->sole()->id;
    }

    protected function matchTheBanksLine(BillPayment $payment): BankMatch
    {
        return app(BankMatches::class)->make([
            'account_id' => $payment->account_id,
            'bank_lines' => [['id' => $this->laterLine, 'attempt' => 0]],
            'ledger_lines' => [LedgerLine::query()->where('entry_id', $payment->entry_id)->where('account_id', $payment->account_id)->sole()->id],
            'start_items' => [],
        ], md5('match-keyline-line'));
    }
}
