<?php

namespace App\Http\Expenses;

use Anvil\Core\Clock;
use Anvil\Platform\Files\FileKind;
use App\Expenses\CardAccounts;
use App\Expenses\DocumentReading;
use App\Expenses\ExpenseVoids;
use App\Expenses\StoredReceipts;
use App\Http\Banking\AtTheBank;
use App\Http\Bills\BillPages;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A document's own page (mockups/books-0.8, BM146 to BM152 and BM159 to
 * BM163): an expense, a vendor refund, a sales tax payment, or a transfer. It
 * is drawn here for its own address and again, with the reason, when a receipt
 * chosen on it is refused.
 *
 * The stored file of each receipt is checked against its fingerprint each time,
 * so a page never offers to open one that is missing or changed.
 */
final class DocumentPages
{
    /** What a stored file is called, by its media type. */
    private const KINDS = [FileKind::PDF => 'PDF', FileKind::JPEG => 'JPEG', FileKind::PNG => 'PNG', FileKind::WEBP => 'WebP'];

    public function __construct(
        private readonly DocumentReading $reading,
        private readonly ExpenseVoids $voids,
    ) {}

    /** @param Problems|null $problems why a receipt wasn't added */
    public function of(Expense|Transfer|VendorBill|VendorCredit $document, ?Problems $problems = null): Response
    {
        return match (true) {
            $document instanceof Transfer => $this->transfer($document, $problems),
            $document instanceof VendorBill => app(BillPages::class)->bill($document, $problems),
            $document instanceof VendorCredit => app(BillPages::class)->credit($document, $problems),
            default => $this->expense($document, $problems),
        };
    }

    public function expense(Expense $expense, ?Problems $problems = null): Response
    {
        $read = $this->reading->expense($expense);
        $standing = array_values(array_filter($read['refunds'], static fn (array $refund): bool => $refund['void_date'] === null));

        return $this->page('expenses.show', $read, [
            'refundedMinor' => array_sum(array_map(static fn (array $refund): int => $refund['document']->amount_minor, $standing)),
        ], $problems);
    }

    public function transfer(Transfer $transfer, ?Problems $problems = null): Response
    {
        $read = $this->reading->transfer($transfer);
        $to = $read['document']->toAccount;

        return $this->page('expenses.transfers.show', $read, ['card' => $to->subtype === CardAccounts::SUBTYPE ? $to : null], $problems);
    }

    /** The address of a document's own page. */
    public static function address(Expense|Transfer|VendorBill|VendorCredit $document): string
    {
        return route(match (true) {
            $document instanceof Transfer => 'expenses.transfers.show',
            $document instanceof VendorBill => 'expenses.bills.show',
            $document instanceof VendorCredit => 'expenses.bills.credits.show',
            default => 'expenses.show',
        }, $document);
    }

    /** "PDF", or "JPEG, drawn again when added". */
    public static function kind(Receipt $receipt): string
    {
        return (self::KINDS[$receipt->media_type] ?? 'File').(in_array($receipt->media_type, FileKind::IMAGES, true) ? ', drawn again when added' : '');
    }

    /**
     * @param  array<string, mixed>  $read  DocumentReading's
     * @param  array<string, mixed>  $more
     */
    private function page(string $view, array $read, array $more, ?Problems $problems): Response
    {
        $document = $read['document'];

        return response()->view($view, $more + [
            'receipts' => self::receipts($document, $read['receipts'], $read['receipts_taken_off']),
            'recordedBy' => self::names([$document->recorded_by])[$document->recorded_by] ?? null,
            'voidRefusals' => $read['void'] === null ? $this->voids->refusalsOn($document, Settling::startDate(Clock::date(), ExpenseWords::dated($document))) : [],
            'atTheBank' => app(AtTheBank::class)->of($document->entry_id, $read['void'] === null),
            'problems' => $problems ?? new Problems,
            'news' => session('news'),
        ] + $read, $problems === null ? 200 : 422);
    }

    /**
     * What a document's receipts panel is drawn from (expenses.partials.receipts).
     *
     * @param  list<Receipt>  $kept
     * @param  list<Receipt>  $takenOff
     * @return array{kept: list<array<string, mixed>>, taken_off: list<array<string, mixed>>, add: string, key: string}
     */
    public static function receipts(Expense|Transfer|VendorBill|VendorCredit $document, array $kept, array $takenOff): array
    {
        $names = self::names([...array_map(static fn (Receipt $receipt): ?int => $receipt->attached_by, $kept), ...array_map(static fn (Receipt $receipt): ?int => $receipt->removal?->removed_by, $takenOff)]);
        $on = static fn (mixed $moment): string => Clock::local($moment)->format('Y-m-d');

        return [
            'kept' => array_map(static fn (Receipt $receipt): array => [
                'receipt' => $receipt, 'kind' => self::kind($receipt), 'added' => $on($receipt->attached_at), 'by' => $names[$receipt->attached_by] ?? null,
                'fault' => StoredReceipts::fault($receipt->sha256) !== null,
                'view' => route(self::receiptRoute($document, 'receipt'), [$document->id, $receipt->id]), 'remove' => route(self::receiptRoute($document, 'receipt.remove'), [$document->id, $receipt->id]),
            ], $kept),
            'taken_off' => array_map(static fn (Receipt $receipt): array => [
                'name' => $receipt->name, 'on' => $on($receipt->removal->removed_at), 'by' => $names[$receipt->removal->removed_by] ?? null, 'reason' => $receipt->removal->reason,
            ], $takenOff),
            'add' => route(self::receiptRoute($document, 'receipts.store'), $document->id),
            'key' => RequestKeys::make(),
        ];
    }

    /** The name of one of the receipts' routes for a kind of document: "expenses.bills.receipt.remove". */
    public static function receiptRoute(Expense|Transfer|VendorBill|VendorCredit $document, string $route): string
    {
        return match (true) {
            $document instanceof Transfer => "expenses.transfers.{$route}",
            $document instanceof VendorBill => "expenses.bills.{$route}",
            $document instanceof VendorCredit => "expenses.bills.credits.{$route}",
            default => "expenses.{$route}",
        };
    }

    /**
     * People's names, by id; one who is gone has none.
     *
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    public static function names(array $ids): array
    {
        return DB::table('users')->whereIn('id', array_filter($ids))->pluck('name', 'id')->all();
    }
}
