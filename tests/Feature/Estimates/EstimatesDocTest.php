<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\Branding;
use Anvil\Platform\Pdf\PdfException;
use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateState;
use App\Invoicing\CustomerPage;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Ledger\ChartOfAccounts;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\InvoiceDraft;
use Carbon\CarbonInterface;
use Closure;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\TestCase;

/**
 * docs/estimates.md held to the code, as docs/recurring.md is: each refusal its
 * tables give is asked of the pages and must be what they say, the six words an
 * estimate reads are the code's, each limit is its constant, each example is the
 * estimates fixture's, the names of buttons and pages are the pages' own, and
 * every address of estimates is told of.
 */
class EstimatesDocTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;

    /** What the guide has to say of each address, so that a new page cannot come without it. */
    private const TOLD_OF = [
        'sales.estimates' => '**Sales › Estimates** lists your drafts and every issued estimate',
        'sales.estimates.show' => "## An estimate's page",
        'sales.estimates.pdf' => '**Download PDF** and **Print**',
        'sales.estimates.drafts.create' => '**New estimate**',
        'sales.estimates.drafts.store' => '**Save draft**',
        'sales.estimates.drafts.edit' => 'Click a draft to go on with it.',
        'sales.estimates.drafts.update' => '**Update totals**',
        'sales.estimates.drafts.preview' => '**Preview PDF**',
        'sales.estimates.drafts.confirm' => 'The page says the number the estimate will take',
        'sales.estimates.drafts.issue' => '**Issue as EST-0001**',
        'sales.estimates.answer' => '**Record an answer**',
        'sales.estimates.answer.store' => '**Record the answer**',
        'sales.estimates.replace' => '**Replace**',
        'sales.estimates.copy' => '**Make an invoice**',
        'sales.estimates.copy.store' => '**Make the invoice draft**',
    ];

    public function test_every_address_of_estimates_is_told_of(): void
    {
        $names = array_values(array_filter(array_map(static fn ($route): string => (string) $route->getName(), iterator_to_array(Route::getRoutes()->getIterator(), false)), static fn (string $name): bool => $name === 'sales.estimates' || str_starts_with($name, 'sales.estimates.')));
        $this->assertEqualsCanonicalizing(array_keys(self::TOLD_OF), $names);

        foreach (self::TOLD_OF as $name => $words) {
            $this->assertStringContainsString($words, self::doc(), $name);
        }
    }

    /** @return array<string, array{0: int, 1: Closure(): TestResponse}> each refusal of the tables in their order, with the status it is answered with */
    private function attempts(): array
    {
        $line = fn (array $typed = []): array => $typed + ['item' => '', 'shown_item' => '', 'description' => 'Tuning', 'quantity' => '1', 'unit_price' => '165.00', 'account' => (string) $this->accountId('4010')];
        $issue = fn (array $typed): TestResponse => $this->post(route('sales.estimates.drafts.store'), $typed + [
            'action' => 'issue', 'form_key' => (string) Str::uuid(), 'contact' => (string) $this->customerIds['pinecrest'], 'estimate_date' => '2028-03-31', 'good_until' => '', 'introduction' => '', 'notes' => '', 'terms' => '', 'lines' => [1 => $line()],
        ]);
        $issued = fn (string $draft): TestResponse => $this->post(route('sales.estimates.drafts.issue', $this->drafts[$draft]), ['version' => (string) $this->drafts[$draft]->version]);
        $answer = fn (string $number, array $typed): TestResponse => $this->post(route('sales.estimates.answer.store', $this->numbered($number)), $typed + ['key' => md5((string) Str::uuid()), 'answer' => 'accepted', 'date' => '2028-03-31', 'note' => '']);
        $copy = fn (string $number, array $lines, ?string $key = null): TestResponse => $this->post(route('sales.estimates.copy.store', $this->numbered($number)), ['key' => $key ?? md5((string) Str::uuid()), 'lines' => $lines]);

        return [
            'nobody' => [422, fn () => $issue(['contact' => ''])],
            'retired' => [422, function () use ($issue): TestResponse {
                app(Contacts::class)->retire($this->customerIds['fennimore']);

                return $issue(['contact' => (string) $this->customerIds['fennimore']]);
            }],
            'no date' => [422, fn () => $issue(['estimate_date' => ''])],
            'good until' => [422, fn () => $issue(['good_until' => '2028-03-30'])],
            'no lines' => [422, fn () => $issue(['lines' => []])],
            'no description' => [422, fn () => $issue(['lines' => [1 => $line(['description' => ''])]])],
            'no quantity' => [422, fn () => $issue(['lines' => [1 => $line(['quantity' => '0'])]])],
            'no price' => [422, fn () => $issue(['lines' => [1 => $line(['unit_price' => ''])]])],
            'a retired account' => [422, function () use ($issue, $line): TestResponse {
                $account = app(ChartOfAccounts::class)->create(['code' => '4090', 'name' => 'Rentals', 'type' => 'income', 'subtype' => 'income']);
                app(ChartOfAccounts::class)->retire($account);

                return $issue(['lines' => [1 => $line(['account' => (string) $account->id])]]);
            }],
            'taxable below zero' => [422, fn () => $issue(['lines' => [1 => $line(), 2 => $line(['unit_price' => '-10.00', 'taxable' => '1'])]])],
            'no rate' => [422, fn () => $issue(['estimate_date' => '2025-12-31', 'lines' => [1 => $line(['taxable' => '1'])]])],
            'nothing in all' => [422, fn () => $issue(['lines' => [1 => $line(), 2 => $line(['unit_price' => '-165.00'])]])],
            'replaced already' => [422, fn () => $issued('late')],
            'a line is invoiced' => [422, fn () => $issued('waits')],
            'changed elsewhere' => [409, fn () => $this->post(route('sales.estimates.drafts.issue', $this->drafts['late']), ['version' => '9'])],
            'no pdf' => [422, function () use ($issue): TestResponse {
                $issue([])->assertRedirect();
                $this->pdfs->fails = true;
                $response = $this->post(route('sales.estimates.drafts.issue', EstimateDraft::query()->orderByDesc('id')->firstOrFail()), ['version' => '1']);
                $this->pdfs->fails = false;

                return $response;
            }],

            'an early answer' => [422, fn () => $answer('EST-0007', ['date' => '2028-03-19'])],
            'no day' => [422, fn () => $answer('EST-0007', ['date' => ''])],
            'no answer' => [422, fn () => $answer('EST-0007', ['answer' => ''])],
            'a long note' => [422, fn () => $answer('EST-0007', ['note' => str_repeat('a', EstimateAnswers::NOTE_LIMIT + 1)])],
            'an answer to a replaced one' => [422, fn () => $answer('EST-0001', [])],

            'no line' => [422, fn () => $copy('EST-0007', [])],
            'a line taken' => [422, fn () => $copy('EST-0002', ['2'])],
            'declined' => [422, fn () => $copy('EST-0003', ['1'])],
            'a copy of a replaced one' => [422, fn () => $copy('EST-0001', ['1'])],
            'no line of it' => [422, fn () => $copy('EST-0007', ['4'])],
            'an old form' => [422, fn () => $copy('EST-0007', ['1'], md5('an old form'))],
        ];
    }

    /** @var array<string, EstimateDraft> a draft that came too late, and one whose old estimate has an invoiced line */
    private array $drafts = [];

    /** @var InvoicePdfs&object{fails: bool} */
    private InvoicePdfs $pdfs;

    private function numbered(string $number): Estimate
    {
        return Estimate::query()->where('number', $number)->sole();
    }

    /** The fixture's books on March 31, 2028, and what the fixture's seven have no example of. */
    private function guideBooks(): void
    {
        $this->pdfs = new class(app(Branding::class)) extends InvoicePdfs
        {
            public bool $fails = false;

            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                return $this->fails ? throw new PdfException('It could not be made.') : 'A stand-in for '.hash('sha256', $html);
            }
        };
        $this->app->instance(InvoicePdfs::class, $this->pdfs);
        $this->replayLarkspurEstimates(before: function (array $event): void {
            // Started while each could still be replaced.
            if (in_array($event['key'], ['est-0002', 'copy-est-0002-whole'], true)) {
                $this->drafts[$event['key'] === 'est-0002' ? 'late' : 'waits'] = app(EstimateDrafts::class)->replacing($this->numbered($event['key'] === 'est-0002' ? 'EST-0001' : 'EST-0002'));
            }
        });
        $this->travelTo('2028-03-31 12:00:00');
        $this->post(route('sales.estimates.copy.store', $this->numbered('EST-0007')), ['key' => md5('an old form'), 'lines' => ['1']])->assertRedirect();
        app(InvoiceDrafts::class)->discard(InvoiceDraft::query()->orderByDesc('id')->firstOrFail());
    }

    /** @return array<string, int> what a refusal may not add to */
    private function written(): array
    {
        $rows = ['the next estimate' => (int) DB::table('sequences')->where('key', 'estimate')->value('next_number')];

        foreach (['estimates', 'estimate_lines', 'estimate_answers', 'estimate_invoicings', 'invoice_drafts', 'invoices', 'ledger_entries'] as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }

    public function test_every_refusal_in_the_tables_is_what_the_pages_say(): void
    {
        $this->guideBooks();
        $said = $this->saidInTheTables();
        $attempts = $this->attempts();
        $this->assertSameSize($said, $attempts, 'one attempt for each row, in the tables\' order');
        $written = $this->written();

        foreach (array_keys($attempts) as $index => $what) {
            [$status, $attempt] = $attempts[$what];
            $html = (string) $attempt()->assertStatus($status)->getContent();
            $this->assertStringContainsString($said[$index], $this->textOf($html, '//*[contains(@class, "error-summary") or contains(@class, "notice")]'), "{$what}: it is said as the reason");
        }

        $this->assertSame($written, $this->written(), 'nothing was issued, answered or copied, and no number was used');
    }

    public function test_the_six_words_the_limits_and_the_prefix_are_the_codes_own(): void
    {
        $doc = self::doc();
        $table = (string) strstr((string) strstr($doc, '| It reads | When |'), "\n\n", true);
        $words = [];

        foreach (array_slice(explode("\n", $table), 2) as $row) {
            array_push($words, ...preg_split('/, | or /', trim(explode('|', $row)[1])));
        }

        // In the order the code asks: the first that applies is the one.
        $this->assertSame(['Replaced', 'Accepted', 'Declined', 'Withdrawn', 'Out of date', 'Open'], $words);
        $this->assertEqualsCanonicalizing(array_map(static fn (EstimateState $state): string => ucfirst($state->value), EstimateState::cases()), $words);
        $this->assertStringContainsString('An estimate reads one of six words.', $doc);
        $this->assertStringContainsString('"The note is at most '.EstimateAnswers::NOTE_LIMIT.' characters."', $doc);
        $this->assertStringContainsString('the latest '.CustomerPage::LIST_LIMIT.', in a list of their own', $doc);
    }

    public function test_every_date_and_amount_is_the_fixtures_own(): void
    {
        $doc = self::doc();
        $expected = self::estimatesFixture('expected');
        $of = array_column($expected['estimates'], null, 'number');
        $dollars = static fn (int $cents): string => self::plainCents($cents);
        $on = static fn (string $day, string $number): array => $expected['estimates_by_day'][$day][$number];
        $charged = array_column(array_merge(...array_column($expected['invoices'], 'lines')), 'amount');

        foreach ([
            'EST-0006 is dated February 28, 2028 and was issued on March 7, when the rate had gone up from 8.25% to 8.5%: it shows 8.25%.',
            'EST-0005 was good until March 3, 2028, and the dance studio said yes on March 9.',
            "EST-0001, for {$dollars($of['EST-0001']['total'])}, was too dear for Pinecrest. EST-0002, with cheaper parts, for {$dollars($of['EST-0002']['total'])}, replaced it on February 7, 2028.",
            "The estimate for the dance studio, EST-0005, has labor of {$dollars($of['EST-0005']['at_the_end']['lines'][0]['amount'])}. The invoice charges 130.01,",
            "EST-0002, for {$dollars($of['EST-0002']['subtotal'])} before tax, was invoiced in two parts: on February 11, 2028 the parts, {$dollars($on('2028-02-11', 'EST-0002')['invoiced_so_far'])}, were on INV-1062 and {$dollars($on('2028-02-11', 'EST-0002')['rest'])} was left; on February 25 the labor was invoiced too and nothing was left.",
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $doc);
        }

        $this->assertSame(['2028-02-28', '2028-03-07', 82500, 85000], [$of['EST-0006']['estimate_date'], $of['EST-0006']['issued_on'], $of['EST-0006']['rate_millionths'], $of['EST-0007']['rate_millionths']]);
        $this->assertSame(['2028-03-03', 'EST-0001', '2028-02-07'], [$of['EST-0005']['good_until'], $of['EST-0002']['replaces'], $of['EST-0002']['issued_on']]);
        $this->assertContains('2028-03-09', array_column(array_filter($expected['estimate_answers'], static fn (array $answer): bool => $answer['estimate'] === 'EST-0005'), 'date'));
        $this->assertContains(13001, $charged);
        $this->assertSame('2028-02-25', array_column($expected['invoices'], 'issue_date', 'number')['INV-1064']);
        $this->assertSame([0, ['INV-1062'], ['INV-1064']], [$on('2028-02-28', 'EST-0002')['rest'], $on('2028-02-11', 'EST-0002')['lines'][1]['on'], $on('2028-02-28', 'EST-0002')['lines'][0]['on']]);
    }

    public function test_the_words_it_puts_in_bold_and_quotes_are_the_pages_own(): void
    {
        $this->guideBooks();
        $doc = self::doc();
        $open = $this->numbered('EST-0007');
        $new = EstimateDraft::query()->findOrFail(app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'estimate_date' => '2028-03-31', 'lines' => [['description' => 'Tuning', 'quantity' => '1', 'unit_price_minor' => 16500, 'account_id' => $this->accountId('4010')]]])->id);
        $nobodyYet = app(Contacts::class)->create(['name' => 'Nobody Yet', 'is_customer' => false]);
        $copied = app(EstimateCopies::class)->toInvoiceDraft($open, [1], false, md5('the guide'));

        // The page it is on => what the guide says is there.
        $pages = [
            [route('sales.estimates'), ['Estimates', 'Left, before tax', 'New estimate']],
            [route('sales.estimates.drafts.create'), ['Add a contact', 'Save draft', 'Update totals', 'Preview PDF', 'Issue']],
            [route('sales.estimates.drafts.edit', $new), ['Discard draft']],
            [route('sales.estimates.show', $open), ['Record an answer', 'Make an invoice', 'Replace', 'Download PDF', 'Print', 'Copy message']],
            [route('sales.estimates.answer', $open), ['Record the answer']],
            [route('sales.estimates.copy', $open), ['Make the invoice draft', 'Take a line again that is invoiced already']],
            [route('sales.customer', $this->customerIds['pinecrest']), ['New estimate', 'Estimates']],
            [route('sales.drafts.edit', $copied), ['Copied from']],
            [route('contacts.show', $nobodyYet), ['Change sales tax']],
            [route('sales.customers.edit', $nobodyYet), ['Tax-exempt', 'Up to 200 characters']],
            [route('contacts.show', $this->customerIds['pinecrest']), ['Change terms and tax']],
        ];

        foreach ($pages as [$url, $words]) {
            $this->assertPageSays((string) $this->get($url)->assertOk()->getContent(), ...$words);

            foreach ($words as $word) {
                $this->assertStringContainsStringIgnoringCase($word, $doc, $url);
            }
        }

        $this->get(route('sales.estimates.drafts.create'))->assertSee('<optgroup label="Not customers yet">', false);
        $this->assertStringContainsString('**Not customers yet**', $doc);

        // The question's button has the number, which is the guide's own example with a new install's.
        $this->assertPageSays((string) $this->get(route('sales.estimates.drafts.confirm', $new))->assertOk()->getContent(), 'Issue as EST-0008');
        $this->assertStringContainsString('"'.InvoicePdfs::ESTIMATE_TAX_SENTENCE.'"', $doc);
    }

    public function test_it_and_the_index_and_the_pages_beside_it_link_to_each_other(): void
    {
        foreach (['README.md' => 'docs/estimates.md', 'docs/README.md' => 'estimates.md', 'docs/accounting.md' => 'estimates.md', 'docs/invoicing.md' => 'estimates.md', 'docs/databases.md' => 'estimates.md'] as $page => $link) {
            $this->assertStringContainsString("]({$link}", (string) file_get_contents(base_path($page)), $page);
        }
    }

    /** Nothing of estimates has run on a server, so nothing may say it has. To be changed with the docs, by whoever reads the first run that passed. */
    public function test_no_page_says_that_estimates_ran_on_a_server(): void
    {
        $this->assertStringContainsString('nothing of estimates has run on MySQL or MariaDB yet', self::doc());
        $this->assertStringContainsString('All of it has been tested on SQLite only.', (string) strstr((string) file_get_contents(base_path('docs/databases.md')), "## Estimates' tables"));

        foreach (['mysql', 'mariadb'] as $pack) {
            $this->assertStringContainsString('Files `0014` to `0017`, for estimates, have never been run on a server', (string) file_get_contents(base_path("database/guards/{$pack}/README.md")));
        }
    }

    /** @return list<string> what each row of the refusals' tables quotes, in their order */
    private function saidInTheTables(): array
    {
        $said = [];

        foreach (array_slice(explode("| What | What it says | What to do |\n|---|---|---|\n", self::doc()), 1) as $table) {
            foreach (explode("\n", (string) strstr($table, "\n\n", true)) as $row) {
                $this->assertSame(1, preg_match('/^\| .+? \| "(.+)" \| [^|]*\|$/', $row, $found), $row);
                $said[] = $found[1];
            }
        }

        return $said;
    }

    private static function doc(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/estimates.md')));
    }

    private function textOf(string $html, string $path): string
    {
        $found = (new DOMXPath($this->loadHtml($html)))->query($path);

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn (\DOMNode $node): string => $node->textContent, iterator_to_array($found)))));
    }
}
