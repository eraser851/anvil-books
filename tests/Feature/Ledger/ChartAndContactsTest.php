<?php

namespace Tests\Feature\Ledger;

use App\Contacts\Contacts;
use App\History\Action;
use App\Ledger\ChartCsv;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Ledger\StarterChart;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The chart of accounts' service, the starter charts, the chart's CSV
 * (preview, all-or-nothing import, export and the round trip) and the
 * contacts' service (order step 8). Every write is one history line; every
 * refusal is a named reason with its sentence, and writes nothing.
 */
class ChartAndContactsTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->travelTo('2026-01-01 12:00:00');
    }

    /** @return array{0: list<string>, 1: string} the reasons and the message */
    private function refusedBy(\Closure $attempt): array
    {
        $before = [DB::table('ledger_accounts')->count(), DB::table('contacts')->count(), DB::table('activity_history')->count()];

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, [DB::table('ledger_accounts')->count(), DB::table('contacts')->count(), DB::table('activity_history')->count()], 'a refusal writes nothing');

            return [$refused->reasons(), $refused->getMessage()];
        }

        $this->fail('It was not refused.');
    }

    /** @param list<LineInput> $lines */
    private function postEntry(string $date, string $memo, array $lines): void
    {
        static $draft = 0;
        app(Posting::class)->post(new EntryInput(new Source('journal_draft', ++$draft, 'posted'), $date, $memo, 'journal', $lines));
    }

    private function account(string $code): LedgerAccount
    {
        return LedgerAccount::query()->where('code', $code)->firstOrFail();
    }

    public function test_accounts_are_added_and_changed_with_one_history_line_each(): void
    {
        $chart = app(ChartOfAccounts::class);
        $account = $chart->create(['code' => '6050', 'name' => ' Office supplies ', 'type' => 'expense', 'subtype' => 'expense']);
        $this->assertSame(['6050', 'Office supplies', false, null], [$account->code, $account->name, $account->contra, $account->role]);

        $depreciation = $chart->create(['code' => '1510', 'name' => 'Accumulated depreciation', 'type' => 'asset', 'subtype' => 'accumulated_depreciation']);
        $this->assertTrue($depreciation->contra, 'counts down by its subtype');

        $chart->change($account, ['name' => 'Office supplies and postage', 'description' => 'Paper, toner, stamps']);
        $chart->change($account, ['name' => 'Office supplies and postage']);

        $history = HistoryEntry::query()->orderBy('id')->get();
        $this->assertSame([Action::ACCOUNT_CREATED, Action::ACCOUNT_CREATED, Action::ACCOUNT_CHANGED], $history->pluck('action')->all(), 'a change to nothing writes nothing');
        $this->assertSame(['name' => 'Office supplies', 'description' => null], $history[2]->old_values);
        $this->assertSame(['name' => 'Office supplies and postage', 'description' => 'Paper, toner, stamps'], $history[2]->new_values);
        $this->assertSame([Action::SUBJECT_ACCOUNT, $account->id], [$history[2]->subject_type, $history[2]->subject_id]);
    }

    public function test_each_refusal_adding_or_changing_an_account_is_named_and_writes_nothing(): void
    {
        $chart = app(ChartOfAccounts::class);
        $chart->create(['code' => '6050', 'name' => 'Office supplies', 'type' => 'expense', 'subtype' => 'expense']);
        $advertising = $chart->create(['code' => '6070', 'name' => 'Advertising', 'type' => 'expense', 'subtype' => 'expense']);

        // BM19, in the mockup's words.
        $this->assertSame([[Reasons::CODE_USED], 'Code 6050 is already 6050 Office supplies. Each code is used once.'], $this->refusedBy(static fn () => $chart->change($advertising, ['code' => '6050'])));
        $this->assertSame([Reasons::CODE_USED], $this->refusedBy(static fn () => $chart->create(['code' => '6050', 'name' => 'Postage', 'type' => 'expense', 'subtype' => 'expense']))[0]);

        // BM21's sentence comes from the service, the same for the form and the import.
        $this->assertSame([[Reasons::SUBTYPE_MISMATCH], 'Credit card is a liability subtype; an asset can\'t take it.'], $this->refusedBy(static fn () => $chart->create(['code' => '1090', 'name' => 'Card', 'type' => 'asset', 'subtype' => 'credit_card'])));

        $this->assertSame([Reasons::CODE_INVALID], $this->refusedBy(static fn () => $chart->create(['code' => '60a', 'name' => 'X', 'type' => 'expense', 'subtype' => 'expense']))[0]);
        $this->assertSame([Reasons::CODE_INVALID], $this->refusedBy(static fn () => $chart->create(['code' => '12', 'name' => 'X', 'type' => 'expense', 'subtype' => 'expense']))[0]);
        $this->assertSame([Reasons::NAME_REQUIRED], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => '  ', 'type' => 'expense', 'subtype' => 'expense']))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => str_repeat('a', 121), 'type' => 'expense', 'subtype' => 'expense']))[0]);
        $this->assertSame([Reasons::UNKNOWN_TYPE], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => 'X', 'type' => 'cost', 'subtype' => 'expense']))[0]);
        $this->assertSame([Reasons::UNKNOWN_SUBTYPE], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => 'X', 'type' => 'expense', 'subtype' => 'overhead']))[0]);
        $this->assertSame([Reasons::UNKNOWN_ROLE], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => 'X', 'type' => 'expense', 'subtype' => 'expense', 'role' => 'petty_cash']))[0]);
        $this->assertSame([Reasons::ROLE_TYPE_MISMATCH], $this->refusedBy(static fn () => $chart->create(['code' => '6080', 'name' => 'X', 'type' => 'expense', 'subtype' => 'expense', 'role' => 'receivables']))[0]);

        // Several refusals at once, each named.
        $this->assertSame([Reasons::CODE_USED, Reasons::NAME_REQUIRED, Reasons::SUBTYPE_MISMATCH], $this->refusedBy(static fn () => $chart->create(['code' => '6070', 'name' => '', 'type' => 'income', 'subtype' => 'expense']))[0]);
    }

    public function test_the_type_is_fixed_once_an_account_has_lines_and_roles_move_but_are_never_dropped(): void
    {
        $this->loadTheLarkspurChart();
        $chart = app(ChartOfAccounts::class);
        $this->stepOn('2026-01-02');

        // Before any line: the type may change.
        $chart->change($this->account('6070'), ['type' => 'asset', 'subtype' => 'other_asset']);
        $chart->change($this->account('6070'), ['type' => 'expense', 'subtype' => 'expense']);

        $this->postEntry('2026-01-02', 'Ad', [new LineInput('6070', 10000), new LineInput('1010', -10000)]);

        // BM18.
        $this->assertSame([[Reasons::TYPE_FIXED], 'The type can\'t change: entries are posted to this account.'], $this->refusedBy(fn () => $chart->change($this->account('6070'), ['type' => 'asset', 'subtype' => 'other_asset'])));
        $this->assertSame([Reasons::TYPE_FIXED], $this->refusedBy(fn () => $chart->change($this->account('6070'), ['contra' => true]))[0]);
        // The subtype within the type, the name, the code still change.
        $chart->change($this->account('6070'), ['code' => '6075', 'name' => 'Advertising and promotion']);
        $this->assertSame('Advertising and promotion', $this->account('6075')->name);

        // A role moves: one account holds it, and the move is two history lines in one batch.
        $last = (int) DB::table('activity_history')->max('id');
        $chart->create(['code' => '3810', 'name' => 'Retained earnings, new', 'type' => 'equity', 'subtype' => 'retained_earnings', 'role' => 'retained_earnings']);
        $this->assertNull($this->account('3800')->role);
        $this->assertSame('retained_earnings', $this->account('3810')->role);
        $moved = HistoryEntry::query()->where('id', '>', $last)->orderBy('id')->get();
        $this->assertSame([Action::ACCOUNT_CHANGED, Action::ACCOUNT_CREATED], $moved->pluck('action')->all());
        $this->assertNotNull($moved[0]->batch);
        $this->assertSame($moved[0]->batch, $moved[1]->batch);

        // A role is never dropped, only moved; receivables move only to an account with no lines.
        $this->assertSame([Reasons::ROLE_CANNOT_BE_DROPPED], $this->refusedBy(fn () => $chart->change($this->account('3810'), ['role' => null]))[0]);
        $this->stepOn('2026-01-03');
        $this->postEntry('2026-01-03', 'Owed', [new LineInput('1300', 5000), new LineInput('1010', -5000)]);
        $this->assertSame([Reasons::ROLE_NEEDS_UNUSED_ACCOUNT], $this->refusedBy(fn () => $chart->change($this->account('1300'), ['role' => 'receivables']))[0]);
    }

    public function test_retiring_is_refused_with_a_balance_or_a_role_and_restoring_brings_it_back(): void
    {
        $this->loadTheLarkspurChart();
        $chart = app(ChartOfAccounts::class);
        $this->stepOn('2026-01-02');
        $this->postEntry('2026-01-02', 'Move to savings', [new LineInput('1020', 608513), new LineInput('1010', -608513)]);

        $this->assertSame([[Reasons::RETIRE_WITH_BALANCE], 'Savings wasn\'t retired. It has a balance of $6,085.13 on January 2, 2026. Move the balance to another account with a journal entry, then retire it.'], $this->refusedBy(fn () => $chart->retire($this->account('1020'))));
        $this->assertSame([[Reasons::RETIRE_ROLE_HELD], '3900 Opening balance equity holds the role Opening balance equity. Move the role to another account first, then retire it.'], $this->refusedBy(fn () => $chart->retire($this->account('3900'))));

        // A later-dated line counts: the balance on its date.
        $this->stepOn('2026-01-03');
        $this->postEntry('2026-01-03', 'Back to checking', [new LineInput('1010', 608513), new LineInput('1020', -608513)]);
        $this->postEntry('2026-03-01', 'Prepaid', [new LineInput('1300', 1000), new LineInput('1010', -1000)]);
        $this->assertSame('Prepaid insurance wasn\'t retired. It has a balance of $10.00 on March 1, 2026. Move the balance to another account with a journal entry, then retire it.', $this->refusedBy(fn () => $chart->retire($this->account('1300')))[1]);

        $retired = $chart->retire($this->account('1020'));
        $this->assertTrue($retired->isRetired());
        $this->assertSame($retired->retired_at?->format('Y-m-d H:i:s'), $chart->retire($retired)->retired_at?->format('Y-m-d H:i:s'), 'retiring again changes nothing');
        $this->assertFalse($chart->restore($retired)->isRetired());
        $this->assertSame([Action::ACCOUNT_RETIRED, Action::ACCOUNT_RESTORED], HistoryEntry::query()->where('subject_type', Action::SUBJECT_ACCOUNT)->where('subject_id', $retired->id)->where('action', '!=', Action::ACCOUNT_CREATED)->orderBy('id')->pluck('action')->all());
    }

    public function test_the_starter_charts_are_added_once_to_an_empty_chart(): void
    {
        $starter = app(StarterChart::class);
        $this->assertSame([], $starter->start('import-later'));

        $added = $starter->start('template');
        $this->assertCount(count(StarterChart::STANDARD), $added);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::CHART_ADDED)->count());
        $this->assertSame(1, HistoryEntry::query()->whereIn('action', [Action::ACCOUNT_CREATED, Action::CHART_ADDED])->distinct()->count('batch'), 'one batch');
        $this->assertSame(['1050', '1060', '1200', '2100', '2200', '3800', '3900', '6090'], LedgerAccount::query()->whereNotNull('role')->orderBy('code')->pluck('code')->map('strval')->all());
        $this->assertTrue($this->account('1510')->contra);
        $this->assertTrue($this->account('3020')->contra);
        $this->assertSame(2, LedgerAccount::query()->where('contra', true)->count() - 1, 'accumulated depreciation twice and owner\'s draws');

        $this->assertSame([], $starter->start('template'), 'a retry adds nothing');
        $this->assertSame([[Reasons::CHART_NOT_EMPTY], 'The chart already has 40 accounts; the pair of retained earnings and opening balance equity accounts is added only to an empty chart. Add accounts one at a time or from a CSV file instead.'], $this->refusedBy(static fn () => $starter->start('empty')));

        $this->expectException(\InvalidArgumentException::class);
        $starter->start('everything');
    }

    public function test_the_empty_choice_adds_only_the_two_accounts_with_roles(): void
    {
        $added = app(StarterChart::class)->start('empty');
        $this->assertSame(['3800' => 'retained_earnings', '3900' => 'opening_balance_equity'], collect($added)->mapWithKeys(static fn (LedgerAccount $account): array => [(string) $account->code => $account->role])->all());
    }

    public function test_a_chart_csv_is_previewed_row_by_row_then_imported_all_or_nothing(): void
    {
        app(StarterChart::class)->start('empty');
        $csv = app(ChartCsv::class);
        $file = "Code,Name,Type,Subtype,Role\r\n"
            ."1010,Checking,Asset,Bank,\r\n"
            ."1090,Card,asset,credit card,\r\n"
            ."2010,Credit card,Liability,Credit card,\r\n"
            ."1010,Checking again,asset,bank,\r\n"
            ."3800,Retained earnings,equity,retained earnings,retained earnings\r\n"
            ."3810,Second earnings,equity,retained earnings,retained earnings\r\n";

        $preview = $csv->preview($file);
        $this->assertSame(0, LedgerAccount::query()->whereNotIn('code', ['3800', '3900'])->count(), 'a preview writes nothing');
        $this->assertSame(['ready', 'refused', 'ready', 'refused', 'unchanged', 'refused'], array_map(static fn ($row): string => $row->status(), $preview->rows));
        $this->assertSame([2, 3, 4, 5, 6, 7], array_map(static fn ($row): int => $row->row, $preview->rows));
        // BM21.
        $this->assertSame('Credit card is a liability subtype; an asset can\'t take it.', $preview->rows[1]->refusals[0]->sentence);
        $this->assertSame([Reasons::CODE_REPEATED], array_map(static fn ($refusal): string => $refusal->reason, $preview->rows[3]->refusals));
        $this->assertSame([Reasons::ROLE_TAKEN], array_map(static fn ($refusal): string => $refusal->reason, $preview->rows[5]->refusals));

        // "Nothing is added until every row is ready."
        [$reasons, $message] = $this->refusedBy(static fn () => $csv->import($file));
        $this->assertSame([Reasons::SUBTYPE_MISMATCH, Reasons::CODE_REPEATED, Reasons::ROLE_TAKEN], $reasons);
        $this->assertStringStartsWith('Row 3: Credit card is a liability subtype', $message);

        $good = "Code,Name,Type,Subtype\r\n1010,Checking,Asset,Bank\r\n2010,Credit card,Liability,Credit card\r\n3800,Retained earnings,equity,retained earnings\r\n";
        $this->assertCount(2, $csv->import($good));
        $this->assertSame([], $csv->import($good), 'importing the same file again adds nothing');
        $this->assertSame(2, HistoryEntry::query()->where('action', Action::CHART_ADDED)->count(), 'the empty chart, then the file; the repeat wrote nothing');

        // A file that is not a chart.
        $this->assertSame([Reasons::FILE_UNREADABLE], $this->refusedBy(static fn () => $csv->import("Account,Amount\r\nChecking,10\r\n"))[0]);
        $this->assertSame([Reasons::FILE_UNREADABLE], $this->refusedBy(static fn () => $csv->import(''))[0]);
    }

    public function test_the_larkspur_chart_exported_and_imported_into_an_empty_install_is_the_same_chart(): void
    {
        $this->loadTheLarkspurChart();
        $exported = app(ChartCsv::class)->export();
        $chart = static fn (): array => LedgerAccount::query()->orderBy('code')->get()
            ->map(static fn (LedgerAccount $account): array => [(string) $account->code, $account->name, $account->type, $account->subtype, $account->contra, $account->role, $account->description, $account->retired_at?->format('Y-m-d')])
            ->all();
        $before = $chart();
        $this->assertStringStartsWith("\xEF\xBB\xBFcode,name,type,subtype,counts down,role,description,retired on\r\n1010,Checking,asset,bank,no,,,\r\n", $exported);
        $this->assertStringContainsString("6110,Trade show fees,expense,expense,no,,,2026-02-01\r\n", $exported);

        // An empty install: every account goes.
        DB::table('activity_history')->delete();
        DB::table('ledger_accounts')->delete();

        app(ChartCsv::class)->import($exported);
        $this->assertSame($before, $chart());
        $this->assertSame(33, HistoryEntry::query()->where('action', Action::ACCOUNT_CREATED)->count());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::ACCOUNT_RETIRED)->count());
        $this->assertSame($exported, app(ChartCsv::class)->export(), 'the export of the import is the same file');
    }

    public function test_contacts_are_added_changed_retired_and_restored_with_one_history_line_each(): void
    {
        $contacts = app(Contacts::class);

        $this->assertSame([Reasons::NAME_REQUIRED], $this->refusedBy(static fn () => $contacts->create(['name' => ' ', 'is_customer' => false, 'is_vendor' => false]))[0]);
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy(static fn () => $contacts->create(['name' => 'Long', 'is_customer' => true, 'is_vendor' => false, 'phone' => str_repeat('5', 41)]))[0]);

        $contact = $contacts->create(['name' => ' Brightwater Mutual ', 'is_customer' => false, 'is_vendor' => true, 'email' => 'billing@example.test', 'phone' => '']);
        $this->assertSame(['Brightwater Mutual', false, true, 'billing@example.test', null], [$contact->name, $contact->is_customer, $contact->is_vendor, $contact->email, $contact->phone]);

        $contacts->change($contact, ['is_customer' => true]);
        $contacts->change($contact, ['is_customer' => true]);

        $retired = $contacts->retire($contact);
        $this->assertNotNull($retired->retired_at);
        $contacts->retire($contact);
        $this->assertNull($contacts->restore($contact)->retired_at);

        $this->assertSame([Action::CONTACT_CREATED, Action::CONTACT_CHANGED, Action::CONTACT_RETIRED, Action::CONTACT_RESTORED], HistoryEntry::query()->orderBy('id')->pluck('action')->all());
        $changed = HistoryEntry::query()->where('action', Action::CONTACT_CHANGED)->sole();
        $this->assertSame([['is_customer' => false], ['is_customer' => true]], [$changed->old_values, $changed->new_values]);
        $this->assertSame(1, Contact::query()->count());
    }

    public function test_a_contact_may_be_neither_a_customer_nor_a_vendor_and_become_one_later(): void
    {
        $contacts = app(Contacts::class);
        $contact = $contacts->create(['name' => 'Oxbrindle Town Hall', 'is_customer' => false, 'is_vendor' => false]);
        $this->assertSame([false, false], [$contact->fresh()->is_customer, $contact->fresh()->is_vendor]);

        $contacts->retire($contact);
        $contacts->restore($contact);
        $this->assertTrue($contacts->change($contact, ['is_customer' => true])->is_customer);
        $contact = $contacts->change($contact->id, ['is_customer' => false]);
        $this->assertSame([false, false], [$contact->is_customer, $contact->is_vendor], 'and back, with no document in the books');
    }
}
