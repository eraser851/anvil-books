<?php

namespace Tests\Feature\Books;

use App\Journal\JournalDrafts;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * A new entry's form makes one draft, however often and however fast it is
 * sent. The form's key is kept on the draft (journal_drafts.form_key, unique),
 * not only in the session: two requests that arrive at the same moment each
 * read their own copy of the session, so the second sees nothing there. Here
 * that request is the one sent with an empty session; and the moment between
 * one request's look for the draft and its insert, when the other request's
 * draft lands, is made by inserting that draft right after the look.
 */
class FormKeyTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-01-01 12:00:00', 'UTC'));
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->travelTo(CarbonImmutable::parse('2026-01-01 12:00:00', 'UTC'));
        $opening = self::larkspurYear()['entries'][0];
        app(OpeningBalances::class)->enter($opening['date'], $this->larkspurLines($opening['lines']), $opening['memo']);
        $this->travelTo(CarbonImmutable::parse('2026-01-20 12:00:00', 'UTC'));
    }

    /** @return array<string, mixed> */
    private function form(string $key, string $action): array
    {
        return [
            'form_key' => $key,
            'date' => '2026-01-20',
            'memo' => 'Office paper',
            'lines' => [
                1 => ['account' => (string) $this->accountIds['6050'], 'debit' => '25.00', 'credit' => '', 'contact' => '', 'memo' => ''],
                2 => ['account' => (string) $this->accountIds['1010'], 'debit' => '', 'credit' => '25.00', 'contact' => '', 'memo' => ''],
            ],
            'action' => $action,
        ];
    }

    public function test_two_posts_of_one_form_with_an_empty_session_give_one_draft_and_one_entry(): void
    {
        $key = (string) Str::uuid();
        $entries = LedgerEntry::query()->count();

        $first = $this->post(route('journal.store'), $this->form($key, 'post'))->assertRedirect();
        $this->flushSession();
        $this->post(route('journal.store'), $this->form($key, 'post'))
            ->assertRedirect($first->headers->get('Location'))
            ->assertSessionHas('status', 'This was posted already, as J-0001. Nothing new was posted.');

        $this->assertSame(1, JournalDraft::query()->where('form_key', $key)->count());
        $this->assertSame($entries + 1, LedgerEntry::query()->count());
    }

    public function test_two_saves_of_one_form_with_an_empty_session_give_one_draft(): void
    {
        $key = (string) Str::uuid();

        $this->post(route('journal.store'), $this->form($key, 'save'))->assertRedirect();
        $this->flushSession();
        $this->post(route('journal.store'), $this->form($key, 'save'))->assertRedirect();

        $this->assertSame(1, JournalDraft::query()->count());
        $this->assertSame($key, JournalDraft::query()->value('form_key'));
    }

    public function test_when_the_other_request_inserts_first_the_insert_that_collides_returns_its_draft(): void
    {
        $key = (string) Str::uuid();
        $other = null;

        // The other request's draft lands right after this one looked for it and found nothing.
        DB::listen(function (QueryExecuted $query) use ($key, &$other): void {
            if ($other === null && str_contains($query->sql, 'form_key') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $other = DB::table('journal_drafts')->insertGetId(['entry_date' => '2026-01-20', 'memo' => 'The other request', 'version' => 1, 'created_by' => 1, 'form_key' => $key, 'created_at' => '2026-01-20 12:00:00', 'updated_at' => '2026-01-20 12:00:00']);
            }
        });

        $lines = [['account_id' => $this->accountIds['6050'], 'amount_minor' => 2500], ['account_id' => $this->accountIds['1010'], 'amount_minor' => -2500]];
        $draft = DB::transaction(fn (): JournalDraft => app(JournalDrafts::class)->create('2026-01-20', 'This request', $lines, $key));

        $this->assertNotNull($other);
        $this->assertSame($other, $draft->id);
        $this->assertSame('The other request', $draft->memo);
        $this->assertSame(1, JournalDraft::query()->where('form_key', $key)->count());
        // Nothing of the insert that collided was kept: no lines, and the caller's transaction went on.
        $this->assertSame(0, DB::table('journal_draft_lines')->where('draft_id', '!=', $other)->count());
    }

    public function test_a_collision_on_a_draft_without_a_form_key_is_not_hidden(): void
    {
        Event::listen('eloquent.creating: '.JournalDraft::class, static function (JournalDraft $draft): void {
            // A draft with an id already taken: a collision that has nothing to do with a form.
            $draft->id = DB::table('journal_drafts')->insertGetId(['version' => 1, 'created_at' => '2026-01-20 12:00:00', 'updated_at' => '2026-01-20 12:00:00']);
        });

        $this->expectException(UniqueConstraintViolationException::class);
        app(JournalDrafts::class)->create('2026-01-20', 'No key', []);
    }

    public function test_a_draft_copied_from_an_entry_has_no_form_key(): void
    {
        $entry = LedgerEntry::query()->firstOrFail();
        $this->assertNull(app(JournalDrafts::class)->copyFromEntry($entry)->form_key);
    }

    public function test_a_key_the_app_would_not_make_is_replaced_and_an_upper_case_key_finds_its_draft(): void
    {
        // Refused by MariaDB's uuid column; a version 1 UUID; not a UUID. Each makes a draft, under a key of the app's own.
        foreach (['0123abcd-0123-8123-0123-0123456789ab', '6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'not-a-key'] as $index => $bad) {
            $this->post(route('journal.store'), $this->form($bad, 'save'))->assertRedirect();
            $this->flushSession();
            $kept = (string) JournalDraft::query()->orderByDesc('id')->value('form_key');
            $this->assertSame($index + 1, JournalDraft::query()->count());
            $this->assertNotSame($bad, $kept);
            $this->assertTrue(Str::isUuid($kept, 4), $kept);
        }

        $key = 'abcdef01-2345-4678-9abc-def012345678';

        foreach ([$key, strtoupper($key), $key] as $sent) {
            $this->post(route('journal.store'), $this->form($sent, 'save'))->assertRedirect();
            $this->flushSession();
        }

        $this->assertSame(1, JournalDraft::query()->where('form_key', $key)->count());
        $this->assertSame(4, JournalDraft::query()->count(), 'one draft for the three');
    }
}
