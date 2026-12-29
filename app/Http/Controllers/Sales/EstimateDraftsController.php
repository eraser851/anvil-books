<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateDraftView;
use App\Estimates\EstimateReader;
use App\Estimates\Estimates;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\EstimateForm;
use App\Http\Sales\EstimateWords;
use App\Http\Sales\SalesChoices;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\Item;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An estimate being written (mockups/books-0.13: estimate-draft,
 * estimate-draft-replacing, estimate-refused-good-until,
 * estimate-refused-no-lines). The rules and every figure are EstimateDrafts'
 * and Estimates'. The page works as an invoice draft's does
 * (InvoiceDraftsController): every button but Discard saves first, a new form
 * has a key so that sent twice it makes one draft, a draft has its version so
 * that a change made in another tab is never overwritten, and issuing a draft
 * already issued gives its estimate.
 */
class EstimateDraftsController extends Controller
{
    private const NOT_SAVED = 'This draft wasn\'t saved.';

    private const NOT_ISSUED = 'This estimate wasn\'t issued.';

    public function __construct(
        private readonly EstimateDrafts $drafts,
        private readonly Estimates $estimates,
        private readonly EstimateReader $reader,
        private readonly SalesTaxRates $rates,
    ) {}

    public function create(Request $request): Response
    {
        $contact = $request->query('contact');
        $contact = is_string($contact) && ctype_digit($contact) && Contact::query()->whereKey((int) $contact)->whereNull('retired_at')->exists() ? $contact : '';

        return $this->page(EstimateForm::blank(Clock::date(), $contact), null, null, new Problems, self::NOT_SAVED);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = EstimateForm::fromRequest($request);
        $action = (string) $request->input('action', 'save');
        $existing = $this->drafts->byFormKey($form->key);

        if ($action === 'discard') {
            if ($existing !== null && ! $existing->isIssued()) {
                $this->drafts->discard($existing);
            }

            return $this->discarded();
        }

        if ($existing !== null) {
            // The same form sent again (a double click): its draft is the answer.
            return $existing->isIssued() ? $this->issuedAlready($existing) : redirect()->route('sales.estimates.drafts.edit', $existing);
        }

        [$form, $blank] = $this->shaped($form, $request);
        $problems = new Problems;

        // Nothing in it: Add a line and Update totals draw the form again, and any button that saves says why it did not.
        if ($form->isEmpty()) {
            $drawn = $action === 'add' || $form->typed->rows === [] ? $form->with($form->typed->withRow()) : $form;

            if (in_array($action, ['add', 'totals'], true) || $request->filled('remove')) {
                return $this->page($drawn, null, null, $problems, self::NOT_SAVED);
            }

            $problems->add('Choose who the estimate is for.', 'd-for');
            $problems->add('The estimate has no lines. Add at least one.', 'd1-desc', null, null, 1);

            return $this->page($drawn, null, null, $problems, $action === 'issue' ? self::NOT_ISSUED : 'Nothing was saved: the form is empty.', 422);
        }

        $fields = $form->fields($problems, $this->taxShown());

        if ($fields === null) {
            return $this->page($form, null, null, $problems, $this->title($action), 422);
        }

        try {
            $draft = $this->drafts->create($fields, $form->key);
        } catch (Refused $refused) {
            EstimateWords::saving($refused->refusals(), $form->typed->rowOfLine(), $problems);

            return $this->page($form, null, null, $problems, $this->title($action), 422);
        }

        return $this->after($draft, $action, $blank);
    }

    public function edit(Request $request, EstimateDraft $estimateDraft): Response|RedirectResponse
    {
        if ($estimateDraft->isIssued()) {
            return $this->issuedAlready($estimateDraft);
        }

        $blank = $request->query('blank');
        $blank = is_string($blank) && ctype_digit($blank) ? min((int) $blank, 10) : 0;
        $view = $this->drafts->view($estimateDraft);

        return $this->page(EstimateForm::fromView($view, $blank), $estimateDraft, $view, new Problems, self::NOT_SAVED, 200, session('status'));
    }

