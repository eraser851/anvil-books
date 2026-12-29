<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateLineReading;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateReading;
use App\Estimates\Estimates;
use App\Estimates\LinePlace;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A seeded, deterministic generator of books with estimates, on the random
 * invoicing books of MakesRandomInvoicing: between their ordinary steps
 * (invoices, payments, credit, voids, closes of months and years) estimates are
 * written, changed, discarded, issued, answered and answered again, replaced,
 * and copied to invoice drafts, whole, in part and with the tick; and those
 * drafts are changed, discarded and issued, and their invoices voided, or voided
 * and copied. The estimates are for customers, tax-exempt ones among them, for
 * vendors and for contacts of neither kind, and are dated at random: today, in a
 * closed month, before invoicing started, or in days to come.
 *
 * Every step says which tables it may change, and every other table and every
 * stored file is compared before and after. Every report is compared too: no
 * step of an estimate changes one, but for issuing a copied invoice and voiding
 * one. Those two are done twice, once in a transaction that is taken back: an
 * issue as an invoice typed by hand with the same lines, and a void in the same
 * books with every estimate taken out of them. Both must give the same reports.
 *
 * Beside the books it keeps its own account of every estimate: its answers, what
 * replaced it, and where each copy of its lines went, from what the steps did and
 * from the voids of the ordinary steps, never from App\Estimates\LinePlaces or
 * EstimateReader. assertTheEstimatesHold() holds both to that account.
 */
trait MakesRandomEstimateBooks
{
    use MakesRandomInvoicing {
        genClose as private closeOfTheInvoicing;
    }
    use ReadsEveryReport;
    use SnapshotsBooks;

    /** @var list<int> vendors and contacts of neither kind, until an invoice makes one a customer */
    private array $notCustomers = [];

    /** @var array<int, array{contact: int|null, date: string|null, good: string|null, lines: list<array<string, mixed>>, version: int, replaces: int|null, key: string}> the drafts not issued, by id */
    private array $offerDrafts = [];

    /** @var array<int, array{contact: int, date: string, good: string|null, amounts: array<int, int>, answers: list<string>, replacedBy: int|null, row: string, draft: int}> what was issued, by id */
    private array $offers = [];

    /** @var list<array{offer: int, lines: list<int>, again: bool, key: string, first: int, draft: int, invoice: int|null, stands: bool, gone: bool, unseen: bool}> every copy of lines and where it is now; gone: its first draft was discarded */
    private array $copies = [];

    /** @var array<string, array<int, list<mixed>>> day => what each estimate read at its end */
    private array $readAt = [];

    /** @var array<string, mixed>|null the reports as last read, while nothing changed since */
    private ?array $reportsNow = null;

    private string $reportsFor = '';

    private string $firstDay = '';

    protected function startRandomEstimateBooks(int $seed): void
    {
        [$this->offerDrafts, $this->offers, $this->copies, $this->readAt, $this->notCustomers, $this->reportsNow] = [[], [], [], [], [], null];
        $this->startRandomInvoicing($seed);
        $this->firstDay = $this->genToday;
        DB::table('contacts')->where('id', $this->genCustomers[0])->update(['tax_exempt' => true, 'tax_exempt_note' => 'Resale certificate on file']);
        $this->newContactNoCustomer();
        $this->newContactNoCustomer();
    }

    /** One step, of the ordinary books or of an estimate; returns what it did. */
    protected function randomEstimateStep(): string
    {
        $day = $this->genToday;

        if ($this->chanceOf(35)) {
            // It moves the clock itself, and what every estimate read is kept for each day that ends.
            $reading = $this->readingsWorkedHere();
            $did = $this->randomInvoicingStep();
            $this->reportsNow = null;
            $this->followTheVoids();
        } else {
            $reading = $this->readingsWorkedHere();
            $this->moveTheClock();
            $did = 'estimate: '.$this->estimateStep();
            $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
            $this->genLog = array_slice([...$this->genLog, "{$this->genToday}: {$did}"], -14);
        }

        if ($this->genToday !== $day) {
            $this->readAt[$day] = $reading;
        }

        return $did;
    }

    private function estimateStep(): string
    {
        $steps = ['write' => 14, 'changeADraft' => 5, 'discardADraft' => 3, 'issueADraft' => 16, 'issueAgain' => 2, 'answerOne' => 10, 'answerRefused' => 2, 'replaceOne' => 6, 'copyLines' => 16, 'copyRefused' => 5, 'copyAgain' => 3, 'changeACopy' => 4, 'discardACopy' => 4, 'issueACopy' => 9, 'voidAnInvoice' => 6, 'voidAndCopyLate' => 7];
        $pick = $this->genRandom->getInt(1, array_sum($steps));

        foreach ($steps as $step => $weight) {
            if (($pick -= $weight) <= 0) {
                return $this->{$step}();
            }
        }

        throw new \LogicException('No step was chosen.');
    }

    // ---- Drafts and issuing --------------------------------------------------------------------------------

    private function write(): string
    {
        $fields = $this->anOffer();
        $key = $this->formKey();
        $draft = $this->quietly(['estimate_drafts', ...($fields['lines'] === [] ? [] : ['estimate_draft_lines']), 'activity_history'], static fn () => app(EstimateDrafts::class)->create($fields, $key), 'a new draft');
        $this->offerDrafts[$draft->id] = ['contact' => $fields['contact_id'], 'date' => $fields['estimate_date'], 'good' => $fields['good_until'], 'lines' => $fields['lines'], 'version' => 1, 'replaces' => null, 'key' => $key];
        // Whatever is typed in it by then. (Worked out first: an offer may need a new contact.)
        $other = $this->anOffer();
        $this->quietly([], fn () => $this->assertSame($draft->id, app(EstimateDrafts::class)->create($other, $key)->id), 'the same new form again');

        return 'draft written';
    }

