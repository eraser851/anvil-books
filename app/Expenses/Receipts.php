<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\ReceiptRemoval;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Receipts (the expenses plan's section H): the PDF or picture kept with an
 * expense, a vendor refund, a sales tax payment, a transfer, or a vendor's
 * bill or credit, carried in or not (the bills plan's section I). They are added
 * when the document is recorded, with its form, or later (attach()), and taken
 * off by a row of their own (remove()); a receipt's row and its file stay.
 * Nothing posts. A void document takes and loses receipts as any other: its
 * papers still say why it was entered and why it was voided.
 *
 * attach() and remove() are each one database transaction, all or nothing
 * (the caller's when one is open, which must have read nothing before):
 *  1. The locks, in the order every writer keeps: the document's contact row,
 *     when it has one, then the document's row. Everything that writes a
 *     receipt of the document waits there, which is what makes "10 a document"
 *     and "the same file once" hold. The ledger is not taken: nothing posts
 *     and no number is given, so an upload never holds up a posting.
 *  2. Then the request key: the receipt, or the removal, that form already
 *     made is returned. It is a plain read. A locking one that finds no row
 *     locks the space around it on MySQL and MariaDB, and two uploads to two
 *     documents, with no lock in common, could then each stop the other's row.
 *     A plain read is enough: it is the first in the transaction, so it sees
 *     all that was committed before the locks were given.
 *  3. Every refusal at once, nothing written or stored.
 *  4. The file, put in the store (App\Expenses\ReceiptStore), then the row and
 *     the history line. If the transaction fails after that, the file may be
 *     left behind with no row: harmless, and anvil:documents:check lists it.
 *
 * The file is checked, and a picture drawn again, before the transaction, so
 * no lock is held meanwhile.
 */
final class Receipts
{
    /** The most receipts a document has at a time; one taken off no longer counts. */
    public const LIMIT = 10;

    /** The longest reason for taking one off. */
    public const REASON_LIMIT = 200;

    /** The documents this service keeps receipts of, by document_type. */
    private const DOCUMENTS = [Expense::DOCUMENT_TYPE => Expense::class, Transfer::DOCUMENT_TYPE => Transfer::class, VendorBill::DOCUMENT_TYPE => VendorBill::class, VendorCredit::DOCUMENT_TYPE => VendorCredit::class];

    /** What the history calls each. */
    private const SUBJECTS = [Expense::DOCUMENT_TYPE => Action::SUBJECT_EXPENSE, Transfer::DOCUMENT_TYPE => Action::SUBJECT_TRANSFER, VendorBill::DOCUMENT_TYPE => Action::SUBJECT_VENDOR_BILL, VendorCredit::DOCUMENT_TYPE => Action::SUBJECT_VENDOR_CREDIT];

    public function __construct(private readonly ReceiptFiles $files, private readonly StoredReceipts $stored) {}

    /**
     * Add a file to a document, or return the receipt this form already added,
     * or the one the document already has of the same file.
     *
     * @throws Refused nothing was written
     */
    public function attach(Expense|Transfer|VendorBill|VendorCredit $document, string $name, string $bytes, string $requestKey): Receipt
    {
        RequestKeys::require($requestKey);
        $file = $this->files->check($name, $bytes);
        $type = $document::DOCUMENT_TYPE;

        return $this->once(
            function () use ($document, $type, $file, $requestKey): Receipt {
                $locked = self::lock($type, $document->id, self::contactOf($document));
                $existing = self::byRequestKey($requestKey, $type, $document->id);

                if ($existing !== null) {
                    return $existing;
                }

                if ($locked === null) {
                    throw Refused::because(Reasons::RECEIPT_NO_DOCUMENT);
                }

                $standing = self::of($locked);
                $same = $file instanceof ReceiptFile ? $standing->firstWhere('sha256', $file->sha256) : null;

                if ($same !== null) {
                    return $same;
                }

                $refusals = $file instanceof Refusal ? [$file] : [];

                if ($standing->count() >= self::LIMIT) {
                    $refusals[] = Refusal::of(Reasons::RECEIPT_LIMIT, "{$locked->label()} has ".self::LIMIT.' receipts, the most a document keeps. Remove one first.');
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($locked, $file, $requestKey, null);
            },
            static fn (): ?Receipt => self::byRequestKey($requestKey, $type, $document->id),
        );
    }

    /**
     * Take a receipt off its document, or return the removal that already did
     * (this form's, or one with the same reason).
     *
     * @throws Refused nothing was written
     */
    public function remove(Receipt $receipt, ?string $reason, string $requestKey): ReceiptRemoval
    {
        RequestKeys::require($requestKey);
        $reason = SettlementForms::text($reason);
        // Read before the locks, to know which contact to lock: neither ever changes.
        $contactId = $receipt->document_type === Transfer::DOCUMENT_TYPE ? null : self::DOCUMENTS[$receipt->document_type]::query()->whereKey($receipt->document_id)->value('contact_id');

        return $this->once(
            static function () use ($receipt, $reason, $requestKey, $contactId): ReceiptRemoval {
                self::lock($receipt->document_type, $receipt->document_id, $contactId === null ? null : (int) $contactId);
                $first = self::removalFor($receipt, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                if ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
                    throw Refused::because(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
                }

                $removal = ReceiptRemoval::query()->create([
                    'receipt_id' => $receipt->id, 'reason' => $reason, 'request_key' => $requestKey, 'removed_at' => Clock::utc(), 'removed_by' => auth()->id(),
                ]);

                History::record(Action::RECEIPT_REMOVED, self::SUBJECTS[$receipt->document_type], $receipt->document_id, null, [
                    'receipt_id' => $receipt->id, 'name' => $receipt->name, 'reason' => $reason,
                ]);

                return $removal;
            },
            static fn (): ?ReceiptRemoval => self::removalFor($receipt, $reason, $requestKey),
        );
    }

    /**
     * A document's receipts that were not taken off, in the order they were added.
     *
     * @return Collection<int, Receipt>
     */
    public static function of(Expense|Transfer|VendorBill|VendorCredit $document): Collection
    {
        return Receipt::query()->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->whereDoesntHave('removal')->orderBy('id')->get();
    }

    /**
     * The files given with a document's own form, checked before its
     * transaction begins: the ones to keep, each once, and every refusal. One
     * file refused refuses the whole form, so nothing is recorded without the
     * papers that were given with it.
     *
     * @param  mixed  $given  the form's 'receipts': [['name' => string, 'bytes' => string], ...], or nothing
     * @return array{0: list<ReceiptFile>, 1: list<Refusal>}
     */
    public function given(mixed $given): array
    {
        $given = is_array($given) ? array_values($given) : [];
        $offered = count(array_unique(array_map(static fn (array $file): string => hash('sha256', $file['bytes']), $given)));

        // Before any of them is drawn again.
        if ($offered > self::LIMIT) {
            return [[], [Refusal::of(Reasons::RECEIPT_LIMIT, "{$offered} files were given. A document keeps at most ".self::LIMIT.' receipts.')]];
        }

        $files = [];
        $refusals = [];

        foreach ($given as ['name' => $name, 'bytes' => $bytes]) {
            $file = $this->files->check($name, $bytes);

            if ($file instanceof Refusal) {
                $refusals[] = $file;
            } else {
                $files[$file->sha256] ??= $file;
            }
        }

        return [array_values($files), $refusals];
    }

    /**
     * The receipts of a voided expense, bill or vendor credit its copy keeps too ("Void and copy"), as they are stored: not drawn again, since
     * each was checked when it was first added. Only those that are the voided document's own and were not taken off; a stored
     * file that is missing or changed is refused, never copied. The same files may be given with the form: together they
     * are at most LIMIT, each file once.
     *
     * @param  mixed  $ids  the form's 'keep_receipts': list<int>, or nothing
     * @param  list<ReceiptFile>  $files  the files given with the form, as given() gives them
     * @return array{0: list<ReceiptFile>, 1: list<Refusal>} those kept then those given, and every refusal
     */
    public function withKept(mixed $ids, Expense|VendorBill|VendorCredit|null $copied, array $files): array
    {
        $ids = is_array($ids) ? array_values(array_unique(array_map(static fn (mixed $id): int => SettlementForms::integer($id) ?? 0, $ids))) : [];
        $standing = $ids === [] || $copied === null ? [] : self::of($copied)->keyBy('id')->all();
        [$kept, $refusals] = [[], []];

        foreach ($ids as $id) {
            $receipt = $standing[$id] ?? null;

            if ($receipt === null) {
                $refusals[] = Refusal::of(Reasons::RECEIPT_NOT_AVAILABLE, $copied === null ? 'Only a copy of a voided document can keep its receipts.' : "A receipt chosen for the copy is not kept with {$copied->label()} any more.");

                continue;
            }

            try {
                $kept[$receipt->sha256] = new ReceiptFile($receipt->name, $receipt->media_type, $this->stored->read($receipt)->bytes);
            } catch (ReceiptFault) {
                $refusals[] = Refusal::of(Reasons::RECEIPT_NOT_AVAILABLE, "The stored file of {$receipt->name} is missing or has changed, so the copy can't keep it. Leave it out, or put the file back from a backup first.");
            }
        }

        foreach ($files as $file) {
            $kept[$file->sha256] ??= $file;
        }

        if (count($kept) > self::LIMIT) {
            $refusals[] = Refusal::of(Reasons::RECEIPT_LIMIT, count($kept).' receipts were chosen, those of the voided document included. A document keeps at most '.self::LIMIT.' receipts.');
        }

        return [array_values($kept), array_values(array_unique($refusals, SORT_REGULAR))];
    }

    /**
     * Keep the files of a document's own form with it, inside the transaction
     * that has just written the document. No other writer can know the document
     * yet, so its row needs no lock. Each file's key is made from the form's.
     *
     * @param  list<ReceiptFile>  $files  as given() gives them
     */
    public function keepWith(Expense|Transfer|VendorBill|VendorCredit $document, array $files, string $requestKey, string $batch): void
    {
        foreach ($files as $index => $file) {
            $this->write($document, $file, md5("{$requestKey} receipt ".($index + 1)), $batch);
        }
    }

    /**
     * @template T of Receipt|ReceiptRemoval
     *
     * @param  Closure(): T  $write
     * @param  Closure(): (T|null)  $answer
     * @return T
     */
    private function once(Closure $write, Closure $answer): Receipt|ReceiptRemoval
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException $collision) {
            // The same key at the same moment: the other request's row is the answer. Nothing of this one was written.
            return $answer() ?? throw $collision;
        }
    }

    private static function contactOf(Expense|Transfer|VendorBill|VendorCredit $document): ?int
    {
        return $document instanceof Transfer ? null : $document->contact_id;
    }

    /** Locks the contact's row, if any, then the document's, and gives the document. */
    private static function lock(string $type, int $id, ?int $contactId): Expense|Transfer|VendorBill|VendorCredit|null
    {
        if ($contactId !== null) {
            Contact::query()->whereKey($contactId)->lockForUpdate()->first();
        }

        return self::DOCUMENTS[$type]::query()->whereKey($id)->lockForUpdate()->first();
    }

    private static function byRequestKey(string $requestKey, string $type, int $id): ?Receipt
    {
        $found = Receipt::query()->where('request_key', $requestKey)->first();

        if ($found !== null && ($found->document_type !== $type || $found->document_id !== $id)) {
            throw new InvalidArgumentException('That request key was used for a receipt of another document.');
        }

        return $found;
    }

    /** @throws Refused receipt_already_removed */
    private static function removalFor(Receipt $receipt, ?string $reason, string $requestKey): ?ReceiptRemoval
    {
        $byKey = ReceiptRemoval::query()->where('request_key', $requestKey)->first();

        if ($byKey !== null && $byKey->receipt_id !== $receipt->id) {
            throw new InvalidArgumentException('That request key was used for the removal of another receipt.');
        }

        $first = $byKey ?? ReceiptRemoval::query()->where('receipt_id', $receipt->id)->first();

        if ($first !== null && $byKey === null && $first->reason !== $reason) {
            throw Refused::because(Reasons::RECEIPT_ALREADY_REMOVED, "{$receipt->name} was removed already.");
        }

        return $first;
    }

    private function write(Expense|Transfer|VendorBill|VendorCredit $document, ReceiptFile $file, string $requestKey, ?string $batch): Receipt
    {
        ReceiptStore::store()->put($file->bytes);

        $receipt = Receipt::query()->create([
            'document_type' => $document::DOCUMENT_TYPE,
            'document_id' => $document->id,
            'sha256' => $file->sha256,
            'name' => $file->name,
            'media_type' => $file->mediaType,
            'size_bytes' => strlen($file->bytes),
            'request_key' => $requestKey,
            'attached_at' => Clock::utc(),
            'attached_by' => auth()->id(),
        ]);

        History::record(Action::RECEIPT_ATTACHED, self::SUBJECTS[$document::DOCUMENT_TYPE], $document->id, null, [
            'receipt_id' => $receipt->id, 'name' => $file->name, 'media_type' => $file->mediaType, 'size_bytes' => $receipt->size_bytes, 'sha256' => $file->sha256,
        ], $batch);

        return $receipt;
    }
}
