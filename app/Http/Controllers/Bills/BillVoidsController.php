<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillVoids;
use App\Http\Bills\BillWords;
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
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Voiding a bill, and "Void and copy" (the bills plan's section C): the date
 * and the reason, one question, then the void (App\Bills\BillVoids), as an
 * expense is voided and with its form (mockups/books-0.8, BM153 to BM158: the
 * bills' mockups draw none of their own). After "Void and copy" the bill form
 * opens, filled from the voided bill. A carried-in bill posted nothing here,
 * so there is nothing to void: its address is not found.
 */
class BillVoidsController extends Controller
{
    public function __construct(
        private readonly BillVoids $voids,
        private readonly Lock $lock,
    ) {}

    /** The form, empty: today's date (or the bill's, when later). A bill void already goes to its page. */
    public function form(Request $request, VendorBill $bill): Response|RedirectResponse
    {
        abort_if($bill->isCarriedIn(), 404);

        if (DocumentVoid::query()->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $bill->id)->exists()) {
            return redirect()->route('expenses.bills.show', $bill);
        }

        return $this->page($bill, self::starts($bill), '', RequestKeys::make(), $request->query('copy') === '1', new Problems);
    }

    public function store(Request $request, VendorBill $bill): Response|RedirectResponse
    {
        abort_if($bill->isCarriedIn(), 404);
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $reason, $key, $step] = [$text('date'), $text('reason'), $text('key'), $text('step')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();
        $copy = $text('copy') === '1';

        if ($step === 'edit') {
            return $this->page($bill, $date, $reason, $key, $copy, new Problems);
        }

        // A date that is not one is said here: the service takes only dates.
        $refusals = Dates::isDate($date) ? ($step === 'confirm' ? [] : $this->voids->refusalsOn($bill, $date, $reason)) : [
            Refusal::of(Reasons::DATE_INVALID),
            // The rest, on a date nothing is said about: the reason, and what stands in the way whatever the date.
            ...array_filter($this->voids->refusalsOn($bill, self::starts($bill), $reason), static fn (Refusal $refusal): bool => (BillWords::VOID[$refusal->reason] ?? null) !== 'v-date'),
        ];

        return match (true) {
            $refusals !== [] => $this->refused($refusals, $bill, $date, $reason, $key, $copy),
            $step === 'confirm' => $this->record($bill, $date, $reason, $key, $copy),
            default => $this->confirm($bill, $date, $reason, $key, $copy),
        };
    }

    private function record(VendorBill $bill, string $date, string $reason, string $key, bool $copy): Response|RedirectResponse
    {
        try {
            $void = $copy ? $this->voids->voidAndCopy($bill, $date, $reason, $key)->void : $this->voids->voidBill($bill, $date, $reason, $key);
        } catch (Refused $refused) {
            return $this->refused($refused->refusals(), $bill, $date, $reason, $key, $copy);
        }

        if ($copy) {
            return redirect()->route('expenses.bills.create', ['copy' => $bill->id]);
        }

        $entry = LedgerEntry::query()->find($void->reversal_entry_id, ['id', 'number']);

        return redirect()->route('expenses.bills.show', $bill)->with('news', [
            'done' => "{$bill->label()} was voided", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $void->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(array $refusals, VendorBill $bill, string $date, string $reason, string $key, bool $copy): Response
    {
        $problems = new Problems;
        BillWords::voidRefused($refusals, $bill, $date, $problems, $this->lock->closedThrough());

        return $this->page($bill, $date, $reason, $key, $copy, $problems, 422);
    }

    /** "Void Bill 6?": what the void posts and does, and that it is final. */
    private function confirm(VendorBill $bill, string $date, string $reason, string $key, bool $copy): Response
    {
        [$name, $words, $amount, $dated] = [$bill->label(), Dates::words($date), Settling::words($bill->total_minor), self::dated($bill)];
        $closedThrough = $this->lock->closedThrough();
        $payables = $bill->entry->lines()->with('account')->orderBy('line_no')->firstOrFail();
        $points = [sprintf(
            'It posts a reversal dated %s: every line of %s turned around, so %s by %s and %s.',
            $words, $bill->entry->number, ExpenseWords::changes($payables->account, -$payables->amount_minor), $amount,
            $bill->lines->count() === 1
                ? ExpenseWords::changes($bill->lines[0]->account, -$bill->lines[0]->amount_minor).' by the same in '.ExpenseWords::month($date, $date)
                : 'each line\'s account goes back by its amount',
        )];

        if ($closedThrough !== null && $dated <= $closedThrough) {
            $month = ExpenseWords::month($dated, $date);
            $points[] = "{$month} is closed: {$month} keeps the {$amount}, and its figures do not change.";
        }

        if ($copy) {
            $points[] = sprintf('Then the bill form opens, filled from %s and dated %s, ready to correct.', $name, Dates::words($this->voids->copyForm($bill)['bill_date']));
        }

        $points[] = 'A void is final: it can\'t be undone.';
        $points[] = "{$name} stays listed, marked void. Nothing recorded is edited.";

        return response()->view('invoicing.settle.confirm', [
            'title' => "Void {$name}?",
            'eyebrow' => $name,
            'facts' => [[$name, implode(', ', [Dates::words($dated), $bill->contact->name, $amount]), null], ['Void date', $words, $date], ['Reason', $reason, null]],
            'points' => $points,
            'posts' => Settling::turnedAround($bill->entry_id),
            'postsTitle' => "The reversal of {$bill->entry->number}",
            'postsNote' => "Each line of {$bill->entry->number} with its debit and credit swapped, dated {$words}.",
            'action' => route('expenses.bills.void.store', $bill),
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key, 'copy' => $copy ? '1' : '0'],
            'button' => $copy ? 'Void and copy' : "Void {$name}",
            'back' => 'Back to the form, as typed',
        ]);
    }

    private static function dated(VendorBill $bill): string
    {
        return Dates::plain((string) $bill->bill_date);
    }

    private static function starts(VendorBill $bill): string
    {
        return Settling::startDate(Clock::date(), self::dated($bill));
    }

    private function page(VendorBill $bill, string $date, string $reason, string $key, bool $copy, Problems $problems, int $code = 200): Response
    {
        $due = Dates::words(Dates::plain((string) $bill->due_date));

        return response()->view('expenses.void', [
            'document' => $bill,
            'facts' => array_values(array_filter([
                ['Vendor', $bill->contact->name],
                $bill->number === null ? null : ['The vendor\'s number', $bill->number],
                ['Due date', $due],
                ['Amount', Settling::words($bill->total_minor)],
            ])),
            'action' => route('expenses.bills.void.store', $bill),
            'back' => route('expenses.bills.show', $bill),
            'dated' => self::dated($bill),
            'noun' => 'bill',
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'copies' => true,
            'copy' => $copy,
            'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
