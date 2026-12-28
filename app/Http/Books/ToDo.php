<?php

namespace App\Http\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Bills\BillsHome;
use App\Bills\Payables;
use App\Http\Banking\BankPages;
use App\Http\Controllers\Bills\BillsController;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\Gate;

/**
 * Home's "To do": what waits for the person, each line saying what and how
 * much, with one link to the place that deals with it. A line is there only
 * while its condition holds, and links only where this person may go. It works
 * out no figure of its own: each is Home's, or counted as the page the line
 * links to counts it.
 */
final class ToDo
{
    /**
     * @param  array<string, mixed>  $figures  what HomeController gathers for the page
     * @return list<array{what: string, more: string|null, href: string, link: string, about: string}> the link's words, and the rest of its name for a screen reader
     */
    public static function lines(array $figures): array
    {
        return array_values(array_filter([
            self::check($figures['check']),
            self::bankLines($figures['bankPanel']),
            self::notPaidIn($figures['waitingLong']),
            self::overdue($figures['sales']),
            self::billsOverdue($figures['bills']),
            self::recurringDue($figures['recurringDue']),
            self::billsDueSoon($figures['bills']),
            ...array_map(self::card(...), $figures['cards']),
            self::invoiceDrafts(),
            self::journalDrafts(),
        ]));
    }

    /** @param array<string, mixed>|null $check LedgerCheckRecord::last() */
    private static function check(?array $check): ?array
    {
        return $check === null || $check['passed'] ? null : self::line(
            'The ledger check found a problem',
            'On '.Figures::words(Clock::local($check['at'])->format('Y-m-d')).', when '.Figures::count($check['entries'], 'entry was', 'entries were').' checked.',
            route('about.show').'#ledger-check', 'See the check', ' of the ledger',
        );
    }

    /** @param array{to_match: int, accounts: list<array<string, mixed>>}|null $panel */
    private static function bankLines(?array $panel): ?array
    {
        if ($panel === null || $panel['to_match'] === 0) {
            return null;
        }

        $with = array_values(array_filter($panel['accounts'], static fn (array $row): bool => $row['to_match'] > 0));

        return self::line(
            Figures::count($panel['to_match'], 'bank line', 'bank lines').' to match',
            implode(', ', array_map(static fn (array $row): string => BankPages::account($row['account']).(count($with) > 1 ? ': '.number_format($row['to_match']) : ''), $with)),
            count($with) === 1 ? route('bank.account', $with[0]['account']) : route('bank'),
            Gate::allows('reconcile-bank') ? 'Match' : 'See', ' the bank lines',
        );
    }

    /** @param list<array<string, mixed>> $waiting UndepositedFunds::waitingLong(), oldest first */
    private static function notPaidIn(array $waiting): ?array
    {
        if ($waiting === []) {
            return null;
        }

        $many = count($waiting);
        $since = Dates::plain((string) $waiting[0]['payment']->payment_date);

        return self::line(
            Figures::money(Money::ofMinor(array_sum(array_map(static fn (array $row): int => $row['payment']->amount_minor, $waiting)))).' has not been paid in',
            ($many === 1 ? '1 payment is in Undeposited funds' : "{$many} payments are in Undeposited funds, the oldest")." for {$waiting[0]['days']} days, since ".Figures::words($since).'.',
            route('bank.undeposited'), $many === 1 ? 'See it' : 'See them', ', not paid in yet',
        );
    }

    /** @param array<string, mixed>|null $sales SalesHome::on() */
    private static function overdue(?array $sales): ?array
    {
        return $sales === null || $sales['overdue_count'] === 0 ? null : self::line(
            Figures::count($sales['overdue_count'], 'invoice', 'invoices').' overdue, '.Figures::money(Money::ofMinor($sales['overdue_minor'])),
            null,
            route('sales', ['status' => 'overdue']), $sales['overdue_count'] === 1 ? 'See it' : 'See them', ', overdue',
        );
    }

    /** @param array<string, mixed>|null $bills BillsHome::on() */
    private static function billsOverdue(?array $bills): ?array
    {
        return $bills === null || $bills['overdue_count'] === 0 ? null : self::line(
            Figures::count($bills['overdue_count'], 'bill', 'bills').' overdue, '.Figures::money(Money::ofMinor($bills['overdue_minor'])),
            null,
            route('expenses.bills', ['status' => Payables::STATUS_OVERDUE]), $bills['overdue_count'] === 1 ? 'See it' : 'See them', $bills['overdue_count'] === 1 ? ', the overdue bill' : ', the overdue bills',
        );
    }

    /** What is due under Recurring (mockups/books-0.12, home): how many dates, and no amount, which a schedule may leave open. */
    private static function recurringDue(int $count): ?array
    {
        return $count === 0 ? null : self::line(
            Figures::count($count, 'recurring date', 'recurring dates').' due',
            null,
            route('recurring'), $count === 1 ? 'See it' : 'See them', ', recurring',
        );
    }

    /** @param array<string, mixed>|null $bills BillsHome::on() */
    private static function billsDueSoon(?array $bills): ?array
    {
        return $bills === null || $bills['due_soon_count'] === 0 ? null : self::line(
            Figures::count($bills['due_soon_count'], 'bill', 'bills').' due in the next '.BillsHome::DUE_SOON.' days, '.Figures::money(Money::ofMinor($bills['due_soon_minor'])),
            null,
            route('expenses.bills', ['status' => BillsController::DUE_SOON]), $bills['due_soon_count'] === 1 ? 'See it' : 'See them', ', due soon',
        );
    }

    /** @param array{account: LedgerAccount, owed: Money} $card */
    private static function card(array $card): ?array
    {
        if (! $card['owed']->isPositive()) {
            return null;
        }

        $name = ExpenseWords::account($card['account']);
        $pays = ! $card['account']->isRetired() && Gate::allows('record-expenses');

        return self::line(
            "{$name} owed ".Figures::money($card['owed']),
            null,
            $pays ? route('expenses.transfers.create', ['card' => $card['account']->id]) : route('accounts.card', $card['account']),
            $pays ? 'Pay this card' : 'See this card', ", {$name}",
        );
    }

    /** Counted as Sales counts them (InvoicesController@index). */
    private static function invoiceDrafts(): ?array
    {
        $count = InvoiceDraft::query()->whereNull('issued_invoice_id')->count();

        return $count === 0 ? null : self::line(Figures::count($count, 'invoice draft', 'invoice drafts').' not issued', null, route('sales', ['status' => 'draft']), $count === 1 ? 'See it' : 'See them', $count === 1 ? ', the invoice draft' : ', the invoice drafts');
    }

    /** Counted as the journal's drafts page counts them (DraftsController@index), for whoever may open it. */
    private static function journalDrafts(): ?array
    {
        $count = Gate::allows('post-entries') ? JournalDraft::query()->whereNull('posted_entry_id')->count() : 0;

        return $count === 0 ? null : self::line(Figures::count($count, 'journal draft', 'journal drafts').' not posted', null, route('journal.drafts'), $count === 1 ? 'See it' : 'See them', $count === 1 ? ', the journal draft' : ', the journal drafts');
    }

    /** @return array{what: string, more: string|null, href: string, link: string, about: string} */
    private static function line(string $what, ?string $more, string $href, string $link, string $about): array
    {
        return ['what' => $what, 'more' => $more, 'href' => $href, 'link' => $link, 'about' => $about];
    }
}
