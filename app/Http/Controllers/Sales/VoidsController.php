<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Http\Sales\VoidSubject;
use App\Invoicing\DocumentVoids;
use App\Invoicing\RequestKeys;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The void of an invoice (with "Void and copy to a new draft"), a credit
 * note, a payment or a refund, and the undo of a write-off (mockups/books-0.7:
 * invoice-void-form, invoice-void-copy, invoice-void-refused-cn,
 * invoice-void-refused-wo, payment-void-form, payment-void-refused; the
 * others drawn the same way, NOTES.md section 5). One form each: the date and
 * the reason, with what the void does to the customer's credit. Sent, the form
 * is checked with what DocumentVoids says without writing (every reason at
 * once); then one plain question says what will be recorded, and the answer
 * records it. Every rule is DocumentVoids'; the form carries a request key,
 * so the same answer sent twice voids once.
 */
class VoidsController extends Controller
{
    public function __construct(
        private readonly DocumentVoids $voids,
        private readonly Settlements $settlements,
        private readonly Lock $lock,
    ) {}

    public function invoiceForm(Request $request, Invoice $invoice): Response|RedirectResponse
    {
        return $this->form($this->invoiceSubject($invoice), $request->query('copy') === '1');
    }

    public function invoice(Request $request, Invoice $invoice): Response|RedirectResponse
    {
        return $this->store($request, $this->invoiceSubject($invoice));
    }

    public function creditNoteForm(CreditNote $creditNote): Response|RedirectResponse
    {
        return $this->form(VoidSubject::creditNote($creditNote));
    }

    public function creditNote(Request $request, CreditNote $creditNote): Response|RedirectResponse
    {
        return $this->store($request, VoidSubject::creditNote($creditNote));
    }

    public function paymentForm(CustomerPayment $payment): Response|RedirectResponse
    {
        return $this->form(VoidSubject::payment($payment));
    }

    public function payment(Request $request, CustomerPayment $payment): Response|RedirectResponse
    {
        return $this->store($request, VoidSubject::payment($payment));
    }

    public function refundForm(CustomerRefund $refund): Response|RedirectResponse
    {
        return $this->form(VoidSubject::refund($refund));
    }

    public function refund(Request $request, CustomerRefund $refund): Response|RedirectResponse
    {
        return $this->store($request, VoidSubject::refund($refund));
    }

    public function writeOffForm(WriteOff $writeOff): Response|RedirectResponse
    {
        return $this->form(VoidSubject::writeOff($writeOff));
    }

    public function writeOff(Request $request, WriteOff $writeOff): Response|RedirectResponse
    {
        return $this->store($request, VoidSubject::writeOff($writeOff));
    }

    private function invoiceSubject(Invoice $invoice): VoidSubject
    {
        $on = max(Clock::date(), Dates::plain((string) $invoice->issue_date));

        return VoidSubject::invoice($invoice, $this->settlements->openBalance($invoice, $on));
    }

    /** The form, empty: today's date (or the document's, when later). A document void already goes to its page. */
    private function form(VoidSubject $subject, bool $copy = false): Response|RedirectResponse
    {
        if ($this->settlements->voidOf($subject->type, $subject->id) !== null) {
            return redirect()->to($subject->page);
        }

        return $this->page($subject, Settling::startDate(Clock::date(), $subject->date), '', RequestKeys::make(), $copy && $subject->copies, new Problems);
    }

    private function store(Request $request, VoidSubject $subject): Response|RedirectResponse
    {
        $date = is_string($request->input('date')) ? trim((string) $request->input('date')) : '';
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';
        $key = is_string($request->input('key')) && preg_match('/\A[0-9a-f]{32}\z/', (string) $request->input('key')) === 1 ? (string) $request->input('key') : RequestKeys::make();
        $copy = $subject->copies && $request->input('copy') === '1';
        $step = (string) $request->input('step', 'check');
        $problems = new Problems;

        if ($step === 'edit') {
            return $this->page($subject, $date, $reason, $key, $copy, $problems);
        }

        if ($step === 'confirm') {
            return $this->record($subject, $date, $reason, $key, $copy);
        }

        if (! Dates::isDate($date)) {
            $problems->add('Enter the date as a whole date, such as 2027-03-16.', 'v-date');
        } else {
            $refusals = $this->voids->refusals($subject->type, $subject->id, $date);
            Settling::refused($refusals, $problems, self::FIELDS, app(AtTheBank::class)->leads($refusals, $subject->entryId));
        }

        if ($reason === '') {
            $problems->add($subject->undo === 'undo' ? 'Give the reason for undoing the write-off.' : 'Give the reason for the void.', 'v-reason');
        } elseif (mb_strlen($reason) > DocumentVoids::REASON_LIMIT) {
            $problems->add('The reason is at most '.DocumentVoids::REASON_LIMIT.' characters.', 'v-reason');
        }

        if ($problems->any()) {
            return $this->page($subject, $date, $reason, $key, $copy, $problems, 422);
        }

        return $this->confirm($subject, $date, $reason, $key, $copy);
    }

