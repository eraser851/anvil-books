<?php

namespace Tests\Feature;

use Anvil\Core\ProductDefinition;
use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Settings > About: the version, the license, where the source code is (the
 * license asks that everyone who uses the app can find it), and the third-party
 * notices. Everyone who is signed in sees those. Only the owner sees the two
 * folders on the computer.
 *
 * The owner is the first account (see Anvil\Platform\Support\Owner), so these
 * tests save two accounts: id 1, the owner, and id 2.
 */
class AboutPageTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private const SOURCE = 'https://source.example.test/anvil/books';

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        config([
            'anvil.version' => '0.5.0',
            'anvil.source' => ['url' => self::SOURCE, 'version_url' => self::SOURCE.'/tree/v{version}'],
            'anvil.update.install_dir' => null,
        ]);

        $this->actingAs($this->owner);
    }

    /** @return array<string, string> the facts on the page: name => what it says, as one line */
    private function facts(string $html): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $facts = [];

        foreach ($xpath->query('//dl[@class="facts"]/dt') as $name) {
            $value = $xpath->query('following-sibling::dd[1]', $name)->item(0);
            $facts[trim($name->textContent)] = trim((string) preg_replace('/\s+/', ' ', $value->textContent));
        }

        return $facts;
    }

    public function test_the_owner_sees_the_version_the_license_the_source_and_both_folders(): void
    {
        $html = $this->get('/settings/about')->assertOk()->getContent();
        $facts = $this->facts($html);

        $this->assertSame(['Version', 'License', 'Source code', 'Data folder', 'Program folder'], array_keys($facts));

        $this->assertStringStartsWith('0.5.0 (pre-release)', $facts['Version']);
        $this->assertStringContainsString('This app never checks for updates by itself.', $facts['Version']);
        $this->assertStringStartsWith('GNU Affero General Public License, version 3 or later.', $facts['License']);
        $this->assertStringContainsString('It comes with no warranty.', $facts['License']);
        $this->assertStringStartsWith('The source code of this version', $facts['Source code']);
        $this->assertStringContainsString('nothing is sent from this app', $facts['Source code']);
        $this->assertStringStartsWith($this->dataDirectory(), $facts['Data folder']);
        $this->assertStringContainsString('An update never replaces it.', $facts['Data folder']);
        $this->assertStringContainsString('not in a synced or network folder', $facts['Data folder']);
        $this->assertStringStartsWith(base_path(), $facts['Program folder']);
        $this->assertStringContainsString('An update replaces it.', $facts['Program folder']);

        $this->assertStringContainsString('<h2 id="about-title">Anvil Books</h2>', $html);
        $this->assertStringContainsString('href="'.route('updates.show').'"', $html);
    }

    public function test_the_desktop_app_names_its_own_program_folder(): void
    {
        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.'program';
        config(['anvil.update.install_dir' => $folder]);

        $this->assertStringStartsWith($folder, $this->facts($this->get('/settings/about')->getContent())['Program folder']);
    }

    public function test_someone_who_is_not_the_owner_sees_the_page_without_the_folders_and_the_owners_links(): void
    {
        $this->actingAs($this->other);

        $html = $this->get('/settings/about')->assertOk()->getContent();
        $facts = $this->facts($html);

        $this->assertSame(['Version', 'License', 'Source code'], array_keys($facts));
        $this->assertSame('0.5.0 (pre-release) This app never checks for updates by itself.', $facts['Version']);

        $this->assertStringNotContainsString($this->dataDirectory(), $html);
        $this->assertStringNotContainsString(base_path(), $html);
        $this->assertStringNotContainsString(route('updates.show'), $html);
        $this->assertStringContainsString('Third-party notices', $html);
    }

    public function test_the_source_link_is_for_exactly_this_version_and_comes_from_the_product_definition(): void
    {
        $html = $this->get('/settings/about')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $link = $xpath->query('//dl[@class="facts"]//a[normalize-space()="The source code of this version"]');
        $this->assertSame(1, $link->length);
        $this->assertSame(self::SOURCE.'/tree/v0.5.0', $link->item(0)->getAttribute('href'));
        // Opening it tells the other site nothing about this one.
        $this->assertSame('noopener noreferrer', $link->item(0)->getAttribute('rel'));
        $this->assertSame('no-referrer', $link->item(0)->getAttribute('referrerpolicy'));
        $this->assertStringContainsString('for version 0.5.0', $html);

        // It is the only address on the page that leaves this site, and nothing is loaded from it.
        $outside = [];

        foreach ($xpath->query('//@href | //@src | //@action') as $attribute) {
            if (preg_match('~^(https?:)?//(?!localhost(:\d+)?(/|$))~', $attribute->value) === 1) {
                $outside[] = $attribute->nodeName.'='.$attribute->value;
            }
        }

        $this->assertSame(['href='.self::SOURCE.'/tree/v0.5.0'], $outside);

        // No page and no class names the project's address or a username: it is in product.json.
        foreach (['packages/platform/resources/views/settings/about.blade.php', 'packages/platform/src/Http/Controllers/AboutController.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('~https?://~', (string) file_get_contents(base_path($file)), $file.' holds an address');
        }

        $product = ProductDefinition::load(base_path('product.json'));
        $this->assertNotNull($product->sourceUrl, 'product.json names no source address');
        $this->assertStringContainsString('{version}', (string) $product->sourceVersionUrl);
    }

    public function test_a_copy_that_does_not_know_its_version_links_to_the_project_and_says_so(): void
    {
        config(['anvil.version' => null]);

        $html = $this->get('/settings/about')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $facts = $this->facts($html);

        $this->assertStringStartsWith('Not known.', $facts['Version']);
        $this->assertSame(self::SOURCE, $xpath->query('//dl[@class="facts"]//a[normalize-space()="The source code"]')->item(0)->getAttribute('href'));
        $this->assertStringNotContainsString('(pre-release)', $html);
    }

    public function test_a_product_that_names_no_source_address_says_where_the_source_is_instead_of_linking(): void
    {
        config(['anvil.source' => ['url' => null, 'version_url' => null]]);

        $html = $this->get('/settings/about')->assertOk()->getContent();

        $this->assertStringContainsString('The program folder holds the source code of this version', $this->facts($html)['Source code']);
        $this->assertStrictMarkup($html, 'About with no source address');
    }

    public function test_the_license_link_opens_the_license_text_that_comes_with_the_app(): void
    {
        $html = $this->get('/settings/about')->assertOk()->getContent();

        $this->assertStringContainsString('<a href="'.route('about.license').'">Read the license</a>', $html);

        $response = $this->get('/settings/about/license')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(file_get_contents(base_path('LICENSE')), $response->getContent());
        $this->assertStringContainsString('GNU AFFERO GENERAL PUBLIC LICENSE', $response->getContent());
    }

    public function test_the_notices_show_the_main_parts_and_link_to_the_full_text_when_the_app_has_it(): void
    {
        $html = $this->get('/settings/about')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $rows = [];

        foreach ($xpath->query('//section[@aria-labelledby="notices-title"]//tbody/tr') as $row) {
            $cells = $xpath->query('./td', $row);
            $rows[trim($cells->item(0)->textContent)] = trim($cells->item(1)->textContent);
        }

        $this->assertSame('MIT', $rows['Laravel framework'] ?? null);
        $this->assertSame('MIT', $rows['FrankenPHP'] ?? null);
        $this->assertSame('Apache 2.0', $rows['Caddy'] ?? null);
        $this->assertSame('PHP License 3.01', $rows['PHP'] ?? null);
        $this->assertSame('SIL Open Font License 1.1', $rows['Inter, Montserrat, Source Serif 4, JetBrains Mono, Atkinson Hyperlegible Next (fonts)'] ?? null);

        // This copy has no notices file (a checkout): the page says which file a release carries, and links to nothing.
        $this->assertStringNotContainsString(route('about.notices'), $html);
        $this->assertStringContainsString('anvil-books-0.5.0-THIRD-PARTY-NOTICES.txt', $html);
        $this->get('/settings/about/notices')->assertNotFound();

        // A copy that has the file links to it and serves it as plain text.
        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'THIRD-PARTY-NOTICES.txt';
        file_put_contents($file, "Third-party notices\n\nA part, and its license text.\n");
        config(['anvil.notices_file' => $file]);

        $html = $this->get('/settings/about')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="'.route('about.notices').'">Every part and its full license text</a>', $html);

        $response = $this->get('/settings/about/notices')->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame("Third-party notices\n\nA part, and its license text.\n", $response->getContent());
    }

    public function test_about_is_the_last_link_in_the_settings_list_for_everyone_and_marks_itself(): void
    {
        foreach ([$this->owner, $this->other] as $person) {
            $this->actingAs($person);

            $xpath = new DOMXPath($this->loadHtml($this->get('/settings/about')->assertOk()->getContent()));
            $links = $xpath->query('//nav[@aria-label="Settings"]//a');
            $last = $links->item($links->length - 1);

            $this->assertSame('About', trim($last->textContent));
            $this->assertSame(route('about.show'), $last->getAttribute('href'));
            $this->assertSame('page', $last->getAttribute('aria-current'));

            // The rail's Settings opens About, as the mockups draw it, and is current on it.
            $main = $xpath->query('//nav[@aria-label="Main"]//a');
            $settings = $main->item($main->length - 1);
            $this->assertSame('Settings', trim($settings->textContent));
            $this->assertSame(route('about.show'), $settings->getAttribute('href'));
            $this->assertSame('page', $settings->getAttribute('aria-current'));
        }
    }

    public function test_the_page_is_clean_and_needs_a_sign_in(): void
    {
        $this->assertStrictMarkupButForTheSourceLink($this->get('/settings/about')->assertOk()->getContent());

        auth()->logout();

        $this->get('/settings/about')->assertRedirect(route('login'));
        $this->get('/settings/about/license')->assertRedirect(route('login'));
        $this->get('/settings/about/notices')->assertRedirect(route('login'));
    }

    /** The strict-markup rules, with the one address that may leave the site taken out first. */
    private function assertStrictMarkupButForTheSourceLink(string $html): void
    {
        $this->assertSame(1, substr_count($html, 'href="'.self::SOURCE.'/tree/v0.5.0"'));

        $this->assertStrictMarkup(str_replace('href="'.self::SOURCE.'/tree/v0.5.0"', 'href="/source"', $html), 'Settings > About');
    }
}
