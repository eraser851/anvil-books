<?php

namespace App\Recurring;

use App\Bills\Bills;
use App\Expenses\Expenses;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use InvalidArgumentException;

/**
 * The four documents a schedule makes, for DueDates: their forms filled in from
 * the schedule, and their writing by the services every other form goes to. So
 * a bill from a schedule posts, is numbered and is refused as any bill is.
 *
 * A bill and an expense are recorded whole, with what the person typed over or
 * into the form. An invoice and a journal entry are made as drafts, as the
 * schedule fills them in; what is empty is typed into the draft.
 */
final class ScheduleDocuments
{
    public function __construct(
        private readonly ScheduleForms $forms,
        private readonly Lock $lock,
        private readonly Bills $bills,
        private readonly Expenses $expenses,
        private readonly InvoiceDrafts $invoiceDrafts,
        private readonly JournalDrafts $journalDrafts,
        private readonly Numbering $numbering,
    ) {}

    /** What an answer calls the document this kind of schedule makes. */
    public static function typeOf(string $kind): string
    {
        return match ($kind) {
            Schedule::KIND_BILL => VendorBill::DOCUMENT_TYPE,
            Schedule::KIND_EXPENSE => Expense::DOCUMENT_TYPE,
            Schedule::KIND_INVOICE => ScheduleOccurrence::INVOICE_DRAFT,
            Schedule::KIND_JOURNAL => JournalDrafts::SOURCE_TYPE,
            default => throw new InvalidArgumentException("\"{$kind}\" is not a kind of schedule."),
        };
    }

    public static function isDraft(string $kind): bool
    {
        return in_array($kind, [Schedule::KIND_INVOICE, Schedule::KIND_JOURNAL], true);
    }

    /** The date a document takes: the due date, or the first open date when that is in closed books. */
    public function offeredDate(string $dueDate): string
    {
        $open = $this->lock->firstOpenDate();

        return $open === null ? $dueDate : max($dueDate, $open);
    }

    /**
     * The document's form, by its own service's names, with what was typed laid
     * over what the schedule says. The whole amount and the lines go together:
     *  - the whole amount typed alone is the one line's, when there is one line
     *    (with more, the document says that they do not add up);
     *  - lines typed alone say the whole amount.
     * A copy's fields are not a schedule's, so they are left out.
     *
     * @param  array<string, mixed>  $typed  none for an invoice or a journal entry
     * @return array<string, mixed>
     */
    public function form(Schedule $schedule, string $dueDate, array $typed = []): array
    {
        $lines = ScheduleForms::linesOf($schedule);
        $date = $this->offeredDate($dueDate);

        if (self::isDraft($schedule->kind)) {
            if ($typed !== []) {
                throw new InvalidArgumentException('An invoice and a journal entry are made as drafts, and what is to be changed is changed there.');
            }

            return $schedule->kind === Schedule::KIND_JOURNAL ? [
                'entry_date' => $date,
                'memo' => $schedule->memo,
                'lines' => array_map(static fn (array $line): array => array_intersect_key($line, ['account_id' => 0, 'amount_minor' => 0, 'contact_id' => 0, 'memo' => 0]), $lines),
            ] : [
                'contact_id' => $schedule->contact_id,
                'issue_date' => $date,
                'memo' => $schedule->memo,
                'lines' => array_map(static fn (array $line): array => array_intersect_key($line, ['item_id' => 0, 'description' => 0, 'quantity' => 0, 'unit_price_minor' => 0, 'account_id' => 0, 'taxable' => 0]), $lines),
            ];
        }

        [$dated, $whole] = $schedule->kind === Schedule::KIND_BILL ? ['bill_date', 'total_minor'] : ['expense_date', 'amount_minor'];
        unset($typed['copied_from_vendor_bill_id'], $typed['copied_from_expense_id'], $typed['keep_receipts']);
        $filled = array_map(static fn (array $line): array => array_intersect_key($line, ['account_id' => 0, 'amount_minor' => 0, 'memo' => 0]), $lines);

        if (array_key_exists($whole, $typed) && ! array_key_exists('lines', $typed) && count($filled) === 1) {
            $filled[0]['amount_minor'] = $typed[$whole];
        }

        $form = $typed + [
            $dated => $date,
            'contact_id' => $schedule->contact_id,
            'memo' => $schedule->memo,
            'lines' => $filled,
        ] + ($schedule->kind === Schedule::KIND_EXPENSE ? ['account_id' => $schedule->account_id, 'method' => $schedule->method] : []);

        return $form + [$whole => self::sum($form['lines'])];
    }

