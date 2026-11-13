<?php

namespace Tests\Feature;

use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Carbon\CarbonImmutable;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The header on a phone (up to 1050 px, where the sidebar is a block above the
 * page). Theme, Mode and Sign out fold into one menu, "Theme and account": a plain
 * <details>, so it opens and closes with no JavaScript, and it opens in place.
 * The page links stay in sight. A backup that is fine is said inside the menu; one
 * that failed or is overdue stays in sight, one line under the links.
 *
 * Above 1050 px nothing changes: the sidebar keeps its footer, and the menu is
 * not shown. Which of the two shows is the stylesheet's job (see the last test);
 * what each holds is checked here.
 */
class PhoneHeaderTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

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

        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'America/Chicago']);
        config(['anvil.backup.schedule' => true, 'anvil.backup.time' => '02:30', 'anvil.backup.timezone' => null]);

        $this->actingAs($this->owner);
    }

    private function page(string $address = '/'): DOMXPath
    {
        return new DOMXPath($this->loadHtml($this->get($address)->assertOk()->getContent()));
    }

    private function backupRun(string $at, string $status): void
    {
        app(BackupRuns::class)->record(['at' => $at, 'trigger' => 'scheduled', 'status' => $status, 'file' => null, 'bytes' => null, 'error' => $status === 'failed' ? 'The backups folder could not be written to.' : null]);
    }

    /** @return list<string> */
    private function values(DOMXPath $xpath, string $query): array
    {
        $values = [];

        foreach ($xpath->query($query) as $node) {
            $values[] = $node instanceof DOMElement && $node->hasAttribute('value') ? $node->getAttribute('value') : trim($node->textContent);
        }

        return $values;
    }

    public function test_the_menu_is_a_closed_disclosure_named_theme_and_account_between_the_name_and_the_links(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $menu = $xpath->query('//aside[@class="sidebar"]/details[@class="phone-menu"]');
        $this->assertSame(1, $menu->length, 'the sidebar has no phone menu');
        $this->assertFalse($menu->item(0)->hasAttribute('open'), 'the menu starts closed');
        $this->assertSame('Theme and account', trim($xpath->query('./summary', $menu->item(0))->item(0)->textContent));

        // The name, then the menu, then the links, then the footer the wide screen shows.
        $order = [];

        foreach ($xpath->query('//aside[@class="sidebar"]/*') as $child) {
            $order[] = $child->nodeName.'.'.$child->getAttribute('class');
        }

        $this->assertSame(['a.brand', 'details.phone-menu', 'nav.main-nav', 'div.sidebar-footer'], $order);

        // It needs no script: nothing on it asks for one.
        foreach ($menu->item(0)->attributes as $attribute) {
            $this->assertSame('class', $attribute->name);
        }

        $this->assertStrictMarkup($html, 'a page with the phone menu');
    }

    public function test_the_menu_holds_theme_mode_and_sign_out_as_the_footer_does(): void
    {
        $xpath = $this->page();
        $panel = '//details[@class="phone-menu"]/div[@class="phone-menu-panel"]';

        // The same themes, under a label of its own.
        $this->assertSame('Theme', trim($xpath->query($panel.'//label[@for="palette-select-phone"]')->item(0)->textContent));
        $this->assertSame(
            $this->values($xpath, '//div[@class="sidebar-footer"]//select[@id="palette-select"][@data-palette-select]/option'),
            $this->values($xpath, $panel.'//select[@id="palette-select-phone"][@data-palette-select]/option'),
        );
        $this->assertContains('harbor', $this->values($xpath, $panel.'//select/option[@selected]'));

        // The same Mode button.
        $mode = $xpath->query($panel.'/button[@type="button"][@data-theme-toggle]');
        $this->assertSame(1, $mode->length);
        $this->assertSame(
            $xpath->query('//div[@class="sidebar-footer"]/button[@data-theme-toggle]')->item(0)->getAttribute('aria-label'),
            $mode->item(0)->getAttribute('aria-label'),
        );
        $this->assertSame(1, $xpath->query('.//span[@data-theme-label]', $mode->item(0))->length);

        // Sign out is an ordinary form, with the token.
        $form = $xpath->query($panel.'/form[@method="post"]');
        $this->assertSame(1, $form->length);
        $this->assertSame(route('logout'), $form->item(0)->getAttribute('action'));
        $this->assertSame(1, $xpath->query('.//input[@type="hidden"][@name="_token"]', $form->item(0))->length);
        $this->assertSame('Signed in as Olive Owner', trim($xpath->query('.//p[@class="signed-in"]', $form->item(0))->item(0)->textContent));
        $this->assertSame('Sign out', trim($xpath->query('.//button[@type="submit"]', $form->item(0))->item(0)->textContent));

        // No id is used twice.
        $ids = $this->values($xpath, '//@id');
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_dark_only_theme_switches_the_menus_mode_button_off_too(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'hearth'])->get('/')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $mode = $xpath->query('//div[@class="phone-menu-panel"]/button[@data-theme-toggle]')->item(0);

        $this->assertTrue($mode->hasAttribute('disabled'));
        $this->assertSame('Color mode: dark. Hearth is dark only.', $mode->getAttribute('aria-label'));
    }

    public function test_a_backup_that_is_fine_is_said_inside_the_menu_and_not_under_the_links(): void
    {
        // 11 p.m. on November 10 in Chicago; the backup was at 9:12 p.m.
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-11T03:12:00Z', 'verified');

        $xpath = $this->page();

        $this->assertSame(['Backed up today at 9:12 PM'], $this->values($xpath, '//div[@class="phone-menu-panel"]/p[@class="sidebar-status"]'));
        $this->assertSame(['Backed up today at 9:12 PM'], $this->values($xpath, '//div[@class="sidebar-footer"]/p[@class="sidebar-status"]'));
        $this->assertSame(0, $xpath->query('//*[contains(@class, "phone-alert")]')->length);
    }

    public function test_a_backup_that_failed_stays_in_sight_under_the_links_and_is_not_folded_away(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-10T08:30:00Z', 'failed');

        $xpath = $this->page();

        $alert = $xpath->query('//aside[@class="sidebar"]/nav[@class="main-nav"]/following-sibling::p[@class="sidebar-status phone-alert"]');
        $this->assertSame(1, $alert->length, 'the line that needs attention is not under the links');

        $link = $xpath->query('./a[@class="is-danger"]', $alert->item(0));
        $this->assertSame('Backup failed Nov 10', trim($link->item(0)->textContent));
        $this->assertSame('/settings/backups', $link->item(0)->getAttribute('href'));

        $this->assertSame(0, $xpath->query('//div[@class="phone-menu-panel"]/p[contains(@class, "sidebar-status")]')->length, 'the line is also folded into the menu');

        // The wide screen's footer says it as before.
        $this->assertSame(['Backup failed Nov 10'], $this->values($xpath, '//div[@class="sidebar-footer"]/p[@class="sidebar-status"]/a[@class="is-danger"]'));
    }

    public function test_a_backup_that_is_overdue_stays_in_sight_too(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-01T08:30:00Z', 'verified');

        $xpath = $this->page();

        $this->assertSame(['Last backup 9 days ago'], $this->values($xpath, '//p[@class="sidebar-status phone-alert"]/a[@class="is-warning"]'));
        $this->assertSame(0, $xpath->query('//div[@class="phone-menu-panel"]/p[contains(@class, "sidebar-status")]')->length);
    }

    public function test_someone_who_may_not_manage_backups_has_the_menu_and_no_backup_line(): void
    {
        $this->actingAs($this->other);
        $this->backupRun('2026-11-10T08:30:00Z', 'failed');

        $xpath = $this->page();

        $this->assertSame(1, $xpath->query('//details[@class="phone-menu"]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class, "sidebar-status")]')->length);
        $this->assertSame('Signed in as Sam Second', trim($xpath->query('//div[@class="phone-menu-panel"]//p[@class="signed-in"]')->item(0)->textContent));
    }

    public function test_the_stylesheet_shows_the_menu_up_to_1050_px_and_the_footer_above_it(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path('packages/ui/resources/css/shell.css')));

        // Outside any width rule the menu is not shown.
        $this->assertMatchesRegularExpression('/^\.phone-menu\s*\{\s*display:\s*none;\s*\}/m', $css);

        $this->assertSame(1, preg_match('/@media \(max-width: 1050px\) \{(.*?)\n\}\n/s', $css, $narrow), 'no rules for 1050 px and under');
        $narrow = $narrow[1];

        $this->assertMatchesRegularExpression('/\.sidebar > \.phone-menu\s*\{[^}]*display:\s*block;/', $narrow);
        $this->assertMatchesRegularExpression('/\.sidebar > \.sidebar-footer\s*\{\s*display:\s*none;\s*\}/', $narrow);
        $this->assertMatchesRegularExpression('/\.main-nav \.nav-label\s*\{\s*display:\s*none;\s*\}/', $narrow, 'the small "Workspace" label stays on a phone');
        // The links stay in sight: nothing hides the navigation.
        $this->assertDoesNotMatchRegularExpression('/\.main-nav\s*\{[^}]*display:\s*none/', $narrow);
        // The arrow on the button is drawn by the stylesheet, and the browser's own marker is taken away.
        $this->assertStringContainsString('.phone-menu > summary::-webkit-details-marker', $narrow);
        $this->assertStringContainsString('list-style: none;', $narrow);

        // Above 1050 px the line that needs attention is already in the footer.
        $this->assertMatchesRegularExpression('/@media \(min-width: 1051px\) \{\s*\.sidebar > \.phone-alert\s*\{\s*display:\s*none;\s*\}\s*\}/', $css);
    }
}
