<?php

namespace Tests\Feature\History;

use App\History\Action;
use App\History\Group;
use App\History\Kinds;
use App\History\Lines;
use App\History\Row;
use App\History\Telling;
use App\Models\LedgerAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsTheHistory;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * The words of the history: every action has them and stands in one group, and
 * what is recorded and has none is noticed and not shown. The actions the
 * Larkspur books never use are told here from records as their writers make
 * them; the others are LarkspurHistoryTest's.
 */
class HistoryKindsTest extends TestCase
{
    use ReadsTheHistory;
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** @return list<string> */
    private static function actions(): array
    {
        return array_values(array_filter((new ReflectionClass(Action::class))->getConstants(), static fn (mixed $value, string $name): bool => ! str_starts_with($name, 'SUBJECT_'), ARRAY_FILTER_USE_BOTH));
    }

    public function test_every_action_has_words_and_stands_in_one_group(): void
    {
        $actions = self::actions();
        $this->assertGreaterThan(80, count($actions));
        $this->assertSame(array_unique($actions), $actions);

        foreach ($actions as $action) {
            $this->assertNotNull(Kinds::of($action), "{$action} has no words: give it a Kind in App\\History\\Kinds");
        }

        $this->assertEqualsCanonicalizing($actions, array_keys(Kinds::all()), 'and there are no words for an action that is not in Action');

        $grouped = array_merge(...array_map(Kinds::actionsIn(...), Group::cases()));
        $this->assertEqualsCanonicalizing($actions, [...$grouped, ...Lines::BY_WHAT_THEY_ARE_ABOUT]);
    }

    public function test_every_action_is_told_without_harm_when_nothing_of_it_is_known(): void
    {
        foreach (self::actions() as $action) {
            foreach ([[null, null], [[], []], [null, ['number' => ['odd' => true], 'lines' => 'x', 'applications' => [1, 2], 'contact_id' => 'seven', 'amount_minor' => 1.5]]] as [$before, $after]) {
                $opened = $this->opened($this->recordOf($action, 'nothing', 987654, $before, $after));
                $this->assertNotSame('', trim($opened->line->sentence), $action);
                $this->assertDoesNotMatchRegularExpression('/987654.*987654|odd|seven/', $opened->line->sentence);
                $this->get(route('history.show', $opened->line->entry->id))->assertOk();
            }
        }

        $this->historyPage();
    }

    public function test_an_action_and_a_value_nobody_gave_words_to_are_said_to_be_there_and_not_shown(): void
    {
        $unknown = $this->recordOf('sundial.turned', 'sundial', 4, ['hour_key' => 'before-noon'], ['hour_key' => 'after-noon', 'sha256' => str_repeat('ab', 32)]);
        $this->assertSame(Kinds::unknown(), $this->linesOn($this->historyPage())[0]['what']);
        $html = (string) $this->get(route('history.show', $unknown))->assertOk()->assertSee('It was recorded by a later version of the app')->getContent();
        $this->assertDoesNotMatchRegularExpression('/sundial|hour_key|noon|abab/', $html);

        foreach (Group::cases() as $group) {
            $this->assertNotContains($unknown, array_column($this->linesOn($this->historyPage(['what' => $group->value])), 'id'));
        }

        $known = $this->recordOf(Action::ITEM_CHANGED, Action::SUBJECT_ITEM, null, ['name' => 'Tuning', 'shelf_key' => 'A-7'], ['name' => 'Tuning visit', 'shelf_key' => 'B-9']);
        $html = (string) $this->get(route('history.show', $known))->assertOk()->assertSee('Tuning visit')->assertSee(Telling::UNTOLD)->getContent();
        $this->assertDoesNotMatchRegularExpression('/shelf_key|A-7|B-9/', $html);

        // And inside a list, where it is as easily missed.
        $inside = $this->opened($this->recordOf(Action::PAYMENT_RECORDED, Action::SUBJECT_CUSTOMER_PAYMENT, 1, null, ['applications' => [['number' => 'INV-1', 'amount_minor' => 100, 'till' => 'left one']]]));
        $this->assertTrue($inside->line->untold);
        $this->assertSame('INV-1: $1.00', $inside->line->rows[1]->text);
    }

