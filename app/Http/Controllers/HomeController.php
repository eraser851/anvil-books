<?php

namespace App\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\Password\ResetNotice;
use App\Banking\AccountsAtTheBank;
use App\Banking\UndepositedFunds;
use App\Bills\BillsHome;
use App\Expenses\ExpenseRows;
use App\Expenses\MoneyOut;
use App\Http\Books\ToDo;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\SalesHome;
use App\Ledger\Balances;
use App\Ledger\FiscalYear;
use App\Ledger\LedgerCheckRecord;
use App\Ledger\Lock;
use App\Ledger\Reports\ByContact;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Recurring\DueList;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The first page after signing in: Home, as the approved 0.6 mockups draw it.
 *
 * Before anything is posted (mockups/books-0.6, home-new): three small cards
 * say where the books stand (the entries posted, the accounts in the chart, the
 * date the books are closed through), then the three first steps, each with
 * the button of its page when this person may use it.
 *
 * Once entries are posted, to someone who may see the books: first what waits
 * to be done (App\Http\Books\ToDo), then the figures in one row, then the
 * lists. The owner approved that order on December 26, 2026, in place of the
 * mockups' (books-0.6 to 0.9, home); what each part says is still theirs. The
 * figures: the first bank account's balance, what is owed to the business and
 * by it (with bills, what is owed on them and what of it is overdue), and,
 * with expenses, the money out this month and last. Under them,
 * the lock date and the ledger check's last result. Then how far each bank
 * account is reconciled, once one has a bank start, the most overdue invoices,
 * once invoicing is in use, and the latest entries. Every figure is read from
 * the services that work it out.
 *
 * The owner (and no one else) is reminded here about backups until they are
 * set up: no backup key yet, or a key file whose copy has not been confirmed
 * (see Anvil\Platform\Backup\KeyCopy). The desktop app has no terminal, so this is where a
 * desktop owner is told.
 *
 * Before all of it, once, at the first visit after a forgotten password was
 * reset: that it was, when and how (Anvil\Platform\Password\ResetNotice).
 */
class HomeController extends Controller
{
    /** The first steps, in order: words, the route and button of its page, and the gate that opens it. */
    private const FIRST_STEPS = [
        [
            'title' => 'Enter your opening balances',
            'text' => 'Your books start on the date of the opening entry, usually the first day of your fiscal year. Every balance you bring from before goes into that one entry.',
            'route' => 'opening',
            'button' => 'Opening balances',
            'gate' => 'view-books',
        ],
        [
            'title' => 'Add your customers and vendors',
            'text' => 'A line on receivables or payables names one, so you can see who owes what.',
            'route' => 'contacts',
            'button' => 'Contacts',
            'gate' => 'view-books',
        ],
        [
            'title' => 'Post your first journal entry',
            'text' => 'Date, memo, and two or more lines whose debits equal their credits.',
            'route' => 'journal.create',
            'button' => 'New journal entry',
            'gate' => 'post-entries',
        ],
    ];

    public function __invoke(Request $request, KeyCopy $copy, Lock $lock): View
    {
        $entries = self::orNothing(static fn (): int => LedgerEntry::query()->count()) ?? 0;
        $closedThrough = self::orNothing(static fn (): ?string => $lock->closedThrough());
        $backupReminder = Gate::allows('manage-backups') ? $copy->reminder() : null;
        $reset = ResetNotice::take($request);

        if ($entries > 0 && Gate::allows('view-books')) {
            return view('home-figures', $this->figures($closedThrough) + ['backupReminder' => $backupReminder, 'reset' => $reset]);
        }

        $steps = array_map(static fn (array $step): array => [...$step, 'exists' => Gate::allows($step['gate'])], self::FIRST_STEPS);

        return view('home', [
            'entries' => $entries,
            'accounts' => self::orNothing(static fn (): int => LedgerAccount::query()->count()) ?? 0,
            'closedThrough' => $closedThrough,
            'steps' => $steps,
            'backupReminder' => $backupReminder,
            'reset' => $reset,
        ]);
    }