    public function update(Request $request, EstimateDraft $estimateDraft): Response|RedirectResponse
    {
        if ($estimateDraft->isIssued()) {
            return $this->issuedAlready($estimateDraft);
        }

        $action = (string) $request->input('action', 'save');

        if ($action === 'discard') {
            try {
                $this->drafts->discard($estimateDraft);
            } catch (Refused) {
                return $this->issuedAlready($estimateDraft->refresh());
            }

            return $this->discarded();
        }

        [$form, $blank] = $this->shaped(EstimateForm::fromRequest($request), $request);
        $problems = new Problems;
        $fields = $form->fields($problems, $this->taxShown());

        if ($fields === null) {
            return $this->page($form, $estimateDraft, null, $problems, $this->title($action), 422);
        }

        try {
            $draft = $this->drafts->update($estimateDraft, $form->version ?? 0, $fields);
        } catch (Refused $refused) {
            if (in_array(Reasons::DRAFT_ISSUED, $refused->reasons(), true)) {
                return $this->issuedAlready($estimateDraft->refresh());
            }

            if (in_array(Reasons::DRAFT_CHANGED_ELSEWHERE, $refused->reasons(), true)) {
                return $this->changedElsewhere($estimateDraft->refresh());
            }

            EstimateWords::saving($refused->refusals(), $form->typed->rowOfLine(), $problems);

            return $this->page($form, $estimateDraft, null, $problems, $this->title($action), 422);
        }

        return $this->after($draft, $action, $blank);
    }

    /** "Issue this estimate?": what issuing does, with the number it takes. */
    public function confirm(EstimateDraft $estimateDraft): Response|RedirectResponse
    {
        if ($estimateDraft->isIssued()) {
            return $this->issuedAlready($estimateDraft);
        }

        $preview = $this->estimates->preview($estimateDraft, $estimateDraft->version);

        if (! $preview->view->canIssue()) {
            return redirect()->route('sales.estimates.drafts.edit', $estimateDraft);
        }

        return response()->view('estimates.drafts.confirm', [
            'draft' => $estimateDraft,
            'view' => $preview->view,
            'number' => $preview->number,
            'replaces' => $estimateDraft->replaces()->first(),
        ]);
    }

    public function issue(Request $request, EstimateDraft $estimateDraft): Response|RedirectResponse
    {
        $version = $request->input('version');

        try {
            $estimate = $this->estimates->issue($estimateDraft, is_string($version) && ctype_digit($version) ? (int) $version : null);
        } catch (Refused $refused) {
            if (in_array(Reasons::DRAFT_CHANGED_ELSEWHERE, $refused->reasons(), true)) {
                return $this->changedElsewhere($estimateDraft->refresh());
            }

            $view = $this->drafts->view($estimateDraft->refresh());
            $problems = new Problems;

            if ($view->canIssue()) {
                foreach ($refused->refusals() as $refusal) {
                    $problems->add($refusal->sentence);
                }
            } else {
                EstimateWords::issuing($view, $this->hasItems(), $problems);
            }

            return $this->page(EstimateForm::fromView($view), $estimateDraft, $view, $problems, self::NOT_ISSUED, 422);
        }

        if (! $estimate->wasRecentlyCreated) {
            // Issued already (a double click, the page sent again): the first estimate, and nothing new.
            return redirect()->route('sales.estimates.show', $estimate)->with('issuedAlready', $estimate->number);
        }

        return redirect()->route('sales.estimates.show', $estimate)->with('issued', $estimate->number);
    }

