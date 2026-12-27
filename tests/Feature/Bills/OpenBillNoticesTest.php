<?php

namespace Tests\Feature\Bills;

use App\Banking\BankRecordings;
use App\Banking\RecordAs;
use App\Bills\OpenBillNotices;
use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Models\BankLine;
use App\Models\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\TestCase;

/**
 * The notice that an expense may be paying a bill (App\Bills\OpenBillNotices;
 * the bills plan's section F): on an expense's own question, and on the bank's
 * for a line of money out, of the vendor chosen or of the one its words name.
 * It stops nothing.
 */
class OpenBillNoticesTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;

    private const ONE = 'Keyline Parts Supply has 1 open bill of $50.00.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    /** @param array<string, mixed> $fields @return list<string> */
    private function onTheForm(array $fields = []): array
    {
        return app(Expenses::class)->preview($this->expenseForm($fields))['notices'];
    }

    /** @param array<string, mixed> $fields @return list<string>|null */
    private function atTheBank(BankLine $line, array $fields = [], RecordAs $kind = RecordAs::Expense): ?array
    {
        return app(BankRecordings::class)->preview($line, $kind, $fields + ['contact_id' => null, 'method' => 'other', 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => abs($line->amount_minor)]]], 0)['notices'] ?? null;
    }

    public function test_an_expense_to_a_vendor_with_open_bills_says_so_and_is_recorded_all_the_same(): void
    {
        $this->assertSame([], $this->onTheForm(), 'no bill yet');
        $bill = $this->billOf();
        $before = $this->digestOfTheBank();
        $this->assertSame([self::ONE.' If this pays it, record a bill payment instead, so the cost is counted once. If it is something else, go on.'], $this->onTheForm());
        $this->assertSame($before, $this->digestOfTheBank(), 'asking writes nothing');
        $this->assertTrue($this->recordExpense($this->expenseForm(), 'all the same')->wasRecentlyCreated);
        $this->assertSame(5000, $this->owed($bill), 'and pays no bill');

        $this->billOf(4000);
        $this->assertSame(['Keyline Parts Supply has 2 open bills, $90.00 in all. If this pays any of them, record a bill payment instead, so the cost is counted once. If it is something else, go on.'], $this->onTheForm());

        // Nothing of a refused form, one with no vendor, or another vendor's.
        $this->assertSame([[], [], []], [$this->onTheForm(['amount_minor' => 0]), $this->onTheForm(['contact_id' => null]), $this->onTheForm(['contact_id' => $this->vendor('Cedar Lane Properties')->id])]);
    }

    /** What is open is what is owed on the expense's day, less what was paid since. */
    public function test_what_is_open_is_of_the_day_and_less_what_was_paid(): void
    {
        $bill = $this->billOf(5000, '2027-05-06');
        $this->assertSame([], $this->onTheForm(['expense_date' => '2027-05-05']), 'before the bill');
        $this->assertCount(1, $this->onTheForm(['expense_date' => '2027-05-06']));
        $this->payBills($this->billPaymentForm(['amount_minor' => 2000, 'payment_date' => '2027-05-08'], [[$bill, 2000]]), 'part');
        $open = app(OpenBillNotices::class)->of($this->vendor(), '2027-05-10');
        $this->assertSame([1, 3000], [$open?->count, $open?->owedMinor]);
        $this->payBills($this->billPaymentForm(['amount_minor' => 3000], [[$bill, 3000]]), 'the rest');
        $this->assertNull(app(OpenBillNotices::class)->of($this->vendor(), '2027-05-10'));
        $this->assertSame([], $this->onTheForm());

        $void = $this->billOf(700);
        $this->assertCount(1, $this->onTheForm());
        $this->voidBill($void);
        $this->assertSame([], $this->onTheForm(), 'a void bill is not open');
    }

    public function test_at_the_bank_the_vendor_chosen_decides_and_else_the_banks_words(): void
    {
        $this->billOf();
        [$named, $other, $in] = $this->bankLines([['2027-05-06', -5000, 'ACH KEYLINE PARTS SUPPLY 0042'], ['2027-05-06', -4200, 'NORTHGATE PARKING'], ['2027-05-06', 5000, 'KEYLINE PARTS SUPPLY']]);
        $says = [self::ONE.' If this paid it, record it as a bill payment, so the cost is counted once.'];
        $cedar = $this->vendor('Cedar Lane Properties')->id;

        $this->assertSame($says, $this->atTheBank($named), 'named in the words, no vendor chosen');
        $this->assertSame($says, $this->atTheBank($other, ['contact_id' => $this->vendor()->id]), 'chosen, whatever the words say');
        $this->assertSame([], $this->atTheBank($named, ['contact_id' => $cedar]), 'another is chosen');
        $this->assertSame([], $this->atTheBank($other), 'no vendor in the words');
        $this->assertSame([], $this->atTheBank($named, ['amount_minor' => 1]), 'refused');
        $this->assertSame([], $this->atTheBank($named, ['to_account_id' => $this->accountId('1020')], RecordAs::Transfer), 'a transfer pays no bill');
        $this->assertSame([], $this->atTheBank($in, ['contact_id' => $this->vendor()->id], RecordAs::VendorRefund), 'money in pays none');

        // It stops nothing: the expense is recorded from the line.
        $this->assertTrue($this->recordFrom($named, RecordAs::Expense)->wasRecentlyCreated);
    }

    /** @return array<string, array{string, string|null}> the bank's words, and the vendor they name */
    public static function words(): array
    {
        return [
            'the name alone' => ['KEYLINE PARTS SUPPLY', 'Keyline Parts Supply'],
            'among other words' => ['ACH DEBIT/KEYLINE  PARTS-SUPPLY*4471 OH', 'Keyline Parts Supply'],
            'a part of the name' => ['KEYLINE PARTS', null],
            'inside a longer word' => ['KEYLINE PARTS SUPPLYCO', null],
            'the words apart' => ['KEYLINE SUPPLY PARTS', null],
            'punctuation in the name' => ['O NEIL & SONS CO PAYMENT', 'O\'Neil & Sons, Co.'],
            'letters with accents' => ['CAFÉ MÜLLER 12', 'Café Müller'],
            'two vendors' => ['KEYLINE PARTS SUPPLY FOR CAFÉ MÜLLER', null],
            'a name within another\'s' => ['ACME TOOLS WEST', null],
            'a customer only' => ['WESTBROOK COMMUNITY CHOIR', null],
            'nothing' => ['', null],
            'signs only' => ['*** --- ***', null],
        ];
    }

    #[DataProvider('words')]
    public function test_whose_name_is_in_the_banks_words(string $words, ?string $names): void
    {
        foreach (['O\'Neil & Sons, Co.', 'Café Müller', 'Acme Tools', 'Acme Tools West', '***'] as $name) {
            app(Contacts::class)->create(['name' => $name, 'is_vendor' => true]);
        }

        $this->assertSame(['of this line' => $names], array_map(static fn (?Contact $vendor): ?string => $vendor?->name, app(OpenBillNotices::class)->named(['of this line' => $words])));
    }

    /** A retired vendor can still be paid (R57), so its open bills are still told of. */
    public function test_a_retired_vendor_is_told_of_in_the_words(): void
    {
        $this->billOf();
        $vendor = $this->vendor();
        Contact::query()->whereKey($vendor->id)->update(['retired_at' => '2027-05-09 12:00:00']);
        $this->assertSame(1, app(OpenBillNotices::class)->inTheWords('KEYLINE PARTS SUPPLY', '2027-05-06')?->count);
    }

    /** One reading of the vendors serves a page of many lines. */
    public function test_many_lines_are_asked_about_at_once(): void
    {
        $named = app(OpenBillNotices::class)->named([7 => 'KEYLINE PARTS SUPPLY', 9 => 'SOMETHING ELSE']);
        $this->assertSame([7, 9], array_keys($named));
        $this->assertSame([$this->vendor()->id, null], [$named[7]?->id, $named[9]]);
    }
}
