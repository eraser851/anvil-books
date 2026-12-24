<?php

namespace App\Http\Banking;

use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\EntriesAtTheBank;
use App\Banking\LineAtStart;
use App\Banking\PaymentsInDeposits;
use App\Expenses\ExpenseAccounts;
use App\Http\Books\Figures;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;

/**
 * What the bank has of an entry, for the page of the document that posted it
 * (mockups/books-0.9, expense-bank-line), and where a refusal to void or
 * reverse it leads (void-refused-matched, void-refused-reconciled). It only
 * says what App\Banking knows.
 *
 * @phpstan-type Fact array{term: string, account: string|null, words: string, url: string|null, through: string|null, matched: bool}
 */
final class AtTheBank
{
    public function __construct(
        private readonly EntriesAtTheBank $entries,
        private readonly BankLineReading $lines,
        private readonly BankStartReading $starts,
    ) {}

    /**
     * One fact for each line of the entry on an account whose lines come from the bank: the bank line it is matched to,
     * "Not yet", or that a bank start settled it. An account with no bank start says nothing. The accounts are named
     * when there are two, as a transfer has.
     *
     * @param  bool  $open  whether a line with no match is worth a word: not once the document is void
     * @return list<Fact>
     */
    public function of(int $entryId, bool $open = true): array
    {
        $matches = collect($this->entries->matchesOf($entryId))->keyBy('account_id');
        $lines = LedgerLine::query()->with('account')->where('entry_id', $entryId)->orderBy('line_no')->get()
            ->filter(static fn (LedgerLine $line): bool => in_array($line->account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true))->unique('account_id')->values();
        $facts = [];

        foreach ($lines as $line) {
            $match = $matches->get($line->account_id);
            $start = $match === null && $open ? $this->starts->standing($line->account_id) : null;

            if ($match === null && $start === null) {
                continue;
            }

            $facts[] = [
                'term' => BankPages::isCard($line->account) ? 'On the card\'s statement' : 'On the bank\'s statement',
                'account' => $lines->count() > 1 ? BankPages::account($line->account) : null,
                'words' => match (true) {
                    $match !== null => $this->bankDates($match),
                    $this->starts->at($line) === LineAtStart::Settled => 'Before the bank start of '.Figures::words(Dates::plain($start->start_date)),
                    default => 'Not matched yet',
                },
                'url' => $match === null ? null : route('bank.matches.show', $match),
                'through' => $match === null ? null : $this->lines->reconciledWith($match),
                'matched' => $match !== null,
            ];
        }

        return $facts;
    }

    /**
     * Each refusal's first sentence as a link, when it is about the bank: to the match in the way, or to the bank start.
     *
     * @param  list<Refusal>  $refusals
     * @return array<int, array{text: string, href: string}> by the refusal's place in the list
     */
    public function leads(array $refusals, ?int $entryId): array
    {
        $ofTheBank = array_filter($refusals, static fn (Refusal $refusal): bool => in_array($refusal->reason, [Reasons::ENTRY_MATCHED, Reasons::ENTRY_RECONCILED, Reasons::ENTRY_SETTLED], true));

        if ($ofTheBank === [] || $entryId === null) {
            return [];
        }

        // The refusals name the entry's matches one by one, in this order (EntriesAtTheBank::holding()).
        $matches = $this->entries->matchesOf($entryId);
        $leads = [];

        foreach ($ofTheBank as $index => $refusal) {
            $settled = $refusal->reason === Reasons::ENTRY_SETTLED;
            $to = $settled ? $this->starts->settling($entryId) : array_shift($matches);

            if ($to !== null) {
                $href = route($settled ? 'bank.starts.show' : 'bank.matches.show', $to);
                $leads[$index] = ['text' => (string) strstr($refusal->sentence, '.', true), 'href' => $href];
            }
        }

        return $leads;
    }

    /**
     * Whether a payment still waits in undeposited funds, the deposit it was paid in with, and the bank's line that took it back.
     *
     * @return array{waits: bool, paidInWith: array{name: string, url: string, bank: list<Fact>}|null, returned: array{date: string, url: string, name: string|null, deposit: string|null, entry: LedgerEntry|null}|null}
     */
    public function ofPayment(CustomerPayment $payment, ?DocumentVoid $void): array
    {
        [$id] = PaymentsInDeposits::holding($payment->id, false);
        $deposit = $id === null ? null : Deposit::query()->find($id);
        $return = $void === null ? null : Deposit::query()->with('entry')->where('returned_payment_id', $payment->id)->first();
        $match = $void === null ? null : BankMatch::query()->where('made', 'returned')
            ->where('document_type', $return === null ? 'void' : Deposit::DOCUMENT_TYPE)->where('document_id', $return->id ?? $void->id)->first();

        return [
            'waits' => $void === null && $deposit === null && SettlementForms::isUndepositedFunds(LedgerAccount::query()->find($payment->account_id)),
            'paidInWith' => $deposit === null ? null : ['name' => $deposit->label(), 'url' => route('bank.deposits.show', $deposit), 'bank' => $this->of($deposit->entry_id)],
            'returned' => $match === null || $void === null ? null : ['date' => Dates::plain((string) $void->void_date), 'url' => route('bank.matches.show', $match), 'name' => $return?->label(), 'deposit' => $return === null ? null : route('bank.deposits.show', $return), 'entry' => $return?->entry],
        ];
    }

    /** "August 5, 2027", or the dates of several, or what it is matched to when the bank has no line in it. */
    private function bankDates(BankMatch $match): string
    {
        $dates = BankMatchLine::query()->with('bankLine')->where('bank_match_id', $match->id)->whereNotNull('bank_line_id')->get()
            ->map(static fn (BankMatchLine $line): string => Dates::plain((string) $line->bankLine?->line_date))->sort()->unique()->values();

        return match ($dates->count()) {
            0 => 'Matched to other lines in the books',
            1 => Figures::words($dates[0]),
            2 => Figures::words($dates[0]).' and '.Figures::words($dates[1]),
            default => Figures::words($dates[0]).' to '.Figures::words((string) $dates->last()),
        };
    }
}
