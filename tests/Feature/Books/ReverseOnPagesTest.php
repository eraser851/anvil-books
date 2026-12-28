<?php

namespace Tests\Feature\Books;

use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use Closure;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * "Reverse on" on the journal's pages (mockups/books-0.12: journal-reverse-on,
 * journal-question, entry-reversed, entry-reversal) and "Repeat this" on a
 * posted entry: the date typed, saved and cleared; the one question that shows
 * both entries, asked only when there is a date; each refusal at its own field;
 * and a draft changed in another window between the question and its answer. The
 * rules themselves are ReversingEntriesTest's.
 */
class ReverseOnPagesTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    /** The form of a new entry as the page draws it, filled in: $150.00 of 6010 against 2300, dated May 31. @param array<string, mixed> $with @return array<string, mixed> */
    private function filled(array $with = ['reverse_on' => '2027-06-01']): array
    {
        $line = fn (string $code, string $debit, string $credit, string $memo = ''): array => ['account' => (string) $this->accountId($code), 'debit' => $debit, 'credit' => $credit, 'contact' => '', 'memo' => $memo];

        return $with + ['date' => '2027-05-31', 'memo' => 'Bookkeeping, not yet billed', 'lines' => [1 => $line('6010', '150.00', '', 'May'), 2 => $line('6020', '', '150.00')]] + $this->openForm(route('journal.create'));
    }

    /** @param array<string, mixed> $with */
    private function send(array $with = ['reverse_on' => '2027-06-01'], string $action = 'post'): TestResponse
    {
        return $this->post(route('journal.store'), ['action' => $action] + $this->filled($with));
    }

    private function draft(?string $reverseOn = '2027-06-01', ?string $date = '2027-05-31'): JournalDraft
    {
        return app(JournalDrafts::class)->create($date, 'Bookkeeping, not yet billed', [
            ['account_id' => $this->accountId('6010'), 'amount_minor' => 15000, 'memo' => 'May'],
            ['account_id' => $this->accountId('6020'), 'amount_minor' => -15000],
        ], null, $reverseOn);
    }

    private function newest(): JournalDraft
    {
        return JournalDraft::query()->orderByDesc('id')->firstOrFail();
    }

    /** What the page says beside a field, or null. */
    private function atField(string $html, string $field): ?string
    {
        $node = (new DOMXPath($this->loadHtml($html)))->query("//*[@id=\"{$field}-error\"]")->item(0);

        return $node === null ? null : trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }

    /** @return list<string> the summary over the form */
    private function summary(string $html): array
    {
        return array_map(static fn ($li): string => trim((string) preg_replace('/\s+/u', ' ', $li->textContent)), iterator_to_array((new DOMXPath($this->loadHtml($html)))->query('//*[contains(@class,"error-summary")]//*[self::li or self::p]')));
    }

    /** No entry is posted while this is done. */
    private function assertPostsNothing(Closure $does): void
    {
        $count = static fn (): array => [DB::table('ledger_entries')->count(), DB::table('ledger_lines')->count(), (int) DB::table('sequences')->where('key', 'journal')->value('next_number')];
        $before = $count();
        $does();
        $this->assertSame($before, $count(), 'it posted something');
    }

    public function test_the_date_is_saved_kept_and_cleared(): void
    {
        $html = $this->page(route('journal.create'));
        $this->assertPageSays($html, 'Reverse on', "Optional, and after the entry's date.", 'With a date in "Reverse on", one question shows both entries before anything is posted.');
        $this->assertStringContainsString('aria-describedby="entry-reverse-help"', $html);

        $this->send(['reverse_on' => '2027-06-01'], 'save')->assertRedirect();
        $draft = $this->newest();
        $this->assertSame('2027-06-01', $draft->reverse_on);
        $edit = route('journal.edit', $draft);
        $this->assertSame('2027-06-01', $this->openForm($edit)['reverse_on']);

        // Kept through every button that only draws the form again, also when it was typed and not saved.
        foreach ([['action' => 'add'], ['action' => 'totals'], ['remove' => '1']] as $button) {
            $drawn = $this->drawn($this->post(route('journal.update', $draft), $button + ['reverse_on' => '2027-06-15'] + $this->openForm($edit)));
            $this->assertSame('2027-06-15', $this->formFields($drawn)['reverse_on']);
        }

        $this->assertSame('2027-06-01', $draft->fresh()->reverse_on);

        // Emptied and saved, it is gone; a form that has no such field leaves it.
        $this->post(route('journal.update', $draft), ['action' => 'save', 'reverse_on' => ''] + $this->openForm($edit))->assertRedirect($edit);
        $this->assertNull($draft->fresh()->reverse_on);
        $this->post(route('journal.update', $draft), ['action' => 'save', 'reverse_on' => '2027-06-02'] + $this->openForm($edit))->assertRedirect($edit);
        $form = $this->openForm($edit);
        unset($form['reverse_on']);
        $this->post(route('journal.update', $draft), ['action' => 'save'] + $form)->assertRedirect($edit);
        $this->assertSame('2027-06-02', $draft->fresh()->reverse_on);
    }

    public function test_a_wrong_date_is_saved_and_refused_at_post_at_its_field(): void
    {
        $this->send(['reverse_on' => '2027-05-31'], 'save')->assertRedirect()->assertSessionHas('status', 'Draft saved. It is not in the books until you post it.');
        $draft = $this->newest();
        $this->assertSame('2027-05-31', $draft->reverse_on);

        $this->assertPostsNothing(function () use ($draft): void {
            $html = $this->drawn($this->post(route('journal.update', $draft), ['action' => 'post'] + $this->openForm(route('journal.edit', $draft))), 422);
            $this->assertPageSays($html, "This entry wasn't posted.");
            $this->assertSame(['The entry is dated May 31, 2027, so it can\'t be reversed on May 31, 2027. Give a later date in "Reverse on", or leave it empty.'], $this->summary($html));
            $this->assertSame(['Give a date after May 31, 2027, or leave it empty.', null], [$this->atField($html, 'entry-reverse'), $this->atField($html, 'entry-date')]);
            $this->assertStringContainsString('aria-invalid="true" aria-describedby="entry-reverse-help entry-reverse-error"', $html);
            $this->assertSame('2027-05-31', $this->formFields($html)['reverse_on']);
        });

        // One that is no date is refused before it is saved, with what was typed beside it.
        $drafts = JournalDraft::query()->count();
        $html = $this->drawn($this->send(['reverse_on' => '2027-06-31'], 'save'), 422);
        $this->assertSame('Enter the date to reverse on as a whole date, such as 2026-05-01, or leave it empty.', $this->atField($html, 'entry-reverse'));
        $this->assertSame($drafts, JournalDraft::query()->count());
    }

    public function test_two_dates_in_closed_books_are_each_said_at_their_own_field_once(): void
    {
        app(Lock::class)->close('2027-04-30');
        $both = $this->drawn($this->send(['date' => '2027-03-31', 'reverse_on' => '2027-04-01']), 422);
        $this->assertCount(2, $summary = $this->summary($both));
        $this->assertCount(2, array_unique($summary));
        $this->assertStringContainsString('Date the entry after April 30, 2027', $summary[0]);
        $this->assertSame('The date in "Reverse on" is in closed books too. Give one after April 30, 2027, or reopen the books first.', $summary[1]);
        $this->assertStringContainsString('closed through April 30, 2027', (string) $this->atField($both, 'entry-date'));
        $this->assertSame('The books are closed through April 30, 2027. Reopen the books to reverse it on this date.', $this->atField($both, 'entry-reverse'));

        // Only the entry's own date closed: nothing at the other. And a draft with no date to reverse on is told as ever.
        $one = $this->drawn($this->send(['date' => '2027-04-30', 'reverse_on' => '2027-05-01']), 422);
        $this->assertSame([1, null], [count($this->summary($one)), $this->atField($one, 'entry-reverse')]);
        $this->assertNotNull($this->atField($one, 'entry-date'));
        $plain = $this->drawn($this->send(['date' => '2027-04-30', 'reverse_on' => '']), 422);
        $this->assertSame($this->summary($one), $this->summary($plain));
    }

    public function test_a_draft_without_the_date_posts_at_once(): void
    {
        $this->send(['reverse_on' => ''])->assertRedirect(route('journal.entry', $entry = LedgerEntry::query()->max('id')))->assertSessionHas('status', 'Posted as '.LedgerEntry::query()->find($entry)->number.'.');
        $draft = $this->draft(null);
        $this->get(route('journal.confirm', $draft))->assertRedirect(route('journal.edit', $draft));
        $html = $this->page(route('journal.entry', $entry));
        $this->assertStringNotContainsString('posted together', $html);
    }

    public function test_with_the_date_one_question_shows_both_and_posts_both(): void
    {
        $this->assertPostsNothing(function (): void {
            $this->send()->assertRedirect(route('journal.confirm', $this->newest()));
            $this->assertNull($this->newest()->posted_entry_id);
        });
        $draft = $this->newest();
        $ask = route('journal.confirm', $draft);
        $html = $this->page($ask);
        $this->assertPageSays($html, 'Post these two entries?', 'Bookkeeping, not yet billed', 'The entry May 31, 2027', 'Its reversal June 1, 2027', '$150.00', 'Both are posted now, together or not at all, and each page names the other.', 'The second is dated ahead: it counts from June 1, 2027, and you do not have to remember it.', 'If this turns out wrong before then, correct it with a new entry.', 'Posted entries are final: nothing changes or deletes them.', 'Back to the draft');
        $rent = $this->tableRows($html, 'The lines dated May 31, 2027');
        $turned = $this->tableRows($html, 'The lines dated June 1, 2027');
        $this->assertSame([['150.00', ''], ['', '150.00']], array_map(static fn (array $row): array => [$row[2], $row[3]], $rent));
        $this->assertSame([['', '150.00'], ['150.00', '']], array_map(static fn (array $row): array => [$row[2], $row[3]], $turned));
        $this->assertSame(array_column($rent, 0), array_column($turned, 0));

        $answer = $this->formFields($html);
        $this->assertSame(['version' => '1'], $answer);
        $sent = $this->post(route('journal.post', $draft), $answer);
        $entry = LedgerEntry::query()->with('reversedBy')->findOrFail($draft->fresh()->posted_entry_id);
        $sent->assertRedirect(route('journal.entry', $entry))->assertSessionHas('status', "Posted as {$entry->number}, with its reversal {$entry->reversedBy->number}, dated June 1, 2027.");
        $this->assertSame(['2027-05-31', '2027-06-01'], [$entry->entry_date, $entry->reversedBy->entry_date]);

        // Sent twice, from the question or from the form it came from, and the question opened again: posted once.
        $this->assertPostsNothing(function () use ($draft, $answer, $entry, $ask): void {
            $already = "This was posted already, as {$entry->number}, with its reversal {$entry->reversedBy->number}, dated June 1, 2027. Nothing new was posted.";
            $this->post(route('journal.post', $draft), $answer)->assertRedirect(route('journal.entry', $entry))->assertSessionHas('status', $already);
            $this->post(route('journal.post', $draft), ['version' => '99'])->assertRedirect(route('journal.entry', $entry))->assertSessionHas('status', $already);
            $this->post(route('journal.update', $draft), ['action' => 'post'])->assertRedirect(route('journal.entry', $entry))->assertSessionHas('status', $already);
            $this->get($ask)->assertRedirect(route('journal.entry', $entry));
        });
    }

    public function test_a_reversal_that_is_not_ahead_is_not_said_to_be(): void
    {
        $html = $this->page(route('journal.confirm', $this->draft('2027-05-10', '2027-05-01')));

        $this->assertPageSays($html, 'The second counts from May 10, 2027.', 'If this turns out wrong, correct it with a new entry.');
        $this->assertStringNotContainsString('dated ahead', $html);
    }

    public function test_a_draft_changed_after_the_question_was_opened_is_shown_as_it_is_now(): void
    {
        $draft = $this->draft();
        $answer = $this->formFields($this->page(route('journal.confirm', $draft)));
        app(JournalDrafts::class)->update($draft, 1, '2027-05-31', 'Changed elsewhere', [
            ['account_id' => $this->accountId('6010'), 'amount_minor' => 99900], ['account_id' => $this->accountId('6020'), 'amount_minor' => -99900],
        ], '2027-07-01');

        $this->assertPostsNothing(function () use ($draft, $answer): void {
            foreach ([$answer, [], ['version' => 'x']] as $sent) {
                $html = $this->drawn($this->post(route('journal.post', $draft), $sent), 409);
                $this->assertSame(['This draft was changed somewhere else meanwhile, so nothing was posted. It is shown below as it is now: check it, then choose Post again.'], $this->summary($html));
                $form = $this->formFields($html);
                $this->assertSame(['2', 'Changed elsewhere', '2027-07-01', '999.00'], [$form['version'], $form['memo'], $form['reverse_on'], $form['lines'][1]['debit']]);
            }
        });

        // Also when only "Reverse on" was taken out there: one entry is not what the question showed.
        app(JournalDrafts::class)->update($draft, 2, '2027-05-31', 'Changed elsewhere', $this->plainLines(), null);
        $this->assertPostsNothing(fn () => $this->post(route('journal.post', $draft), ['version' => '2'])->assertStatus(409));
    }

    /** @return list<array{account_id: int, amount_minor: int}> */
    private function plainLines(): array
    {
        return [['account_id' => $this->accountId('6010'), 'amount_minor' => 100], ['account_id' => $this->accountId('6020'), 'amount_minor' => -100]];
    }

    public function test_the_writer_posts_the_version_that_was_shown_or_nothing(): void
    {
        $drafts = app(JournalDrafts::class);

        foreach (['2027-06-01', null] as $reverseOn) {
            $draft = $this->draft($reverseOn);
            $this->assertPostsNothing(function () use ($drafts, $draft): void {
                foreach ([0, 2, -1] as $version) {
                    try {
                        $drafts->post($draft, $version);
                        $this->fail('Refused');
                    } catch (Refused $refused) {
                        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $refused->reasons());
                    }
                }
            });
            $entry = $drafts->post($draft, 1);
            // Posted, it is answered with its entry whatever version is named; and a caller that names none posts as ever.
            $this->assertSame([$entry->id, $entry->id], [$drafts->post($draft, 7)->id, $drafts->post($draft)->id]);
        }

        $this->assertNotNull($drafts->post($this->draft())->reversedBy);
    }

    public function test_what_stops_the_two_stands_in_the_buttons_place(): void
    {
        $draft = $this->draft('2027-05-31');
        $html = $this->page(route('journal.confirm', $draft));
        $this->assertPageSays($html, "These entries can't be posted.", 'so it can\'t be reversed on May 31, 2027.', 'Back to the draft');
        $this->assertStringContainsString('<a class="button primary" href="'.route('journal.edit', $draft).'">Back to the draft</a>', $html);
        $this->assertStringNotContainsString('Post both', $html);
        $this->assertStringNotContainsString('Both are posted now', $html);

        // A draft with half of what it needs is drawn too, and the answer to its question is the form with each refusal at its field.
        $half = app(JournalDrafts::class)->create(null, null, [['account_id' => null, 'amount_minor' => 100]], null, '2027-06-01');
        $html = $this->page(route('journal.confirm', $half));
        $this->assertPageSays($html, 'No date', 'No account');
        $this->assertStringNotContainsString('Post both', $html);

        // Retired between the question and its answer: said at its line.
        $fine = $this->draft();
        $answer = $this->formFields($this->page(route('journal.confirm', $fine)));
        app(ChartOfAccounts::class)->retire($this->accountId('6020'));
        $this->assertPostsNothing(function () use ($fine, $answer): void {
            $html = $this->drawn($this->post(route('journal.post', $fine), $answer), 422);
            $this->assertNotNull($this->atField($html, 'l2-account'));
        });
    }

    public function test_each_of_the_two_pages_names_the_other_and_neither_is_reversed_again(): void
    {
        $entry = app(JournalDrafts::class)->post($this->draft());
        $first = $this->page(route('journal.entry', $entry));
        $this->assertPageSays($first, "Reversed by {$entry->reversedBy->number} on June 1, 2027.", 'The two were posted together, by "Reverse on".', "{$entry->number} has been reversed already. An entry is reversed once. A correction is a new journal entry.");
        $this->assertStringNotContainsString(route('journal.reverse', $entry), $first);
        $second = $this->page(route('journal.entry', $entry->reversedBy));
        $this->assertPageSays($second, 'A reversal.', "It cancels {$entry->number} without changing it. The two were posted together, by \"Reverse on\".", "The reversal of {$entry->number}");

        // One reversed by hand was not posted together with its reversal, and its pages say what they did.
        $byHand = app(JournalDrafts::class)->post($this->draft(null));
        $reversal = app(Reversal::class)->reverse($byHand, '2027-06-01');
        foreach ([$byHand, $reversal] as $one) {
            $html = $this->page(route('journal.entry', $one));
            $this->assertStringNotContainsString('posted together', $html);
            $this->assertStringNotContainsString('A correction is a new journal entry.', $html);
        }
    }

    public function test_an_entry_is_repeated_from_its_page(): void
    {
        $entry = app(JournalDrafts::class)->post(app(JournalDrafts::class)->create('2027-05-09', 'Insurance used', [
            ['account_id' => $this->accountId('6020'), 'amount_minor' => 5350, 'contact_id' => $this->vendor()->id, 'memo' => 'one month'],
            ['account_id' => $this->accountId('1300'), 'amount_minor' => -5350],
        ]));
        $url = route('recurring.schedules.create', ['kind' => 'journal', 'from' => $entry->id]);
        $this->assertStringContainsString('href="'.e($url).'">Repeat this</a>', $this->page(route('journal.entry', $entry)));

        $html = $this->page($url);
        $this->assertPageSays($html, "Filled from {$entry->number}.", 'Not kept here: a date in "Reverse on". You can give each draft one by hand, before you post it.');
        $this->assertStringNotContainsString('id="entry-reverse"', $html);
        $form = $this->formFields($html);
        $this->assertSame(['', (string) $entry->id, 'Insurance used'], [$form['name'], $form['from'], $form['memo']]);
        $this->post(route('recurring.schedules.create', 'journal'), ['name' => 'Insurance', 'action' => 'save'] + $form)->assertRedirect();
        $this->assertSame(
            [[$this->accountId('6020'), 5350, $this->vendor()->id, 'one month'], [$this->accountId('1300'), -5350, null, null]],
            Schedule::query()->sole()->lines()->orderBy('line_no')->get()->map(static fn ($line): array => [$line->account_id, $line->amount_minor, $line->contact_id, $line->memo])->all(),
        );
    }

    public function test_which_entries_are_repeated(): void
    {
        $drafts = app(JournalDrafts::class);
        $pair = $drafts->post($this->draft());
        $byHand = $drafts->post($this->draft(null));
        $reversal = app(Reversal::class)->reverse($byHand, '2027-06-01');
        $bill = $this->recordBill($this->billForm(), 'a bill');
        $asks = fn (int $id): array => [str_contains($this->page(route('journal.entry', $id)), 'Repeat this'), $this->get(route('recurring.schedules.create', ['kind' => 'journal', 'from' => $id]))->getStatusCode()];

        $this->assertSame([true, 200], $asks($pair->id), 'one posted with "Reverse on"');

        foreach (['its reversal' => $pair->reversedBy->id, 'one reversed by hand' => $byHand->id, 'a reversal by hand' => $reversal->id, 'a bill\'s' => $bill->entry_id, 'the opening entry' => LedgerEntry::query()->where('kind', 'opening')->value('id')] as $what => $id) {
            $this->assertSame([false, 404], $asks($id), $what);
        }
    }

    public function test_a_lines_memo_is_one_line_of_text(): void
    {
        $form = $this->filled(['reverse_on' => '']);
        $form['lines'][1]['memo'] = "Workshop rent\r\nfor May";
        $this->post(route('journal.store'), ['action' => 'save'] + $form)->assertRedirect();

        $this->assertSame('Workshop rent for May', $this->newest()->lines()->orderBy('line_no')->first()->memo);
        $this->assertStringContainsString('<textarea id="l1-memo" name="lines[1][memo]" rows="1" maxlength="255" data-field="memo">Workshop rent for May</textarea>', $this->page(route('journal.edit', $this->newest())));
    }
}