    /** The draft's PDF, with its draft band, never stored: opened in the browser. */
    public function preview(EstimateDraft $estimateDraft, InvoicePdfs $pdfs): Response|RedirectResponse
    {
        if ($estimateDraft->isIssued()) {
            return $this->issuedAlready($estimateDraft);
        }

        return response($pdfs->estimatePreview($this->drafts->view($estimateDraft), Clock::now()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="estimate-draft-'.$estimateDraft->id.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The form with its line removed or added, and how many empty lines to
     * draw after a save.
     *
     * @return array{0: EstimateForm, 1: int}
     */
    private function shaped(EstimateForm $form, Request $request): array
    {
        $remove = $request->input('remove');

        if (is_string($remove) && ctype_digit($remove)) {
            $form = $form->with($form->typed->withoutRow((int) $remove));
        }

        return [$form, $form->typed->blankRows() + ($request->input('action') === 'add' ? 1 : 0)];
    }

    /** What follows a save: the page again, the preview, or the question. */
    private function after(EstimateDraft $draft, string $action, int $blank): Response|RedirectResponse
    {
        if ($action === 'preview') {
            return redirect()->route('sales.estimates.drafts.preview', $draft);
        }

        if ($action === 'issue') {
            $view = $this->drafts->view($draft);

            if ($view->canIssue()) {
                return redirect()->route('sales.estimates.drafts.confirm', $draft);
            }

            $problems = new Problems;
            EstimateWords::issuing($view, $this->hasItems(), $problems);

            return $this->page(EstimateForm::fromView($view, $blank), $draft, $view, $problems, self::NOT_ISSUED, 422, 'The draft is saved.');
        }

        $redirect = redirect()->route('sales.estimates.drafts.edit', ['estimateDraft' => $draft, 'blank' => $blank > 0 ? $blank : null]);

        return $action === 'save' ? $redirect->with('status', 'The draft is saved.') : $redirect;
    }

    private function discarded(): RedirectResponse
    {
        return redirect()->route('sales.estimates')->with('status', 'The draft was discarded.');
    }

    private function issuedAlready(EstimateDraft $draft): RedirectResponse
    {
        $estimate = Estimate::query()->findOrFail($draft->issued_estimate_id);

        return redirect()->route('sales.estimates.show', $estimate)->with('issuedAlready', $estimate->number);
    }

    /** The draft as it was saved elsewhere; nothing sent was saved. */
    private function changedElsewhere(EstimateDraft $draft): Response|RedirectResponse
    {
        if ($draft->isIssued()) {
            return $this->issuedAlready($draft);
        }

        $view = $this->drafts->view($draft);

        return $this->page(EstimateForm::fromView($view), $draft, $view, new Problems, self::NOT_SAVED, 409, null, true);
    }

    private function title(string $action): string
    {
        return $action === 'issue' ? self::NOT_ISSUED : self::NOT_SAVED;
    }

    /** Whether lines offer the Taxable choice: only once a sales tax rate exists. */
    private function taxShown(): bool
    {
        return $this->rates->all() !== [];
    }

    private function hasItems(): bool
    {
        return Item::query()->exists();
    }

    private function page(EstimateForm $form, ?EstimateDraft $draft, ?EstimateDraftView $view, Problems $problems, string $problemsTitle, int $code = 200, ?string $status = null, bool $changedElsewhere = false): Response
    {
        $named = ctype_digit($form->contact) ? [(int) $form->contact] : [];
        $replaces = $draft?->replaces()->first();

        return response()->view('estimates.drafts.form', [
            'form' => $form,
            'draft' => $draft,
            'view' => $view,
            'problems' => $problems,
            'problemsTitle' => $problemsTitle,
            'status' => $status,
            'changedElsewhere' => $changedElsewhere,
            'contacts' => SalesChoices::estimateContacts($named),
            'chosen' => $named === [] ? null : Contact::query()->find($named[0]),
            'accounts' => SalesChoices::incomeAccounts($form->typed->accountIds()),
            'items' => SalesChoices::items($form->typed->itemIds()),
            'hasItems' => $this->hasItems(),
            'taxShown' => $this->taxShown(),
            'replaces' => $replaces === null ? null : $this->reader->of($replaces),
        ], $code);
    }
}