    private function changeADraft(): string
    {
        $id = $this->oneOfThese(array_keys($this->offerDrafts));

        if ($id === null) {
            return $this->write();
        }

        $draft = $this->offerDrafts[$id];
        $fields = $this->anOffer($draft['replaces'] === null ? null : $draft['contact']);
        $this->isRefusedAndQuiet(static fn () => app(EstimateDrafts::class)->update($id, $draft['version'] + 1, $fields), Reasons::DRAFT_CHANGED_ELSEWHERE, 'a draft changed from an old page');
        $this->quietly(['estimate_drafts', ...($fields['lines'] === [] && $draft['lines'] === [] ? [] : ['estimate_draft_lines']), 'activity_history'], static fn () => app(EstimateDrafts::class)->update($id, $draft['version'], $fields), 'a changed draft');
        $this->offerDrafts[$id] = ['contact' => $fields['contact_id'], 'date' => $fields['estimate_date'], 'good' => $fields['good_until'], 'lines' => $fields['lines'], 'version' => $draft['version'] + 1] + $draft;

        return 'draft changed';
    }

    private function discardADraft(): string
    {
        $id = $this->oneOfThese(array_keys($this->offerDrafts));

        if ($id === null) {
            return $this->write();
        }

        $this->quietly(['estimate_drafts', ...($this->offerDrafts[$id]['lines'] === [] ? [] : ['estimate_draft_lines']), 'activity_history'], static fn () => app(EstimateDrafts::class)->discard($id), 'a discarded draft');
        unset($this->offerDrafts[$id]);

        return 'draft discarded';
    }

    private function issueADraft(): string
    {
        $id = $this->oneOfThese(array_keys($this->offerDrafts));

        if ($id === null) {
            return $this->write();
        }

        $draft = $this->offerDrafts[$id];
        $reasons = $this->refusalsWorkedHere($draft);

        if ($reasons !== []) {
            $this->isRefusedAndQuiet(static fn () => app(Estimates::class)->issue($id, $draft['version']), $reasons, 'issuing a draft that can\'t be');

            // Now and then it is put right at once, so that the books don't fill up with what can't be issued.
            if (in_array(Reasons::ESTIMATE_REPLACED, $reasons, true)) {
                $this->quietly(['estimate_drafts', 'estimate_draft_lines', 'activity_history'], static fn () => app(EstimateDrafts::class)->discard($id), 'a draft that came too late, discarded');
                unset($this->offerDrafts[$id]);

                return 'issue refused, replaced already';
            }

            return $reasons === [Reasons::ESTIMATE_HAS_INVOICED_LINES] ? 'issue refused, a line is invoiced' : 'issue refused';
        }

        $figures = $this->figuresWorkedHere($draft['lines'], $draft['date'], $draft['contact']);
        $renders = $this->genPdfs->renders;
        $estimate = $this->quietly(['estimate_drafts', 'estimates', 'estimate_lines', 'sequences', 'activity_history', 'files in the documents store'], static fn () => app(Estimates::class)->issue($id, $draft['version']), 'issuing an estimate', $renders + 1);
        $number = 'EST-'.str_pad((string) (count($this->offers) + 1), 4, '0', STR_PAD_LEFT);
        $this->assertSame(
            [$number, $draft['contact'], $draft['date'], $draft['good'], $draft['replaces'], $figures['subtotal'], $figures['taxable'], $figures['exempt'], $figures['tax'], $figures['total']],
            [$estimate->number, $estimate->contact_id, Dates::plain((string) $estimate->estimate_date), $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until), $estimate->replaces_estimate_id, $estimate->subtotal_minor, $estimate->taxable_minor, $estimate->exempt_minor, $estimate->tax_minor, $estimate->total_minor],
            $this->invoicingContext('the estimate has the next number and the figures worked here'),
        );
        unset($this->offerDrafts[$id]);
        $amounts = [];

        foreach ($draft['lines'] as $index => $line) {
            $amounts[$index + 1] = self::lineAmountWorkedHere((string) $line['quantity'], (int) $line['unit_price_minor']);
        }

        $this->offers[$estimate->id] = ['contact' => $draft['contact'], 'date' => $draft['date'], 'good' => $draft['good'], 'amounts' => $amounts, 'answers' => [], 'replacedBy' => null, 'row' => self::rowOf($estimate->id), 'draft' => $id];

        if ($draft['replaces'] === null) {
            return $draft['date'] <= (string) app(Lock::class)->closedThrough() ? 'issued, in a closed month' : 'issued';
        }

        $this->offers[$draft['replaces']]['replacedBy'] = $estimate->id;

