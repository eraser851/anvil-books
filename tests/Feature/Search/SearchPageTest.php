<?php

namespace Tests\Feature\Search;

use Anvil\Platform\SettingsStore;
use Anvil\Ui\TopSearch;
use App\Models\User;
use App\Search\SearchText;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsBills;
use Tests\Support\SnapshotsBooks;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * The search page (mockups/books-0.14: BM387 to BM392) and the box in the top
 * line of every other page: what each says, who has it, and what anyone may
 * type or send. What is found is SearchTest's and LarkspurSearchTest's.
 */
class SearchPageTest extends TestCase
{
    use ReadsBookPages;
    use RecordsBills;
    use RunsOnEngines;
    use SnapshotsBooks;
    use WatchesWrites;

    private const EMPTY = 'Search looks at numbers, check numbers, names, memos, line descriptions, the reason for a void and exact amounts. Try fewer words, the full amount (such as 412.50), or a name.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** @param array<string, mixed> $ask */
    private function page(array $ask, int $status = 200): string
    {
        $html = (string) $this->get('/search?'.http_build_query($ask))->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, json_encode($ask, JSON_INVALID_UTF8_SUBSTITUTE));

        return $html;
    }

    private function read(string $html): DOMXPath
    {
        return new DOMXPath($this->loadHtml($html));
    }

    private static function text(?DOMElement $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $node?->textContent));
    }

    private function in(DOMXPath $page, string $path): ?DOMElement
    {
        $node = $page->query($path)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    public function test_an_empty_box_is_the_box_and_nothing_else(): void
    {
        foreach ([[], ['q' => ''], ['q' => '   '], ['q' => '', 'from' => '2027-05-09', 'to' => '2027-05-01'], ['q' => ['a', 'b']]] as $ask) {
            $page = $this->read($this->page($ask));
            $this->assertSame('Search', self::text($this->in($page, '//h1')));
            $this->assertSame(1, $page->query('//main//form')->length);
            $this->assertSame(0, $page->query('//main//*[@role="status" or @role="alert" or self::section or self::table]')->length);
        }

        $this->assertSame(['Search for', 'From (optional)', 'To (optional)'], array_map(static fn (DOMElement $label): string => self::text($label), iterator_to_array($page->query('//main//form//label'), false)));
        $this->assertStringContainsString('<title>Search', $this->page([]));
    }

    public function test_what_is_found_links_to_where_it_is_seen_and_what_is_not_found_says_what_is_looked_at(): void
    {
        $bill = $this->recordBill($this->billForm(['number' => 'KP-31', 'memo' => 'Spring order']), 'a bill');
        $payment = $this->payBills($this->billPaymentForm(['reference' => '1201'], [[$bill, 5000]]), 'its payment');
        $this->voidIt($payment);

        $html = $this->page(['q' => '50.00']);
        $page = $this->read($html);
        $this->assertSame('2 results for “50.00”.', self::text($this->in($page, '//main//*[@role="status"]')));
        $this->assertSame(['Bills found', 'Bill payments found'], array_map(static fn (DOMElement $caption): string => self::text($caption), iterator_to_array($page->query('//caption'), false)));
        $this->assertSame([route('expenses.bills.show', $bill), route('expenses.bills.payments.show', $payment)], array_map(static fn (DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($page->query('//td[@class="lead"]/a'), false)));
        $this->assertPageSays($html, 'Bill 1 Their number KP-31', 'Bill payment 1 Void', 'Check 1201, paid Bill 1', 'Total 50.00');
        $this->assertSame(0, $page->query('//main//a[.="All dates"]')->length);

        // Each link opens.
        foreach ($page->query('//td[@class="lead"]/a') as $link) {
            $this->get($link->getAttribute('href'))->assertOk();
        }

        $html = $this->page(['q' => '50.00', 'from' => '2028-01-01']);
        $this->assertPageSays($html, 'Nothing matches “50.00” from January 1, 2028.', self::EMPTY);
        $this->assertSame(url('/search?q=50.00'), $this->in($this->read($html), '//main//a[.="All dates"]')?->getAttribute('href'));
        $this->assertPageSays($this->page(['q' => '50.00', 'to' => '2026-01-31']), 'Nothing matches “50.00” to January 31, 2026.');

        // One contact, and no document.
        $this->assertPageSays($this->page(['q' => 'Corliss', 'to' => '2026-01-01']), 'Nothing matches');
        DB::table('contacts')->insert(['name' => 'Quill & Sons', 'is_customer' => false, 'is_vendor' => false, 'created_at' => now(), 'updated_at' => now()]);
        $html = $this->page(['q' => 'quill']);
        $this->assertPageSays($html, '1 contact for “quill”.', 'Quill & Sons: contact');
        $this->assertStringContainsString(route('contacts.show', (int) DB::table('contacts')->where('name', 'Quill & Sons')->value('id')), $html);
    }

    public function test_dates_that_cannot_be_searched_are_said_at_their_field_and_nothing_is_searched(): void
    {
        $sentence = '"From" is after "To": May 9, 2027 comes after May 1, 2027. Choose a first date on or before the last.';
        $html = $this->page(['q' => 'keyline', 'from' => '2027-05-09', 'to' => '2027-05-01'], 422);
        $page = $this->read($html);

        $this->assertSame($sentence, self::text($this->in($page, '//p[@id="s-from-error"]')));
        $from = $this->in($page, '//input[@id="s-from"]');
        $this->assertSame(['true', 's-from-error', '2027-05-09'], [$from?->getAttribute('aria-invalid'), $from?->getAttribute('aria-describedby'), $from?->getAttribute('value')]);
        $this->assertSame('#s-from', $this->in($page, '//div[@role="alert"]//a')?->getAttribute('href'));
        $this->assertSame('keyline', $this->in($page, '//input[@id="s-q"]')?->getAttribute('value'));
        $this->assertSame(0, $page->query('//main//section | //main//*[@role="status"]')->length);

        $this->assertPageSays($this->page(['q' => 'keyline', 'from' => 'soon'], 422), '"From" isn\'t a date Anvil Books can read.');
        $this->assertPageSays($this->page(['q' => 'keyline', 'to' => '2027-02-30'], 422), '"To" isn\'t a date Anvil Books can read.');
        $this->page(['q' => 'keyline', 'from' => ['2027-05-09'], 'to' => ['x' => 'y']]);
    }

    public function test_the_pages_keep_the_search_and_a_page_past_the_end_is_the_last(): void
    {
        for ($i = 1; $i <= 27; $i++) {
            $this->recordExpense($this->expenseForm(['memo' => 'Rosin & cloth']), "rosin {$i}");
        }

        $ask = ['q' => 'rosin & cloth', 'from' => '2027-05-01'];
        $html = $this->page($ask);
        $this->assertPageSays($html, '27 results for “rosin & cloth” from May 1, 2027. Showing 1 to 25.', 'Results 1 to 25 of 27.', '25 of 27 on this page');
        $page = $this->read($html);
        $this->assertSame(['Page 2' => url('/search?'.http_build_query($ask + ['page' => 2], encoding_type: PHP_QUERY_RFC3986))], $this->pagesOf($page));

        foreach (['2', '99', '99999999999999999999999'] as $number) {
            $html = $this->page($ask + ['page' => $number]);
            $this->assertPageSays($html, 'Showing 26 to 27.', '2 of 27 on this page');
            $this->assertSame(['Page 1'], array_keys($this->pagesOf($this->read($html))));
        }

        foreach (['0', '-1', 'x', '', ['2']] as $number) {
            $this->assertPageSays($this->page($ask + ['page' => $number]), 'Showing 1 to 25.');
        }
    }

    /** @return array<string, string> */
    private function pagesOf(DOMXPath $page): array
    {
        $links = [];

        foreach ($page->query('//nav[@class="pager"]//a') as $link) {
            $links[self::text($link)] = $link->getAttribute('href');
        }

        return $links;
    }

    /** @return array<string, array{mixed, string}> what is sent, and what the box then holds */
    public static function hostile(): array
    {
        return [
            'markup' => ['"><script>alert(1)</script>', '"><script>alert(1)</script>'],
            'an attribute' => ['" autofocus onfocus="alert(1)', '" autofocus onfocus="alert(1)'],
            'a template' => ['{{ 7*7 }} @php', '{{ 7*7 }} @php'],
            'an entity' => ['&lt;b&gt; &amp;', '&lt;b&gt; &amp;'],
            'bytes that are no text' => ["ab\xC3\x28\xFF", "ab\u{FFFD}(\u{FFFD}"],
            'zero bytes and line breaks' => ["a\0b\r\nc", 'a b c'],
            'a query' => ["' union select password from users --", "' union select password from users --"],
            'text that runs the other way' => ["\u{202E}abc", "\u{202E}abc"],
        ];
    }

    #[DataProvider('hostile')]
    public function test_whatever_is_typed_is_shown_as_text(mixed $typed, string $shown): void
    {
        $html = $this->page(['q' => $typed]);
        $page = $this->read($html);

        $this->assertSame($shown, $this->in($page, '//input[@id="s-q"]')?->getAttribute('value'));
        $this->assertSame("Nothing matches “{$shown}”.", self::text($this->in($page, '//section//strong')));
        $this->assertSame(0, $page->query('//main//script | //main//b | //*[@autofocus]')->length);
        $this->assertStringNotContainsString('<script>alert', $html);
    }

    public function test_a_text_that_is_too_long_is_said_at_the_box_and_its_beginning_stays_there(): void
    {
        $this->assertPageSays($this->page(['q' => str_repeat('a', SearchText::LIMIT)]), 'Nothing matches');

        $page = $this->read($this->page(['q' => str_repeat('é', SearchText::LIMIT).'tail'], 422));
        $this->assertSame('That is longer than 200 characters. The first 200 are in the box. Search for fewer words.', self::text($this->in($page, '//p[@id="s-q-error"]')));
        $this->assertSame(str_repeat('é', SearchText::LIMIT), $this->in($page, '//input[@id="s-q"]')?->getAttribute('value'));
        $this->assertSame('s-q-error', $this->in($page, '//input[@id="s-q"]')?->getAttribute('aria-describedby'));
    }

    public function test_only_who_may_see_the_books_searches_them_and_has_the_box(): void
    {
        $box = '<form class="top-search"';
        $this->assertStringContainsString($box, (string) $this->get('/')->assertOk()->getContent());

        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $this->get('/search?q=keyline')->assertForbidden();
        $this->assertStringNotContainsString($box, (string) $this->get('/')->assertOk()->getContent());

        auth()->logout();
        $this->get('/search?q=keyline')->assertRedirect(route('login'));
        $this->assertStringNotContainsString($box, (string) $this->get('/login')->assertOk()->getContent());
    }

    public function test_every_page_but_the_search_has_the_box_and_it_asks_for_no_script(): void
    {
        foreach (['/', '/journal', '/expenses', '/contacts', '/settings/appearance'] as $address) {
            $page = $this->read((string) $this->get($address)->assertOk()->getContent());
            $form = $this->in($page, '//header[@class="top-line"]/form[@role="search"]');
            $this->assertSame(['get', url('/search')], [$form?->getAttribute('method'), $form?->getAttribute('action')], $address);
            $this->assertSame('Search the books', self::text($this->in($page, '//label[@for="top-q"]')));
            $this->assertSame(1, $page->query('//header//form[@role="search"]//input')->length, 'one field, and no token');
            $this->assertSame('q', $this->in($page, '//input[@id="top-q"]')?->getAttribute('name'));
            $this->assertSame('Search', self::text($this->in($page, '//header//form[@role="search"]/button[@type="submit"]')));
            $this->assertSame(0, $page->query('//form[@role="search"]//@*[starts-with(name(), "data-")]')->length);
        }

        $this->assertSame(0, $this->read($this->page(['q' => 'keyline']))->query('//form[@class="top-search"]')->length);
        $this->assertSame(0, $this->read($this->page(['q' => 'keyline', 'from' => 'x'], 422))->query('//form[@class="top-search"]')->length);

        // An error page has no top line, and paper leaves it out.
        $this->assertStringNotContainsString('role="search"', (string) $this->get('/no-such-page')->assertNotFound()->getContent());
        $this->assertStringNotContainsString('role="search"', (string) $this->get('/journal/999999')->assertNotFound()->getContent());
        $this->assertMatchesRegularExpression('/@media print \{.*\.top-line,[^{}]*\{\s*display: none/s', (string) file_get_contents(base_path('packages/ui/resources/css/print.css')));
    }

    /** A product that names no search (Anvil Keep) has the top line as it was, to the byte. */
    public function test_without_a_search_the_top_line_is_as_it_was(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Larkspur Piano Service']]);
        $with = (string) $this->get('/journal')->assertOk()->getContent();
        config(['anvil.search' => null]);
        $without = (string) $this->get('/journal')->assertOk()->getContent();

        $this->assertNull(TopSearch::here());
        $this->assertStringNotContainsString('top-search', $without);
        $this->assertSame($without, (string) preg_replace('~\s*<form class="top-search".*?</form>\s*(?=<div class="utilities">)~s', "\n".str_repeat(' ', 16)."\n".str_repeat(' ', 16), $with));

        // And its defaults name none.
        $this->assertNull((require base_path('packages/ui/config/anvil.php'))['search']);
    }

    public function test_opening_a_search_writes_nothing_and_leaves_what_was_typed_in_no_log(): void
    {
        $this->recordBill($this->billForm(['memo' => 'Spring order']), 'a bill');
        $rows = $this->everyRow();
        $files = $this->filesKept();
        $logged = [];
        Log::listen(static function ($message) use (&$logged): void {
            $logged[] = $message->message;
        });

        $this->assertSame([], $this->writesOf(function (): void {
            foreach ([['q' => 'spring'], ['q' => '50.00', 'from' => '2027-05-01'], ['q' => 'nothing at all'], ['q' => 'spring', 'from' => '2027-05-09', 'to' => '2027-05-01']] as $ask) {
                $this->get('/search?'.http_build_query($ask));
            }
        }));
        $this->assertSame([$rows, $files, []], [$this->everyRow(), $this->filesKept(), $logged]);
    }
}
