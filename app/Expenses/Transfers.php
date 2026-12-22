<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Transfers (the expenses plan's sections E and I): money moved between two of
 * the business's own bank or card accounts. Paying the card is a transfer from
 * checking to the card. It names no vendor and has no lines.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The ledger's writer lock, first: a transfer names no contact and no
 *     other document, so there is nothing to lock before it. Then the request
 *     key: a transfer already recorded with it is returned.
 *  2. Every refusal at once, nothing written: the date (closed books, before
 *     the books' start); the amount above zero; each account a bank or card
 *     account that is not retired; the two not the same; the reference and
 *     memo not too long.
 *  3. The entry (the from account down, then the to account up), the row and
 *     the history line.
 *
 * It cannot block a void for ever, nor a void it: a void locks the row it
 * voids and then waits for the ledger, and a transfer being recorded, which
 * holds the ledger, asks for no transfer's row but its own new one (nextId()
 * says why reading the largest id is a plain read).
 */
final class Transfers
{
    public const SOURCE_TYPE = Transfer::DOCUMENT_TYPE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly ExpenseForms $forms,
        private readonly Receipts $receipts,
    ) {}

    /**
     * Record a transfer, or return the one this form already recorded.
     * $fields: ['transfer_date' => ?'YYYY-MM-DD' (today when left out),
     * 'from_account_id' => int, 'to_account_id' => int, 'amount_minor' => int,
     * 'reference' => ?string, 'memo' => ?string, 'receipts' => the files given
     * with the form, as Expenses::record()'s].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): Transfer
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['transfer_date'] ?? null, Clock::date());
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        try {
            return DB::transaction(function () use ($fields, $requestKey, $date, $files, $refusedFiles): Transfer {
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $amount = SettlementForms::integer($fields['amount_minor'] ?? null);
                $from = self::account($fields['from_account_id'] ?? null);
                $to = self::account($fields['to_account_id'] ?? null);
                $reference = SettlementForms::text($fields['reference'] ?? null);
                $memo = SettlementForms::text($fields['memo'] ?? null);

                $refusals = [
                    ...$this->forms->dates($date, 'a transfer'),
                    ...$this->forms->amount($amount),
                    ...self::accounts($from, $to),
                    ...$this->forms->referenceAndMemo($reference, $memo),
                    ...$refusedFiles,
                ];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($date, $from, $to, $amount, $reference, $memo, $files, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /** The transfer a form already made, if any (a plain read, under the ledger's lock: see ExpenseWriter::byRequestKey()). */
    public function byRequestKey(string $requestKey): ?Transfer
    {
        return Transfer::query()->where('request_key', $requestKey)->first();
    }

    private static function account(mixed $id): ?LedgerAccount
    {
        $id = SettlementForms::integer($id);

        return $id === null ? null : LedgerAccount::query()->find($id);
    }

    /** @return list<Refusal> */
    private static function accounts(?LedgerAccount $from, ?LedgerAccount $to): array
    {
        $refusals = [];

        foreach (['from' => $from, 'to' => $to] as $side => $account) {
            if (! ExpenseAccounts::isMoney($account)) {
                $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_MONEY, "Choose a bank or card account to move the money {$side}, one that is in the chart and not retired.");
            }
        }

        if ($from !== null && $from->id === $to?->id) {
            $refusals[] = Refusal::of(Reasons::TRANSFER_SAME_ACCOUNT, "From and To are both {$from->code} {$from->name}. A transfer moves money between two different accounts: choose another in To.");
        }

        return $refusals;
    }

    /** @param list<ReceiptFile> $files the receipts given with the form */
    private function write(string $date, LedgerAccount $from, LedgerAccount $to, int $amount, ?string $reference, ?string $memo, array $files, string $requestKey): Transfer
    {
        $batch = History::batch();
        $values = [
            'transfer_date' => $date, 'from_account_id' => $from->id, 'to_account_id' => $to->id,
            'amount_minor' => $amount, 'reference' => $reference, 'memo' => $memo,
        ];
        $transfer = new Transfer($values + ['request_key' => $requestKey, 'recorded_at' => Clock::utc(), 'recorded_by' => auth()->id()]);

        // Insert-only, so written once, whole: the id the entry names is chosen first (ExpenseWriter::nextId()).
        $transfer->id = ExpenseWriter::nextId(Transfer::class);

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $transfer->id, 'made'),
            $date,
            mb_substr("{$transfer->label()}, {$from->code} {$from->name} to {$to->code} {$to->name}".ExpenseForms::methodAndReference(null, $reference), 0, 500),
            self::SOURCE_TYPE,
            [new LineInput($from->id, -$amount), new LineInput($to->id, $amount)],
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for transfer {$transfer->id} was posted already.");
        }

        $transfer->entry_id = $entry->id;
        $transfer->save();

        History::record(Action::TRANSFER_RECORDED, Action::SUBJECT_TRANSFER, $transfer->id, null, [
            ...array_diff_key($values, ['memo' => true]),
            'entry' => $entry->number,
        ], $batch);

        $this->receipts->keepWith($transfer, $files, $requestKey, $batch);

        return $transfer;
    }
}
