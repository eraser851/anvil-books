<?php

namespace Tests\Feature\Books;

use App\Models\Contact;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * Every page of the ledger opens on the fixture's whole year, with strict
 * markup, no inline style or script, and no currency symbol in a table's
 * figures: the journal and its entries, the accounts, the contacts, the
 * opening balances, the reports, close the books, Home and Settings.
 */
class LedgerPagesSmokeTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    public function test_every_page_opens_on_the_whole_year(): void
    {
        $ids = $this->replayTheLarkspurYear();
        $entry = LedgerEntry::query()->where('number', 'J-0001')->firstOrFail();
        $reversed = LedgerEntry::query()->whereNotNull('reverses_entry_id')->firstOrFail();
        $contact = Contact::query()->firstOrFail();

        $urls = [
            route('home'),
            route('journal'),
            route('journal', ['from' => '2026-01-01', 'to' => '2026-12-31']),
            route('journal.drafts'),
            route('journal.create'),
            route('journal.entry', $entry),
            route('journal.entry', $reversed),
            route('journal.entry', $reversed->reverses_entry_id),
            route('journal.reverse', $entry),
            route('accounts'),
            route('accounts.create'),
            route('accounts.edit', $this->accountIds['1010']),
            route('accounts.import'),
            route('contacts'),
            route('contacts.create'),
            route('contacts.show', $contact),
            route('opening'),
            route('reports'),
            route('reports.ledger'),
            route('reports.balance-sheet'),
            route('reports.income-statement'),
            route('reports.by-contact'),
            route('close'),
            route('close.year', 2026),
            route('close.year', 2027),
            route('close.reopen'),
            route('about.show'),
            route('general.edit'),
        ];

        foreach ($urls as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url.': '.mb_substr(strip_tags((string) $response->getContent()), 0, 3000));
            $html = (string) $response->getContent();
            // About links to the source code's page by design (the license's offer), so it is left out of the local-only check.
            if ($url !== route('about.show')) {
                $this->assertStrictMarkup($html, $url);
            }
            $this->assertStringNotContainsString(' style=', $html, $url);
            $this->assertStringNotContainsString('<script>', $html, $url);
            $this->assertSame(substr_count($html, '<form method="post"'), substr_count($html, 'name="_token"'), "every form that posts on {$url} carries the CSRF token");
        }

        $this->assertNotEmpty($ids);
        $this->assertSame(0, JournalDraft::query()->whereNull('posted_entry_id')->count());
    }
}
