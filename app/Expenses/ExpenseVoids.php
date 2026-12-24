<?php

namespace App\Expenses;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\VoidChecks;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Voiding an expense, a vendor refund, a sales tax payment or a transfer, and
 * "Void and copy" (the expenses plan's section G). Nothing recorded is ever
 * edited: a mistake is voided, and recorded again.
 *
 * A void is dated by the person (today unless they say) and has a reason. It
 * posts the framework's Reversal of the document's entry, unchanged (memo
 * "Void of Expense 13: the reason"), and writes one row of invoicing's voids
 * table and one history line. A document dated in closed books is voided by a
 * reversal dated in open books, so it lowers the month the void is dated.
 *
 * Refused, with every reason at once and nothing written: no reason, or one
 * too long; a date in closed books; a date before the document's; an expense
 * while a refund that is not void names it (void the refund first), or dated
 * before the void of a refund that named it; and whatever
 * App\Ledger\VoidChecks adds, which is nothing yet for these documents.
 *
 * The locks, in the order every invoicing writer keeps: the contact's row
 * (when the document names one; its id is read before the transaction, since
 * the column never changes), then the document's own row, then the ledger's
 * writer lock; only then are the request key and the document's void read. A
 * refund of the expense holds the same contact's row and the same expense's,
 * so a void and a refund of one expense happen one after the other. A
 * transfer names no contact, so its own row is the first.
 *
 * Once only, as invoicing's voids: the same form sent again returns the first
 * void, and so does a second void of the same document with the same date and
 * reason; a different one is refused (already_void), carrying the first void's
 * reversal. Each method joins the caller's transaction when one is open; a
 * caller that opens one reads nothing before calling.
 */
final class ExpenseVoids
{
    public const REASON_LIMIT = 500;

    /** What each kind's void is called in the history. */
    private const ACTIONS = [
        Expense::KIND_EXPENSE => Action::EXPENSE_VOIDED,
        Expense::KIND_VENDOR_REFUND => Action::VENDOR_REFUND_VOIDED,
        Expense::KIND_SALES_TAX_PAYMENT => Action::SALES_TAX_PAYMENT_VOIDED,
    ];

    /**
     * The entries this service is reversing at this moment, each only while its document's void is being written
     * (write(), after every rule held and under the locks): the ledger lets an entry a document posted be reversed only
     * then (App\Ledger\Checks\EntriesCorrectedFromTheirDocument, through ExpenseSources). Nothing outside this class can
     * add to it.
     *
     * @var array<int, true>
     */
    private static array $voiding = [];

    public function __construct(
        private readonly Reversal $reversal,
        private readonly Lock $lock,
        private readonly Numbering $numbering,
        private readonly VoidChecks $checks,
    ) {}

    /** Whether this service is writing the void that reverses the entry right now (see $voiding). */
    public static function isVoiding(int $entryId): bool
    {
        return isset(self::$voiding[$entryId]);
    }

    /**
     * Void an expense, a vendor refund or a sales tax payment, or return the
     * void this request (or the same void asked for again) already made.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidExpense(Expense|int $document, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = self::checked($date, $reason, $requestKey);
        $id = $document instanceof Expense ? $document->id : $document;
        $contactId = $document instanceof Expense ? $document->contact_id : Expense::query()->whereKey($id)->value('contact_id');

        return $this->once(Expense::DOCUMENT_TYPE, $id, $date, $reason, $requestKey, static function () use ($id, $contactId): Expense {
            if ($contactId !== null) {
                Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
            }

            return Expense::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        });
    }

    /**
     * Void a transfer, or return the void this request (or the same void asked
     * for again) already made.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidTransfer(Transfer|int $transfer, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        [$date, $reason] = self::checked($date, $reason, $requestKey);
        $id = $transfer instanceof Transfer ? $transfer->id : $transfer;

        return $this->once(Transfer::DOCUMENT_TYPE, $id, $date, $reason, $requestKey, static fn (): Transfer => Transfer::query()->whereKey($id)->lockForUpdate()->firstOrFail());
    }

    /**
     * "Void and copy": the void, and the expense form filled from the voided
     * expense (copyForm()). The person changes what was wrong and records it,
     * which makes a new expense naming this one. Asked for again, it returns
     * the same void and the form again. Only an expense is copied: a refund, a
     * sales tax payment or a transfer is voided and entered again.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidAndCopy(Expense|int $expense, ?string $date, string $reason, string $requestKey): VoidedAndCopied
    {
        $expense = $expense instanceof Expense ? $expense : Expense::query()->findOrFail($expense);
        self::requireAnExpense($expense);

        return new VoidedAndCopied($this->voidExpense($expense, $date, $reason, $requestKey), $this->copyForm($expense));
    }

    /**
     * Why a document can't be voided on a date: every reason voidExpense(), or voidTransfer(), would give for it now,
     * writing nothing and locking nothing, for its page and the void's form. The void checks again.
     * With no reason given (null) the reason is not asked about.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(Expense|Transfer $document, string $date, ?string $reason = null): array
    {
        $first = DocumentVoid::query()->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->first();

        if ($first !== null) {
            return self::alreadyVoid($first)->refusals();
        }

        return [
            ...($reason === null ? [] : self::reason(trim($reason))),
            ...$this->dateRefusals($document, $date),
            ...$this->checks->run($document::DOCUMENT_TYPE, $document->id, $date, false),
        ];
    }

    /**
     * The expense form filled from an expense, as Expenses::record() takes it:
     * everything as it was, naming the expense it corrects, its date kept when
     * that is in open books and today when it is closed.
     *
     * @return array<string, mixed>
     */
    public function copyForm(Expense $expense): array
    {
        self::requireAnExpense($expense);
        $date = Dates::plain((string) $expense->expense_date);

        return [
            'copied_from_expense_id' => $expense->id,
            'expense_date' => $this->lock->isOpen($date) ? $date : Clock::date(),
            'contact_id' => $expense->contact_id,
            'account_id' => $expense->account_id,
            'amount_minor' => $expense->amount_minor,
            'method' => $expense->method,
            'reference' => $expense->reference,
            'memo' => $expense->memo,
            'lines' => $expense->lines()->get()->map(static fn (ExpenseLine $line): array => ['account_id' => $line->account_id, 'amount_minor' => $line->amount_minor, 'memo' => $line->memo])->all(),
        ];
    }

    private static function requireAnExpense(Expense $expense): void
    {
        if ($expense->kind !== Expense::KIND_EXPENSE) {
            throw new InvalidArgumentException("{$expense->label()} is not an expense: only an expense is copied.");
        }
    }

    /**
     * The date and reason as kept, or a refusal of a date that is not one.
     *
     * @return array{0: string, 1: string}
     *
     * @throws Refused
     */
    private static function checked(?string $date, string $reason, string $requestKey): array
    {
        RequestKeys::require($requestKey);

        return [SettlementForms::date($date, Clock::date()), trim($reason)];
    }

    /**
     * The transaction every void is: the document's own locks, the ledger's,
     * the void that answers this request if there is one, the rules, the void.
     *
     * @param  \Closure(): (Expense|Transfer)  $lock  locks the contact's row, if any, then the document's, and gives the document
     */
    private function once(string $documentType, int $documentId, string $date, string $reason, string $requestKey, \Closure $lock): DocumentVoid
    {
        try {
            return DB::transaction(function () use ($documentType, $documentId, $date, $reason, $requestKey, $lock): DocumentVoid {
                $document = $lock();
                $this->numbering->holdLedger();
                $first = $this->repeatOf($documentType, $documentId, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = [...self::reason($reason), ...$this->dateRefusals($document, $date), ...$this->checks->run($documentType, $documentId, $date, true)];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($documentType, $document, $date, $reason, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same void at the same moment: the other request's is the answer. Nothing of this one was written.
            return $this->repeatOf($documentType, $documentId, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * The void that answers this request when one exists: the one the same
     * form made, or the document's void when it has the same date and reason.
     * A different void of a document already void is refused.
     *
     * @throws Refused already_void
     */
    private function repeatOf(string $documentType, int $documentId, string $date, string $reason, string $requestKey): ?DocumentVoid
    {
        $byKey = DocumentVoid::query()->where('request_key', $requestKey)->sharedLock()->first();

        if ($byKey !== null) {
            if ($byKey->document_type !== $documentType || $byKey->document_id !== $documentId) {
                throw new InvalidArgumentException('That request key was used for the void of another document.');
            }

            return $byKey;
        }

        $first = DocumentVoid::query()->where('document_type', $documentType)->where('document_id', $documentId)->sharedLock()->first();

        if ($first === null || (Dates::plain((string) $first->void_date) === $date && $first->reason === $reason)) {
            return $first;
        }

        throw self::alreadyVoid($first);
    }

    private static function alreadyVoid(DocumentVoid $first): Refused
    {
        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        return Refused::because(Reasons::ALREADY_VOID, sprintf('It was voided already, on %s by %s; a document is voided once.', Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /** @return list<Refusal> */
    private static function reason(string $reason): array
    {
        return match (true) {
            $reason === '' => [Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the void.')],
            mb_strlen($reason) > self::REASON_LIMIT => [Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.')],
            default => [],
        };
    }

    /** @return list<Refusal> the void's date, and the refunds that name the expense */
    private function dateRefusals(Expense|Transfer $document, string $date): array
    {
        $refusals = [];
        $through = $this->lock->closedThrough();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s, so a void can\'t be dated %s. Date it after %s.', Dates::words($through), Dates::words($date), Dates::words($through)));
        }

        $documentDate = Dates::plain((string) ($document instanceof Transfer ? $document->transfer_date : $document->expense_date));

        if ($date < $documentDate) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s. Date the void on or after it.', $document->label(), Dates::words($documentDate)));
        }

        foreach ($document instanceof Expense ? self::refundsStanding($document) : [] as $refund) {
            $refusals[] = Refusal::of(Reasons::REFUND_NAMES_EXPENSE, sprintf(
                '%s (%s, %s) refunds %s. Void the refund first, then void the expense.',
                $refund->label(),
                Dates::words(Dates::plain((string) $refund->expense_date)),
                $refund->amount()->format(),
                $document->label(),
            ));
        }

        $lastRefundVoid = $document instanceof Expense ? self::lastRefundVoid($document) : null;

        if ($lastRefundVoid !== null && $date < $lastRefundVoid) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_REFUND_VOID, sprintf('A refund of %s was voided on %s. Date the void on or after that.', $document->label(), Dates::words($lastRefundVoid)));
        }

        return $refusals;
    }

    /** The latest date a refund that names the expense was voided on, or none: until then the refund still stood against it. */
    private static function lastRefundVoid(Expense $expense): ?string
    {
        $last = DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)
            ->whereIn('document_id', Expense::query()->where('refunds_expense_id', $expense->id)->select('id'))->max('void_date');

        return $last === null ? null : Dates::plain((string) $last);
    }

    /** @return list<Expense> the refunds that name the expense and are not void, in id order */
    private static function refundsStanding(Expense $expense): array
    {
        $refunds = Expense::query()->where('refunds_expense_id', $expense->id)->orderBy('id')->get();
        $void = DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->whereIn('document_id', $refunds->modelKeys())->pluck('document_id')->all();

        return $refunds->whereNotIn('id', $void)->values()->all();
    }

    /** The reversal, the void's row and one history line. */
    private function write(string $documentType, Expense|Transfer $document, string $date, string $reason, string $requestKey): DocumentVoid
    {
        $batch = History::batch();
        $entryId = $document->entry_id;
        self::$voiding[$entryId] = true;

        try {
            $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$document->label()}: {$reason}", 0, 500), $batch);
        } finally {
            unset(self::$voiding[$entryId]);
        }

        $void = DocumentVoid::query()->create([
            'document_type' => $documentType,
            'document_id' => $document->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey,
            'voided_at' => Clock::utc(),
            'voided_by' => auth()->id(),
        ]);

        [$action, $subject] = $document instanceof Transfer
            ? [Action::TRANSFER_VOIDED, Action::SUBJECT_TRANSFER]
            : [self::ACTIONS[$document->kind], Action::SUBJECT_EXPENSE];

        History::record($action, $subject, $document->id, null, [
            'void_id' => $void->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal' => $reversal->number,
        ], $batch);

        return $void;
    }
}
