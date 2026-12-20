<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\DraftWords;
use App\Http\Sales\InvoiceForm;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\CreditNotes;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Invoicing\Settlements;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A credit note against one invoice: its form, its page and its stored PDF
 * (mockups/books-0.7: credit-note-form, credit-note-over, credit-note). The
 * form's lines are typed as an invoice's are (InvoiceForm reads them); every
 * figure, the tax (capped at the invoice's tax not yet credited) and every
 * refusal are CreditNotes::preview()'s, worked out by the server when the form
 * is sent (Update totals, Enter). Issuing asks once on a page of its own; the
 * answer issues, once per request key. A carried-in credit has the same page,
 * without lines or PDF.
 */
class CreditNotesController extends Controller
{
    public function __construct(
        private readonly CreditNotes $creditNotes,
        private readonly Settlements $settlements,
        private readonly DocumentNumbers $numbers,
        private readonly Lock $lock,
    ) {}

    public function create(Invoice $invoice): Response
    {
        $date = Settling::startDate(Clock::date(), Dates::plain((string) $invoice->issue_date));

        return $this->page($invoice, InvoiceForm::blank($date, null), $date, '', RequestKeys::make(), new Problems, null);
    }

    public function store(Request $request, Invoice $invoice): Response|RedirectResponse
    {
        $form = InvoiceForm::fromRequest($request);
        $date = is_string($request->input('date')) ? trim((string) $request->input('date')) : '';
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';
        $key = is_string($request->input('key')) && preg_match('/\A[0-9a-f]{32}\z/', (string) $request->input('key')) === 1 ? (string) $request->input('key') : RequestKeys::make();
        $step = is_string($request->input('step')) ? (string) $request->input('step') : '';
        $action = is_string($request->input('action')) ? (string) $request->input('action') : 'totals';

        if ($request->filled('remove') && ctype_digit((string) $request->input('remove'))) {
            $form = $form->withoutRow((int) $request->input('remove'));

            if ($form->rows === []) {
                $form = $form->withRow();
            }

            return $this->worked($invoice, $form, $date, $reason, $key, false);
        }

        if ($action === 'add') {
            return $this->worked($invoice, $form->withRow(), $date, $reason, $key, false);
        }

        if ($step === 'confirm') {
            $problems = new Problems;
            $fields = $form->fields($problems, $this->taxShown($invoice));

            if ($fields === null) {
                return $this->page($invoice, $form, $date, $reason, $key, $problems, null, 422);
            }

            try {
                $note = $this->creditNotes->issue($invoice, ['credit_date' => $date, 'reason' => $reason, 'lines' => $fields['lines']], $key);
            } catch (Refused $refused) {
                return $this->worked($invoice, $form, $date, $reason, $key, true);
            }

            $entry = LedgerEntry::query()->find($note->entry_id, ['id', 'number']);

            return redirect()->route('sales.credit-note', $note)->with('news', [
                'done' => "Credit note {$note->number} was issued", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $note->wasRecentlyCreated,
            ]);
        }

        return $this->worked($invoice, $form, $date, $reason, $key, $action === 'issue' && $step !== 'edit');
    }

    public function show(CreditNote $creditNote): Response
    {
        $on = max(Clock::date(), Dates::plain((string) $creditNote->credit_date));
        $void = $this->settlements->voidOf(DocumentVoids::CREDIT_NOTE, $creditNote->id);
        $carriedIn = $creditNote->kind === CreditNote::KIND_CARRIED_IN;
        $entries = LedgerEntry::query()->whereIn('id', array_filter([$creditNote->entry_id, $void?->reversal_entry_id]) ?: [0])->orderBy('id')->get(['id', 'number'])->keyBy('id');
        $rows = [];
        $invoices = Invoice::query()->whereIn('id', InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_CREDIT_NOTE)->where('from_id', $creditNote->id)->select('invoice_id'))->orderBy('id')->get()->keyBy('id');

        foreach ($this->settlements->applicationsFrom(InvoiceApplication::FROM_CREDIT_NOTE, $creditNote->id) as $application) {
            $date = Dates::plain((string) $application->applied_date);
            $rows[] = [
                'date' => $date,
                'name' => (string) $invoices->get($application->invoice_id)?->number,
                'url' => route('sales.invoice', $application->invoice_id),
                'what' => match (true) {
                    $application->releases_application_id !== null => 'Released: '.$application->reason,
                    $date === Dates::plain((string) $creditNote->credit_date) => 'Applied when issued',
                    default => 'Credit applied later',
                },
                'amount_minor' => $application->amount_minor,
            ];
        }

        $source = ['type' => InvoiceApplication::FROM_CREDIT_NOTE, 'id' => $creditNote->id, 'date' => Dates::plain((string) $creditNote->credit_date), 'amount' => $creditNote->total_minor, 'void' => $void === null ? null : Dates::plain((string) $void->void_date)];

        return response()->view('invoicing.credit-notes.show', [
            'note' => $creditNote,
            'carriedIn' => $carriedIn,
            'inClosedBooks' => ($closedThrough = $this->lock->closedThrough()) !== null && Dates::plain((string) $creditNote->credit_date) <= $closedThrough,
            'contact' => Contact::query()->find($creditNote->contact_id),
            'invoice' => $creditNote->invoice_id === null ? null : Invoice::query()->find($creditNote->invoice_id),
            'lines' => $carriedIn ? collect() : CreditNoteLine::query()->where('credit_note_id', $creditNote->id)->orderBy('line_no')->get(),
            'accounts' => LedgerAccount::query()->whereIn('id', CreditNoteLine::query()->where('credit_note_id', $creditNote->id)->select('account_id'))->orderBy('id')->get()->keyBy('id'),
            'entry' => $creditNote->entry_id === null ? null : $entries->get($creditNote->entry_id),
            'void' => $void,
            'reversal' => $void === null ? null : $entries->get($void->reversal_entry_id),
            'rows' => $rows,
            'on' => $on,
            'applied' => $this->settlements->appliedFrom(InvoiceApplication::FROM_CREDIT_NOTE, $creditNote->id, $on),
            'refunded' => $this->settlements->drawnFrom(InvoiceApplication::FROM_CREDIT_NOTE, $creditNote->id, $on),
            'left' => $this->settlements->leftOn($source, $on),
            'pdfFault' => $carriedIn ? null : StoredDocuments::fault($creditNote->pdf_sha256),
            'issuedBy' => $creditNote->issued_by === null ? null : DB::table('users')->where('id', $creditNote->issued_by)->value('name'),
            'voidRefusals' => $void === null ? app(DocumentVoids::class)->refusals(DocumentVoids::CREDIT_NOTE, $creditNote->id, $on) : [],
            'news' => session('news'),
        ]);
    }

    /** The stored PDF, as it was stored: opened in the browser (Print), or downloaded. */
    public function pdf(Request $request, CreditNote $creditNote, StoredDocuments $documents): Response|RedirectResponse
    {
        abort_if($creditNote->kind !== CreditNote::KIND_CREDIT_NOTE, 404);

        try {
            $bytes = $documents->creditNotePdf($creditNote);
        } catch (StoredDocumentFault) {
            return redirect()->route('sales.credit-note', $creditNote);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$creditNote->number.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function taxShown(Invoice $invoice): bool
    {
        return $invoice->tax_rate_millionths !== null && ! $invoice->tax_exempt;
    }

    /**
     * The form worked out by the server: its figures, and, when Issue was
     * asked for, its refusals, or, when there are none, the one question.
     */
    private function worked(Invoice $invoice, InvoiceForm $form, string $date, string $reason, string $key, bool $issuing): Response
    {
        $problems = new Problems;

        if ($date !== '' && ! Dates::isDate($date)) {
            $problems->add('Enter the date as a whole date, such as 2027-03-05.', 'c-date');
        }

        $fields = $form->fields($problems, $this->taxShown($invoice));

        if ($problems->any() || $fields === null) {
            return $this->page($invoice, $form, $date, $reason, $key, $problems, null, $issuing ? 422 : 200);
        }

        $preview = $this->creditNotes->preview($invoice, ['credit_date' => $date === '' ? Clock::date() : $date, 'reason' => $reason, 'lines' => $fields['lines']]);

        if (! $issuing) {
            return $this->page($invoice, $form, $date, $reason, $key, $problems, $preview);
        }

        if ($preview['refusals'] !== []) {
            $this->refused($preview['refusals'], $form, $problems);

            return $this->page($invoice, $form, $date, $reason, $key, $problems, $preview, 422);
        }

        return $this->confirm($invoice, $form, $date, $reason, $key, $preview);
    }

    /**
     * The refusals on the form's fields: a line's on its row, the total's on
     * the first line (the mockup's credit-note-over), the date's and the
     * reason's on theirs.
     *
     * @param  list<Refusal>  $refusals
     */
    private function refused(array $refusals, InvoiceForm $form, Problems $problems): void
    {
        $rows = $form->rowOfLine();
        $byLine = [];
        $other = [];

        foreach ($refusals as $refusal) {
            match (true) {
                in_array($refusal->reason, [Reasons::DATE_INVALID, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::CREDIT_NOTE_BEFORE_INVOICE, Reasons::BEFORE_BOOKS_START, Reasons::BEFORE_INVOICING_START], true) => $problems->add($refusal->sentence, 'c-date'),
                $refusal->reason === Reasons::REASON_REQUIRED || ($refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The reason')) => $problems->add($refusal->sentence, 'c-reason'),
                $refusal->reason === Reasons::CREDIT_NOTE_OVER_INVOICE && $rows !== [] => $problems->add($refusal->sentence, 'd'.$rows[1].'-qty', 'This line takes the credit past the invoice\'s total.', null, $rows[1]),
                $refusal->line !== null => $byLine[] = $refusal,
                default => $other[] = $refusal,
            };
        }

        foreach ($byLine as $refusal) {
            $row = $rows[$refusal->line] ?? $refusal->line;
            $sentence = str_replace("Line {$refusal->line}", "Line {$row}", $refusal->sentence);
            $field = match ($refusal->reason) {
                Reasons::QUANTITY_INVALID, Reasons::QUANTITY_NOT_ABOVE_ZERO => "d{$row}-qty",
                Reasons::PRICE_INVALID, Reasons::ZERO_LINE => "d{$row}-price",
                Reasons::UNKNOWN_ACCOUNT, Reasons::ACCOUNT_NOT_INCOME => "d{$row}-account",
                Reasons::UNKNOWN_ITEM => "d{$row}-item",
                default => "d{$row}-desc",
            };
            $problems->add($sentence, $field, null, null, $row);
        }

        DraftWords::saving($other, $rows, $problems);
    }

    /** "Issue credit note CN-0002?": what it posts and does, and that it is recorded. */
    private function confirm(Invoice $invoice, InvoiceForm $form, string $date, string $reason, string $key, array $preview): Response
    {
        $number = $this->numbers->peek(DocumentNumbers::CREDIT_NOTE);
        $date = $date === '' ? Clock::date() : $date;
        $words = Dates::words($date);
        $open = $this->settlements->lowestOpenBalanceFrom($invoice, $date);
        $total = (int) $preview['total'];
        $hidden = ['date' => $date, 'reason' => $reason, 'key' => $key];

        foreach ($form->rows as $index => $row) {
            $n = $index + 1;
            $hidden["lines[{$n}][item]"] = $row['item'];
            $hidden["lines[{$n}][shown_item]"] = $row['shown_item'];
            $hidden["lines[{$n}][description]"] = $row['description'];
            $hidden["lines[{$n}][quantity]"] = $row['quantity'];
            $hidden["lines[{$n}][unit_price]"] = $row['price'];
            $hidden["lines[{$n}][account]"] = $row['account'];

            if ($row['taxable']) {
                $hidden["lines[{$n}][taxable]"] = '1';
            }
        }

        $points = ["It takes the number {$number} and posts an entry dated {$words}: the invoice's posting in part turned around, for ".Settling::words($total).'.'];
        $points[] = $preview['applied'] > 0
            ? "It is applied to {$invoice->number} at once: the open balance goes from ".Settling::words($open).' to '.Settling::words($open - $preview['applied']).'.'
                .($total > $preview['applied'] ? ' The other '.Settling::words($total - $preview['applied'])." is {$invoice->bill_to_name}'s credit." : '')
            : "{$invoice->number} has nothing open, so the whole ".Settling::words($total)." is {$invoice->bill_to_name}'s credit.";

        if ($preview['takes_all_taxable']) {
            $points[] = "It takes all of {$invoice->number}'s taxable amount not yet credited, so its tax is exactly the tax not yet credited: ".Settling::words((int) $preview['tax']).'.';
        }

        $points[] = 'Its PDF is stored when it is issued. It is issued at once and stays in the books: it can\'t be edited after; a mistake is corrected by voiding it.';
        $lines = [];

        foreach ($preview['lines'] as $line) {
            $lines[] = Settling::line((int) $line['account_id'], null, (int) $line['amount_minor']);
        }

        if ((int) $preview['tax'] !== 0) {
            $lines[] = Settling::line((int) LedgerAccount::query()->where('role', 'sales_tax_payable')->value('id'), null, (int) $preview['tax']);
        }

        $lines[] = Settling::line((int) LedgerAccount::query()->where('role', 'receivables')->value('id'), $invoice->contact_id, -$total);

        return response()->view('invoicing.settle.confirm', [
            'title' => "Issue credit note {$number}?",
            'eyebrow' => "Invoice {$invoice->number}",
            'facts' => [['Customer', $invoice->bill_to_name, null], ['Date', $words, $date], ['Reason', $reason, null], ['Total credit', Settling::words($total), null]],
            'points' => $points,
            'posts' => $lines,
            'postsTitle' => "The entry of {$number}",
            'postsNote' => 'Income (and sales tax) down, receivables down for the customer.',
            'action' => route('sales.credit-notes.store', $invoice),
            'hidden' => $hidden,
            'button' => "Issue credit note {$number}",
            'back' => 'Back to the form',
        ]);
    }

    /** @param array<string, mixed>|null $preview */
    private function page(Invoice $invoice, InvoiceForm $form, string $date, string $reason, string $key, Problems $problems, ?array $preview, int $code = 200): Response
    {
        $on = Dates::isDate($date) ? max($date, Dates::plain((string) $invoice->issue_date)) : Settling::startDate(Clock::date(), Dates::plain((string) $invoice->issue_date));
        $blocked = $this->creditNotes->refusalsOn($invoice, $on);
        $blocked = array_values(array_filter($blocked, static fn (Refusal $refusal): bool => in_array($refusal->reason, [Reasons::CARRIED_IN_ITEM, Reasons::INVOICE_VOID, Reasons::WRITE_OFF_STANDS], true)));

        return response()->view('invoicing.credit-notes.form', [
            'invoice' => $invoice,
            'form' => $form,
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'problems' => $problems,
            'preview' => $preview,
            'blocked' => $blocked,
            'open' => $this->settlements->lowestOpenBalanceFrom($invoice, $on),
            'percent' => $invoice->tax_rate_millionths === null ? null : InvoiceArithmetic::percent((int) $invoice->tax_rate_millionths),
            'taxShown' => $this->taxShown($invoice),
            'accounts' => SalesChoices::incomeAccounts($form->accountIds()),
            'items' => SalesChoices::items($form->itemIds()),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
