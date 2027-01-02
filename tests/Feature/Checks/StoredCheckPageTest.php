<?php

namespace Tests\Feature\Checks;

use App\Checks\StoredCheckRecord;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\History\Action;
use App\History\History;
use App\Ledger\LedgerCheckRecord;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReadsTheHistory;
use Tests\Support\RecordsBills;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * "Check stored documents and files" in Settings › About: it finds what
 * `php artisan anvil:documents:check` finds, changes nothing, keeps one line of
 * the history, and never says "passed" of what it could not check. The sheets'
 * own figures are LarkspurChecksTest's.
 */
class StoredCheckPageTest extends TestCase
{
    use MakesReceiptFiles;
    use ReadsBookPages;
    use ReadsTheHistory;
    use RecordsBills;
    use RunsOnEngines;
    use SnapshotsBooks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
        // About's link to the source is the one address of another site.
        config(['anvil.source.url' => null, 'anvil.source.version_url' => null]);
    }

    private function about(): string
    {
        $html = (string) $this->get(route('about.show'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'about');
        $this->assertDoesNotMatchRegularExpression('/SHA-256|[0-9a-f]{64}/', $html);

        return $html;
    }

    private function check(): string
    {
        $this->post(route('documents.check'))->assertRedirect(route('about.show').'#checks');

        return $this->about();
    }

    /** @return array<string, mixed> what the last check kept */
    private function kept(): array
    {
        return (array) HistoryEntry::query()->where('action', Action::DOCUMENTS_CHECKED)->orderByDesc('id')->firstOrFail()->new_values;
    }

    private function withAReceipt(Expense $expense, string $name): Receipt
    {
        return app(Receipts::class)->attach($expense, $name, $this->receiptPdf($name), md5($name));
    }

    public function test_before_it_was_ever_run_the_panel_says_so_of_both(): void
    {
        $html = $this->about();
        $this->assertPageSays($html, 'Checks of your books', 'Owner only', 'The stored documents and files have not been checked here yet.', 'The ledger check has not been run here yet.', 'Check the ledger now', 'Check stored documents and files', 'Run both after restoring a backup.');
        $this->assertNull(app(StoredCheckRecord::class)->last());
    }

    public function test_it_writes_one_line_of_the_history_and_changes_nothing_else(): void
    {
        $this->withAReceipt($this->recordExpense($this->expenseForm(), 'expense'), 'a.pdf');
        $this->recordBill($this->billForm(), 'bill');
        [$rows, $files] = [$this->everyRow(), $this->filesKept()];

        $this->assertPageSays($this->check(), 'The stored documents and files were checked. Nothing is wrong.', 'Invoices and credit notes issued 0 and 0', 'Estimates 0', 'Attached files 1', 'Bills, their payments and vendor credits 1');

        $after = $this->everyRow();
        $line = array_pop($after['activity_history']);
        $this->assertSame([$rows, $files], [$after, $this->filesKept()]);
        $this->assertSame(['documents.checked', 'documents', null, null], [$line['action'], $line['subject_type'], $line['subject_id'], $line['old_values']]);
        $this->assertEquals(['passed' => true, 'invoices' => 0, 'credit_notes' => 0, 'estimates' => 0, 'receipts' => 1, 'bills' => 1, 'schedules' => 0, 'answers' => 0, 'found' => 0, 'faults' => [], 'unfinished' => [], 'folders' => []], $this->kept());

        // The message is for the one who pressed; the result stays. And pressed twice, there are two results.
        $this->assertStringNotContainsString('Nothing is wrong.', $this->about());
        $this->post(route('documents.check'))->assertRedirect();
        $this->assertSame(2, DB::table('activity_history')->where('action', 'documents.checked')->count());

        // The command keeps nothing.
        $this->assertSame(0, $this->artisanRun('anvil:documents:check')[0]);
        $this->assertSame(2, DB::table('activity_history')->where('action', 'documents.checked')->count());
    }

    public function test_it_is_the_owners_and_a_form_sent_with_its_token(): void
    {
        $route = Route::getRoutes()->getByName('documents.check');
        $this->assertNotNull($route);
        $this->assertSame(Route::getRoutes()->getByName('ledger.check')?->gatherMiddleware(), $route->gatherMiddleware());
        $this->assertSame(['POST'], $route->methods());
        $this->assertStringContainsString('name="_token"', (string) strstr($this->about(), route('documents.check')));

        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $this->post(route('documents.check'))->assertForbidden();
        $this->assertStringNotContainsString('Checks of your books', $this->about());
        $this->assertSame(0, DB::table('activity_history')->where('action', 'documents.checked')->count());
    }

    public function test_it_finds_what_the_command_finds_and_says_it_in_plain_words(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');
        $bill = $this->recordBill($this->billForm(), 'bill');
        $changed = $this->withAReceipt($expense, 'a & b.pdf');
        $missing = app(Receipts::class)->attach($transfer, 'c.pdf', $this->receiptPdf('c'), md5('c'));
        $store = ReceiptStore::store();
        file_put_contents($store->path($changed->sha256), 'changed');
        unlink($store->path($missing->sha256));
        DB::table('vendor_bill_lines')->where('vendor_bill_id', $bill->id)->update(['amount_minor' => 5001]);

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        preg_match_all('/^FAULT \((\w+)\)/m', $output, $codes);
        $html = $this->check();
        $this->assertSame($codes[1], array_column($this->kept()['faults'], 'code'));
        $this->assertCount(3, $codes[1]);

        $this->assertPageSays($html, 'The check of stored documents and files found 3 problems. Nothing was changed.', 'Found 3 problems',
            "Expense {$expense->id}: its attached file a & b.pdf has changed since it was added.",
            "Transfer {$transfer->id}: its attached file c.pdf is missing.",
            "Bill {$bill->id}: its total does not agree with its lines.",
            'one made before that holds the files as they were.', 'figures that come from them may be wrong', 'do not void or enter anything again');

        foreach ([route('expenses.show', $expense), route('expenses.transfers.show', $transfer), route('expenses.bills.show', $bill)] as $page) {
            $this->assertStringContainsString('href="'.$page.'"', $html);
            $this->get($page)->assertOk();
        }

        // Nothing is said of figures when records do not agree, and nothing was put right.
        $this->assertStringNotContainsString('not affected', $html);
        $this->assertSame('changed', file_get_contents($store->path($changed->sha256)));
        $this->assertStringNotContainsString($changed->sha256, (string) json_encode($this->kept()));

        $line = $this->linesOn($this->historyPage(['what' => 'checks']))[0];
        $this->assertSame('Stored documents and files checked: 3 problems found', $line['what']);
        $this->assertPageSays((string) $this->get(route('history.show', $line['id']))->assertOk()->getContent(), "Expense {$expense->id}: its attached file a & b.pdf has changed since it was added.");
        $this->assertFalse($this->opened($line['id'])->line->untold);
    }

    public function test_a_fault_about_what_is_gone_has_a_name_and_no_link(): void
    {
        History::record(Action::DOCUMENTS_CHECKED, Action::SUBJECT_DOCUMENTS, null, null, ['passed' => false, 'invoices' => 1, 'credit_notes' => 0, 'found' => 1, 'faults' => [['code' => 'pdf_missing', 'type' => 'invoice', 'id' => 999, 'name' => 'INV-9999']]]);
        $html = $this->about();
        $this->assertPageSays($html, 'INV-9999: its stored PDF is missing.', 'one made before it went missing holds the file as it was.', 'Invoices and credit notes issued 1 and 0', 'Estimates Not checked to the end');
        $this->assertStringNotContainsString('/sales/invoices/999', $html);
    }

    public function test_very_many_faults_are_counted_and_at_most_fifty_are_kept_with_one_of_every_kind(): void
    {
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $bill = $this->recordBill($this->billForm(), 'bill');
        $receipt = (array) DB::table('receipts')->where('id', $this->withAReceipt($expense, 'a.pdf')->id)->first();
        unset($receipt['id']);

        foreach (array_chunk(range(1, 1299), 100) as $some) {
            DB::table('receipts')->insert(array_map(static fn (int $n): array => ['request_key' => md5("more {$n}"), 'name' => str_repeat("\u{1F4CE}", 40)." {$n}.pdf"] + $receipt, $some));
        }

        unlink(ReceiptStore::store()->path($receipt['sha256']));
        DB::table('vendor_bill_lines')->where('vendor_bill_id', $bill->id)->update(['amount_minor' => 5001]);

        $html = $this->check();
        $this->assertPageSays($html, 'found 1,301 problems.', 'And 1,251 more, not listed here.', "Bill {$bill->id}: its total does not agree with its lines.");
        $kept = $this->kept();
        $this->assertSame([1301, StoredCheckRecord::MOST_KEPT], [$kept['found'], count($kept['faults'])]);
        $this->assertLessThan(65536, strlen((string) DB::table('activity_history')->where('action', 'documents.checked')->value('new_values')));

        $line = $this->linesOn($this->historyPage(['what' => 'checks']))[0];
        $this->assertSame('Stored documents and files checked: 1,301 problems found', $line['what']);
        $this->assertPageSays((string) $this->get(route('history.show', $line['id']))->getContent(), 'Found and not listed 1,251');
    }

    public function test_a_folder_that_is_gone_is_said_to_be(): void
    {
        $this->withAReceipt($this->recordExpense($this->expenseForm(), 'expense'), 'a.pdf');
        $folder = ReceiptStore::store()->folder();
        rename($folder, "{$folder} moved");

        $html = $this->check();
        $this->assertPageSays($html, 'its attached file a.pdf is missing.', 'The folder of attached files is missing or can\'t be opened, so every file in it counts as missing.', 'The figures in the books are not affected.');
        $this->assertStringNotContainsString($folder, $html);
        $this->assertDirectoryDoesNotExist($folder, 'it is not made again');
    }

    public function test_a_file_that_cannot_be_read_is_not_said_to_have_changed_or_passed(): void
    {
        $file = ReceiptStore::store()->path($this->withAReceipt($this->recordExpense($this->expenseForm(), 'expense'), 'a.pdf')->sha256);
        // On Windows a file another program holds locked can't be read; elsewhere, one without the right to.
        $held = fopen($file, 'r+b');
        $this->assertIsResource($held);
        PHP_OS_FAMILY === 'Windows' ? flock($held, LOCK_EX) : chmod($file, 0);

        try {
            if (@hash_file('sha256', $file) !== false) {
                $this->markTestSkipped('this account may read every file');
            }

            $html = $this->check();
        } finally {
            fclose($held);
            chmod($file, 0600);
        }

        $this->assertPageSays($html, 'found a problem.', 'its attached file a.pdf could not be read, so it was not checked.', 'Whether it changed is not known. Check again later.');
        $this->assertStringNotContainsString('has changed since', $html);
        $this->assertStringNotContainsString('not affected', $html);
        $this->assertPageSays($this->check(), 'Nothing is wrong.');
    }

    public function test_a_part_that_stops_on_an_error_is_not_said_to_have_passed_and_the_others_are_checked(): void
    {
        $this->recordBill($this->billForm(), 'bill');
        $receipt = $this->withAReceipt($this->recordExpense($this->expenseForm(), 'expense'), 'a.pdf');
        Schema::drop('vendor_credit_draws');

        $html = $this->check();
        $this->assertPageSays($html, 'The check of stored documents and files could not be finished. Nothing was changed.', 'Not finished', 'Attached files 1', 'Bills, their payments and vendor credits Not checked to the end', 'Not checked to the end: bills, their payments and vendor credits. So this is not a full result.');
        $this->assertStringNotContainsString('Nothing is wrong', $html);
        $this->assertSame([false, null, [['part' => 'bills']]], [$this->kept()['passed'], $this->kept()['bills'], $this->kept()['unfinished']]);
        $this->assertSame('Stored documents and files checked: not finished', $this->linesOn($this->historyPage(['what' => 'checks']))[0]['what']);

        unlink(ReceiptStore::store()->path($receipt->sha256));
        $html = $this->check();
        $this->assertPageSays($html, 'found a problem.', 'its attached file a.pdf is missing.', 'So this is not a full result.');
        $this->assertStringNotContainsString('not affected', $html);
        $this->assertSame('Stored documents and files checked: 1 problem found, and not finished', $this->linesOn($this->historyPage(['what' => 'checks']))[0]['what']);
    }

    public function test_both_checks_can_have_failed_and_each_says_what_it_found(): void
    {
        $receipt = $this->withAReceipt($this->recordExpense($this->expenseForm(), 'expense'), 'a.pdf');
        unlink(ReceiptStore::store()->path($receipt->sha256));
        // ledger-write-ok: a test corrupts a copy of the ledger
        DB::table('ledger_entries')->where('number', 'J-0002')->update(['memo' => 'Changed outside the app']);

        $this->post(route('ledger.check'))->assertRedirect(route('about.show').'#ledger-check');
        $this->assertPageSays($this->about(), 'The ledger check found a problem.');
        $html = $this->check();
        $this->assertPageSays($html, 'its attached file a.pdf is missing.', 'J-0002 does not match its fingerprint');
        $this->assertSame(2, substr_count($html, '<span class="chip off">Found a problem</span>'));
        $this->assertNotNull(app(LedgerCheckRecord::class)->lastFailed(), 'the other check does not touch its result');
    }
}
