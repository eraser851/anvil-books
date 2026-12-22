<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\ExpenseVoids;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\DocumentPages;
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
use App\Models\Transfer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Voiding an expense, a vendor refund, a sales tax payment or a transfer, and
 * "Void and copy" for an expense (mockups/books-0.8, BM153 to BM158): the date and the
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
        return $this->start($expense, $request->query('copy') === '1');
    }

    public function store(Request $request, Expense $expense): Response|RedirectResponse
    {
        return $this->sent($request, $expense);
    }

    /** The same form and question for a transfer: no sheet of its own shows them. */
    public function transferForm(Transfer $transfer): Response|RedirectResponse
    {
        return $this->start($transfer, false);
    }

    public function transferStore(Request $request, Transfer $transfer): Response|RedirectResponse
    {
        return $this->sent($request, $transfer);
    }

    private function start(Expense|Transfer $document, bool $copy): Response|RedirectResponse
    {
        if (DocumentVoid::query()->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->exists()) {
            return redirect()->to(DocumentPages::address($document));
        }

        return $this->page($document, Settling::startDate(Clock::date(), ExpenseWords::dated($document)), '', RequestKeys::make(), $copy && self::copies($document), new Problems);
    }

    private function sent(Request $request, Expense|Transfer $document): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $reason, $key, $step] = [$text('date'), $text('reason'), $text('key'), $text('step')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();
        $copy = self::copies($document) && $text('copy') === '1';

        if ($step === 'edit') {
            return $this->page($document, $date, $reason, $key, $copy, new Problems);
        }

        if ($step === 'confirm') {
            return $this->record($document, $date, $reason, $key, $copy);
        }

        $refusals = Dates::isDate($date) ? $this->voids->refusalsOn($document, $date, $reason) : [
            Refusal::of(Reasons::DATE_INVALID),
            // The rest, on a date nothing is said about: the reason, and what stands in the way whatever the date.
            ...array_filter($this->voids->refusalsOn($document, Settling::startDate(Clock::date(), ExpenseWords::dated($document)), $reason), static fn (Refusal $refusal): bool => (ExpenseWords::VOID[$refusal->reason] ?? null) !== 'v-date'),
        ];

        return $refusals === [] ? $this->confirm($document, $date, $reason, $key, $copy) : $this->refused($refusals, $document, $date, $reason, $key, $copy);
    }

    private function record(Expense|Transfer $document, string $date, string $reason, string $key, bool $copy): Response|RedirectResponse
    {
        try {
            $void = match (true) {
                $document instanceof Transfer => $this->voids->voidTransfer($document, $date, $reason, $key),
                $copy => $this->voids->voidAndCopy($document, $date, $reason, $key)->void,
                default => $this->voids->voidExpense($document, $date, $reason, $key),
            };
        } catch (Refused $refused) {
            return $this->refused($refused->refusals(), $document, $date, $reason, $key, $copy);
        }

        if ($copy) {
            return redirect()->route('expenses.create', ['copy' => $document->id]);
        }

        $entry = LedgerEntry::query()->find($void->reversal_entry_id, ['id', 'number']);

        return redirect()->to(DocumentPages::address($document))->with('news', [
            'done' => "{$document->label()} was voided", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $void->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(array $refusals, Expense|Transfer $document, string $date, string $reason, string $key, bool $copy): Response
    {
        $problems = new Problems;
        ExpenseWords::voidRefused($refusals, $document, $date, $problems, $this->lock->closedThrough());

        return $this->page($document, $date, $reason, $key, $copy, $problems, 422);
    }

    /** "Void Expense 8?": what the void posts and does, and that it is final. */
    private function confirm(Expense|Transfer $document, string $date, string $reason, string $key, bool $copy): Response
    {
        [$name, $words, $amount] = [$document->label(), Dates::words($date), Settling::words($document->amount_minor)];
        $dated = ExpenseWords::dated($document);
        $closedThrough = $this->lock->closedThrough();
        [$first, $back, $only] = self::turns($document);
        $party = $document instanceof Transfer ? ExpenseWords::account($document->fromAccount).' to '.ExpenseWords::account($document->toAccount) : $document->contact?->name;
        $points = [sprintf(
            'It posts a reversal dated %s: every line of %s turned around, so %s by %s and %s.',
            $words, $document->entry->number, self::changes($first, $back), $amount,
            $only === null ? 'each line\'s account goes back by its amount' : self::changes($only, -$back).' by the same'.($document instanceof Transfer ? '' : ' in '.ExpenseWords::month($date, $date)),
        )];

        if ($closedThrough !== null && $dated <= $closedThrough) {
            $month = ExpenseWords::month($dated, $date);
            $points[] = "{$month} is closed: {$month} keeps the {$amount}, and its figures do not change.";
        }

        if ($copy) {
            $points[] = sprintf('Then the expense form opens, filled from %s and dated %s, ready to correct.', $name, Dates::words($this->voids->copyForm($document)['expense_date']));
        }

        $points[] = 'A void is final: it can\'t be undone.';
        $points[] = "{$name} stays listed, marked void. Nothing recorded is edited.";

        return response()->view('invoicing.settle.confirm', [
            'title' => "Void {$name}?",
            'eyebrow' => $name,
            'facts' => [[$name, implode(', ', array_filter([Dates::words($dated), $party, $amount])), null], ['Void date', $words, $date], ['Reason', $reason, null]],
            'points' => $points,
            'posts' => Settling::turnedAround($document->entry_id),
            'postsTitle' => "The reversal of {$document->entry->number}",
            'postsNote' => "Each line of {$document->entry->number} with its debit and credit swapped, dated {$words}.",
            'action' => self::action($document),
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key, 'copy' => $copy ? '1' : '0'],
            'button' => $copy ? 'Void and copy' : "Void {$name}",
            'back' => 'Back to the form, as typed',
        ]);
    }

    /**
     * What the void turns around: an expense's money comes back, a refund's goes out again, a transfer's goes back where
     * it was.
     *
     * @return array{0: LedgerAccount, 1: int, 2: LedgerAccount|null} the money account, what it changes by, and the one other account, or null when there are several
     */
    private static function turns(Expense|Transfer $document): array
    {
        if ($document instanceof Transfer) {
            return [$document->fromAccount, $document->amount_minor, $document->toAccount];
        }

        $lines = $document->lines;

        return [$document->account, $document->kind === Expense::KIND_VENDOR_REFUND ? -$document->amount_minor : $document->amount_minor, $lines->count() === 1 ? $lines->first()->account : null];
    }

    private static function action(Expense|Transfer $document): string
    {
        return route($document instanceof Transfer ? 'expenses.transfers.void.store' : 'expenses.void.store', $document);
    }

    /** "2010 Credit card owed falls", "1010 Checking rises": how an amount (plus a debit) changes an account. */
    private static function changes(LedgerAccount $account, int $amount): string
    {
        return (string) preg_replace(['/ up$/', '/ down$/'], [' rises', ' falls'], ExpenseWords::moves($account, $amount));
    }

    private static function copies(Expense|Transfer $document): bool
    {
        return $document instanceof Expense && $document->kind === Expense::KIND_EXPENSE;
    }

    /** @return list<array{0: string, 1: string}> what is voided, between its date and its entry */
    private static function facts(Expense|Transfer $document): array
    {
        $amount = ['Amount', Settling::words($document->amount_minor)];

        if ($document instanceof Transfer) {
            return [['From', ExpenseWords::account($document->fromAccount)], ['To', ExpenseWords::account($document->toAccount)], $amount];
        }

        $how = ExpenseWords::method($document->method, $document->reference);

        return array_values(array_filter([
            [$document->kind === Expense::KIND_VENDOR_REFUND ? 'Paid into' : 'Paid from', ExpenseWords::account($document->account)],
            [$document->kind === Expense::KIND_SALES_TAX_PAYMENT ? 'Tax agency' : 'Vendor', $document->contact->name ?? 'No vendor'],
            $how === '' ? null : ['Method', $how],
            $amount,
        ]));
    }

    private function page(Expense|Transfer $document, string $date, string $reason, string $key, bool $copy, Problems $problems, int $code = 200): Response
    {
        return response()->view('expenses.void', [
            'document' => $document,
            'facts' => self::facts($document),
            'action' => self::action($document),
            'back' => DocumentPages::address($document),
            'dated' => ExpenseWords::dated($document),
            'noun' => ExpenseWords::noun($document),
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'copies' => self::copies($document),
            'copy' => $copy,
            'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
