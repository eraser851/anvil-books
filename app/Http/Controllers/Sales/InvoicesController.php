<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Controllers\Controller;
use App\Http\Sales\InvoiceActions;
use App\Invoicing\CopyMessage;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Receivables;
use App\Invoicing\SettlementForms;
use App\Invoicing\Settlements;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Sales: the invoices list and an invoice's page (mockups/books-0.7:
 * invoices, invoices-empty, invoices-void-shown; invoice-issued and its
 * states invoice-part-paid, invoice-paid, invoice-overdue, invoice-void,
 * invoice-written-off, invoice-carried-in, invoice-pdf-missing,
 * invoice-issued-again), and the stored PDF as it was stored. Every figure
 * and status is read from Receivables and Settlements on today's date.
 */
class InvoicesController extends Controller
{
    /** The statuses the list filters by, as the list says them. */
    public const STATUSES = [
        'draft' => 'Draft',
        Receivables::STATUS_OPEN => 'Open',
        Receivables::STATUS_PART_PAID => 'Part paid',
        Receivables::STATUS_OVERDUE => 'Overdue',
        Receivables::STATUS_PAID => 'Paid',
        Receivables::STATUS_WRITTEN_OFF => 'Written off',
    ];

    public function __construct(
        private readonly Receivables $receivables,
        private readonly Settlements $settlements,
        private readonly InvoicingSettings $settings,
        private readonly InvoiceDrafts $drafts,
        private readonly Lock $lock,
    ) {}

    public function index(Request $request): Response
    {
        $today = Clock::date();
        $startDate = $this->settings->startDate();
        $draftCount = InvoiceDraft::query()->whereNull('issued_invoice_id')->count();

        if ($draftCount === 0 && ! Invoice::query()->exists()) {
            return response()->view('invoicing.invoices.empty', ['startDate' => $startDate]);
        }

        $filters = self::filters($request);
        $rows = [];

        if ($filters['status'] === '' || $filters['status'] === 'draft') {
            array_push($rows, ...$this->draftRows($filters));
        }

        if ($filters['status'] !== 'draft') {
            foreach ($this->invoiceRows($today) as $row) {
                if (($filters['status'] === '' || $filters['status'] === $row['status']) && ($filters['void'] || $row['status'] !== Receivables::STATUS_VOID) && self::kept($row, $filters)) {
                    $rows[] = $row;
                }
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$b['sort_date'], $b['draft'], $b['id']] <=> [$a['sort_date'], $a['draft'], $a['id']]);
        $names = Contact::query()->whereIn('id', array_filter(array_column($rows, 'contact_id')) ?: [0])->orderBy('id')->pluck('name', 'id')->all();

        return response()->view('invoicing.invoices.index', [
            'rows' => $rows,
            'names' => $names,
            'today' => $today,
            'filters' => $filters,
            'customers' => Contact::query()->where('is_customer', true)->orWhereIn('id', Invoice::query()->select('contact_id'))->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'openTotal' => array_sum(array_map(static fn (array $row): int => $row['status'] === Receivables::STATUS_VOID ? 0 : (int) $row['open_minor'], $rows)),
            'startDate' => $startDate,
        ]);
    }

    public function show(Invoice $invoice, CopyMessage $messages, InvoiceActions $actions): Response
    {
        $today = Clock::date();
        $on = max($today, Dates::plain((string) $invoice->issue_date));
        $row = collect($this->receivables->invoicesOn($on, $invoice->contact_id))->firstWhere('invoice_id', $invoice->id);
        $closedThrough = $this->lock->closedThrough();
        $void = $this->settlements->voidOf('invoice', $invoice->id);
        $writeOff = $this->settlements->standingWriteOff($invoice->id);
        $isInvoice = $invoice->kind === Invoice::KIND_INVOICE;
        $applications = $this->applications($invoice);
        $entries = LedgerEntry::query()->whereIn('id', array_filter([$invoice->entry_id, $void?->reversal_entry_id, $writeOff?->entry_id]) ?: [0])->orderBy('id')->get(['id', 'number'])->keyBy('id');

        return response()->view('invoicing.invoices.show', [
            'invoice' => $invoice,
            'contact' => Contact::query()->find($invoice->contact_id),
            'row' => $row,
            'on' => $on,
            'lines' => InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get(),
            'accounts' => LedgerAccount::query()->whereIn('id', InvoiceLine::query()->where('invoice_id', $invoice->id)->select('account_id'))->orderBy('id')->get()->keyBy('id'),
            'applications' => $applications,
            'void' => $void,
            'voidCredit' => $void === null ? [] : self::released($applications),
            'writeOff' => $writeOff,
            'writeOffAccount' => $writeOff === null ? null : LedgerAccount::query()->find($writeOff->account_id),
            'entries' => $entries,
            'inClosedBooks' => $closedThrough !== null && Dates::plain((string) $invoice->issue_date) <= $closedThrough,
            'issuedBy' => $invoice->issued_by === null ? null : DB::table('users')->where('id', $invoice->issued_by)->value('name'),
            'pdfFault' => $isInvoice ? StoredDocuments::fault($invoice->pdf_sha256) : null,
            'message' => $isInvoice ? $messages->forInvoice($invoice) : null,
            'issued' => session('issued'),
            'issuedAlready' => session('issuedAlready'),
            'defaultTerms' => $this->settings->termsDays(),
            'actions' => $void === null && $writeOff === null ? $actions->on($invoice, $on) : null,
            'news' => session('news'),
        ]);
    }