        return 'issued, replacing one';
    }

    private function issueAgain(): string
    {
        $id = $this->oneOfThese(array_keys($this->offers));

        if ($id === null) {
            return $this->issueADraft();
        }

        $draft = $this->offers[$id]['draft'];
        $this->quietly([], fn () => $this->assertSame($id, app(Estimates::class)->issue($draft)->id), 'a draft issued again');
        $this->isRefusedAndQuiet(static fn () => app(EstimateDrafts::class)->discard($draft), Reasons::DRAFT_ISSUED, 'an issued draft discarded');
        $this->isRefusedAndQuiet(static fn () => app(EstimateDrafts::class)->update($draft, 2, []), Reasons::DRAFT_ISSUED, 'an issued draft changed');

        return 'issued again';
    }

    // ---- Answers and replacing -----------------------------------------------------------------------------

    private function answerOne(): string
    {
        $id = $this->anOfferThat(static fn (array $offer): bool => $offer['replacedBy'] === null);

        if ($id === null) {
            return $this->issueADraft();
        }

        $answer = $this->oneOfThese(['accepted', 'accepted', 'accepted', 'declined', 'withdrawn']);
        $fields = ['answer' => $answer, 'date' => max($this->offers[$id]['date'], Dates::addDays($this->genToday, $this->genRandom->getInt(-10, 3))), 'note' => $this->chanceOf(50) ? 'By phone' : null];
        $key = $this->nextKey();
        $row = $this->quietly(['estimate_answers', 'activity_history'], static fn () => app(EstimateAnswers::class)->record($id, $fields, $key), 'an answer');
        $this->offers[$id]['answers'][] = $answer;
        $this->quietly([], fn () => $this->assertSame($row->id, app(EstimateAnswers::class)->record($id, ['answer' => 'declined'] + $fields, $key)->id), 'the same answer\'s form again');

        return count($this->offers[$id]['answers']) > 1 ? 'answered again' : $answer;
    }

    private function answerRefused(): string
    {
        $id = $this->anOfferThat(static fn (array $offer): bool => $offer['replacedBy'] !== null) ?? $this->oneOfThese(array_keys($this->offers));

        if ($id === null) {
            return $this->issueADraft();
        }

        $offer = $this->offers[$id];
        $late = $offer['replacedBy'] !== null;
        $date = $late ? $offer['date'] : Dates::addDays($offer['date'], -1);
        $key = $this->nextKey();
        $this->isRefusedAndQuiet(static fn () => app(EstimateAnswers::class)->record($id, ['answer' => 'accepted', 'date' => $date], $key), $late ? Reasons::ESTIMATE_REPLACED : Reasons::ANSWER_BEFORE_ESTIMATE, 'an answer that can\'t be');

        return $late ? 'answer refused, replaced' : 'answer refused, too early';
    }

    private function replaceOne(): string
    {
        $id = $this->oneOfThese(array_keys($this->offers));

        if ($id === null) {
            return $this->issueADraft();
        }

        $reasons = [...($this->offers[$id]['replacedBy'] === null ? [] : [Reasons::ESTIMATE_REPLACED]), ...($this->countedLines($id) === [] ? [] : [Reasons::ESTIMATE_HAS_INVOICED_LINES])];
        $key = $this->formKey();

        if ($reasons !== []) {
            $this->isRefusedAndQuiet(static fn () => app(EstimateDrafts::class)->replacing($id, $key), $reasons, 'an estimate that can\'t be replaced');

            return 'replace refused';
        }

        $draft = $this->quietly(['estimate_drafts', 'estimate_draft_lines', 'activity_history'], static fn () => app(EstimateDrafts::class)->replacing($id, $key), 'a draft to replace one');
        $lines = DB::table('estimate_lines')->where('estimate_id', $id)->orderBy('line_no')->get()->map(self::asLine(...))->all();
        $this->offerDrafts[$draft->id] = ['contact' => $this->offers[$id]['contact'], 'date' => $this->genToday, 'good' => null, 'lines' => $lines, 'version' => 1, 'replaces' => $id, 'key' => $key];

        return 'replacing draft';
    }

    // ---- To an invoice ---------------------------------------------------------------------------------------

    private function copyLines(): string
    {
        $id = $this->anOfferThat(fn (array $offer, int $id): bool => $this->mayBeInvoicedHere($id) && ($this->chanceOf(30) || count($this->countedLines($id)) < count($offer['amounts'])));

        if ($id === null) {
            return $this->issueADraft();
        }

        $all = array_keys($this->offers[$id]['amounts']);
        $counted = $this->countedLines($id);
        $left = array_values(array_diff($all, $counted));
        $again = $left === [] || ($counted !== [] && $this->chanceOf(30));
        $from = $again ? $all : $left;
        $lines = $this->chanceOf(45) ? $from : array_values(array_filter($from, fn (): bool => $this->chanceOf(50)));
        $lines = $lines === [] ? [$this->oneOfThese($from)] : $lines;
        $taken = array_values(array_intersect($lines, $counted));

        if ($taken !== []) {
            $key = $this->nextKey();
            $this->isRefusedAndQuiet(static fn () => app(EstimateCopies::class)->toInvoiceDraft($id, $lines, false, $key), Reasons::LINE_TAKEN, 'a line taken already, without the tick');
        }

        $key = $this->nextKey();
        // In any order and each twice: a line is copied once, in the estimate's order.
        $draft = $this->quietly(['invoice_drafts', 'invoice_draft_lines', 'estimate_invoicings', 'activity_history'], fn () => app(EstimateCopies::class)->toInvoiceDraft($id, $this->chanceOf(20) ? [...array_reverse($lines), ...$lines] : $lines, $taken !== [], $key), 'lines copied');
        $this->copies[] = ['offer' => $id, 'lines' => $lines, 'again' => $taken !== [], 'key' => $key, 'first' => $draft->id, 'draft' => $draft->id, 'invoice' => null, 'stands' => true, 'gone' => false, 'unseen' => false];
        $kept = DB::table('estimate_lines')->where('estimate_id', $id)->whereIn('line_no', $lines)->orderBy('line_no')->get()->map(self::asLine(...))->all();
        $this->assertSame([$this->offers[$id]['contact'], $this->genToday, $kept], [$draft->contact_id, Dates::plain((string) $draft->issue_date), $this->linesOfDraft($draft->id)], $this->invoicingContext('the draft has the lines chosen, for the contact, today'));

        return match (true) {
            $taken !== [] => 'copied with the tick',
            count($lines) === count($all) => 'copied whole',
            default => 'copied in part',
        };
    }

    private function copyRefused(): string
    {
        $id = $this->anOfferThat(fn (array $offer, int $id): bool => ! $this->mayBeInvoicedHere($id)) ?? $this->oneOfThese(array_keys($this->offers));

        if ($id === null) {
            return $this->issueADraft();
        }

        $all = array_keys($this->offers[$id]['amounts']);
        [$lines, $reason, $did] = match (true) {
            $this->offers[$id]['replacedBy'] !== null => [$all, Reasons::ESTIMATE_REPLACED, 'replaced'],
            ! $this->mayBeInvoicedHere($id) => [$all, Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN, 'declined or withdrawn'],
            $this->chanceOf(50) => [[], Reasons::NO_LINES_CHOSEN, 'no line'],
            default => [[$all[0], count($all) + 1], Reasons::UNKNOWN_ESTIMATE_LINE, 'no line of it'],
        };
        $key = $this->nextKey();
        $this->isRefusedAndQuiet(static fn () => app(EstimateCopies::class)->toInvoiceDraft($id, $lines, true, $key), $reason, "a copy, {$did}");

        return "copy refused, {$did}";
    }

    private function copyAgain(): string
    {
        $copy = $this->oneOfThese($this->copies);

        if ($copy === null) {
            return $this->copyLines();
        }

        $send = static fn () => app(EstimateCopies::class)->toInvoiceDraft($copy['offer'], $copy['lines'], false, $copy['key']);

        if ($copy['gone']) {
            $this->isRefusedAndQuiet($send, Reasons::COPIED_DRAFT_DISCARDED, 'the form of a discarded draft');

            return 'old form refused';
        }

        $this->quietly([], fn () => $this->assertSame($copy['first'], $send()->id), 'the same copy form again');

        return 'copy form again';
    }

    private function changeACopy(): string
    {
        $at = $this->aCopyOnADraft();

        if ($at === null) {
            return $this->copyLines();
        }

        $draft = InvoiceDraft::query()->findOrFail($this->copies[$at]['draft']);
        $lines = $this->linesOfDraft($draft->id);
        $lines = match ($this->genRandom->getInt(1, 4)) {
            1 => array_reverse($lines),
            2 => array_slice($lines, 1),
            3 => $this->randomInvoiceLines(),
            default => array_map(fn (array $line): array => ['quantity' => '1.5', 'unit_price_minor' => $this->genRandom->getInt(100, 9000)] + $line, $lines),
        };
        $fields = ['contact_id' => $draft->contact_id, 'issue_date' => $this->documentDate(), 'note' => $draft->note, 'memo' => $draft->memo, 'lines' => $lines];
        $this->quietly(['invoice_drafts', ...($lines === [] && ! DB::table('invoice_draft_lines')->where('draft_id', $draft->id)->exists() ? [] : ['invoice_draft_lines']), 'activity_history'], static fn () => app(InvoiceDrafts::class)->update($draft, $draft->version, $fields), 'a copied draft changed');

        return 'copied draft changed';
    }

    private function discardACopy(): string
    {
        $at = $this->aCopyOnADraft();

        if ($at === null) {
            return $this->copyLines();
        }

        $draft = $this->copies[$at]['draft'];
        $lines = DB::table('invoice_draft_lines')->where('draft_id', $draft)->exists();
        $this->quietly(['invoice_drafts', ...($lines ? ['invoice_draft_lines'] : []), 'activity_history'], static fn () => app(InvoiceDrafts::class)->discard($draft), 'a copied draft discarded');
        $this->fellFrom($at);

        return 'copied draft discarded';
    }

    /** The one step that changes a report, and by exactly what an invoice typed by hand with the same lines does. */
    private function issueACopy(): string
    {
        $at = $this->aCopyOnADraft();

        if ($at === null) {
            return $this->copyLines();
        }

        $id = $this->copies[$at]['draft'];
        $draft = InvoiceDraft::query()->findOrFail($id);
        $contact = $draft->contact_id;
        $new = in_array($contact, $this->notCustomers, true);

        if (! app(InvoiceDrafts::class)->view($draft)->canIssue()) {
            $this->isRefusedAndQuiet(static fn () => app(Invoices::class)->issue($id), [], 'issuing a copied draft that can\'t be');

            return $this->discardACopy() === 'copied draft discarded' ? 'copied draft refused' : 'copied';
        }

        $alsoVoid = $this->chanceOf(30) ? $this->nextKey() : null;
        $lines = $this->linesOfDraft($id);
        $typed = $this->takenBack(function () use ($draft, $contact, $lines, $new, $alsoVoid): array {
            ! $new ?: DB::table('contacts')->where('id', $contact)->update(['is_customer' => true]);
            $byHand = app(InvoiceDrafts::class)->create(['contact_id' => $contact, 'issue_date' => Dates::plain((string) $draft->issue_date), 'due_date' => $draft->due_date === null ? null : Dates::plain((string) $draft->due_date), 'terms_days' => $draft->terms_days, 'note' => $draft->note, 'memo' => $draft->memo, 'lines' => $lines]);

            return $this->issuedAndVoided($byHand->id, $alsoVoid);
        });
        $this->assertSame($typed, $this->takenBack(fn (): array => $this->issuedAndVoided($id, $alsoVoid)), $this->invoicingContext('a copied draft, issued (and voided), and the same typed by hand'));

        $renders = $this->genPdfs->renders;
        $before = $this->invoicingSnapshot();
        $invoice = app(Invoices::class)->issue($id);
        $changed = $this->changedSince($before);
        $this->assertSame($renders + 1, $this->genPdfs->renders);
        $this->assertSame([], array_values(array_filter($changed, static fn (string $table): bool => str_starts_with($table, 'estimate'))), $this->invoicingContext('issuing writes nothing of an estimate'));
        $this->assertSame($new, in_array('contacts', $changed, true), $this->invoicingContext('only a contact who is no customer yet is changed'));
        $this->reportsNow = null;
        $this->assertSame($typed['issued'], self::withoutTheEntry($this->reports(), $invoice), $this->invoicingContext('the reports after it are those of the invoice typed by hand'));
        $this->copies[$at]['invoice'] = $invoice->id;

        if ($new) {
            $this->notCustomers = array_values(array_diff($this->notCustomers, [$contact]));
            $this->genCustomers[] = $contact;

            return 'copied draft issued, a new customer';
        }

        return 'copied draft issued';
    }

    private function voidAnInvoice(): string
    {
        $books = $this->invoicingBooks();
        $date = $this->documentDate();
        $at = $this->oneOfThese(array_keys(array_filter($this->copies, fn (array $copy): bool => $copy['stands'] && $copy['invoice'] !== null && $this->voidRefusalsWorkedHere($books, 'invoice', $copy['invoice'], $date, 'Wrong lines') === [])));

        if ($at === null) {
            return $this->issueACopy();
        }

        $id = $this->copies[$at]['invoice'];
        $key = $this->nextKey();
        $copy = $this->chanceOf(40);
        $void = static fn () => $copy ? app(DocumentVoids::class)->voidAndCopy($id, $date, 'Wrong lines', $key) : app(DocumentVoids::class)->voidInvoice($id, $date, 'Wrong lines', $key);
        $without = $this->takenBack(function () use ($void): array {
            $this->takeEveryEstimateOut();
            $void();
            $this->reportsNow = null;

            return $this->reports();
        });
        $before = $this->invoicingSnapshot();
        $done = $void();
        $this->genVoidForms[] = ['invoice', $id, $date, 'Wrong lines', $key];
        $this->assertSame([], array_values(array_filter($this->changedSince($before), static fn (string $table): bool => str_starts_with($table, 'estimate'))), $this->invoicingContext('a void writes nothing of an estimate'));
        $this->reportsNow = null;
        $this->assertSame(self::unnumbered($without), self::unnumbered($this->reports()), $this->invoicingContext('the void changes every report as it does in books with no estimate'));

        if (! $copy) {
            $this->fellFrom($at);

            return 'copied invoice void';
        }

        [$this->copies[$at]['draft'], $this->copies[$at]['invoice']] = [$done->draft->id, null];

        return 'copied invoice void and copied';
    }

    /**
     * "Void and copy" sent for an invoice that is void already, as the form sent again or as a window opened before the
     * void and sent after it. The draft that void made is given again while it is there, issued or not; without one it is
     * refused (R284), so no line of an estimate comes onto a second draft by it.
     */
    private function voidAndCopyLate(): string
    {
        $forms = array_values(array_filter($this->genVoidForms, static fn (array $form): bool => $form[0] === 'invoice'));
        $billed = array_values(array_filter($forms, fn (array $form): bool => $this->copyBehind($form[1]) !== null));
        $form = $this->oneOfThese($billed !== [] && $this->chanceOf(85) ? $billed : $forms);

        if ($form === null) {
            return $this->voidAnInvoice();
        }

        [, $id, $date, $reason, $key] = $form;
        $key = $this->chanceOf(50) ? $key : $this->nextKey();
        $send = static fn () => app(DocumentVoids::class)->voidAndCopy($id, $date, $reason, $key);
        $draft = DB::table('invoice_drafts')->where('copied_from_invoice_id', $id)->value('id');

        if ($draft !== null) {
            $this->quietly([], fn () => $this->assertSame((int) $draft, $send()->draft->id), 'the same "Void and copy" again');

            return 'void and copy again';
        }

        $this->isRefusedAndQuiet($send, Reasons::ALREADY_VOID, 'a "Void and copy" of an invoice that is void, with no draft of that void');
        $behind = $this->copyBehind($id);

        return match (true) {
            $behind === null => 'late void and copy refused',
            $this->offers[$behind['offer']]['replacedBy'] !== null => 'late void and copy refused, replaced since',
            array_intersect($behind['lines'], $this->countedLines($behind['offer'])) !== [] => 'late void and copy refused, a line taken since',
            default => 'late void and copy refused, its lines left',
        };
    }

    /** @return array<string, mixed>|null the copy of an estimate's lines that an invoice came from, through any corrections of it */
    private function copyBehind(int $invoice): ?array
    {
        while (true) {
            $draft = DB::table('invoice_drafts')->where('issued_invoice_id', $invoice)->first(['id', 'copied_from_invoice_id']);

            if ($draft === null || $draft->copied_from_invoice_id === null) {
                break;
            }

            $invoice = (int) $draft->copied_from_invoice_id;
        }

        return $draft === null ? null : (array_values(array_filter($this->copies, static fn (array $copy): bool => $copy['first'] === (int) $draft->id))[0] ?? null);
    }

    /** A year's close asks that no draft is dated in it, so the copied ones are dated today first, as an owner would. */
    private function genClose(): string
    {
        $last = Dates::monthEnd(Dates::addDays(substr($this->genToday, 0, 8).'01', -1));
        $open = app(Lock::class)->openYear(app(Lock::class)->closedThrough());

        if ($open !== null && $last >= app(FiscalYear::class)->end($open)) {
            foreach ($this->copies as $copy) {
                $draft = $copy['stands'] && $copy['invoice'] === null ? InvoiceDraft::query()->findOrFail($copy['draft']) : null;

                if ($draft !== null && Dates::plain((string) $draft->issue_date) <= $last) {
                    app(InvoiceDrafts::class)->update($draft, $draft->version, ['contact_id' => $draft->contact_id, 'issue_date' => $this->genToday, 'note' => $draft->note, 'memo' => $draft->memo, 'lines' => $this->linesOfDraft($draft->id)]);
                }
            }
        }

        return $this->closeOfTheInvoicing();
    }

    // ---- What must hold ----------------------------------------------------------------------------------------

    /** Every estimate against the generator's own account, and the rules that hold for each. */
    protected function assertTheEstimatesHold(string $when): void
    {
        $context = $this->invoicingContext($when);
        $rows = Estimate::query()->orderBy('id')->get();
        $this->assertSame(array_keys($this->offers), $rows->pluck('id')->all(), "every estimate is one a step issued {$context}");
        $this->assertSame(array_map(static fn (int $n): string => 'EST-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), $rows->isEmpty() ? [] : range(1, $rows->count())), $rows->pluck('number')->all(), "their numbers have no gap {$context}");
        $this->assertSame(array_keys($this->offerDrafts), DB::table('estimate_drafts')->whereNull('issued_estimate_id')->orderBy('id')->pluck('id')->all(), "every draft {$context}");
        $readings = app(EstimateReader::class)->now($rows);
        $this->assertSame($this->readingsWorkedHere(), array_map(self::reads(...), $readings), "what each reads, what is invoiced, on drafts and left, and its lines {$context}");

        foreach ($readings as $id => $reading) {
            $offer = $this->offers[$id];
            $name = "{$reading->estimate->number} {$context}";
            $this->assertSame($offer['row'], self::rowOf($id), "an issued estimate never changes: {$name}");
            $this->assertSame($offer['answers'], DB::table('estimate_answers')->where('estimate_id', $id)->orderBy('id')->pluck('answer')->all(), "the answers recorded, and none after it was replaced: {$name}");
            $this->assertSame($reading->beforeTax(), $reading->invoicedSoFar() + $reading->rest(), "invoiced and left are the whole: {$name}");
            $this->assertSame(array_sum($offer['amounts']), $reading->beforeTax(), $name);
            $on = array_filter($reading->lines, static fn (EstimateLineReading $line): bool => $line->isOnlyOnADraft());
            $this->assertSame([], array_diff(array_keys($on), array_keys(array_filter($reading->lines, static fn (EstimateLineReading $line): bool => $line->isInvoiced()))), "a line on a draft is a line invoiced: {$name}");

            // In money that is "no more than", unless a discount, which is less than nothing, is on an invoice by itself.
            if (array_filter($reading->invoicedLines(), static fn (EstimateLineReading $line): bool => $line->line->amount_minor < 0) === []) {
                $this->assertLessThanOrEqual($reading->invoicedSoFar(), $reading->ofItOnDrafts(), "of it on drafts: {$name}");
            }

            foreach ($reading->lines as $line) {
                $unticked = array_filter($line->on, fn (LinePlace $place): bool => ! array_column($this->copies, 'again', 'key')[$place->copied->request_key]);
                $this->assertLessThanOrEqual(1, count($unticked), "a line is on one draft or invoice, and on another only by the tick: {$name}, line {$line->line->line_no}");
            }

            if ($offer['replacedBy'] !== null) {
                $this->assertSame([], $reading->invoicedLines(), "no line of a replaced estimate stands on an invoice: {$name}");
            }
        }
    }

    /** What each day read at its end, asked for now. A copy made by "Void and copy" and discarded since is not shown on an earlier day (LinePlaces says so), so those estimates are left out. */
    protected function assertThePastDaysRead(): int
    {
        $rows = Estimate::query()->orderBy('id')->get();
        $unseen = array_flip(array_column(array_filter($this->copies, static fn (array $copy): bool => $copy['unseen']), 'offer'));
        $asked = 0;

        foreach ($this->readAt as $day => $were) {
            $are = array_map(self::reads(...), app(EstimateReader::class)->on($day, $rows));
            $this->assertSame(array_diff_key($were, $unseen), array_diff_key($are, $unseen), $this->invoicingContext("what each estimate read at the end of {$day}"));
            $asked += count($were);
        }

        return $asked;
    }

    /** Every estimate, draft, answer and copy taken out of the books, and every report as it was: an estimate is in none. */
    protected function assertTheBooksAreTheSameWithoutThem(): void
    {
        $with = $this->reports();
        $this->assertSame($with, $this->takenBack(function (): array {
            $this->takeEveryEstimateOut();
            $this->reportsNow = null;

            return $this->reports();
        }), $this->invoicingContext('the reports of the same books with no estimate in them'));
    }

    // ---- The generator's own account --------------------------------------------------------------------------

    /** @return array<int, list<mixed>> each estimate's word, what is invoiced, of it on drafts, the rest, and how many places each line is on */
    private function readingsWorkedHere(): array
    {
        $readings = [];

        foreach ($this->offers as $id => $offer) {
            [$places, $issued] = [array_fill_keys(array_keys($offer['amounts']), 0), []];

            foreach ($this->copies as $copy) {
                foreach ($copy['offer'] === $id && $copy['stands'] ? $copy['lines'] : [] as $line) {
                    $places[$line]++;
                    $copy['invoice'] === null ?: $issued[$line] = true;
                }
            }

            $counted = array_intersect_key($offer['amounts'], array_filter($places));
            $readings[$id] = [$this->wordWorkedHere($offer), array_sum($counted), array_sum(array_diff_key($counted, $issued)), array_sum($offer['amounts']) - array_sum($counted), array_values($places)];
        }

        return $readings;
    }

    /** @param array<string, mixed> $offer the first of the four that applies */
    private function wordWorkedHere(array $offer): string
    {
        if ($offer['replacedBy'] !== null) {
            return 'replaced';
        }

        if ($offer['answers'] !== []) {
            return $offer['answers'][count($offer['answers']) - 1];
        }

        return $offer['good'] !== null && $this->genToday > $offer['good'] ? 'out of date' : 'open';
    }

    /** @return list<mixed> a reading as readingsWorkedHere() has it */
    private static function reads(EstimateReading $reading): array
    {
        return [$reading->state->value, $reading->invoicedSoFar(), $reading->ofItOnDrafts(), $reading->rest(), array_map(static fn (EstimateLineReading $line): int => count($line->on), $reading->lines)];
    }

    /** @return list<int> the lines that count as invoiced */
    private function countedLines(int $offer): array
    {
        $lines = [];

        foreach ($this->copies as $copy) {
            $lines = $copy['offer'] === $offer && $copy['stands'] ? [...$lines, ...$copy['lines']] : $lines;
        }

        sort($lines);

        return array_values(array_unique($lines));
    }

    private function mayBeInvoicedHere(int $offer): bool
    {
        return in_array($this->wordWorkedHere($this->offers[$offer]), ['open', 'accepted', 'out of date'], true);
    }

    /** What the ordinary steps voided of the invoices that came of a copy, and what "Void and copy" made of them. */
    private function followTheVoids(): void
    {
        foreach ($this->copies as $at => $copy) {
            while ($this->copies[$at]['stands'] && ($invoice = $this->copies[$at]['invoice']) !== null && DB::table('voids')->where('document_type', 'invoice')->where('document_id', $invoice)->exists()) {
                $draft = DB::table('invoice_drafts')->where('copied_from_invoice_id', $invoice)->first(['id', 'issued_invoice_id']);

                if ($draft === null) {
                    // Void, or void and copied to a draft that was discarded in the same step: on this day it is the same.
                    $this->copies[$at]['stands'] = false;
                } else {
                    [$this->copies[$at]['draft'], $this->copies[$at]['invoice']] = [(int) $draft->id, $draft->issued_invoice_id === null ? null : (int) $draft->issued_invoice_id];
                }
            }
        }
    }

    private function fellFrom(int $at): void
    {
        $copy = $this->copies[$at];
        $this->copies[$at]['stands'] = false;

        if ($copy['invoice'] === null) {
            $this->copies[$at]['gone'] = $copy['draft'] === $copy['first'];
            $this->copies[$at]['unseen'] = $copy['draft'] !== $copy['first'];
        }
    }

    /** @param array<string, mixed> $draft @return list<string> why it can't be issued, worked here */
    private function refusalsWorkedHere(array $draft): array
    {
        $reasons = [];
        $old = $draft['replaces'];
        $old === null || $this->offers[$old]['replacedBy'] === null ?: $reasons[] = Reasons::ESTIMATE_REPLACED;
        $old === null || $this->countedLines($old) === [] ?: $reasons[] = Reasons::ESTIMATE_HAS_INVOICED_LINES;

        if ($draft['contact'] === null) {
            $reasons[] = Reasons::CUSTOMER_REQUIRED;
        } elseif (DB::table('contacts')->where('id', $draft['contact'])->value('retired_at') !== null) {
            $reasons[] = Reasons::CUSTOMER_RETIRED;
        }

        if ($draft['date'] === null) {
            $reasons[] = Reasons::DATE_REQUIRED;
        } elseif ($draft['good'] !== null && $draft['good'] < $draft['date']) {
            $reasons[] = Reasons::GOOD_UNTIL_BEFORE_DATE;
        }

        if ($draft['lines'] === []) {
            return [...$reasons, Reasons::NO_LINES];
        }

        $amounts = array_map(static fn (array $line): int => self::lineAmountWorkedHere((string) $line['quantity'], (int) $line['unit_price_minor']), $draft['lines']);
        $taxable = array_sum(array_intersect_key($amounts, array_filter(array_column($draft['lines'], 'taxable'))));

        if ($taxable < 0) {
            $reasons[] = Reasons::TAXABLE_BELOW_ZERO;
        }

        // A sales tax rate is in force on every date these estimates have.
        if ($draft['date'] === null || $draft['contact'] === null ? array_sum($amounts) <= 0 && $taxable <= 0 : $this->figuresWorkedHere($draft['lines'], $draft['date'], $draft['contact'])['total'] <= 0) {
            $reasons[] = Reasons::TOTAL_NOT_ABOVE_ZERO;
        }

        return $reasons;
    }

    protected function invoicingContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_ESTIMATES_SEEDS=%d; the last steps:\n  %s)", $what, $this->genSeed, $this->genSeed, implode("\n  ", $this->genLog));
    }

    // ---- Helpers ----------------------------------------------------------------------------------------------

    /** @return array<string, mixed> an estimate draft's fields: mostly one that can be issued, for $contact if one is given */
    private function anOffer(?int $contact = null): array
    {
        $contact ??= $this->oneOfThese($this->chanceOf(55) ? $this->genCustomers : ($this->notCustomers === [] ? [$this->newContactNoCustomer()] : $this->notCustomers));
        $date = Dates::addDays($this->genToday, match ($this->genRandom->getInt(1, 5)) {
            1 => -$this->genRandom->getInt(20, 200),
            2 => $this->genRandom->getInt(1, 20),
            default => 0,
        });
        $fields = [
            'contact_id' => $contact, 'estimate_date' => $date, 'good_until' => $this->chanceOf(25) ? null : Dates::addDays($date, $this->genRandom->getInt(0, 40)),
            'introduction' => $this->chanceOf(50) ? 'What the work would cost.' : null, 'notes' => null, 'terms' => null, 'lines' => $this->randomInvoiceLines(),
        ];

        if (! $this->chanceOf(12)) {
            return $fields;
        }

        $line = ['item_id' => null, 'description' => 'Less', 'quantity' => '1', 'unit_price_minor' => -99999999, 'account_id' => $this->genIncome[0], 'taxable' => $this->chanceOf(50)];

        return match ($this->genRandom->getInt(1, 5)) {
            1 => ['lines' => []],
            2 => ['good_until' => Dates::addDays($date, -1)],
            3 => ['estimate_date' => null, 'good_until' => null],
            4 => ['lines' => [...$fields['lines'], $line]],
            default => ['introduction' => str_repeat('a', EstimateDrafts::TEXT_LIMIT)],
        } + $fields;
    }

    private function newContactNoCustomer(): int
    {
        $n = (int) DB::table('contacts')->count() + 1;

        foreach (['Vendor' => true, 'Someone' => false] as $name => $vendor) {
            $this->notCustomers[] = app(Contacts::class)->create(['name' => "{$name} {$n}", 'is_customer' => false, 'is_vendor' => $vendor, 'address' => "{$n} Side Street"])->id;
        }

        $this->reportsNow = null;

        return $this->notCustomers[count($this->notCustomers) - 1];
    }

    /** @param Closure(array<string, mixed>, int): bool $that */
    private function anOfferThat(Closure $that): ?int
    {
        return $this->oneOfThese(array_keys(array_filter($this->offers, $that, ARRAY_FILTER_USE_BOTH)));
    }

    private function aCopyOnADraft(): ?int
    {
        return $this->oneOfThese(array_keys(array_filter($this->copies, static fn (array $copy): bool => $copy['stands'] && $copy['invoice'] === null)));
    }

    /** @return list<array<string, mixed>> */
    private function linesOfDraft(int $draft): array
    {
        return DB::table('invoice_draft_lines')->where('draft_id', $draft)->orderBy('line_no')->get()->map(self::asLine(...))->all();
    }

    /** @return array<string, mixed> a stored line as the services take one */
    private static function asLine(object $line): array
    {
        return ['item_id' => $line->item_id, 'description' => $line->description, 'quantity' => (string) $line->quantity, 'unit_price_minor' => $line->unit_price_minor, 'account_id' => $line->account_id, 'taxable' => (bool) $line->taxable];
    }

    /** An estimate and its lines as they are stored, in one text. */
    private static function rowOf(int $id): string
    {
        return json_encode([DB::table('estimates')->find($id), DB::table('estimate_lines')->where('estimate_id', $id)->orderBy('line_no')->get()], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> every report, from before the books' first estimate to past the last day any document is dated */
    private function reports(): array
    {
        if ($this->reportsNow === null || $this->reportsFor !== $this->genToday) {
            [$this->reportsNow, $this->reportsFor] = [$this->everyReport($this->firstDay, Dates::addDays($this->genToday, 60), $this->genToday), $this->genToday];
        }

        return $this->reportsNow;
    }

    /** @param array<string, mixed> $before as invoicingSnapshot() gave it @return list<string> the tables changed since, and the documents store if it was */
    private function changedSince(array $before): array
    {
        $after = $this->invoicingSnapshot();

        return array_values(array_filter(array_keys($before), static fn (string $table): bool => $before[$table] !== $after[$table]));
    }

    /**
     * Do something that changes these tables and no other, makes this many
     * PDFs, and leaves every report as it was.
     *
     * @param  list<string>  $tables
     */
    private function quietly(array $tables, Closure $do, string $what, ?int $renders = null): mixed
    {
        $renders ??= $this->genPdfs->renders;
        $reports = $this->reports();
        $before = $this->invoicingSnapshot();
        $done = $this->expectWritten($do, $what);
        sort($tables);
        $changed = $this->changedSince($before);
        sort($changed);
        $this->assertSame($tables, $changed, $this->invoicingContext("{$what} changes these tables and no other"));
        $this->assertSame($renders, $this->genPdfs->renders, $this->invoicingContext("{$what}: the PDFs made"));

        if ($tables !== []) {
            $this->reportsNow = null;
            $this->assertSame($reports, $this->reports(), $this->invoicingContext("{$what} changes no report"));
        }

        return $done;
    }

    /** @param string|list<string> $reasons */
    private function isRefusedAndQuiet(Closure $do, string|array $reasons, string $what): void
    {
        $renders = $this->genPdfs->renders;
        $this->expectRefusedWithNothingWritten($do, $reasons, $what, $this->invoicingSnapshot());
        $this->assertSame($renders, $this->genPdfs->renders, $this->invoicingContext("{$what}: no PDF is made"));
    }

    /** What $do gives, in books that are then as they were, their stored files too. */
    private function takenBack(Closure $do): mixed
    {
        $before = $this->invoicingSnapshot();
        [$renders, $now] = [$this->genPdfs->renders, $this->reportsNow];
        DB::beginTransaction();

        try {
            return $do();
        } finally {
            DB::rollBack();

            foreach (array_diff(DocumentStore::store()->hashes(), $before['files in the documents store']) as $file) {
                DocumentStore::store()->delete($file);
            }

            [$this->genPdfs->renders, $this->reportsNow] = [$renders, $now];
            $this->assertNothingAtAllWritten($before, $this->invoicingContext('taken back'));
        }
    }

    /** @return array<string, mixed> the reports once a draft is issued, and once its invoice is void, with what the invoice says */
    private function issuedAndVoided(int $draft, ?string $void): array
    {
        $invoice = app(Invoices::class)->issue($draft);
        $this->reportsNow = null;
        $said = ['invoice' => $invoice->only(['number', 'contact_id', 'issue_date', 'due_date', 'terms_days', 'subtotal_minor', 'taxable_minor', 'exempt_minor', 'tax_minor', 'total_minor', 'pdf_sha256']), 'issued' => self::withoutTheEntry($this->reports(), $invoice)];

        if ($void === null) {
            return $said;
        }

        app(DocumentVoids::class)->voidInvoice($invoice, max($this->genToday, Dates::plain((string) $invoice->issue_date)), 'Wrong lines', $void);
        $this->reportsNow = null;

        return $said + ['void' => self::unnumbered($this->reports())];
    }

    /** Everything of estimates taken out of the tables, as no page or service does. */
    private function takeEveryEstimateOut(): void
    {
        foreach (['estimate_invoicings', 'estimate_answers', 'estimate_lines', 'estimate_draft_lines'] as $table) {
            DB::table($table)->delete();
        }

        // One may name another: the last goes first.
        foreach (['estimate_drafts', 'estimates'] as $table) {
            foreach (DB::table($table)->orderByDesc('id')->pluck('id') as $id) {
                DB::table($table)->where('id', $id)->delete();
            }
        }
    }

    /** The reports with the invoice's entry named, not numbered: on a server two rows written one after the other have two ids. */
    private static function withoutTheEntry(mixed $reads, Invoice $invoice): mixed
    {
        return self::unnumbered($reads, $invoice->entry_id);
    }

    /** The reports without the ids of their entries, or of the one entry given. */
    private static function unnumbered(mixed $reads, ?int $entry = null): mixed
    {
        if (! is_array($reads)) {
            return $reads;
        }

        foreach ($reads as $key => $value) {
            $reads[$key] = in_array($key, ['entry_id', 'entryId'], true) && ($entry === null || $value === $entry) ? 'its entry' : self::unnumbered($value, $entry);
        }

        return $reads;
    }
}
