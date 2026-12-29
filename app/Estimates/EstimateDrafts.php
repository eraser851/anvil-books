<?php

namespace App\Estimates;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentLines;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoiceFigures;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\EstimateLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Estimates before they are issued (section P of the plan for 0.13): a draft
 * may be unfinished, has no number and posts nothing. Estimates::issue() turns
 * a draft into an estimate; after that the draft does not change.
 *
 * Fields, for create() and update(): ['contact_id' => ?int, 'estimate_date'
 * => ?'YYYY-MM-DD', 'good_until' => ?'YYYY-MM-DD' (the last day the offer
 * stands; may stay empty), 'introduction' => ?string (above the lines),
 * 'notes' => ?string, 'terms' => ?string (both below them), 'lines' => list of
 * lines]. A line is an invoice draft's (App\Invoicing\DocumentLines): one that
 * names an item copies from it whatever it leaves out. create() gives a draft
 * with no date today's, and leaves everything else as given: no good-until
 * date and no text is filled in. It also takes 'replaces_estimate_id', the
 * estimate a changed offer is to replace, which a later change does not touch.
 * update() replaces every other field. replacing() starts such a draft with
 * what the old estimate says. The old one stays as it is until the draft is
 * issued.
 *
 * The contact need not be a customer, or a vendor.
 *
 * Refused when saving, with nothing written: what an invoice draft refuses
 * where an estimate has it (unknown_contact, unknown_account, unknown_item,
 * date_invalid, quantity_invalid, price_invalid, too_long), a draft already
 * issued (draft_issued), a draft changed elsewhere since it was read
 * (draft_changed_elsewhere: its version), a new draft that is to replace an
 * estimate replaced already (estimate_replaced) or with a line on an invoice or
 * an invoice draft (estimate_has_invoiced_lines), and one that is to replace an
 * estimate for another contact (replaces_another_contacts). Whatever else is wrong or missing is
 * asked only when it is issued.
 *
 * Every change is one transaction and one history line. Each method joins the
 * caller's transaction when one is open and never commits on its own. The
 * new-estimate form's key (form_key, unique) makes one draft of a form sent
 * twice.
 */
final class EstimateDrafts
{
    /** The most characters the introduction, the notes and the terms hold, each. */
    public const TEXT_LIMIT = 2000;

    /** How each text is named in a sentence. */
    private const TEXTS = ['introduction' => 'The introduction is', 'notes' => 'The notes are', 'terms' => 'The terms are'];

    public function __construct(private readonly SalesTaxRates $rates, private readonly EstimateReader $reader) {}

    /**
     * Start a draft; with a form key, or return the draft that form already made.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(array $fields = [], ?string $formKey = null): EstimateDraft
    {
        if ($formKey !== null && ($existing = $this->byFormKey($formKey)) !== null) {
            return $existing;
        }

        $fields += ['estimate_date' => Clock::date()];

        try {
            return DB::transaction(function () use ($fields, $formKey): EstimateDraft {
                $replaces = $fields['replaces_estimate_id'] ?? null;
                $old = $replaces === null ? null : Estimate::query()->find($replaces);

                if ($replaces !== null && $old === null) {
                    throw new InvalidArgumentException('A draft can only replace an estimate that exists.');
                }

                [$values, $lines] = $this->normalised($fields, $old, isNew: true);

                $draft = EstimateDraft::query()->create($values + [
                    'replaces_estimate_id' => $replaces,
                    'version' => 1,
                    'issued_estimate_id' => null,
                    'form_key' => $formKey,
                    'created_by' => auth()->id(),
                ]);

                $this->writeLines($draft, $lines);
                History::record(Action::ESTIMATE_DRAFT_CREATED, Action::SUBJECT_ESTIMATE_DRAFT, $draft->id, null, self::describe($draft));

                return $draft;
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's draft is the answer. Nothing of this one was written.
            return ($formKey !== null ? $this->byFormKey($formKey) : null) ?? throw $collision;
        }
    }

    /**
     * Start the draft of a changed offer, or return the one this form already
     * made: it has the old estimate's contact, introduction, lines, notes and
     * terms, today's date and no good-until date, and names the old one.
     *
     * @throws Refused nothing was written: the estimate is replaced already, or a line of it is invoiced
     */
    public function replacing(Estimate|int $estimate, ?string $formKey = null): EstimateDraft
    {
        $estimate = $estimate instanceof Estimate ? $estimate : Estimate::query()->findOrFail($estimate);

        return $this->create([
            'replaces_estimate_id' => $estimate->id,
            'contact_id' => $estimate->contact_id,
            'introduction' => $estimate->introduction,
            'notes' => $estimate->notes,
            'terms' => $estimate->terms,
            'lines' => $estimate->lines()->get()->map(static fn (EstimateLine $line): array => [
                'item_id' => $line->item_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'account_id' => $line->account_id,
                'taxable' => (bool) $line->taxable,
            ])->all(),
        ], $formKey);
    }

