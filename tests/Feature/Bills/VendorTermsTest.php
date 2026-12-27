<?php

namespace Tests\Feature\Bills;

use App\Expenses\Vendors;
use App\History\Action;
use App\Invoicing\Customers;
use App\Ledger\Reasons;
use App\Models\Contact;
use App\Models\HistoryEntry;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * A vendor's payment terms (App\Expenses\Vendors): whole days from 0 to 365,
 * or none, set and taken away with a history line each; a bill's due date is
 * its date plus them, and its own date without any; and they are apart from
 * the terms a contact has as a customer.
 */
class VendorTermsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function vendors(): Vendors
    {
        return app(Vendors::class);
    }

    public function test_they_are_set_changed_and_taken_away_with_a_history_line_each(): void
    {
        $vendor = $this->vendor();
        $this->assertNull($vendor->vendor_terms_days);

        $this->assertSame(30, $this->vendors()->setTerms($vendor, 30)->vendor_terms_days);
        $this->vendors()->setTerms($vendor->id, 30);
        $this->assertSame(0, $this->vendors()->setTerms($vendor->id, 0)->fresh()?->vendor_terms_days, 'due on the day is not the same as none');
        $this->assertNull($this->vendors()->setTerms($vendor, null)->vendor_terms_days);

        $this->assertSame([
            [['vendor_terms_days' => null], ['vendor_terms_days' => 30]], [['vendor_terms_days' => 30], ['vendor_terms_days' => 0]], [['vendor_terms_days' => 0], ['vendor_terms_days' => null]],
        ], HistoryEntry::query()->where('action', Action::VENDOR_CHANGED)->where('subject_type', Action::SUBJECT_CONTACT)->where('subject_id', $vendor->id)->orderBy('id')->get()
            ->map(static fn (HistoryEntry $line): array => [$line->old_values, $line->new_values])->all(), 'setting the terms it has writes nothing');
    }

    public function test_what_is_not_terms_or_not_a_vendor_is_refused(): void
    {
        [$vendor, $customer] = [$this->vendor(), $this->customerOnly()];

        foreach ([-1, 366] as $days) {
            $this->assertRefusedFor([Reasons::TERMS_INVALID], fn () => $this->vendors()->setTerms($vendor, $days), (string) $days);
        }

        $this->assertRefusedFor([Reasons::NOT_A_VENDOR], fn () => $this->vendors()->setTerms($customer, 30));
        $this->assertRefusedFor([Reasons::NOT_A_VENDOR, Reasons::TERMS_INVALID], fn () => $this->vendors()->setTerms($customer, -1));
        $this->assertNull($vendor->fresh()?->vendor_terms_days);
        $this->assertSame(365, $this->vendors()->setTerms($vendor, 365)->vendor_terms_days);
    }

    public function test_the_terms_are_looked_at_without_a_vendor_and_a_bill_starts_only_with_an_account_it_takes(): void
    {
        foreach ([[null, []], [0, []], [365, []], [-1, [Reasons::TERMS_INVALID]], [366, [Reasons::TERMS_INVALID]]] as [$days, $reasons]) {
            $this->assertSame($reasons, array_column(Vendors::termsRefusals($days), 'reason'));
        }

        // An expense's line may be on payables, a bill's may not.
        foreach ([[null, null, null], ['5010', '5010', '5010'], ['2100', '2100', null]] as [$default, $expense, $bill]) {
            $vendor = $this->vendors()->setDefaultAccount($this->vendor(), $default === null ? null : $this->accountId($default));
            $this->assertSame([$expense, $bill], [$this->vendors()->startingAccount($vendor)?->code, $this->vendors()->startingBillAccount($vendor)?->code]);
        }
    }

    public function test_a_bill_is_due_its_terms_after_its_date_and_on_its_date_without_any(): void
    {
        $vendor = $this->vendor();
        $this->assertSame('2027-10-06', $this->vendors()->dueDate($vendor, '2027-10-06'));

        // The fixture's own: Keyline's 30 days and Corliss's 14.
        foreach ([[30, '2027-10-06', '2027-11-05'], [14, '2027-10-20', '2027-11-03'], [0, '2027-10-06', '2027-10-06'], [30, '2028-01-31', '2028-03-01'], [365, '2027-10-06', '2028-10-05']] as [$days, $date, $due]) {
            $this->assertSame($due, $this->vendors()->dueDate($this->vendors()->setTerms($vendor, $days), $date));
        }
    }

    public function test_they_are_apart_from_the_terms_it_has_as_a_customer(): void
    {
        $both = Contact::query()->create(['name' => 'Both ways', 'is_customer' => true, 'is_vendor' => true]);
        app(Customers::class)->change($both->id, ['terms_days' => 15]);
        $this->vendors()->setTerms($both, 45);

        $both = $both->fresh() ?? $both;
        $this->assertSame([15, 45], [$both->terms_days, $both->vendor_terms_days]);
        $this->assertSame(['2027-05-16', '2027-06-15'], [app(Customers::class)->dueDate($both, '2027-05-01'), $this->vendors()->dueDate($both, '2027-05-01')]);

        app(Customers::class)->change($both->id, ['terms_days' => null]);
        $this->assertSame(45, $both->fresh()?->vendor_terms_days);
    }
}
