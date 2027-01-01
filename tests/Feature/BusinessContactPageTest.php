<?php

namespace Tests\Feature;

use Anvil\Platform\BusinessContact;
use Anvil\Platform\SettingsStore;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\User;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Settings > Branding, "Business details": the phone and the email (the approved BM397 sheet), what
 * is refused, the history's line, and a product that prints no documents, which has neither.
 */
class BusinessContactPageTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private const SAVED = ['name' => 'Larkspur Piano Service', 'address' => "14 Larkspur Lane\nBrindlewick"];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->actingAs(User::query()->findOrFail(1));
        app(SettingsStore::class)->write(['business' => self::SAVED, 'timezone' => 'America/Chicago']);
    }

    /** @return array<string, mixed>|null */
    private function business(): ?array
    {
        return app(SettingsStore::class)->business();
    }

    private function file(): string
    {
        return (string) file_get_contents(app(SettingsStore::class)->path());
    }

    private function aProductThatPrintsNoDocuments(): void
    {
        config(['anvil.documents.printed_on' => null]);
    }

    public function test_both_fields_are_drawn_after_the_address_with_the_approved_words(): void
    {
        $html = (string) $this->get('/settings/branding')->assertOk()->getContent();
        $this->assertStrictMarkup($html);
        $xpath = new DOMXPath($this->loadHtml($html));
        $form = '//form[contains(@action, "/settings/branding/business")]';

        $this->assertSame(['name', 'address', 'phone', 'email'], array_values(array_filter(array_map(static fn (DOMElement $field): string => $field->getAttribute('name'), iterator_to_array($xpath->query("{$form}//*[self::input or self::textarea]"))), static fn (string $name): bool => ! str_starts_with($name, '_'))));

        foreach ([
            'phone' => ['tel', '40', 'Printed under the address on invoices, credit notes and estimates issued from now on, and on statements.'],
            'email' => ['email', '255', 'Printed with the phone. Documents already issued keep what they had. Leave either empty to print nothing.'],
        ] as $name => [$type, $limit, $help]) {
            $field = $xpath->query("{$form}//input[@name='{$name}']")->item(0);
            $this->assertSame([$type, $limit, ''], [$field->getAttribute('type'), $field->getAttribute('maxlength'), $field->getAttribute('value')]);
            $this->assertFalse($field->hasAttribute('required'));
            $this->assertSame($help, trim($xpath->query("//*[@id='{$field->getAttribute('aria-describedby')}']")->item(0)->textContent));
            $this->assertStringContainsString('(optional)', $xpath->query("//label[@for='{$field->getAttribute('id')}']")->item(0)->textContent);
        }
    }

    public function test_they_are_saved_trimmed_shown_again_and_cleared_again(): void
    {
        $this->post('/settings/branding/business', self::SAVED + ['phone' => "  (555) 555-0142\t", 'email' => ' office@example.com '])
            ->assertRedirect(route('branding.edit'))->assertSessionHasNoErrors()->assertSessionHas('status', 'The business details were saved.');
        $this->assertSame(self::SAVED + ['phone' => '(555) 555-0142', 'email' => 'office@example.com'], $this->business());
        $this->get('/settings/branding')->assertSee('value="(555) 555-0142"', false)->assertSee('value="office@example.com"', false);

        $this->post('/settings/branding/business', self::SAVED + ['phone' => '', 'email' => ' '])->assertSessionHasNoErrors();
        $this->assertSame(self::SAVED, $this->business());
        $this->assertStringNotContainsString('phone', $this->file(), 'the file is as it was before there was one');
    }

    public function test_a_second_account_is_told_no(): void
    {
        $before = $this->file();
        $this->actingAs(User::query()->findOrFail(2));
        $this->post('/settings/branding/business', self::SAVED + ['phone' => '555-0142', 'email' => 'office@example.com'])->assertForbidden();
        $this->assertSame([$before, 0], [$this->file(), HistoryEntry::query()->count()]);
    }

    /** @return array<string, array{string, string, string}> field, what is typed, what is said */
    public static function refusals(): array
    {
        return [
            'a phone too long' => ['phone', str_repeat('5', 41), 'Use a phone of 40 characters or fewer.'],
            'a phone on two lines' => ['phone', "555-0142\n555-0143", 'Type the phone on one line, with no tabs or hidden characters in it.'],
            'an email too long' => ['email', str_repeat('a', 250).'@example.com', 'Use an email of 255 characters or fewer.'],
            'an email with a tab in it' => ['email', "office\t@example.com", 'Type the email on one line, with no tabs or hidden characters in it.'],
            'not an email' => ['email', 'office at example', 'Type the email as one address, such as office@example.com, or leave it empty.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_says_what_to_do_keeps_what_was_typed_and_changes_nothing(string $field, string $typed, string $says): void
    {
        $before = $this->file();
        $form = [$field => $typed] + ['name' => 'New Name', 'address' => 'New Address', 'phone' => '555-0199', 'email' => 'new@example.com'];
        $html = (string) $this->followingRedirects()->from('/settings/branding')->post('/settings/branding/business', $form)->assertOk()->getContent();
        $this->assertStrictMarkup($html);
        $xpath = new DOMXPath($this->loadHtml($html));

        $this->assertSame([$before, 0], [$this->file(), HistoryEntry::query()->count()]);
        $this->assertSame($says, trim($xpath->query("//*[@id='field-{$field}-error']")->item(0)->textContent));
        $input = $xpath->query("//input[@name='{$field}']")->item(0);
        $this->assertSame(['true', $typed], [$input->getAttribute('aria-invalid'), $input->getAttribute('value')]);
        $this->assertContains("field-{$field}-error", explode(' ', $input->getAttribute('aria-describedby')));
        $this->assertSame(1, $xpath->query("//a[@href='#field-{$field}']")->length, 'the list of problems links to the field');

        foreach (array_diff_key($form, [$field => true, 'address' => true]) as $name => $value) {
            $this->assertSame($value, $xpath->query("//input[@name='{$name}']")->item(0)->getAttribute('value'), "{$name} is kept");
        }
    }

    public function test_the_history_has_one_line_for_a_save_with_only_what_changed(): void
    {
        $this->post('/settings/branding/business', self::SAVED + ['phone' => '(555) 555-0142', 'email' => 'office@example.com'])->assertSessionHasNoErrors();
        $line = HistoryEntry::query()->sole();
        $this->assertSame([Action::BUSINESS_DETAILS_CHANGED, 'business', null, 1], [$line->action, $line->subject_type, $line->subject_id, $line->user_id]);
        $this->assertEquals(['phone' => null, 'email' => null], $line->old_values);
        $this->assertEquals(['phone' => '(555) 555-0142', 'email' => 'office@example.com'], $line->new_values);

        // The same again changes nothing and says nothing.
        $this->post('/settings/branding/business', self::SAVED + ['phone' => '(555) 555-0142', 'email' => 'office@example.com'])->assertSessionHasNoErrors();
        $this->assertSame(1, HistoryEntry::query()->count());

        $this->post('/settings/branding/business', ['name' => 'Larkspur Pianos', 'address' => '', 'phone' => '(555) 555-0142', 'email' => ''])->assertSessionHasNoErrors();
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertEquals(['name' => 'Larkspur Piano Service', 'address' => self::SAVED['address'], 'email' => 'office@example.com'], $line->old_values);
        $this->assertEquals(['name' => 'Larkspur Pianos', 'address' => null, 'email' => null], $line->new_values);
    }

    public function test_the_details_and_the_history_are_saved_together_or_not_at_all(): void
    {
        $before = $this->file();
        HistoryEntry::creating(static fn () => throw new PDOException('no room'));

        try {
            $this->followingRedirects()->post('/settings/branding/business', self::SAVED + ['phone' => '555-0142', 'email' => ''])->assertOk()
                ->assertSee('The business details could not be saved, because the database could not be written to. Nothing was changed. Try again.')
                ->assertSee('value="555-0142"', false);
        } finally {
            HistoryEntry::flushEventListeners();
        }

        $this->assertSame([$before, 0], [$this->file(), HistoryEntry::query()->count()]);

        // And the other way round: a file that cannot be changed leaves no line.
        file_put_contents(app(SettingsStore::class)->path(), '{ "business": ');
        $this->post('/settings/branding/business', self::SAVED + ['phone' => '555-0142'])->assertSessionHasErrors('business');
        $this->assertSame(0, HistoryEntry::query()->count());
    }

    public function test_a_product_that_prints_no_documents_has_neither_and_looks_at_neither(): void
    {
        $this->aProductThatPrintsNoDocuments();
        $html = (string) $this->get('/settings/branding')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="phone"', $html);
        $this->assertStringNotContainsString('name="email"', $html);

        $this->post('/settings/branding/business', ['name' => 'The Hill House', 'address' => '', 'phone' => "two\nlines", 'email' => 'no address'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Business details saved.');
        $this->assertSame(['name' => 'The Hill House', 'address' => null], $this->business());

        $this->expectExceptionMessage('business');
        app(SettingsStore::class)->write(['business' => self::SAVED + ['phone' => '555-0142']]);
    }

    public function test_the_columns_are_as_long_as_what_is_taken(): void
    {
        foreach (['invoices', 'credit_notes', 'estimates'] as $table) {
            foreach (['seller_phone' => BusinessContact::PHONE_LIMIT, 'seller_email' => BusinessContact::EMAIL_LIMIT] as $column => $limit) {
                $found = collect(DB::getSchemaBuilder()->getColumns($table))->firstWhere('name', $column);
                $this->assertTrue($found['nullable']);

                if ($this->onMysqlFamily()) {
                    $this->assertSame("varchar({$limit})", $found['type'], "{$table}.{$column}");
                }
            }
        }

        $migration = (string) file_get_contents(database_path('migrations/2026_12_31_100000_add_seller_phone_and_email_to_issued_documents.php'));
        $this->assertStringContainsString("['seller_phone' => ".BusinessContact::PHONE_LIMIT.", 'seller_email' => ".BusinessContact::EMAIL_LIMIT.']', $migration);
    }
}
