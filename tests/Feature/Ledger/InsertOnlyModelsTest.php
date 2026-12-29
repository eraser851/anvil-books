<?php

namespace Tests\Feature\Ledger;

use App\Ledger\InsertOnlyTables;
use App\Models\BankImport;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankMatchRemoval;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Concerns\InsertOnly;
use App\Models\Concerns\InsertOnlyException;
use App\Models\CreditApplication;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateInvoicing;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceLine;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\LockChange;
use App\Models\Receipt;
use App\Models\ReceiptRemoval;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use App\Models\RefundDraw;
use App\Models\ScheduleOccurrence;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditLine;
use App\Models\VendorCreditRefund;
use App\Models\WriteOff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesBankRows;
use Tests\Support\WritesBillRows;
use Tests\Support\WritesEstimateRows;
use Tests\Support\WritesExpenseRows;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesScheduleRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The insert-only rule at the model level: a row of any table of the one
 * list (the ledger's, the lock changes, the history, invoicing's nine
 * document tables and its two settlement records, the five tables of
 * expenses, the thirteen of the bank's side, the eight of bills, the
 * answers to schedules' dates, and issued estimates with their lines, answers and lines copied to invoices) can be added through its model and never changed
 * or deleted, whichever way Eloquent offers, events or no events. Every attempt
 * throws and leaves every row as it was.
 */
class InsertOnlyModelsTest extends TestCase
{
    use RunsOnEngines;
    use WritesBankRows;
    use WritesBillRows;
    use WritesEstimateRows;
    use WritesExpenseRows;
    use WritesInvoicingRows;
    use WritesScheduleRows;
    use WritesTheLarkspurLedger;

    /** @return array<string, array{class-string<Model>, string, string}> model, table, a column to change */
    public static function insertOnlyModels(): array
    {
        return [
            'ledger entries' => [LedgerEntry::class, 'ledger_entries', 'memo'],
            'ledger lines' => [LedgerLine::class, 'ledger_lines', 'amount_minor'],
            'lock changes' => [LockChange::class, 'lock_changes', 'reason'],
            'history' => [HistoryEntry::class, 'activity_history', 'action'],
            'invoices' => [Invoice::class, 'invoices', 'memo'],
            'invoice lines' => [InvoiceLine::class, 'invoice_lines', 'amount_minor'],
            'credit notes' => [CreditNote::class, 'credit_notes', 'reason'],
            'credit note lines' => [CreditNoteLine::class, 'credit_note_lines', 'description'],
            'customer payments' => [CustomerPayment::class, 'customer_payments', 'amount_minor'],
            'customer refunds' => [CustomerRefund::class, 'customer_refunds', 'memo'],
            'write-offs' => [WriteOff::class, 'write_offs', 'reason'],
            'applications' => [InvoiceApplication::class, 'applications', 'amount_minor'],
            'voids' => [DocumentVoid::class, 'voids', 'reason'],
            'credit applications' => [CreditApplication::class, 'credit_applications', 'applied_date'],
            'refund draws' => [RefundDraw::class, 'refund_draws', 'amount_minor'],
            'expenses' => [Expense::class, 'expenses', 'amount_minor'],
            'expense lines' => [ExpenseLine::class, 'expense_lines', 'amount_minor'],
            'transfers' => [Transfer::class, 'transfers', 'memo'],
            'receipts' => [Receipt::class, 'receipts', 'name'],
            'receipt removals' => [ReceiptRemoval::class, 'receipt_removals', 'reason'],
            'bank starts' => [BankStart::class, 'bank_starts', 'start_date'],
            'bank start items' => [BankStartItem::class, 'bank_start_items', 'amount_minor'],
            'bank start removals' => [BankStartRemoval::class, 'bank_start_removals', 'reason'],
            'bank imports' => [BankImport::class, 'bank_imports', 'file_name'],
            'bank import removals' => [BankImportRemoval::class, 'bank_import_removals', 'reason'],
            'bank lines' => [BankLine::class, 'bank_lines', 'description'],
            'bank matches' => [BankMatch::class, 'bank_matches', 'made'],
            'bank match lines' => [BankMatchLine::class, 'bank_match_lines', 'amount_minor'],
            'bank match removals' => [BankMatchRemoval::class, 'bank_match_removals', 'reason'],
            'reconciliations' => [Reconciliation::class, 'reconciliations', 'end_date'],
            'reconciliation undos' => [ReconciliationUndo::class, 'reconciliation_undos', 'reason'],
            'deposits' => [Deposit::class, 'deposits', 'amount_minor'],
            'deposit lines' => [DepositLine::class, 'deposit_lines', 'amount_minor'],
            'vendor bills' => [VendorBill::class, 'vendor_bills', 'due_date'],
            'vendor bill lines' => [VendorBillLine::class, 'vendor_bill_lines', 'amount_minor'],
            'vendor credits' => [VendorCredit::class, 'vendor_credits', 'number'],
            'vendor credit lines' => [VendorCreditLine::class, 'vendor_credit_lines', 'amount_minor'],
            'bill payments' => [BillPayment::class, 'bill_payments', 'amount_minor'],
            'bill applications' => [BillApplication::class, 'bill_applications', 'amount_minor'],
            'vendor credit refunds' => [VendorCreditRefund::class, 'vendor_credit_refunds', 'reference'],
            'vendor credit draws' => [VendorCreditDraw::class, 'vendor_credit_draws', 'amount_minor'],
            'schedule occurrences' => [ScheduleOccurrence::class, 'schedule_occurrences', 'reason'],
            'estimates' => [Estimate::class, 'estimates', 'good_until'],
            'estimate lines' => [EstimateLine::class, 'estimate_lines', 'amount_minor'],
            'estimate answers' => [EstimateAnswer::class, 'estimate_answers', 'note'],
            'estimate lines copied to invoices' => [EstimateInvoicing::class, 'estimate_invoicings', 'draft_line_no'],
        ];
    }

    /**
     * Every way Eloquent offers to change or delete, each a call on a model
     * that exists in the table (or on its queries).
     *
     * @return array<string, callable(Model, string): mixed>
     */
    private static function attempts(): array
    {
        return [
            'save a change' => static function (Model $model, string $column): mixed {
                $model->setAttribute($column, $column === 'amount_minor' ? 1 : 'changed');

                return $model->save();
            },
            'update()' => static fn (Model $model, string $column): mixed => $model->update([$column => $column === 'amount_minor' ? 1 : 'changed']),
            'updateQuietly()' => static fn (Model $model, string $column): mixed => $model->updateQuietly([$column => $column === 'amount_minor' ? 1 : 'changed']),
            'saveQuietly() of a change' => static function (Model $model, string $column): mixed {
                $model->setAttribute($column, $column === 'amount_minor' ? 1 : 'changed');

                return $model->saveQuietly();
            },
            'a change without events' => static fn (Model $model, string $column): mixed => Model::withoutEvents(static function () use ($model, $column): mixed {
                $model->setAttribute($column, $column === 'amount_minor' ? 1 : 'changed');

                return $model->save();
            }),
            'a bulk touch()' => static fn (Model $model, string $column): mixed => $model::query()->touch($column),
            'increment()' => static fn (Model $model): mixed => $model->increment('id'),
            'delete()' => static fn (Model $model): mixed => $model->delete(),
            'deleteQuietly()' => static fn (Model $model): mixed => $model->deleteQuietly(),
            'forceDelete()' => static fn (Model $model): mixed => $model->forceDelete(),
            'destroy()' => static fn (Model $model): mixed => $model::destroy($model->getKey()),
            'a bulk update' => static fn (Model $model, string $column): mixed => $model::query()->whereKey($model->getKey())->update([$column => $column === 'amount_minor' ? 1 : 'changed']),
            'a bulk delete' => static fn (Model $model): mixed => $model::query()->whereKey($model->getKey())->delete(),
            'a bulk forceDelete' => static fn (Model $model): mixed => $model::query()->forceDelete(),
            'a bulk increment' => static fn (Model $model): mixed => $model::query()->increment('id'),
            'a bulk decrementEach' => static fn (Model $model): mixed => $model::query()->decrementEach(['id' => 1]),
            'upsert' => static fn (Model $model, string $column): mixed => $model::query()->upsert([$model->getAttributes()], ['id'], [$column]),
            'updateOrInsert' => static fn (Model $model, string $column): mixed => $model::query()->updateOrInsert(['id' => $model->getKey()], [$column => 'changed']),
            'truncate()' => static fn (Model $model): mixed => $model::truncate(),
        ];
    }

    /** @param class-string<Model> $class */
    #[DataProvider('insertOnlyModels')]
    public function test_every_way_to_change_or_delete_a_row_throws_and_changes_nothing(string $class, string $table, string $column): void
    {
        $this->writeTheLarkspurLedger();
        $this->writeInvoicingRows();
        $this->writeExpenseRows();
        $this->writeBankRows();
        $this->writeBillRows();
        $this->writeScheduleRows();
        $this->writeEstimateRows();
        $before = $this->rowsOf($table);

        foreach (self::attempts() as $name => $attempt) {
            $model = $class::query()->orderBy('id')->firstOrFail();

            try {
                $attempt($model, $column);
                $this->fail("{$name} on {$table} should have thrown.");
            } catch (InsertOnlyException $e) {
                $this->assertStringContainsString("The table {$table} is insert-only", $e->getMessage(), $name);
            }

            $this->assertSame($before, $this->rowsOf($table), "{$name} changed {$table}");
        }
    }

    public function test_the_one_list_names_each_insert_only_model_and_a_model_off_the_list_is_refused(): void
    {
        $listed = [];

        foreach (InsertOnlyTables::TABLES as $table => $entry) {
            $class = 'App\\Models\\'.$entry['model'];
            $this->assertContains(InsertOnly::class, class_uses_recursive($class), $class);
            $this->assertSame($table, (new $class)->getTable());
            $listed[] = $class;
        }

        // The data provider above is the list, so every way to write is tried on every listed table.
        $this->assertSame($listed, array_column(self::insertOnlyModels(), 0));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not in App\\Ledger\\InsertOnlyTables::TABLES');

        $offTheList = new class extends Model
        {
            use InsertOnly;

            protected $table = 'contacts';
        };
        $offTheList->newQuery();
    }

    public function test_a_relation_cannot_change_or_delete_an_entrys_lines(): void
    {
        $this->writeTheLarkspurLedger();
        $before = $this->rowsOf('ledger_lines');
        $entry = LedgerEntry::query()->where('number', 'J-0001')->firstOrFail();

        foreach ([fn () => $entry->lines()->update(['memo' => 'changed']), fn () => $entry->lines()->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A change through the relation should have thrown.');
            } catch (InsertOnlyException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($before, $this->rowsOf('ledger_lines'));
    }

    public function test_rows_are_added_and_read_through_the_models(): void
    {
        $this->writeTheLarkspurLedger();

        $entry = LedgerEntry::query()->create([
            'number' => 'J-9001', 'entry_date' => '2027-01-31', 'kind' => 'journal', 'source_type' => 'journal_draft',
            'source_id' => 999, 'source_event' => 'posted', 'memo' => 'Added through the model', 'reverses_entry_id' => null,
            'posted_at' => '2027-01-31 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('b', 64),
        ]);
        $entry->lines()->create(['line_no' => 1, 'account_id' => 1, 'amount_minor' => 1250, 'contact_id' => null, 'memo' => null, 'entry_date' => '2027-01-31']);
        $entry->lines()->create(['line_no' => 2, 'account_id' => 2, 'amount_minor' => -1250, 'contact_id' => null, 'memo' => null, 'entry_date' => '2027-01-31']);
        LockChange::query()->create(['closed_through' => '2026-12-31', 'kind' => LockChange::CLOSE, 'fiscal_year' => null, 'reason' => null, 'checklist' => ['a' => true], 'changed_by' => 1, 'changed_at' => '2027-02-01 12:00:00']);
        HistoryEntry::query()->create(['happened_at' => '2027-01-31 12:00:00', 'user_id' => 1, 'action' => 'ledger_entry.posted', 'subject_type' => 'ledger_entry', 'subject_id' => $entry->id, 'batch' => null, 'old_values' => null, 'new_values' => ['number' => 'J-9001']]);

        $fresh = LedgerEntry::query()->where('number', 'J-9001')->firstOrFail();
        $this->assertSame('2027-01-31', $fresh->entry_date);
        $this->assertSame(['12.50', '-12.50'], $fresh->lines->map(fn (LedgerLine $line): string => $line->amount()->toPlainString())->all());
        $this->assertSame(['a' => true], LockChange::query()->latest('id')->firstOrFail()->checklist);
        $this->assertSame(['number' => 'J-9001'], HistoryEntry::query()->latest('id')->firstOrFail()->new_values);

        // A reversal names the entry it reverses, both ways.
        $reversal = LedgerEntry::query()->whereNotNull('reverses_entry_id')->orderBy('id')->firstOrFail();
        $this->assertSame($reversal->reverses_entry_id, $reversal->reverses->id);
        $this->assertSame($reversal->id, $reversal->reverses->reversedBy->id);

        // Saving a model that has not changed writes nothing and is allowed.
        $this->assertTrue($fresh->save());
    }

    public function test_a_posted_draft_is_read_only_and_an_unposted_one_is_not(): void
    {
        $this->writeTheLarkspurLedger();

        $posted = JournalDraft::query()->whereNotNull('posted_entry_id')->orderBy('id')->firstOrFail();
        $this->assertTrue($posted->isPosted());

        foreach ([
            'change' => fn () => $posted->update(['memo' => 'changed']),
            'delete' => fn () => $posted->delete(),
            'add a line' => fn () => JournalDraftLine::query()->create(['draft_id' => $posted->id, 'line_no' => 99, 'account_id' => null, 'amount_minor' => null, 'contact_id' => null, 'memo' => null]),
            'change a line' => fn () => $posted->lines()->firstOrFail()->update(['memo' => 'changed']),
            'delete a line' => fn () => $posted->lines()->firstOrFail()->delete(),
        ] as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} on a posted draft should have thrown.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('posted draft', $e->getMessage(), $name);
            }
        }

        $this->assertSame(['memo' => JournalDraft::query()->find($posted->id)?->memo], ['memo' => $posted->getOriginal('memo')]);

        // A draft still being written can change, gain and lose lines, and be discarded.
        $draft = JournalDraft::query()->create(['entry_date' => null, 'memo' => null, 'version' => 1, 'posted_entry_id' => null, 'created_by' => 1]);
        $line = $draft->lines()->create(['line_no' => 1, 'account_id' => null, 'amount_minor' => null, 'contact_id' => null, 'memo' => null]);
        $draft->update(['memo' => 'Half written', 'version' => 2]);
        $line->update(['amount_minor' => 500]);
        $line->delete();
        $draft->delete();

        $this->assertNull(JournalDraft::query()->find($draft->id));

        // Marking a draft posted is the last change it takes.
        $draft = JournalDraft::query()->create(['entry_date' => '2027-01-31', 'memo' => 'To post', 'version' => 1, 'posted_entry_id' => null, 'created_by' => 1]);
        // The opening entry has no draft: its source is the install itself.
        $entry = DB::table('ledger_entries')->where('kind', 'opening')->value('id');
        $draft->update(['posted_entry_id' => $entry]);

        $this->expectException(LogicException::class);
        $draft->update(['memo' => 'too late']);
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    }
}
