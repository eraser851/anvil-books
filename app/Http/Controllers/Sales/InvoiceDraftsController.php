<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Estimates\CopiedDrafts;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\DraftWords;
use App\Http\Sales\InvoiceForm;
use App\Http\Sales\SalesChoices;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DraftView;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\Item;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An invoice being written (mockups/books-0.7: invoice-draft and its refused
 * states invoice-draft-closed, invoice-draft-zero, invoice-draft-no-rate,
 * invoice-draft-changed; invoice-issue-confirm; invoice-issued-again). The
 * rules and every figure are InvoiceDrafts' and Invoices': this page reads
 * what was typed, saves it, and draws the draft as the server works it out.
 *
 * Every button but Discard saves the draft first, because a line's amount and
 * the totals are only ever the server's: Update totals (also Enter in a
 * field), Add a line and Remove line save and draw it again; Save draft
 * saves; Preview PDF saves and opens the PDF with its draft band; Issue saves,
 * and when nothing would stop it, asks to confirm with the number it will
 * take. Without JavaScript all of it works the same: there is no page script.
 *
 * A new-invoice form carries a key of its own (form_key), kept by the draft
 * it makes, so the same form sent twice makes one draft; a draft carries its
 * version, so a change made in another tab is never overwritten ("This draft
 * was changed in another tab or window"); and issuing a draft already issued
 * returns its invoice ("This draft was issued already").
 *
 * A draft copied from an estimate names it (mockups/books-0.13,
 * invoice-draft-from-estimate), on this page and its question only: the
 * invoice does not (R228). Where its contact is not a customer yet, both say
 * that issuing makes them one (R214).
 */
class InvoiceDraftsController extends Controller
{
    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly Invoices $invoices,
        private readonly DocumentNumbers $numbers,
        private readonly InvoicingSettings $settings,
        private readonly SalesTaxRates $rates,
        private readonly Lock $lock,
        private readonly CopiedDrafts $copied,
    ) {}

    public function create(Request $request): Response
    {
        $customer = $request->query('customer');
        $customer = is_string($customer) && ctype_digit($customer) && Contact::query()->whereKey((int) $customer)->where('is_customer', true)->exists() ? $customer : '';

        return $this->page(InvoiceForm::blank(Clock::date(), $this->settings->note(), $customer), null, null, new Problems, 'This draft wasn\'t saved.');
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = InvoiceForm::fromRequest($request);
        $action = (string) $request->input('action', 'save');

        if ($action === 'discard') {
            $existing = $this->drafts->byFormKey($form->key);

            if ($existing !== null && ! $existing->isIssued()) {
                $this->drafts->discard($existing);
            }

            return redirect()->route('sales')->with('status', 'The draft was discarded.');
        }

        $existing = $this->drafts->byFormKey($form->key);

        if ($existing !== null) {
            // The same form sent again (a double click): its draft is the answer.
            return $existing->isIssued() ? $this->issuedAlready($existing) : redirect()->route('sales.drafts.edit', $existing);
        }

        [$form, $blank] = $this->shaped($form, $request);
        $problems = new Problems;

        // A new invoice with nothing in it (no customer, no line, no memo) is not saved as a draft:
        // Add a line and Update totals draw the form again, and any button that saves says why.
        if ($form->customer === '' && $form->memo === '' && $form->blankRows() === count($form->rows)) {
            if (in_array($action, ['add', 'totals'], true) || $request->filled('remove')) {
                return $this->page($action === 'add' ? $form->withRow() : ($form->rows === [] ? $form->withRow() : $form), null, null, $problems, $this->title($action));
            }

            $problems->add('Choose the customer.', 'd-customer');
            $problems->add('The invoice has no lines. Add at least one.', $form->rows === [] ? null : 'd1-desc', null, null, $form->rows === [] ? null : 1);

            return $this->page($form->rows === [] ? $form->withRow() : $form, null, null, $problems, $action === 'issue' ? 'This invoice wasn\'t issued.' : 'Nothing was saved: the form is empty.', 422);
        }

        $fields = $form->fields($problems, $this->taxShown());

        if ($fields === null) {
            return $this->page($form, null, null, $problems, $this->title($action), 422);
        }

        try {
            $draft = $this->drafts->create($fields, $form->key);
        } catch (Refused $refused) {
            DraftWords::saving($refused->refusals(), $form->rowOfLine(), $problems);

            return $this->page($form, null, null, $problems, $this->title($action), 422);
        }

        return $this->after($draft, $action, $blank);
    }

    public function edit(Request $request, InvoiceDraft $draft): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $blank = $request->query('blank');
        $blank = is_string($blank) && ctype_digit($blank) ? min((int) $blank, 10) : 0;
        $view = $this->drafts->view($draft);

        return $this->page(InvoiceForm::fromView($view, $blank), $draft, $view, new Problems, 'This draft wasn\'t saved.', 200, session('status'));
    }

    public function update(Request $request, InvoiceDraft $draft): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $form = InvoiceForm::fromRequest($request);
        $action = (string) $request->input('action', 'save');

        if ($action === 'discard') {
            try {
                $this->drafts->discard($draft);
            } catch (Refused) {
                return $this->issuedAlready($draft->refresh());
            }

            return redirect()->route('sales')->with('status', 'The draft was discarded.');
        }

        [$form, $blank] = $this->shaped($form, $request);
        $problems = new Problems;
        $fields = $form->fields($problems, $this->taxShown());

        if ($fields === null) {
            return $this->page($form, $draft, null, $problems, $this->title($action), 422);
        }

        try {
            $draft = $this->drafts->update($draft, $form->version ?? 0, $fields);
        } catch (Refused $refused) {
            if (in_array(Reasons::DRAFT_ISSUED, $refused->reasons(), true)) {
                return $this->issuedAlready($draft->refresh());
            }

            if (in_array(Reasons::DRAFT_CHANGED_ELSEWHERE, $refused->reasons(), true)) {
                return $this->changedElsewhere($draft->refresh());
            }

            DraftWords::saving($refused->refusals(), $form->rowOfLine(), $problems);

            return $this->page($form, $draft, null, $problems, $this->title($action), 422);
        }

        return $this->after($draft, $action, $blank);
    }

    /** "Issue this invoice?" (BM63): what issuing does, with the number it takes. */
    public function confirm(InvoiceDraft $draft): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $view = $this->drafts->view($draft);

        if (! $view->canIssue()) {
            return redirect()->route('sales.drafts.edit', $draft);
        }

        return response()->view('invoicing.drafts.confirm', [
            'draft' => $draft,
            'view' => $view,
            'number' => $this->numbers->peek(DocumentNumbers::INVOICE),
            'estimate' => $this->copied->estimateOf($draft),
        ]);
    }

    public function issue(Request $request, InvoiceDraft $draft): Response|RedirectResponse
    {
        $version = $request->input('version');

        try {
            $invoice = $this->invoices->issue($draft, is_string($version) && ctype_digit($version) ? (int) $version : null);
        } catch (Refused $refused) {
            if (in_array(Reasons::DRAFT_CHANGED_ELSEWHERE, $refused->reasons(), true)) {
                return $this->changedElsewhere($draft->refresh());
            }

            $view = $this->drafts->view($draft->refresh());
            $problems = new Problems;

            if ($view->canIssue()) {
                foreach ($refused->refusals() as $refusal) {
                    $problems->add($refusal->sentence);
                }
            } else {
                DraftWords::issuing($view, $this->numbers->peek(DocumentNumbers::INVOICE), $this->lock->closedThrough(), $problems);
            }

            return $this->page(InvoiceForm::fromView($view), $draft, $view, $problems, 'This invoice wasn\'t issued.', 422);
        }

        if (! $invoice->wasRecentlyCreated) {
            // Issued already (a double click, the page sent again): the first invoice, and nothing new.
            return redirect()->route('sales.invoice', $invoice)->with('issuedAlready', $invoice->number);
        }

        $entry = $invoice->entry_id === null ? null : LedgerEntry::query()->find($invoice->entry_id);

        return redirect()->route('sales.invoice', $invoice)->with('issued', [
            'number' => $invoice->number,
            'entry' => $entry?->number,
            'entry_id' => $entry?->id,
        ]);
    }

    /** The draft's PDF, with its draft band, never stored: opened in the browser. */
    public function preview(InvoiceDraft $draft, InvoicePdfs $pdfs): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $bytes = $pdfs->preview($this->drafts->view($draft), Clock::now());

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="invoice-draft-'.$draft->id.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The form with its line removed or added, and how many empty lines to
     * draw after a save.
     *
     * @return array{0: InvoiceForm, 1: int}
     */
    private function shaped(InvoiceForm $form, Request $request): array
    {
        $remove = $request->input('remove');

        if (is_string($remove) && ctype_digit($remove)) {
            $form = $form->withoutRow((int) $remove);
        }

        $blank = $form->blankRows();

        if ($request->input('action') === 'add') {
            $blank++;
        }

        return [$form, $blank];
    }

    /** What follows a save: the page again, the preview, or the confirmation. */
    private function after(InvoiceDraft $draft, string $action, int $blank): Response|RedirectResponse
    {
        if ($action === 'preview') {
            return redirect()->route('sales.drafts.preview', $draft);
        }

        if ($action === 'issue') {
            $view = $this->drafts->view($draft);

            if ($view->canIssue()) {
                return redirect()->route('sales.drafts.confirm', $draft);
            }

            $problems = new Problems;
            DraftWords::issuing($view, $this->numbers->peek(DocumentNumbers::INVOICE), $this->lock->closedThrough(), $problems);

            return $this->page(InvoiceForm::fromView($view, $blank), $draft, $view, $problems, 'This invoice wasn\'t issued.', 422, 'The draft is saved.');
        }

        $redirect = redirect()->route('sales.drafts.edit', ['draft' => $draft, 'blank' => $blank > 0 ? $blank : null]);

        return $action === 'save' ? $redirect->with('status', 'The draft is saved.') : $redirect;
    }

    private function issuedAlready(InvoiceDraft $draft): RedirectResponse
    {
        $invoice = Invoice::query()->findOrFail($draft->issued_invoice_id);

        return redirect()->route('sales.invoice', $invoice)->with('issuedAlready', $invoice->number);
    }

    /** BM62: the draft as it was saved elsewhere; nothing sent was saved. */
    private function changedElsewhere(InvoiceDraft $draft): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $view = $this->drafts->view($draft);

        return $this->page(InvoiceForm::fromView($view), $draft, $view, new Problems, 'This draft wasn\'t saved.', 409, null, true);
    }

    private function title(string $action): string
    {
        return $action === 'issue' ? 'This invoice wasn\'t issued.' : 'This draft wasn\'t saved.';
    }

    /** Whether lines offer the Taxable choice: only once a sales tax rate exists. */
    private function taxShown(): bool
    {
        return $this->rates->all() !== [];
    }

    private function page(InvoiceForm $form, ?InvoiceDraft $draft, ?DraftView $view, Problems $problems, string $problemsTitle, int $code = 200, ?string $status = null, bool $changedElsewhere = false): Response
    {
        $copiedFrom = $draft?->copied_from_invoice_id === null ? null : Invoice::query()->find($draft->copied_from_invoice_id);
        $customers = ctype_digit($form->customer) ? [(int) $form->customer] : [];
        // Of what is chosen on the form, which on a refused one may not be what is saved.
        $chosen = $draft === null || $customers === [] ? null : Contact::query()->find($customers[0]);

        return response()->view('invoicing.drafts.form', [
            'form' => $form,
            'draft' => $draft,
            'view' => $view,
            'problems' => $problems,
            'problemsTitle' => $problemsTitle,
            'status' => $status,
            'changedElsewhere' => $changedElsewhere,
            'customers' => SalesChoices::customers($customers),
            'accounts' => SalesChoices::incomeAccounts($form->accountIds()),
            'items' => SalesChoices::items($form->itemIds()),
            'hasItems' => Item::query()->exists(),
            'taxShown' => $this->taxShown(),
            'defaultTerms' => $this->settings->termsDays(),
            'closedThrough' => $this->lock->closedThrough(),
            'startDate' => $this->settings->startDate(),
            'copiedFrom' => $copiedFrom,
            'estimate' => $draft === null ? null : $this->copied->estimateOf($draft),
            'newCustomer' => $draft !== null && $this->copied->makesACustomer($draft, $chosen) ? $chosen : null,
        ], $code);
    }
}
