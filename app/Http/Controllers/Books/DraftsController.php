<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Http\Books\Choices;
use App\Http\Books\EntryForm;
use App\Http\Books\EntryWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Journal\JournalDrafts;
use App\Ledger\FiscalYear;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Journal entries being written (mockups/books-0.6: drafts, entry-draft and its
 * refused states). The rules are JournalDrafts' and Posting's; this page reads
 * the form, says what was refused in the mockups' words, and keeps a double
 * submit from posting twice: a new entry's form carries a key, which the draft it
 * made keeps in the database (unique), so a second "Post", even one that arrives
 * at the same moment, finds the draft and, once it is posted, its entry (a draft
 * posts once: JournalDrafts returns its entry again). A draft's form carries its version, so a change
 * made somewhere else is not overwritten.
 */
class DraftsController extends Controller
{
    public function __construct(
        private readonly JournalDrafts $drafts,
        private readonly EntryWords $words,
        private readonly Lock $lock,
    ) {}

    public function index(FiscalYear $fiscalYear): Response
    {
        $drafts = JournalDraft::query()->whereNull('posted_entry_id')->with('lines')->orderByRaw('entry_date is null')->orderBy('entry_date')->orderBy('id')->get();

        $rows = $drafts->map(static function (JournalDraft $draft): array {
            $amounts = $draft->lines->pluck('amount_minor')->map(static fn ($amount): int => (int) $amount);
            $debits = $amounts->filter(static fn (int $amount): bool => $amount > 0)->sum();
            $balanced = $draft->lines->count() >= 2 && $amounts->sum() === 0 && $debits > 0;

            return ['draft' => $draft, 'lines' => $draft->lines->count(), 'debits' => Money::ofMinor($debits), 'balanced' => $balanced];
        })->all();

        return response()->view('books.journal.drafts', [
            'rows' => $rows,
            'blocking' => $this->blockingYear($drafts->all(), $fiscalYear),
        ]);
    }

    public function create(): Response
    {
        return $this->form(EntryForm::blank($this->defaultDate()), null, new Problems, '', session('status'));
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = EntryForm::fromRequest($request);
        $draft = $this->drafts->byFormKey($form->key);

        if ($draft !== null) {
            // The same form sent again (a double click, a retried request): it goes to the draft it made.
            if ($draft->isPosted()) {
                return $this->alreadyPosted($draft);
            }

            return $this->save($request, $draft, new EntryForm($form->date, $form->memo, $form->rows, $draft->version, $form->key));
        }

        return $this->save($request, null, $form);
    }

    public function edit(JournalDraft $draft): Response|RedirectResponse
    {
        if ($draft->isPosted()) {
            return redirect()->route('journal.entry', $draft->posted_entry_id);
        }

        return $this->form(EntryForm::fromDraft($draft->load('lines')), $draft, new Problems, '', session('status'));
    }

    public function update(Request $request, JournalDraft $draft): Response|RedirectResponse
    {
        if ($draft->isPosted()) {
            return $this->alreadyPosted($draft);
        }

        return $this->save($request, $draft, EntryForm::fromRequest($request));
    }