    /** The stored PDF, as it was stored: opened in the browser (Print), or downloaded. */
    public function pdf(Request $request, Invoice $invoice, StoredDocuments $documents): Response|RedirectResponse
    {
        abort_if($invoice->kind !== Invoice::KIND_INVOICE, 404);

        try {
            $bytes = $documents->invoicePdf($invoice);
        } catch (StoredDocumentFault) {
            return redirect()->route('sales.invoice', $invoice);
        }

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$invoice->number.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{status: string, customer: string, from: string, to: string, void: bool} */
    private static function filters(Request $request): array
    {
        $text = static fn (string $key): string => is_string($request->query($key)) ? trim((string) $request->query($key)) : '';
        $status = $text('status');
        $from = $text('from');
        $to = $text('to');

        return [
            'status' => isset(self::STATUSES[$status]) ? $status : '',
            'customer' => ctype_digit($text('customer')) ? $text('customer') : '',
            'from' => Dates::isDate($from) ? $from : '',
            'to' => Dates::isDate($to) ? $to : '',
            'void' => $request->query('void') === '1',
        ];
    }

    /** @param array{status: string, customer: string, from: string, to: string, void: bool} $filters */
    private static function kept(array $row, array $filters): bool
    {
        $date = $row['issue_date'];

        return ($filters['customer'] === '' || (string) $row['contact_id'] === $filters['customer'])
            && ($filters['from'] === '' || ($date !== null && $date >= $filters['from']))
            && ($filters['to'] === '' || ($date !== null && $date <= $filters['to']));
    }

    /**
     * Every issued and carried-in invoice with its status: on today's date,
     * and an invoice dated after today on its own date.
     *
     * @return list<array<string, mixed>>
     */
    private function invoiceRows(string $today): array
    {
        $rows = $this->receivables->invoicesOn($today);
        $latest = Invoice::query()->max('issue_date');

        if ($latest !== null && Dates::plain((string) $latest) > $today) {
            foreach ($this->receivables->invoicesOn(Dates::plain((string) $latest)) as $row) {
                if ($row['issue_date'] > $today) {
                    $rows[] = $row;
                }
            }
        }

        return array_map(static fn (array $row): array => $row + ['id' => $row['invoice_id'], 'draft' => 0, 'sort_date' => $row['issue_date']], $rows);
    }

    /**
     * The drafts not issued, each with the total the server works out.
     *
     * @param  array{status: string, customer: string, from: string, to: string, void: bool}  $filters
     * @return list<array<string, mixed>>
     */
    private function draftRows(array $filters): array
    {
        $rows = [];

        foreach (InvoiceDraft::query()->whereNull('issued_invoice_id')->orderBy('id')->get() as $draft) {
            $view = $this->drafts->view($draft);
            $row = [
                'id' => $draft->id,
                'draft' => 1,
                'sort_date' => $view->issueDate ?? '9999-12-31',
                'invoice_id' => null,
                'number' => null,
                'carried_in' => false,
                'contact_id' => $draft->contact_id,
                'issue_date' => $view->issueDate,
                'due_date' => $view->dueDate,
                'total_minor' => $view->figures->complete && ! $view->figures->rateMissing ? $view->figures->totalMinor : null,
                'open_minor' => 0,
                'status' => 'draft',
                'status_label' => 'Draft',
            ];

            if (self::kept($row, $filters)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * What has paid, credited or written off the invoice, oldest first, each
     * as its page says it.
     *
     * @return list<array{date: string, what: string, amount_minor: int, release: bool, source: string|null, link: array{name: string, url: string}|null}>
     */
    private function applications(Invoice $invoice): array
    {
        $applications = $this->settlements->applicationsTo($invoice->id);
        $byId = [];

        foreach ($applications as $application) {
            $byId[$application->id] = $application;
        }

        $paymentIds = [];
        $creditIds = [];

        foreach ($applications as $application) {
            if ($application->from_type === InvoiceApplication::FROM_PAYMENT) {
                $paymentIds[] = $application->from_id;
            } elseif ($application->from_type === InvoiceApplication::FROM_CREDIT_NOTE) {
                $creditIds[] = $application->from_id;
            }
        }

        $payments = CustomerPayment::query()->whereIn('id', $paymentIds ?: [0])->orderBy('id')->get()->keyBy('id');
        $credits = CreditNote::query()->whereIn('id', $creditIds ?: [0])->orderBy('id')->get()->keyBy('id');
        $rows = [];

        foreach ($applications as $application) {
            $from = $application->releases_application_id === null ? $application : ($byId[$application->releases_application_id] ?? $application);
            $what = match ($from->from_type) {
                InvoiceApplication::FROM_PAYMENT => self::paymentWords($payments->get($from->from_id), $from),
                InvoiceApplication::FROM_CREDIT_NOTE => ($credits->get($from->from_id)?->kind === CreditNote::KIND_CARRIED_IN ? 'Carried-in credit ' : 'Credit note ').(string) $credits->get($from->from_id)?->number,
                default => 'Write-off',
            };
            $release = $application->releases_application_id !== null;

            $rows[] = [
                'date' => Dates::plain((string) $application->applied_date),
                'what' => $release ? self::releaseWords((string) $application->reason, $what, $from->from_type) : $what,
                'amount_minor' => (int) $application->amount_minor,
                'release' => $release,
                'source' => $from->from_type === InvoiceApplication::FROM_WRITE_OFF ? null : self::sourceName($what),
                'link' => match ($from->from_type) {
                    InvoiceApplication::FROM_PAYMENT => ['name' => "Payment {$from->from_id}", 'url' => route('sales.payment', $from->from_id)],
                    InvoiceApplication::FROM_CREDIT_NOTE => ['name' => (string) $credits->get($from->from_id)?->number, 'url' => route('sales.credit-note', $from->from_id)],
                    default => null,
                },
            ];
        }

        return $rows;
    }

    private static function paymentWords(?CustomerPayment $payment, InvoiceApplication $application): string
    {
        if ($payment === null) {
            return 'A payment';
        }

        $later = Dates::plain((string) $application->applied_date) !== Dates::plain((string) $payment->payment_date) ? ' (credit applied later)' : '';

        return "Payment {$payment->id}".SettlementForms::methodAndReference($payment->method, $payment->reference).$later;
    }

    /** "Payment 3, check 50817" → "Payment 3". */
    private static function sourceName(string $what): string
    {
        return str_replace(' (credit applied later)', '', preg_replace('/,.*$/', '', $what) ?? $what);
    }

    /**
     * What a void released, source by source: what each payment or credit had
     * paid on the invoice, which is the customer's credit again.
     *
     * @param  list<array{date: string, what: string, amount_minor: int, release: bool, source: string|null}>  $applications
     * @return list<array{source: string, amount_minor: int}>
     */
    private static function released(array $applications): array
    {
        $released = [];

        foreach ($applications as $application) {
            if ($application['release'] && $application['source'] !== null) {
                $released[$application['source']] = ($released[$application['source']] ?? 0) - $application['amount_minor'];
            }
        }

        return array_map(static fn (string $source, int $amount): array => ['source' => $source, 'amount_minor' => $amount], array_keys($released), array_values($released));
    }

    /** "Released: invoice voided. Payment 3 keeps it as the customer's credit." */
    private static function releaseWords(string $reason, string $what, string $fromType): string
    {
        $source = self::sourceName($what);

        return $reason === DocumentVoids::RELEASED_INVOICE_VOIDED && $fromType !== InvoiceApplication::FROM_WRITE_OFF
            ? "Released: {$reason}. {$source} keeps it as the customer's credit."
            : "Released: {$reason}. What it paid is owed again.";
    }
}