    /**
     * What Home shows once entries are posted.
     *
     * @return array<string, mixed>
     */
    private function figures(?string $closedThrough): array
    {
        $today = Clock::date();
        $lastChange = LockChange::query()->orderByDesc('id')->first();
        $bank = LedgerAccount::query()->where('subtype', 'bank')->whereNull('retired_at')->orderBy('code')->first();
        $balances = app(Balances::class)->asOf($today);
        $latest = LedgerEntry::query()->orderByDesc('id')->limit(3)->get();
        $totals = [];

        foreach ($latest as $entry) {
            $totals[$entry->id] = Money::ofMinor((int) $entry->lines()->where('amount_minor', '>', 0)->sum('amount_minor'));
        }

        $figures = [
            'today' => $today,
            'closedThrough' => $closedThrough,
            'lastChange' => $lastChange,
            'yearClosed' => $closedThrough !== null && $lastChange?->kind === LockChange::YEAR_CLOSE && app(FiscalYear::class)->isYearEnd($closedThrough) ? $lastChange->fiscal_year : null,
            'bank' => $bank,
            'bankBalance' => $bank === null ? null : ($balances[$bank->id] ?? Money::zero()),
            'check' => app(LedgerCheckRecord::class)->last(),
            'byContact' => app(ByContact::class)->on($today),
            'latest' => $latest,
            'totals' => $totals,
            // Null while bills have no start date: then Home says nothing of them (mockups/books-0.11, home).
            'bills' => app(BillsHome::class)->on($today),
            'recurringDue' => count(app(DueList::class)->on($today)),
        ] + $this->sales($today) + $this->moneyOut($today) + $this->bank();

        return $figures + ['toDo' => ToDo::lines($figures)];
    }

    /**
     * Home's sales figures (mockups/books-0.7: home, home-first), once invoicing
     * is in use (a start date set, or an invoice carried in): owed to you,
     * overdue and credits, and the five most overdue invoices
     * (App\Invoicing\SalesHome); before the first issued invoice, "No
     * invoices yet". Only ever drawn for someone who may view the books.
     *
     * @return array{sales: array<string, mixed>|null, issued: bool}
     */
    private function sales(string $today): array
    {
        $inUse = app(InvoicingSettings::class)->startDate() !== null || Invoice::query()->exists();

        return [
            'sales' => $inUse ? app(SalesHome::class)->on($today) : null,
            'issued' => $inUse && Invoice::query()->where('kind', 'invoice')->exists(),
        ];
    }

    /**
     * Money out this month and last, once a document is recorded, and every
     * card with what it is owed (App\Expenses\MoneyOut). A check of the ledger
     * that passed, or was never run, is said only without exactly one card
     * (mockups/books-0.8, BM127); one that found a problem is always "to do".
     *
     * @return array{moneyOut: array<string, mixed>|null, cards: list<array{account: LedgerAccount, owed: Money}>, showCheck: bool}
     */
    private function moneyOut(string $today): array
    {
        $out = app(MoneyOut::class)->on($today);

        return ['moneyOut' => ExpenseRows::exist() ? $out : null, 'cards' => $out['cards'], 'showCheck' => count($out['cards']) !== 1];
    }

    /**
     * What Home says of the bank, once an account has a bank start (mockups/books-0.9: home, home-undeposited): the lines
     * to match and how far each account is reconciled; and the payments that have waited too long to be paid in, whether
     * or not the bank's lines are kept here.
     *
     * @return array{bankPanel: array{to_match: int, accounts: list<array<string, mixed>>}|null, waitingLong: list<array<string, mixed>>}
     */
    private function bank(): array
    {
        $started = array_values(array_filter(app(AccountsAtTheBank::class)->all(), static fn (array $row): bool => $row['start'] !== null));

        return [
            'bankPanel' => $started === [] ? null : ['to_match' => array_sum(array_column($started, 'to_match')), 'accounts' => $started],
            'waitingLong' => app(UndepositedFunds::class)->waitingLong(),
        ];
    }

    /**
     * A figure for the cards, or null when the ledger's tables cannot be read (a
     * database not yet migrated): Home still opens, and says nothing is there yet.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private static function orNothing(Closure $read): mixed
    {
        try {
            return $read();
        } catch (QueryException) {
            return null;
        }
    }
}
