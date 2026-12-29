<?php

namespace Tests\Feature\Invoicing;

use App\Contacts\Contacts;
use App\History\Action;
use App\Invoicing\Customers;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Invoicing\SalesTaxRates;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Gates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Sequences;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\Item;
use App\Models\LedgerAccount;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The services invoicing's settings screens will call (build order step 6;
 * no pages yet): customers' terms and tax exemption, the items list, sales
 * tax rates with start dates, the invoicing settings and the two document
 * sequences. Every change is one history line; every refusal is a named
 * reason with its sentence and writes nothing. The last test loads the
 * fixture's setup (tests/Support/LarkspurInvoicing) through these services
 * and compares what they give with expected.json.
 */
class InvoicingSetupServicesTest extends TestCase
{
    use RunsOnEngines;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('users')->insertOrIgnore(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        $this->actingAs(User::query()->findOrFail(1));
        $this->writeTheLarkspurLedger();
        $this->travelTo('2027-02-01 15:00:00');
    }

    /** @return array<string, mixed> */
    private static function invoicingFixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/invoicing.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function invoicingExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function account(string $code): int
    {
        return (int) LedgerAccount::query()->where('code', $code)->value('id');
    }

    private function contact(string $name): Contact
    {
        return Contact::query()->where('name', $name)->firstOrFail();
    }

    /** @return list<array<string, mixed>> every row of the tables a refusal must leave alone */
    private function everything(): array
    {
        return array_map(
            static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            ['contacts', 'items', 'sales_tax_rates', 'invoicing_settings', 'sequences', 'activity_history'],
        );
    }

    /** @return array{0: list<string>, 1: string} the reasons and the message */
    private function refusedBy(Closure $attempt): array
    {
        $before = $this->everything();

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, $this->everything(), 'a refusal writes nothing');