    /** The refusals that belong to a field of the form. */
    private const FIELDS = [
        Reasons::DATE_IN_CLOSED_BOOKS => 'v-date',
        Reasons::VOID_BEFORE_DOCUMENT_DATE => 'v-date',
        Reasons::VOID_BEFORE_APPLICATION => 'v-date',
        Reasons::VOID_BEFORE_DEPOSIT_VOID => 'v-date',
        Reasons::REASON_REQUIRED => 'v-reason',
        Reasons::TOO_LONG => 'v-reason',
    ];

    private function record(VoidSubject $subject, string $date, string $reason, string $key, bool $copy): Response|RedirectResponse
    {
        try {
            if ($copy) {
                $done = $this->voids->voidAndCopy($subject->id, $date, $reason, $key);

                return redirect()->route('sales.drafts.edit', $done->draft)->with('status', "{$subject->done}. Here is its copy, a new draft: change what was wrong, then issue it.");
            }

            $void = match ($subject->type) {
                DocumentVoids::INVOICE => $this->voids->voidInvoice($subject->id, $date, $reason, $key),
                DocumentVoids::CREDIT_NOTE => $this->voids->voidCreditNote($subject->id, $date, $reason, $key),
                DocumentVoids::CUSTOMER_PAYMENT => $this->voids->voidPayment($subject->id, $date, $reason, $key),
                DocumentVoids::CUSTOMER_REFUND => $this->voids->voidRefund($subject->id, $date, $reason, $key),
                default => $this->voids->voidWriteOff($subject->id, $date, $reason, $key),
            };
        } catch (Refused $refused) {
            $problems = new Problems;
            Settling::refused($refused->refusals(), $problems, self::FIELDS, app(AtTheBank::class)->leads($refused->refusals(), $subject->entryId));

            return $this->page($subject, $date, $reason, $key, $copy, $problems, 422);
        }

        return redirect()->to($subject->page)->with('news', self::news($subject, $void));
    }

    /** @return array{done: string, entry: string|null, entry_id: int|null, again: bool} */
    private static function news(VoidSubject $subject, DocumentVoid $void): array
    {
        $entry = LedgerEntry::query()->find($void->reversal_entry_id, ['id', 'number']);

        return ['done' => $subject->done, 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $void->wasRecentlyCreated];
    }

    /** "Void INV-1048?": what the void does, and that it is recorded. */
    private function confirm(VoidSubject $subject, string $date, string $reason, string $key, bool $copy): Response
    {
        $entry = LedgerEntry::query()->findOrFail($subject->entryId);
        $words = Dates::words($date);
        $points = match ($subject->type) {
            DocumentVoids::INVOICE => ["It posts a reversal of {$entry->number}, dated {$words}: every line turned around.", "Anything paid or credited on {$subject->name} is released on {$words} and becomes {$subject->customer}'s credit.", "{$subject->name} keeps its number and its stored PDF, marked void."],
            DocumentVoids::CREDIT_NOTE => ["It posts a reversal of {$entry->number}, dated {$words}: every line turned around.", "What {$subject->name} paid on its invoice is released on {$words}, so it is owed again; the rest of its credit is gone."],
            DocumentVoids::CUSTOMER_PAYMENT => ["It posts a reversal of {$entry->number}, dated {$words}: every line turned around.", "What the payment paid is released on {$words}, so it is owed again; what it left as credit is gone."],
            DocumentVoids::CUSTOMER_REFUND => ["It posts a reversal of {$entry->number}, dated {$words}: every line turned around.", "From {$words} the credit it paid back is {$subject->customer}'s again."],
            default => ["It posts a reversal of {$entry->number}, dated {$words}: every line turned around.", "From {$words} the invoice is owed again and takes payments, credit, a credit note or a void."],
        };

        if ($copy) {
            $points[] = 'Then a new draft is made with the same customer and lines, ready to correct; it takes a new number when it is issued.';
        }

        $points[] = $subject->undo === 'undo'
            ? 'It is recorded at once, with its reason, and stays in the books. It can\'t be taken back.'
            : 'It is recorded at once, with its reason, and stays in the books: a void is final and can\'t be undone.';

        return response()->view('invoicing.settle.confirm', [
            'title' => ($copy ? "Void {$subject->name} and copy it" : $subject->title).'?',
            'eyebrow' => $subject->eyebrow,
            'facts' => [...$subject->facts, [$subject->undo === 'undo' ? 'Undo date' : 'Void date', $words, $date], ['Reason', $reason, null]],
            'points' => $points,
            'posts' => Settling::turnedAround($subject->entryId),
            'postsTitle' => "The reversal of {$entry->number}",
            'postsNote' => "Every line of {$entry->number} turned around, dated {$words}.",
            'action' => $subject->store,
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key, 'copy' => $copy ? '1' : '0'],
            'button' => $copy ? 'Void and copy to a new draft' : $subject->button,
            'back' => 'Back to the form',
        ]);
    }

    private function page(VoidSubject $subject, string $date, string $reason, string $key, bool $copy, Problems $problems, int $code = 200): Response
    {
        $figuresOn = Dates::isDate($date) ? max($date, $subject->date) : Settling::startDate(Clock::date(), $subject->date);

        return response()->view('invoicing.voids.form', [
            'subject' => $subject,
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'copy' => $copy,
            'problems' => $problems,
            'figures' => $subject->figures($this->settlements, $figuresOn),
            'figuresOn' => $figuresOn,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
