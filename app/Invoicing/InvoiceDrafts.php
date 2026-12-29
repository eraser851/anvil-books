<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use App\Estimates\CopiedDrafts;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceDraftLine;
use App\Models\LedgerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Invoices before they are issued (the invoicing plan's section C): a draft
 * may be incomplete, has no number and posts nothing. It may carry a date in
 * closed books; only issuing refuses that. Invoices::issue() turns a draft
 * into an invoice; after that the draft does not change.
 *
 * Fields, for create() and update(): ['contact_id' => ?int, 'issue_date' =>
 * ?'YYYY-MM-DD', 'due_date' => ?'YYYY-MM-DD' (null: worked out from the
 * terms), 'terms_days' => ?int (null: the customer's, or the install's
 * default), 'note' => ?string (printed on the invoice), 'memo' => ?string
 * (private), 'lines' => list of lines]. A line: ['item_id' => ?int,
 * 'description' => ?string, 'quantity' => ?string ("2.25"), 'unit_price_minor'
 * => ?int (below zero for a discount), 'account_id' => ?int, 'taxable' =>
 * bool]. A line that names an item copies from it whatever it leaves out
 * (its description, unit price, account and taxable choice); the line keeps
 * its own copy. create() also takes 'copied_from_invoice_id', and gives a
 * draft with no issue date today's date and one with no note the install's
 * note for new invoices. update() replaces every field.
 *
 * Refused when saving, with nothing written: a contact, account or item that
 * does not exist (unknown_contact, unknown_account, unknown_item), a date
 * that is not a date (date_invalid), terms that are not 0 to 365 days
 * (terms_invalid), a quantity that is not a number with at most 10 digits
 * before the point and 4 after (quantity_invalid), a unit price of a billion
 * dollars or more either way (price_invalid), more than 200 lines or a field
 * too long (too_long), a draft already issued (draft_issued), and a draft
 * changed elsewhere since it was read (draft_changed_elsewhere: its version).
 *
 * Every change is one transaction and one history line. Each method joins
 * the caller's transaction when one is open and never commits on its own. As
 * on journal drafts, a draft started from the new-invoice form keeps the
 * form's key (form_key, unique), so that form sent twice makes one draft.
 */
final class InvoiceDrafts
{
    public const MAX_LINES = DocumentLines::MAX_LINES;

    public const DESCRIPTION_LIMIT = DocumentLines::DESCRIPTION_LIMIT;

    public const NOTE_LIMIT = 2000;

    public const MEMO_LIMIT = 500;

    /** The largest unit price either way, in cents ($999,999,999.99). */
    public const MAX_PRICE_MINOR = DocumentLines::MAX_PRICE_MINOR;

    public function __construct(
        private readonly Customers $customers,
        private readonly InvoicingSettings $settings,
        private readonly SalesTaxRates $rates,
        private readonly Lock $lock,
        private readonly CopiedDrafts $copied,
    ) {}

    /**
     * Start a draft; with a form key, or return the draft that form already made.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(array $fields = [], ?string $formKey = null): InvoiceDraft
    {
        if ($formKey !== null && ($existing = $this->byFormKey($formKey)) !== null) {
            return $existing;
        }

        $fields += [
            'issue_date' => Clock::date(),
            'note' => $this->settings->note(),
        ];

        try {
            return DB::transaction(function () use ($fields, $formKey): InvoiceDraft {
                [$values, $lines] = $this->normalised($fields);
                $copiedFrom = $fields['copied_from_invoice_id'] ?? null;

                if ($copiedFrom !== null && ! Invoice::query()->whereKey($copiedFrom)->exists()) {
                    throw new InvalidArgumentException('A draft can only be copied from an invoice that exists.');
                }

                $draft = InvoiceDraft::query()->create($values + [
                    'copied_from_invoice_id' => $copiedFrom,
                    'version' => 1,
                    'issued_invoice_id' => null,
                    'form_key' => $formKey,
                    'created_by' => auth()->id(),
                ]);

                $this->writeLines($draft, $lines);
                History::record(Action::INVOICE_DRAFT_CREATED, Action::SUBJECT_INVOICE_DRAFT, $draft->id, null, self::describe($draft));

                return $draft;
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's draft is the answer. Nothing of this one was written.
            return ($formKey !== null ? $this->byFormKey($formKey) : null) ?? throw $collision;
        }
    }

    /** The draft a new-invoice form made, if any (a locking read, as JournalDrafts::byFormKey()). */
    public function byFormKey(string $formKey): ?InvoiceDraft
    {
        return InvoiceDraft::query()->where('form_key', $formKey)->sharedLock()->first();
    }

    /**
     * Change a draft: every field is replaced. $version is the version the
     * person started from; if the draft has changed since, the change is refused.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function update(InvoiceDraft|int $draft, int $version, array $fields): InvoiceDraft
    {
        return DB::transaction(function () use ($draft, $version, $fields): InvoiceDraft {
            $draft = $this->lockedDraft($draft);
            $this->refuseIfIssuedOrChanged($draft, $version);

            [$values, $lines] = $this->normalised($fields);
            $before = self::describe($draft);

            $draft->fill($values);
            $draft->version = $version + 1;
            $draft->save();

            InvoiceDraftLine::query()->where('draft_id', $draft->id)->delete();
            $this->writeLines($draft, $lines);

            History::record(Action::INVOICE_DRAFT_CHANGED, Action::SUBJECT_INVOICE_DRAFT, $draft->id, $before, self::describe($draft));

            return $draft;
        });
    }

    /**
     * Discard a draft that is not issued: it is deleted, with its lines, and
     * the history keeps what it was.
     *
     * @throws Refused the draft is issued
     */
    public function discard(InvoiceDraft|int $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $draft = $this->lockedDraft($draft);

            if ($draft->isIssued()) {
                throw Refused::because(Reasons::DRAFT_ISSUED);
            }

            History::record(Action::INVOICE_DRAFT_DISCARDED, Action::SUBJECT_INVOICE_DRAFT, $draft->id, self::describe($draft), null);
            InvoiceDraftLine::query()->where('draft_id', $draft->id)->delete();
            $draft->delete();
        });
    }

    /**
     * The draft as the server reads it: its lines, terms, due date, the rate in
     * force on its issue date, its figures and what would stop it issuing now.
     * $locking reads the invoicing start date with a shared lock (Invoices::issue(),
     * which holds the ledger's lock first). A draft copied from an estimate of a
     * contact who is not a customer yet is not refused for that: issuing it makes
     * them one (R214).
     */
    public function view(InvoiceDraft|int $draft, bool $locking = false): DraftView
    {
        $draft = $draft instanceof InvoiceDraft ? $draft : InvoiceDraft::query()->findOrFail($draft);
        $contact = $draft->contact_id === null ? null : Contact::query()->find($draft->contact_id);
        $issueDate = $draft->issue_date === null ? null : Dates::plain((string) $draft->issue_date);
        $termsDays = $draft->terms_days ?? ($contact === null ? null : $this->customers->termsDays($contact));
        $dueDate = $draft->due_date !== null
            ? Dates::plain((string) $draft->due_date)
            : ($issueDate !== null && $termsDays !== null ? Dates::addDays($issueDate, $termsDays) : null);
        $rate = $issueDate === null ? null : $this->rates->inForceOn($issueDate);

        $lines = InvoiceDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')->get()->map(static fn (InvoiceDraftLine $line): array => [
            'line_no' => $line->line_no,
            'item_id' => $line->item_id,
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price_minor' => $line->unit_price_minor,
            'account_id' => $line->account_id,
            'taxable' => (bool) $line->taxable,
        ])->all();

        $figures = InvoiceArithmetic::figures($lines, (bool) $contact?->tax_exempt, $rate?->rate_millionths === null ? null : (int) $rate->rate_millionths);
        $lines = DocumentLines::withAmounts($lines, $figures);

        $makesCustomer = $this->copied->makesACustomer($draft, $contact);

        return new DraftView(
            draft: $draft,
            contact: $contact,
            lines: $lines,
            issueDate: $issueDate,
            termsDays: $termsDays,
            dueDate: $dueDate,
            rate: $rate,
            figures: $figures,
            refusals: $this->refusals($contact, $lines, $issueDate, $dueDate, $figures, $locking, $makesCustomer),
            makesCustomer: $makesCustomer,
        );
    }

    /** @return array<string, mixed> what a draft is, for the history */
    public static function describe(InvoiceDraft $draft): array
    {
        return [
            'contact_id' => $draft->contact_id,
            'issue_date' => $draft->issue_date === null ? null : Dates::plain((string) $draft->issue_date),
            'due_date' => $draft->due_date === null ? null : Dates::plain((string) $draft->due_date),
            'terms_days' => $draft->terms_days,
            'note' => $draft->note,
            'memo' => $draft->memo,
            'version' => $draft->version,
            'lines' => InvoiceDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')->get()
                ->map(static fn (InvoiceDraftLine $line): array => [
                    'item_id' => $line->item_id,
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'unit_price_minor' => $line->unit_price_minor,
                    'account_id' => $line->account_id,
                    'taxable' => (bool) $line->taxable,
                ])->all(),
        ];
    }

    /** The draft's row, locked for the rest of the transaction. */
    public function lockedDraft(InvoiceDraft|int $draft): InvoiceDraft
    {
        return InvoiceDraft::query()->whereKey($draft instanceof InvoiceDraft ? $draft->id : $draft)->lockForUpdate()->firstOrFail();
    }

    /** @throws Refused */
    private function refuseIfIssuedOrChanged(InvoiceDraft $draft, int $version): void
    {
        if ($draft->isIssued()) {
            throw Refused::because(Reasons::DRAFT_ISSUED);
        }

        if ($draft->version !== $version) {
            throw Refused::because(Reasons::DRAFT_CHANGED_ELSEWHERE);
        }
    }

    /**
     * Every reason issuing would be refused now (section C, item 1). The
     * posting checks run again when the entry posts.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private function refusals(?Contact $contact, array $lines, ?string $issueDate, ?string $dueDate, InvoiceFigures $figures, bool $locking = false, bool $makesCustomer = false): array
    {
        $refusals = self::customerRefusals($contact, $makesCustomer);

        if ($issueDate === null) {
            $refusals[] = Refusal::of(Reasons::DATE_REQUIRED, 'The invoice needs an issue date.');
        } else {
            array_push($refusals, ...$this->dateRefusals($issueDate, $locking));

            if ($dueDate !== null && $dueDate < $issueDate) {
                $refusals[] = Refusal::of(Reasons::DUE_BEFORE_ISSUE, sprintf('The due date, %s, is before the issue date, %s.', Dates::words($dueDate), Dates::words($issueDate)));
            }
        }

        array_push($refusals, ...DocumentLines::refusals($lines, $figures, Reasons::sentence(Reasons::NO_LINES)));

        if ($figures->tooLarge) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE);
        } elseif ($figures->taxableLinesMinor < 0) {
            $refusals[] = Refusal::of(Reasons::TAXABLE_BELOW_ZERO);
        }

        if ($figures->rateMissing && $issueDate !== null) {
            $refusals[] = Refusal::of(Reasons::NO_TAX_RATE, sprintf('A line is taxable and no sales tax rate is in force on %s. Add the rate under Sales › Sales tax, or mark the line not taxable.', Dates::words($issueDate)));
        }

        if ($lines !== [] && $figures->complete && ! $figures->tooLarge && $figures->totalMinor <= 0) {
            $refusals[] = Refusal::of(Reasons::TOTAL_NOT_ABOVE_ZERO);
        }

        if (LedgerAccount::query()->where('role', 'receivables')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_RECEIVABLES_ACCOUNT);
        }

        if ($figures->taxMinor !== 0 && LedgerAccount::query()->where('role', 'sales_tax_payable')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_SALES_TAX_ACCOUNT);
        }

        return $refusals;
    }

    /**
     * Why an invoice to the contact would not be issued, whatever else it
     * holds: none chosen, not a customer, or retired. A page asks it to say
     * why New invoice is not offered. $makesCustomer: issuing the draft makes the
     * contact a customer, so that they are not one yet is no reason.
     *
     * @return list<Refusal>
     */
    public static function customerRefusals(?Contact $contact, bool $makesCustomer = false): array
    {
        if ($contact === null) {
            return [Refusal::of(Reasons::CUSTOMER_REQUIRED)];
        }

        if (! $contact->is_customer && ! $makesCustomer) {
            return [Refusal::of(Reasons::NOT_A_CUSTOMER, "{$contact->name} is not marked a customer.")];
        }

        if ($contact->retired_at !== null) {
            return [Refusal::of(Reasons::CUSTOMER_RETIRED, "{$contact->name} is retired, so it takes no new invoice. Restore the customer first.")];
        }

        return [];
    }

    /** @return list<Refusal> the lock date, the books' start and the invoicing start date */
    private function dateRefusals(string $issueDate, bool $locking = false): array
    {
        $refusals = [];
        $through = $this->lock->closedThrough();
        $booksStart = $this->lock->booksStart();
        $invoicingStart = $this->settings->startDate($locking);

        if ($through !== null && $issueDate <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s. Date the invoice after it.', Dates::words($through)));
        }

        if ($booksStart !== null && $issueDate < $booksStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Date the invoice on or after it.', Dates::words($booksStart)));
        }

        if ($invoicingStart === null) {
            $refusals[] = Refusal::of(Reasons::NO_INVOICING_START_DATE);
        } elseif ($issueDate < $invoicingStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_INVOICING_START, sprintf('Invoicing starts on %s. Date the invoice on or after it.', Dates::words($invoicingStart)));
        }

        return $refusals;
    }

    /**
     * The fields as the tables keep them, or a refusal of what cannot be kept.
     *
     * @param  array<string, mixed>  $fields
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     *
     * @throws Refused
     */
    private function normalised(array $fields): array
    {
        $refusals = [];
        $text = static function (mixed $value): ?string {
            $value = $value === null ? '' : trim((string) $value);

            return $value === '' ? null : $value;
        };

        $values = [
            'contact_id' => $fields['contact_id'] ?? null,
            'issue_date' => $text($fields['issue_date'] ?? null),
            'due_date' => $text($fields['due_date'] ?? null),
            'terms_days' => $fields['terms_days'] ?? null,
            'note' => $text($fields['note'] ?? null),
            'memo' => $text($fields['memo'] ?? null),
        ];

        if ($values['contact_id'] !== null && (! is_int($values['contact_id']) || ! Contact::query()->whereKey($values['contact_id'])->exists())) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, 'The customer chosen does not exist.');
        }

        foreach (['issue_date', 'due_date'] as $date) {
            if ($values[$date] !== null && ! Dates::isDate($values[$date])) {
                $refusals[] = Refusal::of(Reasons::DATE_INVALID);
            }
        }

        if ($values['terms_days'] !== null && (! is_int($values['terms_days']) || $values['terms_days'] < 0 || $values['terms_days'] > InvoicingSettings::MAX_TERMS_DAYS)) {
            $refusals[] = Refusal::of(Reasons::TERMS_INVALID);
        }

        if ($values['note'] !== null && mb_strlen($values['note']) > self::NOTE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The note is at most '.self::NOTE_LIMIT.' characters.');
        }

        if ($values['memo'] !== null && mb_strlen($values['memo']) > self::MEMO_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The private memo is at most '.self::MEMO_LIMIT.' characters.');
        }

        $lines = DocumentLines::kept($fields['lines'] ?? [], $refusals, 'An invoice');

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        return [$values, $lines];
    }

    /** @param list<array<string, mixed>> $lines */
    private function writeLines(InvoiceDraft $draft, array $lines): void
    {
        foreach ($lines as $index => $line) {
            InvoiceDraftLine::query()->create(['draft_id' => $draft->id, 'line_no' => $index + 1] + $line);
        }
    }
}