    /** @return array<string, array{0: string, 1: string, 2: int|null, 3: array<string, mixed>|null, 4: array<string, mixed>|null, 5: string, 6: list<list<string>>}> */
    public static function recordsOfTheOthers(): array
    {
        $digest = str_repeat('0a1b', 16);
        $void = ['void_id' => 4, 'void_date' => '2027-05-09', 'reason' => 'Entered twice', 'reversal' => 'J-9001'];
        $saidOfTheVoid = [['Date of the void', 'May 9, 2027'], ['Reason', 'Entered twice'], ['Reversed by', 'J-9001']];

        return [
            'a credit note voided' => [Action::CREDIT_NOTE_VOIDED, Action::SUBJECT_CREDIT_NOTE, 90, null, ['number' => 'CN-0009', ...$void, 'released' => [['application_id' => 3, 'invoice_id' => null, 'from_type' => 'credit_note', 'from_id' => 90, 'amount_minor' => 2570]]], 'CN-0009 voided', [['Credit note', 'CN-0009'], ...$saidOfTheVoid, ['Taken off', 'An invoice: $25.70']]],
            'a write-off undone' => [Action::WRITE_OFF_UNDONE, Action::SUBJECT_WRITE_OFF, 90, null, ['number' => 'INV-1053', ...$void, 'released' => []], 'Write-off on INV-1053 undone', [['Invoice', 'INV-1053'], ...$saidOfTheVoid]],
            'a refund voided' => [Action::REFUND_VOIDED, Action::SUBJECT_CUSTOMER_REFUND, 90, null, ['number' => 'Refund 90', ...$void, 'released' => []], 'Refund 90 voided', [['Refund', 'Refund 90'], ...$saidOfTheVoid]],
            'an estimate draft discarded' => [Action::ESTIMATE_DRAFT_DISCARDED, Action::SUBJECT_ESTIMATE_DRAFT, 90, ['contact_id' => null, 'estimate_date' => '2027-05-09', 'good_until' => null, 'introduction' => null, 'notes' => 'By June', 'terms' => null, 'replaces_estimate_id' => null, 'version' => 3, 'lines' => []], null, 'Estimate draft discarded', [['Date', 'May 9, 2027'], ['Notes', 'By June']]],
            'a journal draft changed' => [Action::DRAFT_CHANGED, Action::SUBJECT_DRAFT, 90, ['entry_date' => '2027-05-09', 'memo' => 'Strings', 'reverse_on' => null, 'version' => 1, 'lines' => [['account_id' => null, 'amount_minor' => 15000, 'contact_id' => null, 'memo' => null]]], ['entry_date' => '2027-05-09', 'memo' => 'Strings', 'reverse_on' => '2027-06-01', 'version' => 2, 'lines' => [['account_id' => null, 'amount_minor' => -15000, 'contact_id' => null, 'memo' => 'Two sets']]], 'Journal entry draft changed: Strings', [['Reverse on', 'None', 'June 1, 2027'], ['Line 1, amount', '$150.00 debit', '$150.00 credit'], ['Line 1, memo', 'None', 'Two sets']]],
            'a journal draft discarded, as kept before 0.12' => [Action::DRAFT_DISCARDED, Action::SUBJECT_DRAFT, 90, ['entry_date' => '2027-05-09', 'memo' => 'Strings', 'version' => 1, 'lines' => []], null, 'Journal entry draft discarded: Strings', [['Date', 'May 9, 2027'], ['Memo', 'Strings']]],
            'a journal draft copied' => [Action::DRAFT_CREATED, Action::SUBJECT_DRAFT, 90, null, ['copied_from' => 'J-0012', 'entry_date' => null, 'memo' => 'Strings', 'reverse_on' => null, 'version' => 1, 'lines' => []], 'Journal entry draft copied from J-0012: Strings', [['Copied from', 'J-0012'], ['Memo', 'Strings']]],
            'an entry posted by itself' => [Action::ENTRY_POSTED, Action::SUBJECT_ENTRY, 90000, null, ['number' => 'OB-0009', 'entry_date' => '2027-05-09', 'kind' => 'opening', 'source' => 'opening 1', 'memo' => 'Opening balances', 'lines' => 6, 'debits_minor' => 150000], 'Opening entry OB-0009 posted: Opening balances', [['Entry', 'OB-0009'], ['Date', 'May 9, 2027'], ['Memo', 'Opening balances'], ['Total', '$1,500.00'], ['Lines', '6']]],
            'an entry reversed by hand' => [Action::ENTRY_REVERSED, Action::SUBJECT_ENTRY, 90000, null, ['number' => 'J-9002', 'entry_date' => '2027-05-09', 'kind' => 'reversal', 'source' => 'ledger_entry 4 reversed', 'memo' => 'Wrong month', 'reverses' => 'J-9001', 'lines' => 2, 'debits_minor' => 100], 'Journal entry J-9001 reversed by J-9002', [['Entry reversed', 'J-9001'], ['Entry', 'J-9002'], ['Date', 'May 9, 2027'], ['Memo', 'Wrong month'], ['Total', '$1.00'], ['Lines', '2']]],
            'the books reopened' => [Action::BOOKS_REOPENED, Action::SUBJECT_LOCK, 9, ['closed_through' => '2027-04-30'], ['closed_through' => null, 'kind' => 'reopen', 'fiscal_year' => 2026, 'reason' => 'A missing bill'], 'Books reopened, nothing closed now', [['Closed through', 'April 30, 2027', 'None'], ['Fiscal year', '2026'], ['Reason', 'A missing bill']]],
            'a chart from a file' => [Action::CHART_ADDED, Action::SUBJECT_ACCOUNT, null, null, ['from' => 'CSV file', 'accounts' => 12, 'already_there' => 3], 'Chart of accounts added from a CSV file, 12 accounts', [['Where they came from', 'A CSV file'], ['Accounts added', '12'], ['There already', '3']]],
            'an account brought back' => [Action::ACCOUNT_RESTORED, Action::SUBJECT_ACCOUNT, 90000, ['retired_at' => '2027-05-08 12:00:00'], ['retired_at' => null], 'Account brought back', [['Retired on', 'May 8, 2027', 'None']]],
            'a contact renamed' => [Action::CONTACT_CHANGED, Action::SUBJECT_CONTACT, 90000, ['name' => 'Oakley'], ['name' => 'Oakley and Daughters'], 'Contact Oakley renamed to Oakley and Daughters', [['Name', 'Oakley', 'Oakley and Daughters']]],
            'terms of a vendor' => [Action::VENDOR_CHANGED, Action::SUBJECT_CONTACT, 90000, ['vendor_terms_days' => 30], ['vendor_terms_days' => null], 'Payment terms of a vendor removed', [['Payment terms', '30 days', 'None']]],
            'an item deleted' => [Action::ITEM_DELETED, Action::SUBJECT_ITEM, 90, ['name' => 'Bow rehair', 'description' => null, 'unit_price_minor' => 6000, 'account_id' => null, 'taxable' => true], null, 'Item Bow rehair deleted', [['Name', 'Bow rehair'], ['Unit price', '$60.00'], ['Taxed', 'Yes']]],
            'a tax rate changed' => [Action::TAX_RATE_CHANGED, Action::SUBJECT_TAX_RATE, 90, ['rate_millionths' => 75000], ['rate_millionths' => 62500], 'Sales tax rate of 7.5% changed', [['Rate', '7.5%', '6.25%']]],
            'a tax rate removed' => [Action::TAX_RATE_REMOVED, Action::SUBJECT_TAX_RATE, 90, ['name' => 'County tax', 'rate_millionths' => 10000, 'starts_on' => '2027-06-01'], null, 'County tax rate of 1% removed', [['Name', 'County tax'], ['Rate', '1%'], ['From', 'June 1, 2027']]],
            'the note on invoices' => [Action::INVOICING_SETTINGS_CHANGED, Action::SUBJECT_INVOICING, 1, ['note' => 'Thank you.'], ['note' => 'Thank you. Checks to Larkspur.'], 'Note printed on new invoices changed', [['Note printed on new invoices', 'Thank you.', 'Thank you. Checks to Larkspur.']]],
            'the business, phone and email' => [Action::BUSINESS_DETAILS_CHANGED, Action::SUBJECT_BUSINESS, null, ['phone' => null, 'email' => null], ['phone' => '(555) 010-0143', 'email' => 'bench@larkspur.test'], 'Business phone and email added', [['Phone', 'None', '(555) 010-0143'], ['Email', 'None', 'bench@larkspur.test']]],
            'the business, its address' => [Action::BUSINESS_DETAILS_CHANGED, Action::SUBJECT_BUSINESS, null, ['address' => "1 Row\nBrindlewick"], ['address' => null], 'Business address removed', [['Address', "1 Row\nBrindlewick", 'None']]],
            'the ledger checked' => [Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, ['passed' => true, 'entries' => 1200, 'lines' => 3400, 'debits' => 900000, 'credits' => 900000, 'faults' => []], 'Ledger checked: nothing wrong', [['Nothing wrong', 'Yes'], ['Entries', '1,200'], ['Lines', '3,400'], ['Debits', '$9,000.00'], ['Credits', '$9,000.00']]],
            'the ledger checked, two problems' => [Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, ['passed' => false, 'entries' => 2, 'lines' => 4, 'debits' => 1, 'credits' => 2, 'faults' => [['code' => 'a', 'sentence' => 'J-0001 does not balance.'], ['code' => 'b', 'sentence' => "J-0002 reads {$digest}."]]], 'Ledger checked: 2 problems found', [['Nothing wrong', 'No'], ['Entries', '2'], ['Lines', '4'], ['Debits', '$0.01'], ['Credits', '$0.02'], ['What was found', "J-0001 does not balance.\nJ-0002 reads \u{2026}."]]],
            'the documents checked' => [Action::DOCUMENTS_CHECKED, Action::SUBJECT_DOCUMENTS, null, null, ['passed' => true, 'invoices' => 1200, 'credit_notes' => 1, 'estimates' => 7, 'receipts' => 3, 'bills' => 32, 'schedules' => 5, 'answers' => 20, 'found' => 0, 'faults' => [], 'unfinished' => [], 'folders' => []], 'Stored documents and files checked: nothing wrong', [['Nothing wrong', 'Yes'], ['Invoices', '1,200'], ['Credit notes', '1'], ['Estimates', '7'], ['Attached files', '3'], ['Bills, their payments and vendor credits', '32'], ['Schedules', '5'], ['Dates of schedules answered', '20']]],
            'the documents checked, not to the end' => [Action::DOCUMENTS_CHECKED, Action::SUBJECT_DOCUMENTS, null, null, ['passed' => false, 'invoices' => 2, 'credit_notes' => 0, 'estimates' => null, 'receipts' => 1, 'bills' => 0, 'schedules' => 0, 'answers' => 0, 'found' => 3, 'faults' => [['code' => 'receipt_missing', 'type' => 'expense', 'id' => 14, 'name' => 'Expense 14', 'file' => 'parts.pdf'], ['code' => 'not_known_yet', 'type' => 'invoice', 'id' => 3, 'name' => 'INV-1062']], 'unfinished' => [['part' => 'estimates']], 'folders' => [['of' => 'receipts']]], 'Stored documents and files checked: 3 problems found, and not finished', [['Nothing wrong', 'No'], ['Invoices', '2'], ['Credit notes', '0'], ['Attached files', '1'], ['Bills, their payments and vendor credits', '0'], ['Schedules', '0'], ['Dates of schedules answered', '0'], ['Not checked to the end', 'estimates'], ['Folders that could not be opened', 'the folder of attached files'], ['What was found', "Expense 14: its attached file parts.pdf is missing.\nINV-1062: a problem was found that this version has no words for."], ['Found and not listed', '1']]],
            'a password reset on a server' => [Action::PASSWORD_RESET, Action::SUBJECT_USER, 1, null, ['name' => 'Odile Brandt', 'how' => 'server', 'signed_out' => 'all'], 'Password reset by a command on the server', [['Whose password', 'Odile Brandt'], ['How', 'By a command on the server'], ['Browsers signed out', 'All of them']]],
            'a receipt removed' => [Action::RECEIPT_REMOVED, Action::SUBJECT_VENDOR_BILL, 90, null, ['receipt_id' => 4, 'name' => 'statement-4000123412341234.pdf', 'reason' => 'Another bill\'s'], 'Receipt removed from Bill 90: statement-…1234.pdf', [['Kept with', 'Bill 90'], ['File', 'statement-…1234.pdf'], ['Reason', 'Another bill\'s']]],
            'a card\'s statement finished' => [Action::STATEMENT_FINISHED, Action::SUBJECT_STATEMENT, 90, null, ['account_id' => 'card', 'end_date' => '2027-04-30', 'closing_minor' => -16420, 'book_minor' => -16420, 'outstanding_minor' => 0, 'straddling_minor' => 0, 'bank_line_count' => 2, 'outstanding_count' => 0, 'straddling_count' => 0, 'last_entry_id' => 1, 'last_match_id' => 1], 'Statement of 2010 Credit card to April 30, 2027 finished, closing balance $164.20 owed', [['Account', '2010 Credit card'], ['Statement to', 'April 30, 2027'], ['Closing balance', '$164.20 owed'], ['Balance in the books', '$164.20 owed'], ['Bank lines', '2']]],
            'a bank number remembered' => [Action::BANK_ACCOUNT_REMEMBERED, Action::SUBJECT_BANK_ACCOUNT, 1, null, ['last_four' => '2216'], 'Bank number ending in 2216 remembered for 1010 Checking', [['Number ends in', '2216']]],
            'a bank number forgotten' => [Action::BANK_ACCOUNT_NUMBER_FORGOTTEN, Action::SUBJECT_BANK_ACCOUNT, 1, ['last_four' => '2216'], ['last_four' => null], 'Bank number ending in 2216 forgotten for 1010 Checking', [['Number ends in', '2216', 'None']]],
            'a bank rule changed' => [Action::BANK_RULE_CHANGED, Action::SUBJECT_BANK_RULE, 90, ['text' => 'ACH 123456789012'], ['text' => 'ACH PAYROLL'], 'Bank rule for "ACH …9012" changed', [['Text looked for', 'ACH …9012', 'ACH PAYROLL']]],
            'bank rules in another order' => [Action::BANK_RULES_REORDERED, Action::SUBJECT_BANK_RULE, null, ['rules' => [90, 91]], ['rules' => [91, 90]], 'Bank rules put in another order', []],
            'a bank start taken off' => [Action::BANK_START_TAKEN_OFF, Action::SUBJECT_BANK_START, 90, null, ['account_id' => 1, 'start_date' => '2027-04-30', 'reason' => 'Wrong day'], 'Bank start of 1010 Checking taken off', [['Account', '1010 Checking'], ['Start date', 'April 30, 2027'], ['Reason', 'Wrong day']]],
            'a statement undone' => [Action::STATEMENT_UNDONE, Action::SUBJECT_STATEMENT, 90, null, ['account_id' => 1, 'end_date' => '2027-04-30', 'reason' => 'A line missing'], 'Statement of 1010 Checking to April 30, 2027 undone', [['Account', '1010 Checking'], ['Statement to', 'April 30, 2027'], ['Reason', 'A line missing']]],
            'a credit taken off a bill' => [Action::BILL_APPLICATION_TAKEN_OFF, Action::SUBJECT_BILL_APPLICATION, 90, null, ['application_id' => 4, 'contact_id' => null, 'vendor_bill_id' => 7, 'from_type' => 'credit', 'from_id' => 2, 'amount_minor' => 4000, 'applied_date' => '2027-05-09', 'reason' => 'The wrong bill'], '$40.00 taken off Bill 7', [['Bill', 'Bill 7'], ['Amount', '$40.00'], ['It came from', 'Vendor credit 2'], ['Date', 'May 9, 2027'], ['Reason', 'The wrong bill']]],
            'a bill voided, as kept before bills took credits' => [Action::VENDOR_BILL_VOIDED, Action::SUBJECT_VENDOR_BILL, 90, null, $void, 'Bill 90 voided', [['Bill', 'Bill 90'], ...$saidOfTheVoid]],
            'a transfer voided' => [Action::TRANSFER_VOIDED, Action::SUBJECT_TRANSFER, 90, null, $void, 'Transfer 90 voided', [['Transfer', 'Transfer 90'], ...$saidOfTheVoid]],
            'a deposit voided' => [Action::DEPOSIT_VOIDED, Action::SUBJECT_DEPOSIT, 90, null, $void, 'Deposit 90 voided', [['Deposit', 'Deposit 90'], ...$saidOfTheVoid]],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  list<list<string>>  $rows
     */
    #[DataProvider('recordsOfTheOthers')]
    public function test_a_record_is_told_in_full(string $action, string $subject, ?int $id, ?array $before, ?array $after, string $sentence, array $rows): void
    {
        if (($after['account_id'] ?? null) === 'card') {
            $after['account_id'] = (int) LedgerAccount::query()->where('code', '2010')->value('id');
        }

        $record = $this->recordOf($action, $subject, $id, $before, $after);
        $line = $this->opened($record)->line;

        $this->assertSame($sentence, $line->sentence);
        $this->assertSame($rows, array_map(static fn (Row $row): array => $row->before === null ? [$row->label, $row->text] : [$row->label, $row->before, $row->text], $line->rows));
        $this->assertFalse($line->untold);
        $html = (string) $this->get(route('history.show', $record))->assertOk()->getContent();
        $this->assertStrictMarkup($html, $sentence);
        $this->assertStringNotContainsString(str_repeat('0a1b', 16), $html);
    }

    public function test_a_changed_line_whose_item_was_deleted_since_does_not_say_there_was_none(): void
    {
        $line = ['description' => 'Tuning', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => null, 'taxable' => false];
        $record = $this->recordOf(Action::INVOICE_DRAFT_CHANGED, Action::SUBJECT_INVOICE_DRAFT, 90, ['lines' => [['item_id' => 90000, ...$line]]], ['lines' => [['item_id' => null, ...$line]]]);

        $this->assertEquals([Row::change('Line 1, item', 'An item since deleted', 'None')], $this->opened($record)->line->rows);
    }

    public function test_a_change_of_the_business_leads_to_the_page_it_was_made_on(): void
    {
        $record = $this->recordOf(Action::BUSINESS_DETAILS_CHANGED, Action::SUBJECT_BUSINESS, null, ['phone' => null], ['phone' => '(555) 010-0143']);

        $this->assertSame(route('branding.edit'), $this->opened($record)->line->about?->url);
    }

    public function test_a_draft_saved_with_nothing_different_says_so(): void
    {
        $same = ['entry_date' => '2027-05-09', 'memo' => 'Strings', 'reverse_on' => null, 'lines' => []];
        $record = $this->recordOf(Action::DRAFT_CHANGED, Action::SUBJECT_DRAFT, 90, $same + ['version' => 1], $same + ['version' => 2]);
        $this->get(route('history.show', $record))->assertOk()->assertSee('It was saved, and nothing in it was different.');
    }
}