    /** One of the form's buttons, for a new entry (draft null) or a saved draft. */
    private function save(Request $request, ?JournalDraft $draft, EntryForm $form): Response|RedirectResponse
    {
        $action = (string) $request->input('action', 'post');

        if ($request->filled('remove')) {
            return $this->form($form->withoutRow((int) $request->input('remove')), $draft, new Problems, '', null);
        }

        if ($action === 'add') {
            return $this->form($form->withRow(), $draft, new Problems, '', null);
        }

        if ($action === 'totals') {
            return $this->form($form, $draft, new Problems, '', null);
        }

        if ($action === 'discard') {
            if ($draft !== null) {
                $this->drafts->discard($draft);
            }

            return redirect()->route('journal.drafts')->with('status', $draft !== null ? 'The draft was discarded.' : 'Nothing was saved.');
        }

        $posting = $action !== 'save';
        $title = $posting ? 'This entry wasn\'t posted.' : 'The draft wasn\'t saved.';
        $form = $form->compacted();
        $problems = new Problems;
        $lines = $form->lines($problems);

        if ($lines === null) {
            return $this->form($form, $draft, $problems, $title, null, 422);
        }

        $date = $form->date === '' ? null : $form->date;
        $memo = $form->memo === '' ? null : $form->memo;

        try {
            if ($draft === null) {
                // With the form's key: the same form sent again, even at the same moment, finds this draft.
                $draft = $this->drafts->create($date, $memo, $lines, $form->key);
            } else {
                $draft = $this->drafts->update($draft, $form->version ?? -1, $date, $memo, $lines);
            }
        } catch (Refused $refused) {
            if ($refused->reason() === Reasons::DRAFT_POSTED) {
                return $this->alreadyPosted($draft);
            }

            $fresh = $draft->fresh(['lines']) ?? $draft;

            return $this->form(EntryForm::fromDraft($fresh), $fresh, $this->words->entry($refused, $form, new Problems), $title, null, 409);
        }

        $draft->load('lines');
        $saved = EntryForm::fromDraft($draft);

        if (! $posting) {
            return redirect()->route('journal.edit', $draft)->with('status', 'Draft saved. It is not in the books until you post it.');
        }

        try {
            $entry = DB::transaction(fn (): LedgerEntry => $this->drafts->post($draft));
        } catch (Refused $refused) {
            return $this->form($saved, $draft, $this->words->entry($refused, $saved, new Problems), $title, null, 422);
        }

        return redirect()->route('journal.entry', $entry)->with('status', "Posted as {$entry->number}.");
    }

    private function alreadyPosted(JournalDraft $draft): RedirectResponse
    {
        $number = LedgerEntry::query()->whereKey($draft->posted_entry_id)->value('number');

        return redirect()->route('journal.entry', $draft->posted_entry_id)->with('status', "This was posted already, as {$number}. Nothing new was posted.");
    }

    private function form(EntryForm $form, ?JournalDraft $draft, Problems $problems, string $title, ?string $status, int $code = 200): Response
    {
        $copied = null;

        if ($draft?->copied_from_entry_id !== null) {
            $original = LedgerEntry::query()->with('reversedBy')->find($draft->copied_from_entry_id);

            if ($original !== null) {
                $copied = [
                    'number' => $original->number,
                    'id' => $original->id,
                    'reversedBy' => $original->reversedBy === null ? null : ['number' => $original->reversedBy->number, 'id' => $original->reversedBy->id],
                ];
            }
        }

        return response()->view('books.journal.form', [
            'form' => $form,
            'draft' => $draft,
            'problems' => $problems,
            'problemsTitle' => $title,
            'accounts' => Choices::accounts($form->accountIds()),
            'contacts' => Choices::contacts($form->contactIds()),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => $copied,
            'status' => $status,
        ], $code);
    }

    /** A new entry is dated today, or the first open date when today is closed. */
    private function defaultDate(): string
    {
        $today = Clock::date();
        $first = $this->lock->firstOpenDate();

        return $first !== null && $first > $today ? $first : $today;
    }

    /**
     * The fiscal year that has ended, is not closed, and holds a draft: the
     * drafts in it keep it from closing (the year close's checklist).
     *
     * @param  list<JournalDraft>  $drafts
     * @return array{year: int, count: int}|null
     */
    private function blockingYear(array $drafts, FiscalYear $fiscalYear): ?array
    {
        $through = $this->lock->closedThrough();
        $today = Clock::date();
        $years = [];

        foreach ($drafts as $draft) {
            if ($draft->entry_date === null) {
                continue;
            }

            $year = $fiscalYear->of((string) $draft->entry_date);
            $end = $fiscalYear->end($year);

            if ($end < $today && ($through === null || $through < $end)) {
                $years[$year] = ($years[$year] ?? 0) + 1;
            }
        }

        if ($years === []) {
            return null;
        }

        ksort($years);
        $year = array_key_first($years);

        return ['year' => $year, 'count' => $years[$year]];
    }
}
