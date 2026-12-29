<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\Branding;
use Anvil\Platform\Pdf\PdfException;
use Anvil\Platform\SettingsStore;
use App\Contacts\Contacts;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Estimates\EstimatesCheck;
use App\History\Action;
use App\Invoicing\Customers;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentStore;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\LedgerFault;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\HistoryEntry;
use App\Models\Item;
use App\Models\SalesTaxRate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * Estimate drafts and issuing (the plan for 0.13, order step 3; no pages yet):
 * a draft may be unfinished, has a version and a form key, and may be
 * discarded; every refusal of issue is named, writes nothing and uses no
 * number; an estimate keeps its own copy of everything and its PDF, made once;
 * it posts nothing and the lock date does not stop it; and what
 * anvil:documents:check says of estimates.
 *
 * On top of the ledger fixture and the invoicing fixture's setup (February 1,
 * 2027). The estimates fixture is LarkspurEstimatesReplayTest's.
 */
class EstimateIssuingTest extends TestCase
{
    use ReadsPdfText;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use ShowsLocksInQueries;
    use SnapshotsBooks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');
    }

    private function drafts(): EstimateDrafts
    {
        return app(EstimateDrafts::class);
    }

    private function estimates(): Estimates
    {
        return app(Estimates::class);
    }

    /** Labor of $340.00 and parts of $20.00, taxable, for the choir. @param array<string, mixed> $fields */
    private function draft(array $fields = [], ?string $formKey = null): EstimateDraft
    {
        return $this->drafts()->create($fields + ['contact_id' => $this->customerIds['westbrook'], 'lines' => $this->lines()], $formKey);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        return [
            ['description' => 'Action regulation', 'quantity' => '1', 'unit_price_minor' => 34000, 'account_id' => $this->accountId('4020'), 'taxable' => false],
            ['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '2', 'unit_price_minor' => 1000],
        ];
    }

    private function noRate(): void
    {
        foreach (SalesTaxRate::query()->get() as $rate) {
            app(SalesTaxRates::class)->remove($rate);
        }
    }

    /** @return list<string> the reasons, after checking the refusal wrote nothing and left no file */
    private function refusedBy(Closure $attempt): array
    {
        $before = [$this->everyRow(), $this->filesKept()];

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, [$this->everyRow(), $this->filesKept()], 'a refusal writes nothing and uses no number');

            return $refused->reasons();
        }

        $this->fail('It was not refused.');
    }

    // Drafts ----------------------------------------------------------------------------------------------

    public function test_a_draft_may_be_unfinished_and_nothing_is_filled_in_but_its_date(): void
    {
        app(InvoicingSettings::class)->change(['note' => 'Thank you for your business.']);
        $empty = $this->drafts()->create();
        $this->assertSame(['2027-02-03', null, null, null, null, null, 1], [$empty->fresh()->estimate_date, $empty->good_until, $empty->introduction, $empty->notes, $empty->terms, $empty->contact_id, $empty->version]);
        $this->assertSame([], $this->drafts()->view($empty)->lines);
        $this->assertNull($this->drafts()->create(['estimate_date' => null])->fresh()->estimate_date);

        $unpriced = $this->draft(['lines' => [['description' => 'Hammers', 'quantity' => '2', 'unit_price_minor' => null, 'account_id' => $this->accountId('4030'), 'taxable' => true]], 'notes' => '  ', 'terms' => ' Half now. ']);
        $view = $this->drafts()->view($unpriced);
        $this->assertSame([null, null, 'Half now.', false], [$view->lines[0]['amount_minor'], $unpriced->notes, $unpriced->terms, $view->canIssue()]);

        // A line takes from its item what it leaves out, and keeps its own copy.
        $line = $this->draft(['lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]])->lines->sole();
        $item = Item::query()->findOrFail($this->itemIds['tuning']);
        $this->assertSame([$item->unit_price_minor, $item->account_id], [$line->unit_price_minor, $line->account_id]);
    }

    public function test_a_form_sent_twice_makes_one_draft_and_a_page_opened_before_a_change_is_refused(): void
    {
        $key = '0f0e0d0c-0b0a-4908-8706-050403020100';
        $draft = $this->draft([], $key);
        $rows = $this->everyRow();
        $this->assertSame($draft->id, $this->draft(['notes' => 'Another'], $key)->id);
        $this->assertSame($rows, $this->everyRow(), 'the form sent again writes nothing');

        $changed = $this->drafts()->update($draft, 1, ['contact_id' => $draft->contact_id, 'estimate_date' => '2027-02-02', 'notes' => 'Second look', 'lines' => array_slice($this->lines(), 0, 1)]);
        $this->assertSame([2, '2027-02-02', 'Second look', 1], [$changed->version, $changed->fresh()->estimate_date, $changed->notes, $changed->lines()->count()]);
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => $this->drafts()->update($draft->id, 1, ['lines' => []])));
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => $this->estimates()->issue($draft->id, 1)));
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => $this->estimates()->preview($draft->id, 1)));

        $this->drafts()->discard($draft->id);
        $this->assertSame([0, 0], [EstimateDraft::query()->count(), EstimateDraftLine::query()->count()]);
        $history = HistoryEntry::query()->where('subject_type', Action::SUBJECT_ESTIMATE_DRAFT)->orderBy('id')->get();
        $this->assertSame([Action::ESTIMATE_DRAFT_CREATED, Action::ESTIMATE_DRAFT_CHANGED, Action::ESTIMATE_DRAFT_DISCARDED], $history->pluck('action')->all());
        $this->assertSame([2, 'Second look', 1], [$history[2]->old_values['version'], $history[2]->old_values['notes'], count($history[2]->old_values['lines'])], 'the history keeps what was discarded');
    }

    public function test_what_cannot_be_kept_is_refused_when_a_draft_is_saved(): void
    {
        foreach ([
            [['contact_id' => 999999], Reasons::UNKNOWN_CONTACT], [['good_until' => '2027-02-30'], Reasons::DATE_INVALID], [['estimate_date' => 'soon'], Reasons::DATE_INVALID],
            [['introduction' => str_repeat('a', 2001)], Reasons::TOO_LONG], [['notes' => str_repeat('a', 2001)], Reasons::TOO_LONG], [['terms' => str_repeat('a', 2001)], Reasons::TOO_LONG],
            [['lines' => [['quantity' => 'two', 'description' => 'Tuning']]], Reasons::QUANTITY_INVALID], [['lines' => [['item_id' => 999999]]], Reasons::UNKNOWN_ITEM], [['lines' => array_fill(0, 201, [])], Reasons::TOO_LONG],
        ] as [$fields, $reason]) {
            $this->assertSame([$reason], $this->refusedBy(fn () => $this->draft($fields)), json_encode(array_keys($fields)).' '.$reason);
        }
    }

    // Issuing ---------------------------------------------------------------------------------------------

    public function test_every_reason_issue_is_refused_is_named_and_writes_nothing(): void
    {
        $retired = app(Contacts::class)->create(['name' => 'Marrowvale Library', 'is_customer' => false, 'is_vendor' => false]);
        $labor = $this->lines()[0];
        $drafts = [
            Reasons::CUSTOMER_REQUIRED => $this->draft(['contact_id' => null]),
            Reasons::CUSTOMER_RETIRED => $this->draft(['contact_id' => $retired->id]),
            Reasons::DATE_REQUIRED => $this->draft(['estimate_date' => null, 'lines' => [$labor]]),
            Reasons::GOOD_UNTIL_BEFORE_DATE => $this->draft(['good_until' => '2027-02-02']),
            Reasons::NO_LINES => $this->draft(['lines' => []]),
            Reasons::DESCRIPTION_REQUIRED => $this->draft(['lines' => [['description' => null] + $labor]]),
            Reasons::QUANTITY_NOT_ABOVE_ZERO => $this->draft(['lines' => [$labor, ['quantity' => null] + $labor]]),
            Reasons::ZERO_LINE => $this->draft(['lines' => [$labor, ['unit_price_minor' => 0] + $labor]]),
            Reasons::ACCOUNT_NOT_INCOME => $this->draft(['lines' => [['account_id' => $this->accountId('6010')] + $labor]]),
            Reasons::TOTAL_NOT_ABOVE_ZERO => $this->draft(['lines' => [$labor, ['unit_price_minor' => -34000] + $labor]]),
            Reasons::TAXABLE_BELOW_ZERO => $this->draft(['lines' => [$labor, ['unit_price_minor' => -100, 'taxable' => true] + $labor]]),
            Reasons::AMOUNT_TOO_LARGE => $this->draft(['lines' => [['quantity' => '9999999999', 'unit_price_minor' => 99999999999] + $labor]]),
        ];
        app(Contacts::class)->retire($retired);

        foreach ($drafts as $reason => $draft) {
            $this->assertSame([$reason], $this->refusedBy(fn () => $this->estimates()->issue($draft)), $reason);
        }

        $this->noRate();
        $this->assertSame([Reasons::GOOD_UNTIL_BEFORE_DATE, Reasons::NO_TAX_RATE], $this->refusedBy(fn () => $this->estimates()->issue($drafts[Reasons::GOOD_UNTIL_BEFORE_DATE])), 'all of them at once');
        $this->assertSame(0, Estimate::query()->count());
    }

    public function test_an_estimate_may_stand_for_one_day_or_have_no_last_day_and_may_be_dated_before_invoicing_and_in_closed_books(): void
    {
        app(Lock::class)->close('2027-01-31');
        $before = [DB::table('ledger_entries')->count(), DB::table('sequences')->where('key', 'invoice')->value('next_number')];

        $this->assertSame('EST-0001', $this->estimates()->issue($this->draft(['good_until' => '2027-02-03']))->number, 'the last day may be its own');
        $this->assertNull($this->estimates()->issue($this->draft())->good_until);
        // Dated in books that are closed, before invoicing started: neither is asked of an offer.
        $old = $this->estimates()->issue($this->draft(['estimate_date' => '2027-01-15', 'lines' => [$this->lines()[0]]]));
        $this->assertSame(['EST-0003', '2027-01-15'], [$old->number, $old->fresh()->estimate_date]);

        $this->assertSame($before, [DB::table('ledger_entries')->count(), DB::table('sequences')->where('key', 'invoice')->value('next_number')], 'nothing is posted and no invoice number is used');
    }

    public function test_the_rate_is_the_one_in_force_on_the_estimates_own_date(): void
    {
        app(SalesTaxRates::class)->add(['name' => 'Sales tax', 'rate_millionths' => 82500, 'starts_on' => '2027-03-01']);
        $draft = $this->draft(['estimate_date' => '2027-02-28']);
        $this->travelTo('2027-03-07 12:00:00');
        $this->assertSame([80000, 160], [$this->drafts()->view($draft)->rate?->rate_millionths, $this->drafts()->view($draft)->figures->taxMinor]);
        $estimate = $this->estimates()->issue($draft);
        $this->assertSame([80000, 'Sales tax', 160, 36160], [$estimate->tax_rate_millionths, $estimate->tax_rate_name, $estimate->tax_minor, $estimate->total_minor]);

        $march = $this->estimates()->issue($this->draft());
        $this->assertSame([82500, 165], [$march->tax_rate_millionths, $march->tax_minor]);
    }

    public function test_an_estimate_keeps_what_it_was_issued_with_and_an_issued_draft_never_changes(): void
    {
        $contact = app(Contacts::class)->create(['name' => 'Oxbrindle Town Hall', 'is_customer' => false, 'is_vendor' => false, 'address' => "2 The Green\nOxbrindle", 'email' => 'clerk@town-hall.test']);
        $draft = $this->draft(['contact_id' => $contact->id, 'introduction' => 'The hall piano.', 'notes' => 'Weekdays only.', 'terms' => 'Half now.', 'good_until' => '2027-03-05']);
        app(Contacts::class)->change($contact, ['address' => '3 The Green']);
        $estimate = $this->estimates()->issue($draft, 1);
        $kept = $estimate->fresh()->getAttributes();
        $this->assertSame(['Oxbrindle Town Hall', '3 The Green', 'clerk@town-hall.test', false], [$estimate->to_name, $estimate->to_address, $estimate->to_email, $contact->fresh()->is_customer], 'as they stand the day it is issued, and the contact is no customer for it');
        $this->assertSame([$estimate->id, 2], [$draft->fresh()->issued_estimate_id, $draft->fresh()->version]);

        app(Contacts::class)->change($contact, ['name' => 'Renamed', 'address' => null, 'is_customer' => true]);
        app(Customers::class)->change($contact->fresh(), ['tax_exempt' => true, 'tax_exempt_note' => 'A town.']);
        app(SettingsStore::class)->write(['business' => ['name' => 'Renamed Pianos', 'address' => null]]);
        $this->assertSame($kept, $estimate->fresh()->getAttributes());

        $rows = $this->everyRow();
        $this->assertSame($estimate->id, $this->estimates()->issue($draft->id)->id);
        $this->assertSame($estimate->id, $this->estimates()->issue($draft->id, 1)->id, 'also from the page it was issued from');
        $this->assertSame($rows, $this->everyRow(), 'issued twice: one estimate, one number');
        $this->assertSame([Reasons::DRAFT_ISSUED], $this->refusedBy(fn () => $this->drafts()->update($draft->id, 2, ['lines' => []])));
        $this->assertSame([Reasons::DRAFT_ISSUED], $this->refusedBy(fn () => $this->drafts()->discard($draft->id)));
        $this->assertSame([Reasons::DRAFT_ISSUED], $this->refusedBy(fn () => $this->estimates()->preview($draft->id, 2)));

        // Exempt from now on: the rate is kept, and nothing is charged.
        $exempt = $this->estimates()->issue($this->draft(['contact_id' => $contact->id]));
        $this->assertSame([true, 'A town.', 80000, 0, 2000, 36000, 'Renamed Pianos'], [$exempt->tax_exempt, $exempt->tax_exempt_note, $exempt->tax_rate_millionths, $exempt->tax_minor, $exempt->exempt_minor, $exempt->total_minor, $exempt->seller_name]);
        $issued = HistoryEntry::query()->where('action', Action::ESTIMATE_ISSUED)->orderBy('id')->get();
        $this->assertSame([[$estimate->id, 'EST-0001'], [$exempt->id, 'EST-0002']], $issued->map(static fn (HistoryEntry $line): array => [$line->subject_id, $line->new_values['number']])->all());
    }

    public function test_the_preview_before_issue_says_what_would_happen_and_writes_nothing(): void
    {
        $draft = $this->draft();
        $before = [$this->everyRow(), $this->filesKept()];
        $preview = $this->estimates()->preview($draft, 1);
        $this->assertSame(['EST-0001', 36160, true], [$preview->number, $preview->view->figures->totalMinor, $preview->view->canIssue()]);
        $refused = $this->estimates()->preview($bad = $this->draft(['lines' => []]), 1);
        $this->assertSame([Reasons::NO_LINES], array_map(static fn ($refusal): string => $refusal->reason, $refused->view->refusals));
        $this->drafts()->discard($bad);
        $this->assertSame($before[1], $this->filesKept());
        $this->assertSame($before[0]['sequences'], $this->everyRow()['sequences']);
        $this->assertSame($preview->number, $this->estimates()->issue($draft, 1)->number);
    }

    public function test_the_draft_names_the_estimate_it_replaces_from_the_start_and_one_is_replaced_once(): void
    {
        $first = $this->estimates()->issue($this->draft());
        [$one, $two] = [$this->draft(['replaces_estimate_id' => $first->id]), $this->draft(['replaces_estimate_id' => $first->id])];
        $one = $this->drafts()->update($one, 1, ['contact_id' => $one->contact_id, 'estimate_date' => '2027-02-03', 'lines' => $this->lines()]);
        $this->assertSame($first->id, $one->fresh()->replaces_estimate_id, 'a change of the draft leaves it');

        $rows = $first->fresh()->getAttributes();
        $second = $this->estimates()->issue($one);
        $this->assertSame([$first->id, 'EST-0002', $rows], [$second->replaces_estimate_id, $second->number, $first->fresh()->getAttributes()], 'the old one is not touched');

        $this->assertSame([Reasons::ESTIMATE_REPLACED], $this->refusedBy(fn () => $this->estimates()->issue($two)), 'by name, and not by the database\'s own key');
        $this->assertSame('EST-0003', $this->estimates()->issue($this->draft())->number, 'the refusal used no number');
    }

    public function test_an_item_on_an_estimate_or_its_draft_is_not_deleted(): void
    {
        $item = app(Items::class)->create(['name' => 'Felt', 'description' => 'Felt', 'unit_price_minor' => 500, 'account_id' => $this->accountId('4030'), 'taxable' => true]);
        $draft = $this->draft(['lines' => [['item_id' => $item->id, 'quantity' => '1']]]);
        $this->assertSame([Reasons::ITEM_IN_USE], $this->refusedBy(fn () => app(Items::class)->delete($item->id)));
        $this->drafts()->discard($draft);
        app(Items::class)->delete($item->id);
        $this->assertNull(Item::query()->find($item->id));
    }

    public function test_issuing_locks_the_draft_the_contact_and_the_estimates_sequence_and_never_the_ledger(): void
    {
        $this->showLocksInQueries();
        $draft = $this->draft();
        $locks = $this->locksOf(fn () => $this->estimates()->issue($draft->id, 1));
        $order = array_values(array_unique(array_map(static fn (array $lock): string => $lock[0] === 'sequences' ? "sequences: {$lock[1]}" : $lock[0], $locks)));
        $this->assertSame(['estimate_drafts', 'contacts', 'sequences: '.DocumentNumbers::ESTIMATE], $order);

        // One that replaces another holds that one too, after the contact and before the sequence.
        $replacing = $this->drafts()->replacing(Estimate::query()->sole());
        $locks = $this->locksOf(fn () => $this->estimates()->issue($replacing->id, 1));
        $this->assertSame(['estimate_drafts', 'contacts', 'estimates', 'sequences'], array_values(array_unique(array_column($locks, 0))));
    }

    // The PDF ---------------------------------------------------------------------------------------------

    public function test_the_pdf_is_made_once_and_read_as_it_was_stored(): void
    {
        $pdfs = $this->app->instance(InvoicePdfs::class, app(InvoicePdfs::class));
        $draft = $this->draft();
        $estimate = $this->estimates()->issue($draft);
        $this->assertSame(1, $pdfs->renders);
        $stored = app(StoredDocuments::class)->estimatePdf($estimate);
        $this->assertSame($estimate->pdf_sha256, hash('sha256', $stored));
        $this->assertStringContainsString('/Lang (en-US)', $stored);
        $this->estimates()->issue($draft);
        $this->drafts()->view($draft);
        $this->assertSame(1, $pdfs->renders, 'never made again');

        $path = DocumentStore::store()->path($estimate->pdf_sha256);

        foreach ([StoredDocumentFault::CHANGED => static fn () => file_put_contents($path, 'changed'), StoredDocumentFault::MISSING => static fn () => unlink($path)] as $reason => $spoil) {
            $spoil();

            try {
                app(StoredDocuments::class)->estimatePdf($estimate);
                $this->fail('A spoiled file was served.');
            } catch (StoredDocumentFault $fault) {
                $this->assertSame($reason, $fault->fault);
            }

            $this->assertSame([$reason], array_map(static fn (LedgerFault $fault): string => $fault->code, app(EstimatesCheck::class)->run()));
        }

        $this->assertSame(1, $pdfs->renders, 'a missing file is said, not made again');
    }

    public function test_a_pdf_that_cannot_be_made_refuses_the_issue_and_leaves_nothing(): void
    {
        $this->app->instance(InvoicePdfs::class, new class(app(Branding::class)) extends InvoicePdfs
        {
            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                throw new PdfException('The PDF could not be made.');
            }
        });
        $draft = $this->draft();
        $this->assertSame([Reasons::PDF_FAILED], $this->refusedBy(fn () => $this->estimates()->issue($draft)));
    }

    public function test_the_pdf_leaves_out_what_the_estimate_has_not_and_a_preview_is_marked_a_draft(): void
    {
        $plain = $this->estimates()->issue($this->draft(['lines' => [$this->lines()[0]]]));
        $words = $this->pdfWords(app(StoredDocuments::class)->estimatePdf($plain));
        $this->assertStringContainsString('Total $340.00', $words);

        foreach (['Good until', 'Sales tax', InvoicePdfs::ESTIMATE_TAX_SENTENCE, 'NOTES', 'TERMS', 'Tax-exempt', 'Amount due', 'Due date', 'Bill to'] as $never) {
            $this->assertStringNotContainsStringIgnoringCase($never, $words);
        }

        $draft = $this->draft(['good_until' => '2027-03-05', 'introduction' => 'First, the action.', 'terms' => 'Half now.']);
        $before = [$this->everyRow(), $this->filesKept()];
        $preview = app(InvoicePdfs::class)->estimatePreview($this->drafts()->view($draft), CarbonImmutable::now());
        $words = $this->pdfWords($preview);

        foreach (['Draft, not issued', 'Good until March 5, 2027', 'First, the action.', 'Sales tax 8% on $20.00', InvoicePdfs::ESTIMATE_TAX_SENTENCE, 'Total $361.60', 'TERMS Half now.'] as $phrase) {
            $this->assertStringContainsString($phrase, $words);
        }

        $this->assertStringNotContainsString('EST-', $words);
        $this->assertSame('Estimate draft preview', $this->pdfTitle($preview));
        $this->assertSame($before, [$this->everyRow(), $this->filesKept()], 'a preview is not stored');
    }

    // The check -------------------------------------------------------------------------------------------

    public function test_the_check_says_nothing_with_no_estimate_and_names_each_fault(): void
    {
        $this->draft();
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsStringIgnoringCase('estimate', $output);

        foreach ([1, 2, 3] as $time) {
            $this->estimates()->issue($this->draft());
        }

        app(DocumentNumbers::class)->setNext(DocumentNumbers::ESTIMATE, 10);
        $this->assertSame('EST-0010', $this->estimates()->issue($this->draft())->number);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 4 estimates checked;', $output, 'a next number set forward is no gap');
        $this->assertStringNotContainsString('NOTE (unused_file)', $output, 'an estimate uses its file');

        $faults = [
            'totals_differ' => static fn () => DB::table('estimates')->where('number', 'EST-0001')->update(['tax_minor' => 161]),
            'line_amount_differs' => static fn () => DB::table('estimate_lines')->where('line_no', 1)->limit(1)->update(['unit_price_minor' => 33999]),
            'no_draft' => static fn () => DB::table('estimate_drafts')->where('issued_estimate_id', Estimate::query()->min('id'))->update(['issued_estimate_id' => null]),
            'number_left_out' => static fn () => DB::table('estimates')->where('number', 'EST-0010')->update(['number' => 'EST-0011']),
            'number_repeated' => static fn () => DB::table('estimates')->where('number', 'EST-0003')->update(['number' => 'EST-0000']),
            'next_number_used' => static fn () => DB::table('sequences')->where('key', DocumentNumbers::ESTIMATE)->update(['next_number' => 10]),
        ];

        foreach ($faults as $code => $spoil) {
            DB::beginTransaction();
            $spoil();
            $this->assertContains($code, array_map(static fn (LedgerFault $fault): string => $fault->code, app(EstimatesCheck::class)->run()), $code);
            DB::rollBack();
        }

        DB::table('estimates')->where('number', 'EST-0001')->update(['tax_minor' => 161]);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("FAULT (totals_differ): EST-0001: its totals are not what its lines add up to.\nFAIL: 1 fault in 4 estimates.", str_replace("\r", '', $output));
    }
}
