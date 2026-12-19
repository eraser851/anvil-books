<?php

namespace Tests\Support;

use App\Invoicing\Customers;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Invoicing\SalesTaxRates;
use App\Ledger\ChartOfAccounts;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The invoicing fixture's start (tests/Support/LarkspurInvoicing, "setup"),
 * on top of the ledger fixture written straight into its tables
 * (WritesTheLarkspurLedger): the owner signed in, the Bad debts account, the
 * invoicing settings, the invoice numbers continuing at 1045, Hollis made
 * tax-exempt, the four items and the 8% rate, each through its service, on
 * February 1, 2027. The carried-in invoices are written as rows (their
 * service is a later step).
 */
trait SetsUpLarkspurInvoicing
{
    use WritesTheLarkspurLedger;

    /** @var array<string, int> item key => id */
    protected array $itemIds = [];

    /** @var array<string, int> contact key => id */
    protected array $customerIds = [];

    /** @var array<string, int> carried-in invoice key => id */
    protected array $carriedInIds = [];

    /** @return array<string, mixed> */
    protected static function invoicingFixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/invoicing.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected static function invoicingExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurInvoicing/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The owner, user 1, signed in. The users table may already hold them (the server engines share one test database). */
    protected function signInTheInvoicingOwner(): User
    {
        DB::table('users')->insertOrIgnore(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        $owner = User::query()->findOrFail(1);
        $this->actingAs($owner);

        return $owner;
    }

    protected function setUpLarkspurInvoicing(bool $withCarriedIn = false): void
    {
        $this->signInTheInvoicingOwner();
        $this->writeTheLarkspurLedger();
        $this->travelTo('2027-02-01 12:00:00');

        $setup = self::invoicingFixture()['setup'];
        $year = self::larkspurYear();

        foreach ($setup['new_accounts'] as $account) {
            app(ChartOfAccounts::class)->create(array_intersect_key($account, array_flip(['code', 'name', 'type', 'subtype', 'contra', 'role'])));
        }

        app(InvoicingSettings::class)->change(['terms_days' => $setup['default_terms_days'], 'note' => $setup['invoice_note'], 'start_date' => $setup['invoicing_start_date']]);

        foreach ($setup['sequences'] as $key => $sequence) {
            app(DocumentNumbers::class)->setNext($key, $sequence['next_number']);
        }

        foreach ($year['contacts'] as $contact) {
            $this->customerIds[$contact['key']] = (int) Contact::query()->where('name', $contact['name'])->value('id');
        }

        foreach ($setup['customers'] as $customer) {
            app(Customers::class)->change($this->customerIds[$customer['contact']], array_diff_key($customer, ['contact' => true]));
        }

        foreach ($setup['items'] as $item) {
            $this->itemIds[$item['key']] = app(Items::class)->create([
                'name' => $item['name'], 'description' => $item['description'], 'unit_price_minor' => $item['unit_price'],
                'account_id' => $this->accountId($item['account']), 'taxable' => $item['taxable'],
            ])->id;
        }

        foreach ($setup['tax_rates'] as $rate) {
            app(SalesTaxRates::class)->add(array_intersect_key($rate, array_flip(['name', 'rate_millionths', 'starts_on'])));
        }

        if ($withCarriedIn) {
            $this->writeCarriedInInvoices($setup['carried_in']);
        }
    }

    protected function accountId(string $code): int
    {
        return (int) LedgerAccount::query()->where('code', $code)->value('id');
    }

    /**
     * The carried-in invoices as rows, shaped as the invoicing plan's section
     * K says (the service that enters them is order step 10).
     *
     * @param  list<array<string, mixed>>  $carriedIn
     */
    protected function writeCarriedInInvoices(array $carriedIn): void
    {
        foreach ($carriedIn as $item) {
            $contact = Contact::query()->findOrFail($this->customerIds[$item['contact']]);
            $this->carriedInIds[$item['key']] = DB::table('invoices')->insertGetId([
                'kind' => 'carried_in', 'number' => $item['old_number'], 'contact_id' => $contact->id,
                'issue_date' => $item['issue_date'], 'due_date' => $item['due_date'], 'terms_days' => null,
                'bill_to_name' => $contact->name, 'bill_to_address' => null, 'bill_to_email' => null,
                'seller_name' => 'Larkspur Piano Service', 'seller_address' => null, 'tax_rate_name' => null, 'tax_rate_millionths' => null,
                'tax_exempt' => (bool) $contact->tax_exempt, 'tax_exempt_note' => $contact->tax_exempt_note,
                'subtotal_minor' => $item['amount'], 'taxable_minor' => 0, 'exempt_minor' => 0, 'tax_minor' => 0, 'total_minor' => $item['amount'],
                'note' => null, 'memo' => null, 'entry_id' => null, 'pdf_sha256' => null, 'issued_at' => '2027-02-01 12:00:00', 'issued_by' => 1,
            ]);
        }
    }

    /**
     * A fixture line as InvoiceDrafts takes it.
     *
     * @param  array<string, mixed>  $line  a line of an invoice event in invoicing.json
     * @return array<string, mixed>
     */
    protected function draftLine(array $line): array
    {
        return [
            'item_id' => $line['item'] === null ? null : $this->itemIds[$line['item']],
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price_minor' => $line['unit_price'],
            'account_id' => $this->accountId($line['account']),
            'taxable' => $line['taxable'],
        ];
    }
}
