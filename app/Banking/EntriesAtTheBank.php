<?php

namespace App\Banking;

use App\Bills\BillPayments;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\VoidCheck;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankStartItem;
use App\Models\BillPayment;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Transfer;
use App\Models\VendorCreditRefund;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the bank has is not voided (the bank import plan's section J, "One
 * check, in one place"). An entry is not reversed while a line of it
 *
 *  - is in a match that stands (entry_matched): take the match off first;
 *  - is in one that a finished statement holds (entry_reconciled);
 *  - was settled at a bank start that stands (entry_settled, R19).
 *
 * It is one rule, asked in two places. The posting asks it of every reversal,
 * whoever posts it, with the ledger held (ReversalsAtTheBank): an expense's
 * void, a payment's, a deposit's, a journal entry's own reversal and the
 * opening entry's. And the services that void a document ask it from
 * VoidChecks, so a page can say it before the question.
 *
 * An entry with no line on a bank account has nothing in a match, so this says
 * nothing of it: a payment into undeposited funds is held by its deposit
 * (PaymentsInDeposits, R20).
 *
 * Which finished statement holds a match is BankLineReading::reconciledWith()'s
 * to say. It reads the rows of finished statements that were not undone, their
 * end dates and, for lines in the books alone, their last match, and nothing
 * else of them (Reconciliations writes those rows).
 *
 * Under the ledger's lock every row that decides is read with a shared lock
 * (VoidCheck says why). They are the bank's own rows, whose every writer holds
 * the ledger first, so none of these reads waits for another writer.
 *
 * A payment the bank returned, a customer's or one of bills, is let past while ReturnedPayments writes its
 * void, and only then (R16).
 */
final class EntriesAtTheBank implements VoidCheck
{
    /** The documents whose entry may have a line on a bank account, by what a void calls them. */
    private const DOCUMENTS = [
        Expense::DOCUMENT_TYPE => Expense::class,
        Transfer::DOCUMENT_TYPE => Transfer::class,
        DocumentVoids::CUSTOMER_PAYMENT => CustomerPayment::class,
        DocumentVoids::CUSTOMER_REFUND => CustomerRefund::class,
        Deposit::DOCUMENT_TYPE => Deposit::class,
        BillPayment::DOCUMENT_TYPE => BillPayment::class,
        VendorCreditRefund::DOCUMENT_TYPE => VendorCreditRefund::class,
    ];

    public function __construct(
        private readonly BankMatchReading $matches,
        private readonly BankLineReading $lines,
        private readonly BankStartReading $starts,
        private readonly EntrySources $sources,
    ) {}

    public function check(string $documentType, int $documentId, string $date, bool $locked): array
    {
        $model = self::DOCUMENTS[$documentType] ?? null;
        $entryId = $model === null ? null : $model::query()->whereKey($documentId)->value('entry_id');

        return $entryId === null ? [] : $this->holding((int) $entryId, $locked);
    }

    /**
     * Why an entry is not reversed: one refusal for each match that holds a
     * line of it (a transfer may have one on each account), then one when a
     * bank start settled one. None when the bank has nothing of it.
     *
     * @param  bool  $locked  whether the ledger is held, and the rows are to be read with shared locks
     * @return list<Refusal>
     */
    public function holding(int $entryId, bool $locked): array
    {
        if (ReturnedPayments::isTakingBack($entryId)) {
            return [];
        }

        $source = (string) LedgerEntry::query()->whereKey($entryId)->value('source_type');
        $done = $this->sources->isRegistered($source) ? 'voided' : 'reversed';
        $refusals = [];

        foreach ($this->matchesOf($entryId, $locked) as $match) {
            $through = $this->lines->reconciledWith($match, $locked);
            $refusals[] = $through === null
                ? Refusal::of(Reasons::ENTRY_MATCHED, "This is matched to {$this->otherSide($match, $locked)}. Take the match off first.")
                : Refusal::of(Reasons::ENTRY_RECONCILED, sprintf(
                    'This is on the statement reconciled through %s. It cannot be %s. If that statement is the latest, it can be undone first. If only the account was wrong, a journal entry moves the amount between the two accounts, and the bank is not touched.%s',
                    Dates::words($through),
                    $done,
                    in_array($source, [CustomerPayments::SOURCE_TYPE, BillPayments::SOURCE_TYPE], true) ? ' If the bank returned the payment, record that from the bank\'s own line.' : '',
                ));
        }

        $start = $this->starts->settling($entryId, $locked);

        if ($start !== null) {
            $refusals[] = Refusal::of(Reasons::ENTRY_SETTLED, sprintf(
                'This was already at the bank when the bank start of %s was given. It cannot be %s while that start stands.',
                Dates::words(Dates::plain($start->start_date)),
                $done,
            ));
        }

        return $refusals;
    }

    /** @return list<BankMatch> the standing matches that hold a line of the entry, under its own name or as an item of a bank start, by id */
    public function matchesOf(int $entryId, bool $locked = false): array
    {
        $lock = self::lock($locked);
        $lines = self::ids(LedgerLine::query()->where('entry_id', $entryId)->pluck('id')->all());
        $items = $lines === [] ? [] : self::ids($lock(BankStartItem::query()->whereIn('ledger_line_id', $lines)->orderBy('id'))->pluck('id')->all());
        $matches = array_values(array_unique([
            ...array_values($this->matches->standing(BankMatchReading::MONEY_LINE, $lines, $locked)),
            ...array_values($this->matches->standing(BankMatchReading::START_ITEM, $items, $locked)),
        ]));

        return $matches === [] ? [] : array_values($lock(BankMatch::query()->whereIn('id', $matches)->orderBy('id'))->get()->all());
    }

    /** "the bank's line of August 20, 2027", or what else the match holds the entry to. */
    private function otherSide(BankMatch $match, bool $locked): string
    {
        $lock = self::lock($locked);
        $bank = self::ids($lock(BankMatchLine::query()->where('bank_match_id', $match->id)->whereNotNull('bank_line_id')->orderBy('id'))->pluck('bank_line_id')->all());

        if ($bank === []) {
            return 'other lines in the books';
        }

        $dates = $lock(BankLine::query()->whereIn('id', $bank)->orderBy('line_date')->orderBy('id'))->pluck('line_date')
            ->map(static fn (mixed $date): string => Dates::words(Dates::plain((string) $date)))->all();

        return match (count($dates)) {
            1 => "the bank's line of {$dates[0]}",
            2 => "the bank's lines of {$dates[0]} and {$dates[1]}",
            default => sprintf('%d of the bank\'s lines, from %s to %s', count($dates), $dates[0], $dates[count($dates) - 1]),
        };
    }

    /** @return \Closure(Builder<covariant \Illuminate\Database\Eloquent\Model>): Builder<covariant \Illuminate\Database\Eloquent\Model> */
    private static function lock(bool $locked): \Closure
    {
        return static fn (Builder $query): Builder => $locked ? $query->sharedLock() : $query;
    }

    /** @param array<array-key, mixed> $ids @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
    }
}