    /**
     * What the document's own service says of the form now; it writes and locks nothing.
     *
     * An invoice's and an entry's drafts may be incomplete and are asked
     * nothing, so for them it is what the schedule needs repaired: a draft made
     * with a retired account could only be refused later.
     *
     * @param  array<string, mixed>  $form
     * @return array{refusals: list<Refusal>, ...}
     */
    public function preview(Schedule $schedule, array $form): array
    {
        return match ($schedule->kind) {
            Schedule::KIND_BILL => $this->bills->preview($form),
            Schedule::KIND_EXPENSE => $this->expenses->preview($form),
            default => ['refusals' => array_map(static fn (Repair $repair): Refusal => $repair->refusal, $this->forms->toRepair($schedule))],
        };
    }

    /**
     * Write the document, or return the one this key made already. In the
     * caller's transaction, which holds the schedule's row and has read nothing.
     *
     * A bill and an expense take their own locks: the contact, then the ledger.
     * A draft takes the same: its contacts in the order of their ids, which its
     * rows name, then the ledger. The ledger is held so that two writers with one
     * key follow each other; the draft made already is then read plainly, since
     * whoever issues or posts it may hold its row and wait for the ledger.
     *
     * @param  array<string, mixed>  $form
     *
     * @throws Refused by the document's own rules
     */
    public function write(Schedule $schedule, array $form, string $key): VendorBill|Expense|InvoiceDraft|JournalDraft
    {
        if ($schedule->kind === Schedule::KIND_BILL) {
            return $this->bills->record($form, $key);
        }

        if ($schedule->kind === Schedule::KIND_EXPENSE) {
            return $this->expenses->record($form, $key);
        }

        $contacts = array_unique(array_filter([$form['contact_id'] ?? null, ...array_column($form['lines'], 'contact_id')]));
        sort($contacts);

        foreach ($contacts as $id) {
            Contact::query()->whereKey($id)->lockForUpdate()->first();
        }

        $this->numbering->holdLedger();
        $formKey = RequestKeys::asFormKey($key);

        return $schedule->kind === Schedule::KIND_INVOICE
            ? InvoiceDraft::query()->where('form_key', $formKey)->first() ?? $this->invoiceDrafts->create($form, $formKey)
            : JournalDraft::query()->where('form_key', $formKey)->first() ?? $this->journalDrafts->create($form['entry_date'], $form['memo'], $form['lines'], $formKey);
    }

    /** The document an answer names, when it is there and this key made it. */
    public function madeWith(ScheduleOccurrence $row, string $key): VendorBill|Expense|InvoiceDraft|JournalDraft|null
    {
        return match ($row->document_type) {
            VendorBill::DOCUMENT_TYPE => VendorBill::query()->whereKey($row->document_id)->where('request_key', $key)->first(),
            Expense::DOCUMENT_TYPE => Expense::query()->whereKey($row->document_id)->where('request_key', $key)->first(),
            ScheduleOccurrence::INVOICE_DRAFT => InvoiceDraft::query()->whereKey($row->document_id)->where('form_key', RequestKeys::asFormKey($key))->first(),
            JournalDrafts::SOURCE_TYPE => JournalDraft::query()->whereKey($row->document_id)->where('form_key', RequestKeys::asFormKey($key))->first(),
            default => null,
        };
    }

    /** What the lines come to, or null while one of them has no amount. */
    private static function sum(mixed $lines): ?int
    {
        $amounts = array_map(static fn (mixed $line): ?int => is_array($line) ? SettlementForms::integer($line['amount_minor'] ?? null) : null, is_array($lines) ? $lines : []);

        return $amounts === [] || in_array(null, $amounts, true) ? null : array_sum($amounts);
    }
}
