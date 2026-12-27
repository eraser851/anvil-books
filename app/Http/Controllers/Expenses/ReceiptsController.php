<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Platform\Files\FileKind;
use App\Expenses\ReceiptFault;
use App\Expenses\Receipts;
use App\Expenses\StoredReceipts;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\ReceiptUploads;
use App\Invoicing\RequestKeys;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A document's receipts (the expenses plan's section H; mockups/books-0.8,
 * BM159 to BM163): one opened or saved, one added, one taken off. The rules
 * are App\Expenses\Receipts'.
 *
 * Every address names the document and the receipt. A receipt of another
 * document, and one that was taken off, is not found, whatever its number. A
 * file is sent as what it was stored as, never as what the upload said; the
 * platform's headers (nosniff, no framing, the content security policy) are on
 * it as on every page.
 *
 * The routes give the document's type ("expense" for all three kinds of the
 * expenses table, "transfer", or "vendor_bill").
 */
class ReceiptsController extends Controller
{
    /** The id of the field a receipt is chosen in. */
    private const FIELD = 'rc-file';

    public function __construct(
        private readonly Receipts $receipts,
        private readonly DocumentPages $pages,
    ) {}

    /** The file, shown; or saved with ?download=1. One that is missing or changed is said on the document's page instead. */
    public function show(Request $request, StoredReceipts $stored): Response|RedirectResponse
    {
        $document = self::document($request);
        $receipt = self::receipt($request, $document, false);

        try {
            $contents = $stored->read($receipt);
        } catch (ReceiptFault) {
            return redirect()->to(DocumentPages::address($document).'#receipts');
        }

        // Only a PDF or a picture that was drawn again opens in the browser; nothing else is ever stored.
        $known = in_array($contents->mediaType, FileKind::ALL, true);

        return response($contents->bytes, 200, [
            'Content-Type' => $known ? $contents->mediaType : 'application/octet-stream',
            'Content-Disposition' => $contents->disposition(! $known || $request->query('download') === '1'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $document = self::document($request);
        [$files, $failed] = ReceiptUploads::read($request, 'file');
        $problems = new Problems;

        foreach ($failed as $sentence) {
            $problems->add($sentence, self::FIELD);
        }

        if ($files === [] && $failed === []) {
            $problems->add('Choose a file to add.', self::FIELD);
        }

        if ($problems->any()) {
            return $this->pages->of($document, $problems);
        }

        try {
            $receipt = $this->receipts->attach($document, $files[0]['name'], $files[0]['bytes'], self::key($request));
        } catch (Refused $refused) {
            ExpenseWords::receiptsRefused($refused->refusals(), $problems, self::FIELD);

            return $this->pages->of($document, $problems);
        }

        $added = $receipt->wasRecentlyCreated;

        return self::back($document, $added ? "Receipt added: {$receipt->name}." : "This file is kept already: {$receipt->name}.", match (true) {
            ! $added => 'Nothing new was added.',
            in_array($receipt->media_type, FileKind::IMAGES, true) => 'The picture was drawn again before it was kept: the place it was taken and the camera\'s details are not in the copy kept. What it shows is unchanged.',
            default => "It is kept with {$document->label()}. Adding the same file again returns this one.",
        }, $added);
    }

    /** "Remove keyline.pdf?": what it does, and the reason, if any. One taken off already goes to the document's page. */
    public function confirm(Request $request): Response|RedirectResponse
    {
        $document = self::document($request);
        $receipt = self::receipt($request, $document, true);

        return $receipt->removal === null ? $this->question($document, $receipt, '', RequestKeys::make(), new Problems) : redirect()->to(DocumentPages::address($document).'#receipts');
    }

    public function remove(Request $request): Response|RedirectResponse
    {
        $document = self::document($request);
        $receipt = self::receipt($request, $document, true);
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';
        $key = self::key($request);

        if ($request->input('step') !== 'confirm') {
            return $this->question($document, $receipt, $reason, $key, new Problems);
        }

        try {
            $removal = $this->receipts->remove($receipt, $reason, $key);
        } catch (Refused $refused) {
            $refusal = $refused->refusals()[0];

            if ($refusal->reason === Reasons::RECEIPT_ALREADY_REMOVED) {
                return self::back($document, $refusal->sentence, 'Nothing new was changed.', false);
            }

            return $this->question($document, $receipt, $reason, $key, (new Problems)->add($refusal->sentence, 'rr-reason'));
        }

        return $removal->wasRecentlyCreated
            ? self::back($document, "Receipt removed: {$receipt->name}.", "{$document->label()} says below that it was taken off. Its file stays in the data folder and in every backup.", true)
            : self::back($document, "{$receipt->name} was removed already.", 'Nothing new was changed.', false);
    }

    private function question(Expense|Transfer|VendorBill|VendorCredit $document, Receipt $receipt, string $reason, string $key, Problems $problems): Response
    {
        return response()->view('expenses.receipt-remove', [
            'document' => $document,
            'receipt' => $receipt,
            'reason' => $reason,
            'key' => $key,
            'action' => route(DocumentPages::receiptRoute($document, 'receipt.remove.store'), [$document->id, $receipt->id]),
            'back' => DocumentPages::address($document),
            'problems' => $problems,
        ], $problems->any() ? 422 : 200);
    }

    private static function back(Expense|Transfer|VendorBill|VendorCredit $document, string $title, string $words, bool $done): RedirectResponse
    {
        return redirect()->to(DocumentPages::address($document))->with('receipt_news', ['title' => $title, 'words' => $words, 'done' => $done]);
    }

    private static function key(Request $request): string
    {
        $key = $request->input('key');

        return is_string($key) && preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();
    }

    private static function document(Request $request): Expense|Transfer|VendorBill|VendorCredit
    {
        $id = (int) $request->route('document');

        return match ($request->route()?->defaults['type'] ?? null) {
            Transfer::DOCUMENT_TYPE => Transfer::query()->findOrFail($id),
            VendorBill::DOCUMENT_TYPE => VendorBill::query()->findOrFail($id),
            VendorCredit::DOCUMENT_TYPE => VendorCredit::query()->findOrFail($id),
            default => Expense::query()->findOrFail($id),
        };
    }

    /** The receipt named, when it is this document's. @param bool $takenOff whether one that was taken off is found too */
    private static function receipt(Request $request, Expense|Transfer|VendorBill|VendorCredit $document, bool $takenOff): Receipt
    {
        return Receipt::query()->with('removal')->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)
            ->when(! $takenOff, static fn ($query) => $query->whereDoesntHave('removal'))->findOrFail((int) $request->route('receipt'));
    }
}
