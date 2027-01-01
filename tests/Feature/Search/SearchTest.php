<?php

namespace Tests\Feature\Search;

use App\Contacts\Contacts;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\CarriedIn;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\WriteOffs;
use App\Journal\JournalDrafts;
use App\Ledger\Reversal;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Search\Kind;
use App\Search\PlainText;
use App\Search\Search;
use App\Search\SearchResult;
use App\Search\SearchText;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\Support\SearchesTheBooks;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * What the worked searches (LarkspurSearchTest) have no case for: letters with
 * marks and curly quotes, one date alone, the reasons and the sentences the app
 * writes itself, the kinds of document those books search for by nothing else,
 * what is never looked at, and how the search reads.
 */
class SearchTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;
    use SearchesTheBooks;
    use WatchesWrites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillsAtTheBank();
    }

    private function westbrook(): int
    {
        return $this->choir()->id;
    }

    /** An invoice of May 3, 2027 to the choir. @param array<string, mixed> $fields */
    private function invoice(string $work = 'Strings replaced', int $amount = 40000, array $fields = []): Invoice
    {
        return app(Invoices::class)->issue(app(InvoiceDrafts::class)->create($fields + [
            'contact_id' => $this->westbrook(), 'issue_date' => '2027-05-03',
            'lines' => [['description' => $work, 'quantity' => '1', 'unit_price_minor' => $amount, 'account_id' => $this->accountId('4020'), 'taxable' => false]],
        ]));
    }

    public function test_an_accent_makes_no_difference_typed_or_kept_and_a_letter_of_its_own_is_only_itself(): void
    {
        app(Contacts::class)->create(['name' => 'Antonín Dvořák Hall', 'is_customer' => true, 'is_vendor' => false]);
        // "é" as an "e" and an accent after it, as some computers send it.
        $this->recordExpense($this->expenseForm(['memo' => "Lunch at the Cafe\u{301} Zoe"]), 'an accent apart');
        $this->recordExpense($this->expenseForm(['memo' => 'Bjørn Strauß, Łódź, Æsop']), 'letters of their own');

        foreach (['dvorak', 'DVOŘÁK', 'Dvořák', "dvor\u{30C}a\u{301}k", 'antonin dv'] as $typed) {
            $this->assertSame(['Antonín Dvořák Hall'], array_column($this->search($typed)->contacts, 'name'), $typed);
        }

        foreach (['cafe zoe', 'CAFÉ', "cafe\u{301}", 'Zoé'] as $typed) {
            $this->assertSame(['Expense 1' => 'Words in it'], $this->foundBy($typed), $typed);
        }

        foreach (['bjørn', 'BJØRN', 'strauß', 'łódź', 'łodz', 'æsop', 'Æsop'] as $typed) {
            $this->assertSame(['Expense 2' => 'Words in it'], $this->foundBy($typed), $typed);
        }

        foreach (['bjorn', 'strauss', 'lodz', 'aesop'] as $typed) {
            $this->assertSame([], $this->foundBy($typed), $typed);
        }
    }

    public function test_a_curly_quote_is_a_straight_one_and_spaces_and_line_breaks_are_one_space(): void
    {
        $this->recordExpense($this->expenseForm(['memo' => "The choir\u{2019}s \u{201C}small\u{201D} piano"]), 'curly');
        $this->recordExpense($this->expenseForm(['memo' => "The choir's \"large\" piano,\r\nmoved  twice"]), 'straight');

        foreach (["choir's" => 2, "choir\u{2019}s" => 2, "choir\u{2018}s" => 2, '"small"' => 1, "\u{201E}small\u{201C}" => 1, "\u{201C}large\u{201D}" => 1, 'piano, moved twice' => 1, "  piano,\tmoved\n\ntwice " => 1, 'choirs' => 0] as $typed => $count) {
            $this->assertCount($count, $this->foundBy($typed), $typed);
        }
    }

    public function test_signs_that_mean_something_to_a_database_are_only_themselves(): void
    {
        $this->recordExpense($this->expenseForm(['memo' => 'A 10% discount, part_no 7 \\ half']), 'signs');
        $this->recordExpense($this->expenseForm(['memo' => 'Another']), 'no signs');

        foreach (['%', '_', '10%', 't_n', '\\', ' \\ half'] as $typed) {
            $this->assertSame(['Expense 1' => 'Words in it'], $this->foundBy($typed), $typed);
        }

        foreach (['1%0', '10_', "' or 1=1 --", '*', '?'] as $typed) {
            $this->assertSame([], $this->foundBy($typed), $typed);
        }
    }

    public function test_one_date_alone_and_both_count_their_own_days_and_list_no_contact(): void
    {
        foreach (['2027-05-04', '2027-05-06', '2027-05-08'] as $date) {
            $this->recordExpense($this->expenseForm(['expense_date' => $date, 'memo' => 'Rosin']), $date);
        }

        $this->assertSame(['Expense 3', 'Expense 2', 'Expense 1'], array_keys($this->foundBy('rosin')));
        $this->assertSame(['Expense 3', 'Expense 2'], array_keys($this->foundBy('rosin', '2027-05-06')));
        $this->assertSame(['Expense 2', 'Expense 1'], array_keys($this->foundBy('rosin', null, '2027-05-06')));
        $this->assertSame(['Expense 2'], array_keys($this->foundBy('rosin', '2027-05-06', '2027-05-06')));

        $this->assertCount(1, $this->search('keyline')->contacts);
        $this->assertSame([[], 0], [$this->search('keyline', '2027-01-01')->contacts, $this->search('keyline', null, '2027-12-31')->contactCount]);

        // A reversal has its own date, and is found by its own number only within the dates.
        $this->voidTheFirst();
        $number = (string) LedgerEntry::query()->whereNotNull('reverses_entry_id')->orderByDesc('id')->value('number');
        $this->assertSame([$number => 'Number'], $this->foundBy(strtolower($number), '2027-05-10', '2027-05-10'));
        $this->assertSame([], $this->foundBy($number, null, '2027-05-09'));
        $this->assertSame([], $this->foundBy($number, '2027-05-11'));

        $this->expectException(InvalidArgumentException::class);
        $this->search('rosin', '2027-05-07', '2027-05-06');
    }

    /** The first expense, voided on May 10, 2027. */
    private function voidTheFirst(): void
    {
        $this->voidOf(Expense::query()->findOrFail(1));
    }

    public function test_nothing_typed_finds_nothing_and_asks_the_database_nothing(): void
    {
        $asked = [];
        DB::listen(static function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });

        foreach (['', '   ', "\n\t\u{A0}", "\u{301}", null, [], ['q' => 'rosin'], 12] as $typed) {
            $reading = $this->search($typed);
            $this->assertSame([0, 0, []], [$reading->count, $reading->contactCount, $reading->groups]);
        }

        $this->assertSame([], $asked);
    }

    public function test_the_reason_the_app_wrote_for_a_check_the_bank_returned_finds_the_payment(): void
    {
        $payment = $this->payment(33000);
        $this->deposit($this->depositForm([$payment]));
        $return = $this->returnOf($this->returned($payment, '2027-05-08'));

        $this->assertSame(["Payment {$payment->id}" => 'Words in it'], $this->foundBy('the bank returned'), 'the payment, and no reversal');
        // The return is found by the customer whose payment it took back.
        $this->assertSame('Name', $this->foundBy('westbrook')["Return {$return->id}"]);
        $this->assertSame('Void', self::resultsOf($this->search('the bank returned'))[0]->state);
    }

    public function test_the_sentence_the_app_writes_on_an_entry_ways_to_pay_and_notes_are_not_searched(): void
    {
        $this->invoice(fields: ['memo' => 'Before the midsummer concert', 'due_date' => '2027-06-17']);
        $this->recordTransfer($this->transferForm(['memo' => null]), 'a transfer');
        $this->recordExpense($this->expenseForm(['method' => 'bank_transfer', 'account_id' => $this->accountId('1010')]), 'an expense');
        app(InvoicingSettings::class)->change(['note' => 'Thank you kindly']);
        $estimate = app(Estimates::class)->issue(app(EstimateDrafts::class)->create([
            'contact_id' => $this->westbrook(), 'estimate_date' => '2027-05-04', 'introduction' => 'For the grand in the hall', 'notes' => 'Parking at the back', 'terms' => 'Half before the work',
            'lines' => [['description' => 'Soundboard repaired', 'quantity' => '1', 'unit_price_minor' => 90000, 'account_id' => $this->accountId('4020'), 'taxable' => false]],
        ]));

        // Every sentence the app wrote, word for word: no document is found by one.
        foreach (LedgerEntry::query()->whereIn('source_type', Kind::POSTED_BY_DOCUMENTS)->orderBy('id')->pluck('memo') as $memo) {
            $this->assertNotSame('', $memo);
            $this->assertSame([], $this->foundBy($memo), $memo);
        }

        foreach (['bank transfer', 'bank_transfer', 'checking', 'Repairs and regulation', 'Jun 17', '2027-06-17', 'thank you', 'parking', 'half before'] as $typed) {
            // From May 3 on: what people typed in the ledger before has some of these words.
            $this->assertSame([], $this->foundBy($typed, '2027-05-03'), $typed);
        }

        $this->assertSame([$estimate->number => 'Words in it'], $this->foundBy('grand in the hall'));
        $this->assertSame([$estimate->number => 'Words in it'], $this->foundBy('soundboard'));
        $this->assertSame(['INV-0001' => 'Words in it'], $this->foundBy('midsummer concert'));
    }

    public function test_the_kinds_the_worked_searches_do_not_look_for_by_their_own_words(): void
    {
        $this->recordTransfer($this->transferForm(['amount_minor' => 12345, 'reference' => 'TR-88', 'memo' => 'Card paid off']), 'a transfer');
        $carried = app(CarriedIn::class)->invoice(['contact_id' => $this->westbrook(), 'old_number' => 'OLD-77', 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => 5050]);
        $credit = app(CarriedIn::class)->credit(['contact_id' => $this->westbrook(), 'credit_date' => '2027-01-20', 'amount_minor' => 7000, 'note' => 'Paid twice last winter'], md5('a credit'));
        $refund = app(CustomerRefunds::class)->pay($this->westbrook(), ['refund_date' => '2027-05-06', 'amount_minor' => 2500, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '4471', 'memo' => 'Asked for by phone'], md5('a refund'));

        $this->assertSame(['Transfer 1' => 'Words in it'], $this->foundBy('paid off'));
        $this->assertSame(['Transfer 1' => 'Check or reference number'], $this->foundBy('tr-88'));
        $this->assertSame(['Transfer 1' => 'Total 123.45'], $this->foundBy('(123.45)'));
        $this->assertSame(['Transfer 1' => 'Number'], $this->foundBy('transfer 1'));
        $this->assertSame(["Refund {$refund->id}" => 'Words in it'], $this->foundBy('by phone'));
        $this->assertSame(["Refund {$refund->id}" => 'Check or reference number'], $this->foundBy('4471'));
        $this->assertSame(["Refund {$refund->id}" => 'Total 25.00'], $this->foundBy('$25'));
        $this->assertSame(['OLD-77' => 'Number'], $this->foundBy('old-77'));
        $this->assertSame(['OLD-77' => 'Total 50.50'], $this->foundBy('50.50'));
        $this->assertSame([$credit->number => 'Words in it'], $this->foundBy('last winter'));

        // What each says under its customer.
        $second = fn (string $typed): array => array_map(static fn (SearchResult $result): string => "{$result->who} | {$result->what}", self::resultsOf($this->search($typed)));
        $this->assertSame(['Westbrook Community Choir | Check 4471'], $second('by phone'));
        $this->assertSame(['Westbrook Community Choir | Carried in from before, posts nothing'], $second('old-77'));
        $this->assertSame(['Westbrook Community Choir | Paid twice last winter'], $second('last winter'));
        $this->assertSame([' | Card paid off'], $second('paid off'));
        $this->assertSame('invoice', $carried->kind === Invoice::KIND_INVOICE ? '' : 'invoice');

        // The opening entry: its number, its words, one of its lines, and its total.
        $opening = LedgerEntry::query()->where('kind', 'opening')->sole();
        $this->assertSame([$opening->number => 'Number'], $this->foundBy(strtolower($opening->number)));
        $this->assertSame([$opening->number => 'Words in it'], $this->foundBy('moved in from the spreadsheet'));
        $this->assertSame([$opening->number => 'A line of 7,500.00'], $this->foundBy('7500'));
        $this->assertSame([$opening->number => 'Total 44,255.55'], $this->foundBy('44,255.55'));
        $this->assertSame('', self::resultsOf($this->search($opening->number))[0]->state);
    }

    public function test_an_entry_of_its_own_a_credit_note_a_write_off_and_bills_by_their_words(): void
    {
        $invoice = $this->invoice('Strings replaced', 40000);
        $note = app(CreditNotes::class)->issue($invoice, ['credit_date' => '2027-05-05', 'reason' => 'One bass string too many', 'lines' => [['description' => 'The lowest string', 'quantity' => '1', 'unit_price_minor' => 1500, 'account_id' => $this->accountId('4020'), 'taxable' => false]]], md5('a note'));
        app(WriteOffs::class)->record($invoice, ['write_off_date' => '2027-05-06', 'account_id' => $this->accountId('6050'), 'reason' => 'Moved away'], md5('a write-off'));
        $this->recordBill($this->billForm(['number' => 'KP-31', 'memo' => 'Spring order'], [['5010', 5000, 'Felt by the yard']]), 'a bill');
        $draft = app(JournalDrafts::class)->create('2027-05-07', 'Felt used in April', [
            ['account_id' => $this->accountId('5010'), 'amount_minor' => 900, 'contact_id' => null, 'memo' => 'Green felt'], ['account_id' => $this->accountId('6050'), 'amount_minor' => -900, 'contact_id' => null, 'memo' => null],
        ]);
        $entry = app(JournalDrafts::class)->post($draft);

        $this->assertSame([$note->number => 'Words in it'], $this->foundBy('bass string too'));
        $this->assertSame([$note->number => 'Words in it'], $this->foundBy('lowest string'));
        $this->assertSame(['Write-off of INV-0001' => 'Words in it'], $this->foundBy('moved away'));
        $this->assertSame(['INV-0001' => 'Number', $note->number => 'Invoice number', 'Write-off of INV-0001' => 'Number'], $this->foundBy('INV-0001'));
        $this->assertSame(['Bill 1' => 'Number'], $this->foundBy('kp-31'));
        $this->assertSame(['Bill 1' => 'Words in it', $entry->number => 'Words in it'], $this->foundBy('felt', '2027-05-01'));
        $this->assertSame([$entry->number => 'Words in it'], $this->foundBy('green felt'));

        // Reversed: it says so, its reversal is not listed, and the reason typed for that is not searched.
        app(Reversal::class)->reverse($entry, '2027-05-09', 'Counted wrong');
        $this->assertSame([$entry->number => 'Reversed'], array_column(array_map(static fn (SearchResult $result): array => [$result->name, $result->state], self::resultsOf($this->search('green felt'))), 1, 0));
        $this->assertSame([], $this->foundBy('counted wrong'));
    }

    /** S3 of the worked searches: on one date, what has an entry first, the one posted last before the others. */
    public function test_results_of_one_date_stand_in_the_order_they_were_recorded(): void
    {
        $this->recordCredit($this->creditForm(['number' => 'SAME-1', 'credit_date' => '2027-05-04']), 'first');
        $this->carryInACredit(['number' => 'SAME-2', 'credit_date' => '2027-04-22'], 'before');
        $this->carryInACredit(['number' => 'SAME-3', 'credit_date' => '2027-04-22'], 'before too');
        $last = $this->recordCredit($this->creditForm(['number' => 'SAME-4', 'credit_date' => '2027-05-04']), 'last');
        $refund = $this->refundCredit($this->creditRefundForm([[$last, 500]], ['refund_date' => '2027-05-04', 'reference' => 'SAME-5']), 'a refund');

        $this->assertSame(["Credit refund {$refund->id}", 'Vendor credit 4', 'Vendor credit 1', 'Vendor credit 3', 'Vendor credit 2'], array_keys($this->foundBy('same-')));

        // No books hold the other half: one date, no entry, and two kinds under one heading. The one the headings name first is first.
        $key = new ReflectionMethod(Search::class, 'key');
        $keys = [
            'refund' => $key->invoke(null, Kind::CreditRefund, 9, 0, '2027-05-04', 'name'), 'credit' => $key->invoke(null, Kind::VendorCredit, 2, 0, '2027-05-04', 'name'),
            'credit before' => $key->invoke(null, Kind::VendorCredit, 1, 0, '2027-05-04', 'name'), 'with an entry' => $key->invoke(null, Kind::CreditRefund, 1, 3, '2027-05-04', 'name'),
        ];
        arsort($keys, SORT_STRING);
        $this->assertSame(['with an entry', 'credit', 'credit before', 'refund'], array_keys($keys));
    }

    public function test_drafts_accounts_bank_lines_items_schedules_addresses_emails_and_phones_are_never_found(): void
    {
        $contact = app(Contacts::class)->create(['name' => 'Oxbrindle Hall', 'is_customer' => true, 'is_vendor' => false, 'email' => 'piano@example.test', 'phone' => '555-0142', 'address' => "14 Zephyr Road\nOxbrindle", 'note' => 'Zephyr again']);
        app(InvoiceDrafts::class)->create(['contact_id' => $contact->id, 'issue_date' => '2027-05-03', 'memo' => 'Zephyr draft', 'lines' => []]);
        app(EstimateDrafts::class)->create(['contact_id' => $contact->id, 'introduction' => 'Zephyr draft']);
        app(JournalDrafts::class)->create('2027-05-07', 'Zephyr draft', []);
        $this->bankLines([['2027-05-04', -999, 'ZEPHYR PARKING']]);
        DB::table('ledger_accounts')->where('code', '6050')->update(['description' => 'Zephyr']);

        foreach (['zephyr', 'example.test', '555-0142', '9.99', 'office supplies', 'undeposited'] as $typed) {
            $reading = $this->search($typed);
            $this->assertSame([0, 0], [$reading->count, $reading->contactCount], $typed);
        }

        app(Contacts::class)->retire($contact);
        $this->assertSame([['id' => $contact->id, 'name' => 'Oxbrindle Hall', 'is' => 'customer']], $this->search('oxbrindle')->contacts, 'a retired contact is listed too');
    }

    public function test_contacts_stand_in_the_order_of_the_alphabet_on_the_first_page_and_take_no_place_of_a_result(): void
    {
        foreach (['Ábel Musette', 'zither hall musette', 'Brio Musette', 'abel musette'] as $name) {
            app(Contacts::class)->create(['name' => $name, 'is_customer' => $name === 'Brio Musette', 'is_vendor' => $name === 'Brio Musette']);
        }

        for ($i = 1; $i <= 27; $i++) {
            $this->recordExpense($this->expenseForm(['memo' => 'For the musette']), "musette {$i}");
        }

        $first = $this->search('musette');
        $this->assertSame(['Ábel Musette' => 'contact', 'abel musette' => 'contact', 'Brio Musette' => 'customer and vendor', 'zither hall musette' => 'contact'], array_column($first->contacts, 'is', 'name'));
        $this->assertSame([27, 4, 2, 25], [$first->count, $first->contactCount, $first->lastPage, count(self::resultsOf($first))]);

        $second = $this->search('musette', page: 2);
        $this->assertSame([[], 4, 26, 27, 2], [$second->contacts, $second->contactCount, $second->first(), $second->last(), count(self::resultsOf($second))]);
        $this->assertSame([2, 1, 1], [$this->search('musette', page: 99)->page, $this->search('musette', page: 0)->page, $this->search('musette', page: -5)->page]);
    }

    public function test_a_search_writes_nothing_and_asks_no_more_when_more_is_found(): void
    {
        $this->invoice();
        $this->payment();
        $this->recordBill($this->billForm(['memo' => 'Rosin']), 'a bill');

        for ($i = 1; $i <= 3; $i++) {
            $this->recordExpense($this->expenseForm(['memo' => 'Rosin']), "a few {$i}");
        }

        $queries = function (string $typed): int {
            $asked = 0;
            DB::listen(static function () use (&$asked): void {
                $asked++;
            });
            $this->search($typed);

            return $asked;
        };
        $few = $queries('rosin');

        for ($i = 1; $i <= 40; $i++) {
            $this->recordExpense($this->expenseForm(['memo' => 'Rosin']), "many {$i}");
        }

        $this->assertSame(44, $this->search('rosin')->count);
        $this->assertLessThanOrEqual($few, $queries('rosin'));
        $this->assertLessThan(60, $few);

        $this->assertSame([], $this->writesOf(function (): void {
            foreach (['rosin', '50.00', 'keyline', 'INV-0001', 'zzz', '%'] as $typed) {
                $this->search($typed);
                $this->search($typed, '2027-05-01', '2027-05-31');
            }
        }));
    }

    /** The words typed are never given to the database, where a failed query would write them in a log. */
    public function test_what_was_typed_is_in_no_query(): void
    {
        $this->invoice();
        $given = [];
        DB::listen(static function ($query) use (&$given): void {
            $given[] = $query->sql.' '.json_encode($query->bindings);
        });
        $this->search('strings 12');
        $this->search('INV-0001', '2027-05-01');
        $this->assertNotSame([], $given);
        $this->assertDoesNotMatchRegularExpression('/strings|inv-1001/i', implode("\n", $given));
    }

    /** @return array<string, array{mixed, string, int|null}> what is typed, as it is compared, and its amount in cents */
    public static function typed(): array
    {
        return [
            'words' => ['  The   Choir ', 'the choir', null],
            'an amount' => ['$1,234.50', '$1,234.50', 123450],
            'an amount in brackets' => ['(75.5)', '(75.5)', 7550],
            'one below zero' => ['-12.00', '-12.00', 1200],
            'a whole number' => ['850', '850', 85000],
            'zero is no amount' => ['0.00', '0.00', null],
            'nor is a date' => ['5/3/2027', '5/3/2027', null],
            'a list' => [['850'], '', null],
            'bytes that are no text' => ["caf\xE9 850", "caf\u{FFFD} 850", null],
            'only such bytes' => ["\xFF\xFE", "\u{FFFD}\u{FFFD}", null],
            'signs that are not shown' => ["a\0b\x07c\x1B", 'a b c', null],
            'Greek' => ['Ὀδυσσεύς', 'οδυσσευσ', null],
            'a letter Unicode writes another way' => ["\u{212B}ngstrom", 'angstrom', null],
        ];
    }

    #[DataProvider('typed')]
    public function test_what_is_typed_is_read_one_way(mixed $typed, string $plain, ?int $cents): void
    {
        $text = SearchText::from($typed);
        $this->assertSame([$plain, $cents], [$text->plain, $text->amount?->minor()]);
        $this->assertSame($plain, PlainText::of($plain), 'read again, it stays as it is');
    }

    public function test_a_text_longer_than_the_limit_is_not_searched_for(): void
    {
        $long = SearchText::from(str_repeat('é', SearchText::LIMIT));
        $this->assertSame([false, SearchText::LIMIT], [$long->isTooLong(), mb_strlen($long->plain)]);

        $longer = SearchText::from(str_repeat('é', SearchText::LIMIT).'x');
        $this->assertSame([true, true, str_repeat('é', SearchText::LIMIT)], [$longer->isTooLong(), $longer->isEmpty(), $longer->shown()]);
        $this->assertSame(0, app(Search::class)->for($longer)->count);
    }
}