            return [$refused->reasons(), $refused->getMessage()];
        }

        $this->fail('It was not refused.');
    }

    /** @return list<string> the history's actions since a row id */
    private function historySince(int $id): array
    {
        return HistoryEntry::query()->where('id', '>', $id)->orderBy('id')->pluck('action')->all();
    }

    private function lastHistoryId(): int
    {
        return (int) HistoryEntry::query()->max('id');
    }

    public function test_a_customers_terms_and_exemption_change_with_one_history_line_each(): void
    {
        $customers = app(Customers::class);
        $hollis = $this->contact('Hollis Academy of Music');
        $mark = $this->lastHistoryId();

        $this->assertSame(['terms_days' => null, 'tax_exempt' => false, 'tax_exempt_note' => null], Customers::describe($hollis));
        $this->assertSame(30, $customers->termsDays($hollis), 'no terms of its own: the default');

        $customers->change($hollis, ['tax_exempt' => true, 'tax_exempt_note' => '  Certificate on file  ']);
        $customers->change($hollis, ['tax_exempt' => true, 'tax_exempt_note' => 'Certificate on file']);
        $customers->change($hollis, ['terms_days' => 15]);

        $this->assertSame(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'Certificate on file'], Customers::describe($hollis->fresh()));
        $this->assertSame([Action::CUSTOMER_CHANGED, Action::CUSTOMER_CHANGED], $this->historySince($mark), 'a change that changes nothing writes nothing');
        $this->assertSame('2027-02-18', $customers->dueDate($hollis->fresh(), '2027-02-03'));

        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::SUBJECT_CONTACT, $hollis->id], [$line->subject_type, (int) $line->subject_id]);

        // Terms of 0 days (due on receipt) are terms; null goes back to the default.
        $customers->change($hollis, ['terms_days' => 0]);
        $this->assertSame('2027-02-03', $customers->dueDate($hollis->fresh(), '2027-02-03'));
        $customers->change($hollis, ['terms_days' => null]);
        $this->assertSame('2027-03-05', $customers->dueDate($hollis->fresh(), '2027-02-03'));

        // Taking the exemption off with its note in the same change.
        $customers->change($hollis, ['tax_exempt' => false, 'tax_exempt_note' => null]);
        $this->assertFalse($hollis->fresh()->tax_exempt);
    }

    public function test_a_customers_change_is_refused_with_a_reason(): void
    {
        $customers = app(Customers::class);
        $hollis = $this->contact('Hollis Academy of Music');

        $this->assertSame([[Reasons::NOT_A_CUSTOMER], 'Keyline Parts Supply is not marked a customer, so its payment terms can\'t change. Mark it a customer first.'], $this->refusedBy(fn () => $customers->change($this->contact('Keyline Parts Supply'), ['terms_days' => 15])));
        $this->assertSame([Reasons::TERMS_INVALID], $this->refusedBy(fn () => $customers->change($hollis, ['terms_days' => 366]))[0]);
        $this->assertSame([Reasons::TERMS_INVALID], $this->refusedBy(fn () => $customers->change($hollis, ['terms_days' => -1]))[0]);
        $this->assertSame([Reasons::TERMS_INVALID], $this->refusedBy(fn () => $customers->change($hollis, ['terms_days' => '30']))[0]);
        $this->assertSame([Reasons::NOTE_WITHOUT_EXEMPTION], $this->refusedBy(fn () => $customers->change($hollis, ['tax_exempt_note' => 'A note but no exemption']))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $customers->change($hollis, ['tax_exempt' => true, 'tax_exempt_note' => str_repeat('a', 201)]))[0]);
    }

    /** @return array<string, array{bool, bool}> customer, vendor */
    public static function kindsOfContact(): array
    {
        return ['a customer' => [true, false], 'a vendor' => [false, true], 'both' => [true, true], 'neither' => [false, false]];
    }

    #[DataProvider('kindsOfContact')]
    public function test_any_contact_may_be_tax_exempt_and_only_a_customer_has_terms(bool $customer, bool $vendor): void
    {
        $customers = app(Customers::class);
        $hall = app(Contacts::class)->create(['name' => 'Oxbrindle Town Hall', 'is_customer' => $customer, 'is_vendor' => $vendor])->refresh();
        $mark = $this->lastHistoryId();
        $kinds = fn (): array => [$hall->fresh()->is_customer, $hall->fresh()->is_vendor];

        // Set, changed and cleared: one history line each, of the contact, with only what changed.
        $customers->change($hall, ['tax_exempt' => true, 'tax_exempt_note' => ' A town. ']);
        $customers->change($hall, ['tax_exempt' => true, 'tax_exempt_note' => 'A town.']);
        $this->assertSame(['terms_days' => null, 'tax_exempt' => true, 'tax_exempt_note' => 'A town.'], Customers::describe($hall->fresh()));
        $customers->change($hall, ['tax_exempt_note' => 'A town, letter of 2027.']);
        $customers->change($hall, ['terms_days' => null, 'tax_exempt' => false, 'tax_exempt_note' => null]);
        $this->assertSame(['terms_days' => null, 'tax_exempt' => false, 'tax_exempt_note' => null], Customers::describe($hall->fresh()));
        $lines = HistoryEntry::query()->where('id', '>', $mark)->orderBy('id')->get();
        $this->assertSame(array_fill(0, 3, [Action::CUSTOMER_CHANGED, Action::SUBJECT_CONTACT, $hall->id]), $lines->map(static fn (HistoryEntry $line): array => [$line->action, $line->subject_type, (int) $line->subject_id])->all());
        $this->assertEquals([
            [['tax_exempt' => false, 'tax_exempt_note' => null], ['tax_exempt' => true, 'tax_exempt_note' => 'A town.']],
            [['tax_exempt_note' => 'A town.'], ['tax_exempt_note' => 'A town, letter of 2027.']],
            [['tax_exempt' => true, 'tax_exempt_note' => 'A town, letter of 2027.'], ['tax_exempt' => false, 'tax_exempt_note' => null]],
        ], $lines->map(static fn (HistoryEntry $line): array => [$line->old_values, $line->new_values])->all());

        // The other refusals are the same for everyone.
        $this->assertSame([[Reasons::NOTE_WITHOUT_EXEMPTION], 'An exemption note is kept only for a '.($customer ? 'customer' : 'contact').' marked tax-exempt.'], $this->refusedBy(fn () => $customers->change($hall, ['tax_exempt_note' => 'A note but no exemption'])));
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $customers->change($hall, ['tax_exempt' => true, 'tax_exempt_note' => str_repeat('a', 201)]))[0]);

        // Terms with the exemption: both for a customer, neither for anyone else.
        $both = fn () => $customers->change($hall, ['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A town.']);

        if ($customer) {
            $both();
            $this->assertSame(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A town.'], Customers::describe($hall->fresh()));
        } else {
            $this->assertSame([Reasons::NOT_A_CUSTOMER], $this->refusedBy($both)[0]);
            $this->assertSame([Reasons::NOT_A_CUSTOMER], $this->refusedBy(fn () => $customers->change($hall, ['terms_days' => 0]))[0]);
            $this->assertSame([Reasons::NOT_A_CUSTOMER, Reasons::TERMS_INVALID], $this->refusedBy(fn () => $customers->change($hall, ['terms_days' => 366]))[0]);
        }

        $this->assertSame([$customer, $vendor], $kinds(), 'what kind they are is not changed by it');
    }

    public function test_someone_who_is_no_customer_any_more_keeps_the_exemption_and_the_terms_they_had(): void
    {
        $customers = app(Customers::class);
        $hollis = $customers->change($this->contact('Hollis Academy of Music'), ['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A school.']);
        app(Contacts::class)->change($hollis, ['is_customer' => false]);
        $this->assertSame(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A school.'], Customers::describe($hollis->fresh()));

        // The terms sent as they are change nothing; other terms, or none, do.
        $customers->change($hollis, ['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A new letter.']);
        $this->assertSame('A new letter.', $hollis->fresh()->tax_exempt_note);
        $this->assertSame([Reasons::NOT_A_CUSTOMER], $this->refusedBy(fn () => $customers->change($hollis, ['terms_days' => null, 'tax_exempt' => false, 'tax_exempt_note' => null]))[0]);
        app(Contacts::class)->change($hollis->fresh(), ['is_customer' => true]);
        $this->assertSame(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A new letter.'], Customers::describe($hollis->fresh()));
    }

    public function test_items_are_created_changed_retired_restored_and_deleted_while_unused(): void
    {
        $items = app(Items::class);
        $mark = $this->lastHistoryId();

        $tuning = $items->create(['name' => ' Tuning ', 'description' => 'Piano tuning', 'unit_price_minor' => 16500, 'account_id' => $this->account('4010'), 'taxable' => false]);
        $this->assertSame(['name' => 'Tuning', 'description' => 'Piano tuning', 'unit_price_minor' => 16500, 'account_id' => $this->account('4010'), 'taxable' => false], Items::describe($tuning->fresh()));

        $items->change($tuning, ['unit_price_minor' => 17000]);
        $items->change($tuning, ['unit_price_minor' => 17000]);
        $items->retire($tuning);
        $this->assertTrue($tuning->fresh()->isRetired());
        $this->assertSame('2027-02-01 15:00:00', $tuning->fresh()->retired_at->format('Y-m-d H:i:s'), 'retired at the moment, in UTC');
        $items->retire($tuning);
        $items->change($tuning, ['description' => null]);
        $items->restore($tuning);
        $this->assertFalse($tuning->fresh()->isRetired());

        $mistake = $items->create(['name' => 'Tunign', 'unit_price_minor' => 0, 'account_id' => $this->account('4010'), 'taxable' => true]);
        $items->delete($mistake);
        $this->assertNull(Item::query()->find($mistake->id));

        $this->assertSame([
            Action::ITEM_CREATED, Action::ITEM_CHANGED, Action::ITEM_RETIRED, Action::ITEM_CHANGED, Action::ITEM_RESTORED, Action::ITEM_CREATED, Action::ITEM_DELETED,
        ], $this->historySince($mark));

        $changed = HistoryEntry::query()->where('action', Action::ITEM_CHANGED)->orderBy('id')->firstOrFail();
        $this->assertSame([Action::SUBJECT_ITEM, $tuning->id], [$changed->subject_type, (int) $changed->subject_id]);
    }

    public function test_an_item_is_refused_with_a_reason(): void
    {
        $items = app(Items::class);
        $good = ['name' => 'Tuning', 'unit_price_minor' => 16500, 'account_id' => $this->account('4010'), 'taxable' => false];

        $this->assertSame([Reasons::NAME_REQUIRED], $this->refusedBy(fn () => $items->create(['name' => '  '] + $good))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $items->create(['name' => str_repeat('a', 121)] + $good))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $items->create(['description' => str_repeat('a', 2001)] + $good))[0]);
        $this->assertSame([Reasons::PRICE_INVALID], $this->refusedBy(fn () => $items->create(['unit_price_minor' => -1] + $good))[0]);
        $this->assertSame([Reasons::PRICE_INVALID], $this->refusedBy(fn () => $items->create(['unit_price_minor' => 100000000000] + $good))[0]);
        $this->assertSame([Reasons::PRICE_INVALID], $this->refusedBy(fn () => $items->create(['unit_price_minor' => '16500'] + $good))[0]);
        $this->assertSame([Reasons::ACCOUNT_NOT_INCOME], $this->refusedBy(fn () => $items->create(['account_id' => $this->account('6010')] + $good))[0], 'an expense account');
        $this->assertSame([Reasons::ACCOUNT_NOT_INCOME], $this->refusedBy(fn () => $items->create(['account_id' => 999999] + $good))[0], 'no such account');
        $this->assertSame([Reasons::NAME_REQUIRED, Reasons::PRICE_INVALID], $this->refusedBy(fn () => $items->create(['name' => '', 'unit_price_minor' => -5] + $good))[0], 'every reason at once');

        // An item any line names is retired, not deleted.
        $this->writeInvoicingRows();
        $used = Item::query()->firstOrFail();
        [$reasons, $message] = $this->refusedBy(fn () => $items->delete($used));
        $this->assertSame([Reasons::ITEM_IN_USE], $reasons);
        $this->assertSame('Tuning is on a draft or an invoice, so it can\'t be deleted. Retire it instead.', $message);
        $this->assertTrue($items->inUse($used->id));
    }

    public function test_sales_tax_rates_take_the_latest_start_on_or_before_a_date(): void
    {
        $rates = app(SalesTaxRates::class);
        $mark = $this->lastHistoryId();

        $this->assertNull($rates->inForceOn('2027-02-01'), 'no rate: no sales tax');

        $rates->add(['name' => 'Sales tax', 'rate_millionths' => 80000, 'starts_on' => '2026-01-01']);
        $later = $rates->add(['name' => 'Sales tax', 'rate_millionths' => 82500, 'starts_on' => '2027-04-01']);

        $this->assertNull($rates->inForceOn('2025-12-31'));
        $this->assertSame(80000, $rates->inForceOn('2027-03-31')->rate_millionths);
        $this->assertSame(82500, $rates->inForceOn('2027-04-01')->rate_millionths);
        $this->assertSame(['2026-01-01', '2027-04-01'], array_map(static fn ($rate): string => SalesTaxRates::describe($rate)['starts_on'], $rates->all()));

        // Nothing was issued at the later rate yet, so it may still change or go.
        $rates->change($later, ['rate_millionths' => 82000]);
        $rates->change($later, ['rate_millionths' => 82000]);
        $rates->remove($later);
        $this->assertSame(80000, $rates->inForceOn('2027-04-01')->rate_millionths);

        $this->assertSame([Action::TAX_RATE_ADDED, Action::TAX_RATE_ADDED, Action::TAX_RATE_CHANGED, Action::TAX_RATE_REMOVED], $this->historySince($mark));
    }

    public function test_a_rate_is_refused_with_a_reason_and_an_issued_invoices_rate_never_changes(): void
    {
        $rates = app(SalesTaxRates::class);
        $good = ['name' => 'Sales tax', 'rate_millionths' => 80000, 'starts_on' => '2027-03-01'];

        $this->assertSame([Reasons::NAME_REQUIRED], $this->refusedBy(fn () => $rates->add(['name' => ''] + $good))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $rates->add(['name' => str_repeat('a', 61)] + $good))[0]);
        $this->assertSame([Reasons::RATE_INVALID], $this->refusedBy(fn () => $rates->add(['rate_millionths' => 0] + $good))[0]);
        $this->assertSame([Reasons::RATE_INVALID], $this->refusedBy(fn () => $rates->add(['rate_millionths' => 1000000] + $good))[0]);
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy(fn () => $rates->add(['starts_on' => '2027-02-30'] + $good))[0]);

        // The invoicing rows: INV-1045 issued 2027-02-03 at the 8% rate from 2026-01-01.
        $this->writeInvoicingRows();
        $first = DB::table('sales_tax_rates')->value('id');

        $this->assertSame([Reasons::RATE_DATE_TAKEN], $this->refusedBy(fn () => $rates->add(['starts_on' => '2026-01-01'] + $good))[0]);
        $this->assertSame([Reasons::RATE_USED], $this->refusedBy(fn () => $rates->change($first, ['rate_millionths' => 81000]))[0]);
        $this->assertSame([Reasons::RATE_USED], $this->refusedBy(fn () => $rates->change($first, ['name' => 'State sales tax']))[0]);
        $this->assertSame([Reasons::RATE_USED], $this->refusedBy(fn () => $rates->change($first, ['starts_on' => '2027-02-04']))[0], 'it would leave INV-1045 without a rate');
        $this->assertSame([Reasons::RATE_USED], $this->refusedBy(fn () => $rates->remove($first))[0]);
        [$reasons, $message] = $this->refusedBy(fn () => $rates->add(['starts_on' => '2027-02-02'] + ['rate_millionths' => 81000] + $good));
        $this->assertSame([Reasons::RATE_USED], $reasons, 'a rate from before an issued invoice would change it');
        $this->assertStringContainsString('February 3, 2027', $message);

        // Moving the start earlier changes no issued invoice's rate, and a rate after the last one is new.
        $rates->change($first, ['starts_on' => '2025-07-01']);
        $rates->add(['starts_on' => '2027-02-04', 'rate_millionths' => 82500] + $good);
        $this->assertSame(82500, $rates->inForceOn('2027-02-04')->rate_millionths);
    }

    public function test_the_invoicing_settings_hold_the_default_terms_note_and_start_date(): void
    {
        $settings = app(InvoicingSettings::class);
        $mark = $this->lastHistoryId();

        $this->assertSame([30, null, null], [$settings->termsDays(), $settings->note(), $settings->startDate()]);
        $this->assertSame('2026-01-01', $settings->suggestedStartDate(), 'the books\' start until one is set');

        $settings->change(['terms_days' => 15, 'note' => ' Thank you. ', 'start_date' => '2027-02-01']);
        $settings->change(['terms_days' => 15]);
        $this->assertSame([15, 'Thank you.', '2027-02-01', '2027-02-01'], [$settings->termsDays(), $settings->note(), $settings->startDate(), $settings->suggestedStartDate()]);
        $this->assertSame([Action::INVOICING_SETTINGS_CHANGED], $this->historySince($mark));

        $this->assertSame([Reasons::TERMS_INVALID], $this->refusedBy(fn () => $settings->change(['terms_days' => 400]))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(fn () => $settings->change(['note' => str_repeat('a', 2001)]))[0]);
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy(fn () => $settings->change(['start_date' => '2027-13-01']))[0]);
        $this->assertSame([Reasons::BEFORE_BOOKS_START, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::START_DATE_BEFORE_RECEIVABLES], $this->refusedBy(fn () => $settings->change(['start_date' => '2025-12-01']))[0]);
        $through = app(Lock::class)->closedThrough();
        $this->assertNotNull($through);
        $this->assertContains(Reasons::DATE_IN_CLOSED_BOOKS, $this->refusedBy(fn () => $settings->change(['start_date' => $through]))[0]);

        // Once a document exists the start date is fixed; the rest still changes.
        $this->writeInvoicingRows();
        $this->assertSame([Reasons::START_DATE_FIXED], $this->refusedBy(fn () => $settings->change(['start_date' => '2027-02-02']))[0]);
        $settings->change(['terms_days' => 20]);
        $this->assertSame(20, $settings->termsDays());
    }

    public function test_the_next_document_number_moves_forward_only(): void
    {
        $numbers = app(DocumentNumbers::class);
        $mark = $this->lastHistoryId();

        $this->assertSame(['INV-0001', 'CN-0001'], [$numbers->peek(DocumentNumbers::INVOICE), $numbers->peek(DocumentNumbers::CREDIT_NOTE)]);
        $numbers->setNext(DocumentNumbers::INVOICE, 1045);
        $numbers->setNext(DocumentNumbers::INVOICE, 1045);
        $this->assertSame('INV-1045', $numbers->peek(DocumentNumbers::INVOICE));
        $this->assertSame([Action::SEQUENCE_NEXT_SET], $this->historySince($mark));

        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(Action::SUBJECT_SEQUENCE, $line->subject_type);
        $this->assertStringContainsString('INV-1045', json_encode([$line->old_values, $line->new_values], JSON_THROW_ON_ERROR));

        [$reasons, $message] = $this->refusedBy(fn () => $numbers->setNext(DocumentNumbers::INVOICE, 1044));
        $this->assertSame([Reasons::NEXT_NUMBER_NOT_FORWARD], $reasons);
        $this->assertStringContainsString('INV-1045', $message);
        $this->assertSame([Reasons::NEXT_NUMBER_NOT_FORWARD], $this->refusedBy(fn () => $numbers->setNext(DocumentNumbers::INVOICE, Numbering::MAX_NEXT + 1))[0]);
        $this->assertSame([Reasons::SEQUENCE_NOT_SETTABLE], $this->refusedBy(fn () => app(Numbering::class)->setNext(Sequences::JOURNAL, 500))[0], 'the ledger\'s entry numbers have no gaps');

        $this->assertSame('INV-1045', app(Numbering::class)->next(DocumentNumbers::INVOICE));
        $this->assertSame('INV-1046', $numbers->peek(DocumentNumbers::INVOICE));
    }

    public function test_manage_sales_is_the_owners_alone(): void
    {
        DB::table('users')->insert(['id' => 2, 'name' => 'Second', 'email' => 'second@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);

        $this->assertArrayHasKey('manage-sales', Gates::GATES);
        $this->assertTrue(Gate::forUser(User::query()->findOrFail(1))->allows('manage-sales'));
        $this->assertFalse(Gate::forUser(User::query()->findOrFail(2))->allows('manage-sales'));
    }

    public function test_the_fixtures_setup_loaded_through_the_services_gives_what_expected_json_says(): void
    {
        $fixture = self::invoicingFixture();
        $expected = self::invoicingExpected();
        $setup = $fixture['setup'];
        $year = self::larkspurYear();
        $names = array_column($year['contacts'], 'name', 'key');

        // The new Bad debts account, through the chart; it takes the bad_debts role.
        foreach ($setup['new_accounts'] as $account) {
            app(ChartOfAccounts::class)->create(array_intersect_key($account, array_flip(['code', 'name', 'type', 'subtype', 'contra', 'role'])));
        }

        $this->assertSame('6090', LedgerAccount::query()->where('role', 'bad_debts')->value('code'));

        app(InvoicingSettings::class)->change(['terms_days' => $setup['default_terms_days'], 'note' => $setup['invoice_note'], 'start_date' => $setup['invoicing_start_date']]);

        foreach ($setup['sequences'] as $key => $sequence) {
            $this->assertSame([$sequence['prefix'], $sequence['padding'], $sequence['yearly_reset']], [...array_values(DocumentNumbers::SEQUENCES[$key]), false]);
            app(DocumentNumbers::class)->setNext($key, $sequence['next_number']);
        }

        foreach ($setup['customers'] as $customer) {
            app(Customers::class)->change($this->contact($names[$customer['contact']]), array_diff_key($customer, ['contact' => true]));
        }

        $itemIds = [];

        foreach ($setup['items'] as $item) {
            $itemIds[$item['key']] = app(Items::class)->create([
                'name' => $item['name'], 'description' => $item['description'], 'unit_price_minor' => $item['unit_price'],
                'account_id' => $this->account($item['account']), 'taxable' => $item['taxable'],
            ])->id;
        }

        foreach ($setup['tax_rates'] as $rate) {
            app(SalesTaxRates::class)->add(array_intersect_key($rate, array_flip(['name', 'rate_millionths', 'starts_on'])));
        }

        // The later rate, entered on March 30 for April 1.
        foreach ($fixture['events'] as $event) {
            if ($event['type'] === 'tax_rate') {
                $this->travelTo($event['done_on'].' 15:00:00');
                app(SalesTaxRates::class)->add(array_intersect_key($event['rate'], array_flip(['name', 'rate_millionths', 'starts_on'])));
            }
        }

        $this->assertSame('INV-1045', app(DocumentNumbers::class)->peek(DocumentNumbers::INVOICE));
        $this->assertSame('CN-0001', app(DocumentNumbers::class)->peek(DocumentNumbers::CREDIT_NOTE));

        // Every issued invoice: the rate in force on its issue date, the customer's exemption, its terms and due date, and its lines' items.
        $customers = app(Customers::class);
        $rates = app(SalesTaxRates::class);
        $issued = array_values(array_filter($expected['invoices'], static fn (array $invoice): bool => $invoice['kind'] === 'invoice'));
        $this->assertCount($expected['numbering']['invoice']['count'], $issued);

        foreach ($issued as $invoice) {
            $customer = $this->contact($invoice['customer']);
            $this->assertSame($invoice['tax_rate_millionths'], $rates->inForceOn($invoice['issue_date'])?->rate_millionths, $invoice['number']);
            $this->assertSame($invoice['tax_exempt'], (bool) $customer->tax_exempt, $invoice['number']);
            $this->assertSame($invoice['terms_days'], $customers->termsDays($customer), $invoice['number']);
            $this->assertSame($invoice['due_date'], $customers->dueDate($customer, $invoice['issue_date']), $invoice['number']);

            foreach ($invoice['lines'] as $line) {
                if ($line['item'] === null) {
                    continue;
                }

                $item = Item::query()->findOrFail($itemIds[$line['item']]);
                $this->assertSame([$line['account'], $line['taxable']], [$item->account->code, $item->taxable], "{$invoice['number']} line {$line['line_no']}");

                if ($item->unit_price_minor > 0) {
                    $this->assertSame($line['unit_price'], $item->unit_price_minor, "{$invoice['number']} line {$line['line_no']}: the item's price");
                }
            }
        }

        // The carried-in invoices' exemption copies the customer's too.
        foreach (array_filter($expected['invoices'], static fn (array $invoice): bool => $invoice['kind'] === 'carried_in') as $invoice) {
            $this->assertSame($invoice['tax_exempt'], (bool) $this->contact($invoice['customer'])->tax_exempt, $invoice['number']);
        }

        // The numbers the ten invoices and the credit note take, through the public numbering service.
        $numbering = app(Numbering::class);
        $taken = [];

        foreach ($issued as $invoice) {
            $taken[] = $numbering->next(DocumentNumbers::INVOICE);
        }

        $this->assertSame(array_column($issued, 'number'), $taken);
        $this->assertSame([$expected['numbering']['invoice']['first'], $expected['numbering']['invoice']['last']], [$taken[0], end($taken)]);
        $this->assertSame($expected['numbering']['credit_note']['first'], $numbering->next(DocumentNumbers::CREDIT_NOTE));
        $this->assertSame(array_column($expected['credit_notes'], 'number'), [$expected['numbering']['credit_note']['first']]);

        // One history line for each change.
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::INVOICING_SETTINGS_CHANGED)->count());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::SEQUENCE_NEXT_SET)->count(), 'the credit notes already start at 1, so setting 1 changes nothing');
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::CUSTOMER_CHANGED)->count(), 'only Hollis changes');
        $this->assertSame(4, HistoryEntry::query()->where('action', Action::ITEM_CREATED)->count());
        $this->assertSame(2, HistoryEntry::query()->where('action', Action::TAX_RATE_ADDED)->count());
    }
}
