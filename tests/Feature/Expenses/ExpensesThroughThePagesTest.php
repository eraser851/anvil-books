<?php

namespace Tests\Feature\Expenses;

use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * The expenses fixture replayed with everything of expenses made through the
 * pages (the form, its question, yes) instead of the services: its expenses and
 * their receipts, its refund, its transfers, its sales tax payment, its voids
 * and its copy. The books come out as expected.json says, entry by entry.
 */
class ExpensesThroughThePagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;
    use SendsExpenseForms;

    private int $sent = 0;

    /** @param array<string, mixed> $document */
    protected function recordFromTheFixture(string $kind, array $document, string $key): Expense
    {
        $receipts = array_map(fn (string $file): UploadedFile => self::upload($this->receiptFile($file)), $document['receipts'] ?? []);

        if (isset($document['copied_from'])) {
            $this->recordThroughThePages($this->typedExpense($document, $key) + ['copied_from' => (string) $this->replayedExpenses[$document['copied_from']]])->assertRedirect();
        } else {
            $this->recordDocumentThroughThePages($kind, $document, $key, $receipts)->assertRedirect();
        }

        $this->sent++;

        return Expense::query()->where('request_key', md5($key))->sole();
    }

    /** @param array<string, mixed> $receipt */
    protected function receiptFromTheFixture(array $receipt, string $key): Receipt
    {
        $id = $this->replayedExpenses[$receipt['document']];
        $this->post(route('expenses.receipts.store', $id), ['key' => md5($key), 'file' => self::upload($this->receiptFile($receipt['file']))])->assertRedirect(route('expenses.show', $id));
        $this->sent++;

        return Receipt::query()->where('request_key', md5($key))->sole();
    }

    /**
     * A card's balance is paid with "Pay this card" for that balance's date, and the form's own amount.
     *
     * @param  array<string, mixed>  $transfer
     */
    protected function transferFromTheFixture(array $transfer, string $key): Transfer
    {
        $form = $this->typedTransfer($transfer, $key);

        if ($transfer['pays_card_balance_of'] !== null) {
            $page = (string) $this->get(route('expenses.transfers.create', ['card' => $form['to'], 'on' => $transfer['pays_card_balance_of']]))->assertOk()->getContent();
            $form = ['key' => $form['key'], 'from' => $form['from'], 'memo' => $form['memo']] + $this->formFields($page);
        }

        $this->recordThroughThePages($form, 'expenses.transfers.store')->assertRedirect();
        $this->sent++;

        return Transfer::query()->where('request_key', md5($key))->sole();
    }

    /** @param list<string> $copied */
    private function replayVoid(array $event, array $copied): void
    {
        $this->travelTo("{$event['done_on']} 12:00:00");
        $url = route('expenses.void.store', $this->replayedExpenses[$event['document']]);
        $question = (string) $this->post($url, ['key' => md5($event['key']), 'date' => $event['date'], 'reason' => $event['reason'], 'copy' => in_array($event['document'], $copied, true) ? '1' : '0'])->assertOk()->getContent();
        $this->post($url, $this->formFields($question) + ['step' => 'confirm'])->assertRedirect();
        $this->replayedVoids[$event['key']] = DocumentVoid::query()->where('request_key', md5($event['key']))->sole()->id;
        $this->sent++;
    }

    public function test_the_fixture_recorded_through_the_pages_is_the_books_expected(): void
    {
        $this->replayLarkspurExpenses();
        // Every event of the fixture but the invoicing ones: none went around the pages.
        $this->assertSame(count(array_filter(self::expensesFixture()['events'], static fn (array $event): bool => ! in_array($event['type'], ['invoice', 'payment', 'journal'], true))), $this->sent);
        $expected = self::expensesExpected();

        foreach ($expected['entries'] as $entry) {
            $lines = DB::table('ledger_lines')->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
                ->where('ledger_entries.number', $entry['number'])->orderBy('line_no')->get(['line_no', 'code', 'amount_minor', 'contacts.name', 'ledger_lines.memo', 'ledger_entries.memo as entry_memo']);
            $this->assertSame(
                array_map(static fn (array $line): array => [$line['line_no'], $line['account'], $line['debit'] - $line['credit'], $line['contact'], $line['memo']], $entry['lines']),
                $lines->map(static fn (object $line): array => [(int) $line->line_no, (string) $line->code, (int) $line->amount_minor, $line->name, $line->memo])->all(),
                $entry['number'],
            );
            $this->assertSame($entry['memo'], $lines[0]->entry_memo, $entry['number']);
        }

        foreach ($expected['expenses'] as $document) {
            $row = Expense::query()->findOrFail($document['id']);
            $this->assertSame([$document['amount'], $document['method'], $document['reference'], $document['memo'], $document['entry']], [$row->amount_minor, $row->method, $row->reference, $row->memo, $row->entry->number], $document['label']);
        }

        foreach ($expected['transfers'] as $document) {
            $row = Transfer::query()->findOrFail($document['id']);
            $this->assertSame([$document['amount'], $document['memo'], $document['entry']], [$row->amount_minor, $row->memo, $row->entry->number], $document['label']);
        }

        $this->assertSame([['expense', 4, 'application/pdf'], ['expense', 5, 'application/pdf'], ['expense', 6, 'image/jpeg']], Receipt::query()->orderBy('id')->get()->map(static fn (Receipt $receipt): array => [$receipt->document_type, $receipt->document_id, $receipt->media_type])->all());
        $this->assertSame('2027-06-03', substr((string) Expense::query()->findOrFail(14)->expense_date, 0, 10));
        $this->assertSame(13, Expense::query()->findOrFail(14)->copied_from_expense_id);
    }
}
