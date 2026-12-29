<?php

namespace Tests\Feature\Estimates;

use App\Contacts\Contacts;
use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\HistoryEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * A contact who is neither a customer nor a vendor (R213): someone an estimate
 * is written for before they buy anything. They are in the contacts list, and
 * nowhere that offers customers or vendors, until they are marked one.
 */
class ContactsOfNeitherKindTest extends TestCase
{
    use ReplaysTheLarkspurYear, SetsUpLarkspurInvoicing {
        SetsUpLarkspurInvoicing::accountId insteadof ReplaysTheLarkspurYear;
    }
    use RunsOnEngines;

    private const NAME = 'Oxbrindle Town Hall';

    private Contact $hall;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');
        $this->hall = app(Contacts::class)->create(['name' => self::NAME, 'is_customer' => false, 'is_vendor' => false]);
    }

    /** @return array<string, array{string, string}> a page and the kind it offers */
    public static function pages(): array
    {
        return [
            'the customers' => ['sales.customers', 'is_customer'],
            'a new invoice' => ['sales.drafts.create', 'is_customer'],
            'a statement' => ['sales.statement', 'is_customer'],
            'a payment received' => ['sales.payments.create', 'is_customer'],
            'the invoices' => ['sales', 'is_customer'],
            'the vendors' => ['expenses.vendors', 'is_vendor'],
            'a new expense' => ['expenses.create', 'is_vendor'],
            'a new journal entry' => ['journal.create', 'is_vendor'],
        ];
    }

    #[DataProvider('pages')]
    public function test_they_are_not_offered_until_they_are_marked_one(string $page, string $kind): void
    {
        $this->signInTheOwner();
        $this->assertStringNotContainsString(self::NAME, (string) $this->get(route($page))->assertOk()->getContent());
        app(Contacts::class)->change($this->hall, [$kind => true]);
        $this->assertStringContainsString(self::NAME, (string) $this->get(route($page))->assertOk()->getContent(), 'and they are, once they are');
    }

    public function test_the_contacts_list_and_their_own_page_show_them(): void
    {
        $this->signInTheOwner();
        $this->assertStringContainsString(self::NAME, (string) $this->get(route('contacts'))->assertOk()->getContent());
        $this->get(route('contacts.show', $this->hall))->assertOk();
        $this->get(route('sales.customer', $this->hall))->assertRedirect(route('contacts.show', $this->hall));
        $this->get(route('expenses.vendors.show', $this->hall))->assertNotFound();
    }

    public function test_a_kind_is_given_and_taken_back_and_the_history_says_so(): void
    {
        $contacts = app(Contacts::class);
        $contacts->change($this->hall, ['is_customer' => true]);
        $contacts->change($this->hall->fresh(), ['is_customer' => false]);
        $this->assertSame([false, false], [$this->hall->fresh()->is_customer, $this->hall->fresh()->is_vendor]);
        $this->assertSame(2, HistoryEntry::query()->where('subject_type', Action::SUBJECT_CONTACT)->where('subject_id', $this->hall->id)->where('action', Action::CONTACT_CHANGED)->count());
    }

    public function test_a_journal_draft_that_already_names_them_still_offers_them(): void
    {
        $draft = app(JournalDrafts::class)->create('2027-02-03', null, [
            ['account_id' => $this->accountId('1010'), 'contact_id' => $this->hall->id, 'amount_minor' => 100], ['account_id' => $this->accountId('4020'), 'amount_minor' => -100],
        ]);
        $this->signInTheOwner();
        $this->assertStringContainsString(self::NAME, (string) $this->get(route('journal.edit', $draft))->assertOk()->getContent());
    }

    public function test_a_contact_still_needs_a_name(): void
    {
        try {
            app(Contacts::class)->create(['name' => ' ', 'is_customer' => false, 'is_vendor' => false]);
            $this->fail('A contact with no name was kept.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::NAME_REQUIRED], $refused->reasons());
        }
    }
}