    /** The draft a new-estimate form made, if any (a locking read, as InvoiceDrafts::byFormKey()). */
    public function byFormKey(string $formKey): ?EstimateDraft
    {
        return EstimateDraft::query()->where('form_key', $formKey)->sharedLock()->first();
    }

    /**
     * Change a draft: every field is replaced, but for the estimate it is to
     * replace. $version is the version the person started from; if the draft
     * has changed since, the change is refused.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function update(EstimateDraft|int $draft, int $version, array $fields): EstimateDraft
    {
        return DB::transaction(function () use ($draft, $version, $fields): EstimateDraft {
            $draft = $this->lockedDraft($draft);
            self::refuseIfIssued($draft);
            self::refuseIfChanged($draft, $version);

            [$values, $lines] = $this->normalised($fields, $draft->replaces()->first(), isNew: false);
            $before = self::describe($draft);

            $draft->fill($values);
            $draft->version = $version + 1;
            $draft->save();

            EstimateDraftLine::query()->where('draft_id', $draft->id)->delete();
            $this->writeLines($draft, $lines);

            History::record(Action::ESTIMATE_DRAFT_CHANGED, Action::SUBJECT_ESTIMATE_DRAFT, $draft->id, $before, self::describe($draft));

            return $draft;
        });
    }

    /**
     * Discard a draft that is not issued: it is deleted, with its lines, and
     * the history keeps what it was.
     *
     * @throws Refused the draft is issued
     */
    public function discard(EstimateDraft|int $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $draft = $this->lockedDraft($draft);
            self::refuseIfIssued($draft);

            History::record(Action::ESTIMATE_DRAFT_DISCARDED, Action::SUBJECT_ESTIMATE_DRAFT, $draft->id, self::describe($draft), null);
            EstimateDraftLine::query()->where('draft_id', $draft->id)->delete();
            $draft->delete();
        });
    }

    /**
     * The draft as the server reads it: its lines, the rate in force on the
     * estimate's own date (whatever day it is), its figures and what would stop
     * it issuing now. It writes nothing.
     */
    public function view(EstimateDraft|int $draft): EstimateDraftView
    {
        $draft = $draft instanceof EstimateDraft ? $draft : EstimateDraft::query()->findOrFail($draft);
        $contact = $draft->contact_id === null ? null : Contact::query()->find($draft->contact_id);
        $date = $draft->estimate_date === null ? null : Dates::plain((string) $draft->estimate_date);
        $goodUntil = $draft->good_until === null ? null : Dates::plain((string) $draft->good_until);
        $rate = $date === null ? null : $this->rates->inForceOn($date);
        $lines = [];

        foreach (self::lines($draft) as $index => $line) {
            $lines[] = ['line_no' => $index + 1] + $line;
        }

        $figures = InvoiceArithmetic::figures($lines, (bool) $contact?->tax_exempt, $rate === null ? null : (int) $rate->rate_millionths);
        $lines = DocumentLines::withAmounts($lines, $figures);

        return new EstimateDraftView(
            draft: $draft,
            contact: $contact,
            lines: $lines,
            estimateDate: $date,
            goodUntil: $goodUntil,
            rate: $rate,
            figures: $figures,
            refusals: [...$this->refusalsOfTheReplacement($draft), ...self::refusals($contact, $lines, $date, $goodUntil, $figures)],
        );
    }

    /** @return array<string, mixed> what a draft is, for the history */
    public static function describe(EstimateDraft $draft): array
    {
        return [
            'contact_id' => $draft->contact_id,
            'estimate_date' => $draft->estimate_date === null ? null : Dates::plain((string) $draft->estimate_date),
            'good_until' => $draft->good_until === null ? null : Dates::plain((string) $draft->good_until),
            'introduction' => $draft->introduction,
            'notes' => $draft->notes,
            'terms' => $draft->terms,
            'replaces_estimate_id' => $draft->replaces_estimate_id,
            'version' => $draft->version,
            'lines' => self::lines($draft),
        ];
    }

    /** The draft's row, locked for the rest of the transaction. */
    public function lockedDraft(EstimateDraft|int $draft): EstimateDraft
    {
        return EstimateDraft::query()->whereKey($draft instanceof EstimateDraft ? $draft->id : $draft)->lockForUpdate()->firstOrFail();
    }

    /** @throws Refused */
    public static function refuseIfIssued(EstimateDraft $draft): void
    {
        if ($draft->isIssued()) {
            throw Refused::because(Reasons::DRAFT_ISSUED, 'The draft is issued: it is the source of its estimate and does not change. A changed offer is a new estimate.');
        }
    }

    /** @throws Refused */
    public static function refuseIfChanged(EstimateDraft $draft, int $version): void
    {
        if ($draft->version !== $version) {
            throw Refused::because(Reasons::DRAFT_CHANGED_ELSEWHERE);
        }
    }

    /** @return list<array{item_id: int|null, description: string|null, quantity: string|null, unit_price_minor: int|null, account_id: int|null, taxable: bool}> */
    private static function lines(EstimateDraft $draft): array
    {
        return EstimateDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')->get()
            ->map(static fn (EstimateDraftLine $line): array => [
                'item_id' => $line->item_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'account_id' => $line->account_id,
                'taxable' => (bool) $line->taxable,
            ])->all();
    }

    /**
     * Every reason issuing would be refused now: what an invoice's issue asks
     * where an estimate has it, and a good-until date before the estimate's.
     * The lock date, the books' start and the invoicing start date are not
     * asked, nor the accounts an entry would need: an estimate posts nothing.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private static function refusals(?Contact $contact, array $lines, ?string $date, ?string $goodUntil, InvoiceFigures $figures): array
    {
        $refusals = [];

        if ($contact === null) {
            $refusals[] = Refusal::of(Reasons::CUSTOMER_REQUIRED, 'Choose who the estimate is for.');
        } elseif ($contact->retired_at !== null) {
            $refusals[] = Refusal::of(Reasons::CUSTOMER_RETIRED, "{$contact->name} is retired, so it takes no new estimate. Restore the contact first.");
        }

        if ($date === null) {
            $refusals[] = Refusal::of(Reasons::DATE_REQUIRED, 'The estimate needs a date.');
        } elseif ($goodUntil !== null && $goodUntil < $date) {
            $refusals[] = Refusal::of(Reasons::GOOD_UNTIL_BEFORE_DATE, sprintf('The good-until date, %s, is before the estimate\'s date, %s.', Dates::words($goodUntil), Dates::words($date)));
        }

        array_push($refusals, ...DocumentLines::refusals($lines, $figures, 'The estimate has no lines. Add at least one.'));

        if ($figures->tooLarge) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE);
        } elseif ($figures->taxableLinesMinor < 0) {
            $refusals[] = Refusal::of(Reasons::TAXABLE_BELOW_ZERO);
        }

        if ($figures->rateMissing && $date !== null) {
            $refusals[] = Refusal::of(Reasons::NO_TAX_RATE, sprintf('A line is taxable and no sales tax rate is in force on %s. Add the rate under Sales › Sales tax, or mark the line not taxable.', Dates::words($date)));
        }

        if ($lines !== [] && $figures->complete && ! $figures->tooLarge && $figures->totalMinor <= 0) {
            $refusals[] = Refusal::of(Reasons::TOTAL_NOT_ABOVE_ZERO, 'The estimate\'s total is $0.00 or less. An estimate asks for more than nothing.');
        }

        return $refusals;
    }

    /**
     * What stops a draft from replacing the estimate it names, for the view: an issued draft has done it.
     *
     * @return list<Refusal>
     */
    private function refusalsOfTheReplacement(EstimateDraft $draft): array
    {
        $old = $draft->isIssued() ? null : $draft->replaces()->first();

        return $old === null ? [] : [...$this->refusalsToReplace($old), ...self::refusalsOfItsContact($old, $draft->contact_id)];
    }

    /**
     * Why an estimate can't be replaced at all: it was replaced already, or a
     * line of it counts as invoiced (R216). Estimates::issue() asks it with the
     * old estimate's row held, which a copy to an invoice (EstimateCopies) holds too.
     *
     * @return list<Refusal>
     */
    private function refusalsToReplace(Estimate $old): array
    {
        $reading = $this->reader->of($old);
        $by = $reading->replacedBy;
        $refusals = $by === null ? [] : [Refusal::of(Reasons::ESTIMATE_REPLACED, "{$old->number} was replaced by {$by->number} already. To change the offer again, replace {$by->number}.")];
        $invoiced = $reading->invoicedLines()[0] ?? null;

        if ($invoiced !== null) {
            $refusals[] = Refusal::of(Reasons::ESTIMATE_HAS_INVOICED_LINES, "A line of {$old->number} is on {$invoiced->words()}, so it is not replaced. For more work, write a new estimate.");
        }

        return $refusals;
    }

    /** A changed offer is for whom the old one was. A draft with nobody chosen yet is only unfinished. @return list<Refusal> */
    private static function refusalsOfItsContact(Estimate $old, mixed $contactId): array
    {
        return $contactId === null || $contactId === $old->contact_id ? [] : [
            Refusal::of(Reasons::REPLACES_ANOTHER_CONTACTS, "{$old->number} is for {$old->to_name}, and the estimate that replaces it is for the same contact. For someone else, write a new estimate."),
        ];
    }

    /**
     * The fields as the tables keep them, or a refusal of what cannot be kept.
     *
     * @param  array<string, mixed>  $fields
     * @param  Estimate|null  $replaces  the estimate the draft is to replace
     * @param  bool  $isNew  whether the draft is being made: a later change of it is kept even once the estimate was replaced
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     *
     * @throws Refused
     */
    private function normalised(array $fields, ?Estimate $replaces, bool $isNew): array
    {
        $refusals = [];
        $values = ['contact_id' => $fields['contact_id'] ?? null];

        foreach (['estimate_date', 'good_until', 'introduction', 'notes', 'terms'] as $field) {
            $text = trim((string) ($fields[$field] ?? ''));
            $values[$field] = $text === '' ? null : $text;
        }

        if ($values['contact_id'] !== null && (! is_int($values['contact_id']) || ! Contact::query()->whereKey($values['contact_id'])->exists())) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, 'The contact chosen does not exist.');
        } elseif ($replaces !== null) {
            array_push($refusals, ...self::refusalsOfItsContact($replaces, $values['contact_id']));
        }

        if ($replaces !== null && $isNew) {
            array_push($refusals, ...$this->refusalsToReplace($replaces));
        }

        foreach (['estimate_date', 'good_until'] as $date) {
            if ($values[$date] !== null && ! Dates::isDate($values[$date])) {
                $refusals[] = Refusal::of(Reasons::DATE_INVALID);
            }
        }

        foreach (self::TEXTS as $field => $words) {
            if ($values[$field] !== null && mb_strlen($values[$field]) > self::TEXT_LIMIT) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, $words.' at most '.self::TEXT_LIMIT.' characters.');
            }
        }

        $lines = DocumentLines::kept($fields['lines'] ?? [], $refusals, 'An estimate');

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        return [$values, $lines];
    }

    /** @param list<array<string, mixed>> $lines */
    private function writeLines(EstimateDraft $draft, array $lines): void
    {
        foreach ($lines as $index => $line) {
            EstimateDraftLine::query()->create(['draft_id' => $draft->id, 'line_no' => $index + 1] + $line);
        }
    }
}
