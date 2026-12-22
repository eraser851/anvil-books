<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\ExpenseVoids;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Voiding an expense, a vendor refund or a sales tax payment, and "Void and
 * copy" for an expense (mockups/books-0.8, BM153 to BM158): the date and the
 * reason, one question, then the void (App\Expenses\ExpenseVoids). After "Void
 * and copy" the expense form opens, filled from the voided expense.
 */
class ExpenseVoidsController extends Controller
{
    public function __construct(
        private readonly ExpenseVoids $voids,
        private readonly Lock $lock,
    ) {}

    /** The form, empty: today's date (or the document's, when later). A document void already goes to its page. */
    public function form(Request $request, Expense $expense): Response|RedirectResponse
    {
        if (DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id)->exists()) {
            return redirect()->route('expenses.show', $expense);
        }

        return $this->page($expense, Settling::startDate(Clock::date(), Dates::plain((string) $expense->expense_date)), '', RequestKeys::make(), $request->query('copy') === '1' && self::copies($expense), new Problems);
    }

    public function store(Request $request, Expense $expense): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $reason, $key, $step] = [$text('date'), $text('reason'), $text('key'), $text('step')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();
        $copy = self::copies($expense) && $text('copy') === '1';

        if ($step === 'edit') {
            return $this->page($expense, $date, $reason, $key, $copy, new Problems);
        }

        if ($step === 'confirm') {
            return $this->record($expense, $date, $reason, $key, $copy);
        }

        $refusals = Dates::isDate($date) ? $this->voids->refusalsOn($expense, $date, $reason) : [
            Refusal::of(Reasons::DATE_INVALID),
            // The rest, on a date nothing is said about: the reason, and what stands in the way whatever the date.
            ...array_filter($this->voids->refusalsOn($expense, Settling::startDate(Clock::date(), Dates::plain((string) $expense->expense_date)), $reason), static fn (Refusal $refusal): bool => (ExpenseWords::VOID[$refusal->reason] ?? null) !== 'v-date'),
        ];

        return $refusals === [] ? $this->confirm($expense, $date, $reason, $key, $copy) : $this->refused($refusals, $expense, $date, $reason, $key, $copy);
    }

    private function record(Expense $expense, string $date, string $reason, string $key, bool $copy): Response|RedirectResponse
    {
        try {
            $void = $copy ? $this->voids->voidAndCopy($expense, $date, $reason, $key)->void : $this->voids->voidExpense($expense, $date, $reason, $key);
        } catch (Refused $refused) {
            return $this->refused($refused->refusals(), $expense, $date, $reason, $key, $copy);
        }

        if ($copy) {
            return redirect()->route('expenses.create', ['copy' => $expense->id]);
        }

        $entry = LedgerEntry::query()->find($void->reversal_entry_id, ['id', 'number']);

        return redirect()->route('expenses.show', $expense)->with('news', [
            'done' => "{$expense->label()} was voided", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $void->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(array $refusals, Expense $expense, string $date, string $reason, string $key, bool $copy): Response
    {
        $problems = new Problems;
        ExpenseWords::voidRefused($refusals, $expense, $date, $problems, $this->lock->closedThrough());

        return $this->page($expense, $date, $reason, $key, $copy, $problems, 422);
    }

    /** "Void Expense 8?": what the void posts and does, and that it is final. */
    private function confirm(Expense $expense, string $date, string $reason, string $key, bool $copy): Response
    {
        $expense->load(['contact', 'account', 'lines.account', 'entry']);
        [$name, $words, $amount] = [$expense->label(), Dates::words($date), Settling::words($expense->amount_minor)];
        $dated = Dates::plain((string) $expense->expense_date);
        $closedThrough = $this->lock->closedThrough();
        // The void turns the document's entry around: an expense's money comes back, a refund's goes out again.
        $back = $expense->kind === Expense::KIND_VENDOR_REFUND ? -$expense->amount_minor : $expense->amount_minor;
        $only = $expense->lines->count() === 1 ? $expense->lines->first()->account : null;
        $points = [sprintf(
            'It posts a reversal dated %s: every line of %s turned around, so %s by %s and %s.',
            $words, $expense->entry->number, self::changes($expense->account, $back), $amount,
            $only === null ? 'each line\'s account goes back by its amount' : self::changes($only, -$back).' by the same in '.ExpenseWords::month($date, $date),
        )];

        if ($closedThrough !== null && $dated <= $closedThrough) {
            $month = ExpenseWords::month($dated, $date);
            $points[] = "{$month} is closed: {$month} keeps the {$amount}, and its figures do not change.";
        }

        if ($copy) {
            $points[] = sprintf('Then the expense form opens, filled from %s and dated %s, ready to correct.', $name, Dates::words($this->voids->copyForm($expense)['expense_date']));
        }

        $points[] = 'A void is final: it can\'t be undone.';
        $points[] = "{$name} stays listed, marked void. Nothing recorded is edited.";

        return response()->view('invoicing.settle.confirm', [
            'title' => "Void {$name}?",
            'eyebrow' => $name,
            'facts' => [[$name, implode(', ', array_filter([Dates::words($dated), $expense->contact?->name, $amount])), null], ['Void date', $words, $date], ['Reason', $reason, null]],
            'points' => $points,
            'posts' => Settling::turnedAround($expense->entry_id),
            'postsTitle' => "The reversal of {$expense->entry->number}",
            'postsNote' => "Each line of {$expense->entry->number} with its debit and credit swapped, dated {$words}.",
            'action' => route('expenses.void.store', $expense),
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key, 'copy' => $copy ? '1' : '0'],
            'button' => $copy ? 'Void and copy' : "Void {$name}",
            'back' => 'Back to the form, as typed',
        ]);
    }

    /** "2010 Credit card owed falls", "1010 Checking rises": how an amount (plus a debit) changes an account. */
    private static function changes(LedgerAccount $account, int $amount): string
    {
        return (string) preg_replace(['/ up$/', '/ down$/'], [' rises', ' falls'], ExpenseWords::moves($account, $amount));
    }

    private static function copies(Expense $expense): bool
    {
        return $expense->kind === Expense::KIND_EXPENSE;
    }

    private function page(Expense $expense, string $date, string $reason, string $key, bool $copy, Problems $problems, int $code = 200): Response
    {
        return response()->view('expenses.void', [
            'expense' => $expense->load(['contact', 'account', 'entry']),
            'noun' => ExpenseWords::noun($expense),
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'copies' => self::copies($expense),
            'copy' => $copy,
            'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
