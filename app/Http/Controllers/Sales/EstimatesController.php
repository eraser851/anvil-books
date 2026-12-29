<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateState;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Invoicing\CopyMessage;
use App\Invoicing\RequestKeys;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\Dates;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sales › Estimates (mockups/books-0.13): the list (estimates,
 * estimates-month-end, estimates-empty); an estimate's page in every state
 * (estimate-issued, estimate-replaced, estimate-out-of-date,
 * estimate-part-invoiced, estimate-void-invoice); its stored PDF as it was
 * stored; and starting the draft that is to replace it. What an estimate reads,
 * what is invoiced and left of it and what may be done with it are
 * EstimateReader's.
 *
 * Copying its lines to an invoice has no page yet, and its own page does not
 * offer it.
 */
class EstimatesController extends Controller
{
    /** The filter's word for a draft, beside the states'. */
    public const DRAFT = 'draft';

    public function __construct(
        private readonly EstimateReader $reader,
        private readonly EstimateDrafts $drafts,
        private readonly CopyMessage $messages,
    ) {}

    /** @return array<string, string> what the list is filtered by => as it says it */
    public static function statuses(): array
    {
        return [self::DRAFT => 'Draft'] + array_column(array_map(static fn (EstimateState $state): array => [$state->value, $state->label()], EstimateState::cases()), 1, 0);
    }

    public function index(Request $request): Response
    {
        $drafts = EstimateDraft::query()->whereNull('issued_estimate_id')->orderBy('id')->get();
        $estimates = Estimate::query()->orderBy('id')->get();

        if ($drafts->isEmpty() && $estimates->isEmpty()) {
            return response()->view('estimates.empty');
        }

        $filters = self::filters($request);
        $rows = [];

        foreach ($drafts as $draft) {
            $view = $this->drafts->view($draft);
            $rows[] = [
                'id' => $draft->id, 'draft' => 1, 'number' => null, 'contact_id' => $draft->contact_id, 'date' => $view->estimateDate, 'good_until' => $view->goodUntil,
                'total_minor' => $view->figures->complete && ! $view->figures->rateMissing ? $view->figures->totalMinor : null,
                'has_lines' => $view->lines !== [], 'left_minor' => null, 'status' => self::DRAFT, 'replaced_by' => null,
            ];
        }

        foreach ($this->reader->now($estimates) as $reading) {
            $estimate = $reading->estimate;
            $rows[] = [
                'id' => $estimate->id, 'draft' => 0, 'number' => $estimate->number, 'contact_id' => $estimate->contact_id, 'date' => Dates::plain((string) $estimate->estimate_date),
                'good_until' => $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until), 'total_minor' => $estimate->total_minor,
                // R227: nothing is left to say of one that can no longer be invoiced.
                'has_lines' => true, 'left_minor' => $reading->mayBeInvoiced() ? $reading->rest() : null, 'status' => $reading->state->value, 'replaced_by' => $reading->replacedBy,
            ];
        }

        $rows = array_values(array_filter($rows, static fn (array $row): bool => self::kept($row, $filters)));
        usort($rows, static fn (array $a, array $b): int => [$b['date'] ?? '9999-12-31', $b['draft'], $b['id']] <=> [$a['date'] ?? '9999-12-31', $a['draft'], $a['id']]);

        return response()->view('estimates.index', [
            'rows' => $rows,
            'people' => Contact::query()->whereIn('id', $drafts->pluck('contact_id')->merge($estimates->pluck('contact_id'))->filter()->unique()->values()->all())->orderBy('name')->orderBy('id')->pluck('name', 'id')->all(),
            'today' => Clock::date(),
            'filters' => $filters,
        ]);
    }

    public function show(Estimate $estimate): Response
    {
        return $this->page($estimate, new Problems);
    }

    /** The stored PDF, as it was stored: opened in the browser (Print), or downloaded. */
    public function pdf(Request $request, Estimate $estimate, StoredDocuments $documents): Response|RedirectResponse
    {
        try {
            $bytes = $documents->estimatePdf($estimate);
        } catch (StoredDocumentFault) {
            return redirect()->route('sales.estimates.show', $estimate);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$estimate->number.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Start the draft of a changed offer and open its form. The button has a
     * form key of its own, so pressed twice it starts one draft; without one
     * nothing is started.
     */
    public function replace(Request $request, Estimate $estimate): Response|RedirectResponse
    {
        $key = $request->input('form_key');
        $key = is_string($key) ? RequestKeys::postedFormKey($key) : null;

        if ($key === null) {
            return redirect()->route('sales.estimates.show', $estimate);
        }

        try {
            $draft = $this->drafts->replacing($estimate, $key);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                $problems->add($refusal->sentence);
            }

            return $this->page($estimate, $problems, 422);
        }

        return redirect()->route('sales.estimates.drafts.edit', $draft);
    }

    /** @param Problems $problems what refused to replace it, if that was asked */
    private function page(Estimate $estimate, Problems $problems, int $code = 200): Response
    {
        $reading = $this->reader->of($estimate);
        $answers = $estimate->answers()->get();
        $people = DB::table('users')->whereIn('id', $answers->pluck('recorded_by')->push($estimate->issued_by)->filter()->unique()->values()->all())->pluck('name', 'id')->all();

        return response()->view('estimates.show', [
            'estimate' => $estimate,
            'reading' => $reading,
            'contact' => Contact::query()->find($estimate->contact_id),
            'accounts' => LedgerAccount::query()->whereIn('id', array_map(static fn ($line): int => $line->line->account_id, $reading->lines))->get()->keyBy('id'),
            'replaces' => $estimate->replaces()->first(),
            'answers' => $answers,
            'people' => $people,
            'pdfFault' => StoredDocuments::fault($estimate->pdf_sha256),
            'message' => $this->messages->forEstimate($estimate),
            'issued' => session('issued'),
            'issuedAlready' => session('issuedAlready'),
            'answered' => session('answered'),
            'replaceKey' => (string) Str::uuid(),
            'problems' => $problems,
        ], $code);
    }

    /** @return array{status: string, contact: string, from: string, to: string} */
    private static function filters(Request $request): array
    {
        $text = static fn (string $key): string => is_string($request->query($key)) ? trim((string) $request->query($key)) : '';

        return [
            'status' => isset(self::statuses()[$text('status')]) ? $text('status') : '',
            'contact' => ctype_digit($text('contact')) ? $text('contact') : '',
            'from' => Dates::isDate($text('from')) ? $text('from') : '',
            'to' => Dates::isDate($text('to')) ? $text('to') : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{status: string, contact: string, from: string, to: string}  $filters
     */
    private static function kept(array $row, array $filters): bool
    {
        return ($filters['status'] === '' || $row['status'] === $filters['status'])
            && ($filters['contact'] === '' || (string) $row['contact_id'] === $filters['contact'])
            && ($filters['from'] === '' || ($row['date'] !== null && $row['date'] >= $filters['from']))
            && ($filters['to'] === '' || ($row['date'] !== null && $row['date'] <= $filters['to']));
    }
}
