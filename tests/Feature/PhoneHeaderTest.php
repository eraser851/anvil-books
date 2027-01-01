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
 * The page on a phone (up to 760 px), as the 0.6 mockups draw it: the rail is not
 * shown, and the top line starts with a menu, a plain <details> named after the
 * product, so it opens and closes with no JavaScript and opens in place. It holds
 * the same links and who is signed in. Theme, Mode, Lock now and Sign out stay in
 * sight as buttons in the top line, at every width. A backup that is fine is said
 * inside the menu (and in the rail); one that failed or is overdue stays in sight,
 * one line under the top line.
 *
 * Above 760 px the rail keeps its foot, and the menu is not shown. Which of the two
 * shows is the stylesheet's job (see the last test); what each holds is checked here.
 */ class PhoneHeaderTest extends TestCase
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

    public function test_the_menu_is_a_closed_disclosure_named_after_the_product_at_the_start_of_the_top_line(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $menu = $xpath->query('//div[@class="page-wrap"]/header[@class="top-line"]/details[@class="phone-menu"]');
        $this->assertSame(1, $menu->length, 'the top line has no phone menu');
        $this->assertFalse($menu->item(0)->hasAttribute('open'), 'the menu starts closed');
        $this->assertSame(config('anvil.name').': menu', trim($xpath->query('./summary', $menu->item(0))->item(0)->textContent));

        // The menu, then the business's name, the search box, then the buttons.
        $order = [];

        foreach ($xpath->query('//header[@class="top-line"]/*') as $child) {
            $order[] = $child->nodeName.'.'.$child->getAttribute('class');
        }

        $this->assertSame(['details.phone-menu', 'p.organization', 'form.top-search', 'div.utilities'], $order);

        // The rail: the name, the links, then who is signed in.
        $order = [];

        foreach ($xpath->query('//aside[@class="sidebar"]/*') as $child) {
            $order[] = $child->nodeName.'.'.$child->getAttribute('class');
        }

        $this->assertSame(['a.brand', 'nav.main-nav', 'div.sidebar-footer'], $order);

        // It needs no script: nothing on it asks for one.
        foreach ($menu->item(0)->attributes as $attribute) {
            $this->assertSame('class', $attribute->name);
        }

        $this->assertStrictMarkup($html, 'a page with the phone menu');
    }

    public function test_the_menu_holds_the_links_and_who_is_signed_in_and_the_buttons_stay_in_the_top_line(): void
    {
        $xpath = $this->page();
        $panel = '//details[@class="phone-menu"]/div[@class="phone-menu-panel"]';

        // The same links as the rail.
        $this->assertSame(
            $this->values($xpath, '//aside[@class="sidebar"]/nav[@class="main-nav"]//a'),
            $this->values($xpath, $panel.'/nav[@class="main-nav"]//a'),
        );
        $this->assertSame('Signed in as Olive Owner', trim($xpath->query($panel.'//p[@class="signed-in"]')->item(0)->textContent));
        $this->assertSame('Owner', trim($xpath->query($panel.'//p[@class="user-role"]')->item(0)->textContent));

        // The theme list, once, under a label of its own.
        $utilities = '//header[@class="top-line"]/div[@class="utilities"]';
        $this->assertSame('Theme', trim($xpath->query($utilities.'//label[@for="palette-select"]')->item(0)->textContent));
        $this->assertSame(1, $xpath->query('//select[@data-palette-select]')->length);
        $this->assertContains('harbor', $this->values($xpath, $utilities.'//select/option[@selected]'));

        // The Mode button.
        $mode = $xpath->query($utilities.'/button[@type="button"][@data-theme-toggle]');
        $this->assertSame(1, $mode->length);
        $this->assertSame(1, $xpath->query('.//span[@data-theme-label]', $mode->item(0))->length);

        // Sign out is an ordinary form, with the token.
        $form = $xpath->query($utilities.'/form[@method="post"][@class="sign-out"]');
        $this->assertSame(1, $form->length);
        $this->assertSame(route('logout'), $form->item(0)->getAttribute('action'));
        $this->assertSame(1, $xpath->query('.//input[@type="hidden"][@name="_token"]', $form->item(0))->length);
        $this->assertSame('Sign out', trim($xpath->query('.//button[@type="submit"]', $form->item(0))->item(0)->textContent));

        // No id is used twice.
        $ids = $this->values($xpath, '//@id');
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_dark_only_theme_switches_the_mode_button_off(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'hearth'])->get('/')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $mode = $xpath->query('//div[@class="utilities"]/button[@data-theme-toggle]')->item(0);

        $this->assertTrue($mode->hasAttribute('disabled'));
        $this->assertSame('Color mode: dark. Hearth is dark only.', $mode->getAttribute('aria-label'));
    }

    public function test_a_backup_that_is_fine_is_said_inside_the_menu_and_not_under_the_top_line(): void
    {
        // 11 p.m. on November 10 in Chicago; the backup was at 9:12 p.m.
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-11T03:12:00Z', 'verified');

        $xpath = $this->page();

        $this->assertSame(['Backed up today at 9:12 PM'], $this->values($xpath, '//div[@class="phone-menu-panel"]//p[@class="sidebar-status"]'));
        $this->assertSame(['Backed up today at 9:12 PM'], $this->values($xpath, '//div[@class="sidebar-footer"]//p[@class="sidebar-status"]'));
        $this->assertSame(0, $xpath->query('//*[contains(@class, "phone-alert")]')->length);
    }

    public function test_a_backup_that_failed_stays_in_sight_under_the_top_line(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-10T08:30:00Z', 'failed');

        $xpath = $this->page();

        $alert = $xpath->query('//div[@class="page-wrap"]/header[@class="top-line"]/following-sibling::aside[@class="phone-alert"][@aria-label="Backups"]/p[@class="sidebar-status"]');
        $this->assertSame(1, $alert->length, 'the line that needs attention is not under the top line');

        $link = $xpath->query('./a[@class="is-danger"]', $alert->item(0));
        $this->assertSame('Backup failed Nov 10', trim($link->item(0)->textContent));
        $this->assertSame('/settings/backups', $link->item(0)->getAttribute('href'));

        // The rail's foot says it as before.
        $this->assertSame(['Backup failed Nov 10'], $this->values($xpath, '//div[@class="sidebar-footer"]//p[@class="sidebar-status"]/a[@class="is-danger"]'));
    }

    public function test_a_backup_that_is_overdue_stays_in_sight_too(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));
        $this->backupRun('2026-11-01T08:30:00Z', 'verified');

        $xpath = $this->page();

        $this->assertSame(['Last backup 9 days ago'], $this->values($xpath, '//aside[@class="phone-alert"]/p[@class="sidebar-status"]/a[@class="is-warning"]'));
    }

    public function test_someone_who_may_not_manage_backups_has_the_menu_and_no_backup_line(): void
    {
        $this->actingAs($this->other);
        $this->backupRun('2026-11-10T08:30:00Z', 'failed');

        $xpath = $this->page();

        $this->assertSame(1, $xpath->query('//details[@class="phone-menu"]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class, "sidebar-status")]')->length);
        $this->assertSame('Signed in as Sam Second', trim($xpath->query('//div[@class="phone-menu-panel"]//p[@class="signed-in"]')->item(0)->textContent));
        $this->assertSame(0, $xpath->query('//div[@class="phone-menu-panel"]//p[@class="user-role"]')->length, 'only the owner is named Owner');
    }

    public function test_the_stylesheet_shows_the_menu_up_to_760_px_and_the_rail_above_it(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path('packages/ui/resources/css/shell.css')));

        // Outside any width rule the menu and the copy of the backup line are not shown.
        $this->assertMatchesRegularExpression('/^\.top-line > \.phone-menu\s*\{\s*display:\s*none;\s*\}/m', $css);
        $this->assertMatchesRegularExpression('/^\.page-wrap > \.phone-alert\s*\{\s*display:\s*none;\s*\}/m', $css);

        $this->assertSame(1, preg_match('/@media \(max-width: 760px\) \{\s*\.app-shell \{(.*?)\n\}\n/s', $css, $narrow), 'no rules for 760 px and under');
        $narrow = $narrow[1];

        $this->assertMatchesRegularExpression('/\.app-shell > \.sidebar\s*\{\s*display:\s*none;\s*\}/', $narrow);
        $this->assertMatchesRegularExpression('/\.top-line > \.phone-menu\s*\{[^}]*display:\s*block;/', $narrow);
        $this->assertMatchesRegularExpression('/\.page-wrap > \.phone-alert\s*\{[^}]*display:\s*block;/', $narrow);
        // The browser's own marker is taken away.
        $this->assertStringContainsString('.phone-menu > summary::-webkit-details-marker', $narrow);
        $this->assertStringContainsString('list-style: none;', $narrow);
        // The buttons are 44 px on a phone.
        $this->assertMatchesRegularExpression('/\.icon-button\s*\{[^}]*(width|min-width):\s*44px;/', $narrow);
    }
}
