<?php

namespace Tests\Support;

use App\Models\BillPayment;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\ScheduleOccurrence;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\MadeFromSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * What a replay of the recurring months does through the pages, as a person
 * would: a date made from the list of what is due, its bill paid, a transfer, a
 * payment received, a draft issued, posted or discarded on its own page. Each
 * form is sent twice, the second time with no row written. For a test that
 * replays a fixture (ReplaysLarkspurRecurring) and compares every table with
 * the same months replayed through the services.
 */
trait SendsTheMonthsForms
{
    use SendsBillForms;

    /** @return array<string, list<string>> every table's rows but those of sessions, jobs and the like, in one order */
    protected function everyTable(): array
    {
        $tables = [];
        $batches = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (! in_array($table['name'], ['sessions', 'cache', 'cache_locks', 'migrations', 'users', 'anvil_schema_fingerprint'], true) && ! str_starts_with($table['name'], 'sqlite_')) {
                $rows = DB::table($table['name'])->orderBy(Schema::getColumnListing($table['name'])[0])->get()->map(static function (object $row) use (&$batches): string {
                    // An action's batch is a mark made at random: its place among them is what counts.
                    $batch = isset($row->batch) ? ['batch' => $batches[$row->batch] ??= count($batches)] : [];

                    return json_encode($batch + (array) $row, JSON_THROW_ON_ERROR);
                })->all();
                sort($rows);
                $tables[$table['name']] = $rows;
            }
        }

        ksort($tables);

        return $tables;
    }

    /** @param array<string, list<string>> $before as everyTable() gave it */
    protected function assertNothingSince(array $before): void
    {
        foreach ($this->everyTable() as $table => $rows) {
            $this->assertSame([[], []], [array_values(array_diff($before[$table], $rows)), array_values(array_diff($rows, $before[$table]))], "{$table}, after a form was sent twice");
            $this->assertCount(count($before[$table]), $rows);
        }
    }

    /** Send a form the second time: it leads where the first did, and no row of the books is written. */
    protected function again(TestResponse $first, callable $send): void
    {
        $before = $this->everyTable();
        $send()->assertRedirect((string) $first->headers->get('Location'));
        $this->assertNothingSince($before);
    }

    /** Send a form twice. @param array<string, mixed> $form */
    protected function sendTwice(string $url, array $form): TestResponse
    {
        $first = $this->post($url, $form)->assertRedirect();
        $this->again($first, fn (): TestResponse => $this->post($url, $form));

        return $first;
    }

    /** The question of a form answered twice. @param array<string, mixed> $form */
    protected function askAndAnswerTwice(string $url, array $form): TestResponse
    {
        return $this->sendTwice($url, ['step' => 'confirm'] + $this->formFields($this->askThe($url, $form)));
    }

    /** The due list as it is drawn has the address a date is made at. @param array<string, mixed> $event */
    protected function onTheList(string $route, array $event, mixed ...$more): string
    {
        $url = route($route, [$this->replayedSchedules[$event['schedule']], $event['due_date'], $event['attempt'], ...$more]);
        $this->get(route('recurring'))->assertOk()->assertSee('"'.e($url).'"', false);

        return $url;
    }

    /** @param array<string, mixed> $event */
    protected function makeFromTheList(array $event): void
    {
        $key = $event['key'];
        $kind = $this->replayedSchedules[$event['schedule']]->kind;
        $url = $this->onTheList('recurring.make', $event);
        $answer = fn (): ScheduleOccurrence => ScheduleOccurrence::query()->where('schedule_id', $this->replayedSchedules[$event['schedule']]->id)->where('due_date', $event['due_date'])->where('attempt', $event['attempt'])->sole();

        if ($kind === 'invoice' || $kind === 'journal') {
            $this->sendTwice($url, []);
            $model = $kind === 'invoice' ? InvoiceDraft::class : JournalDraft::class;
            $this->replayedMakes[$key] = new MadeFromSchedule($model::query()->findOrFail($answer()->document_id), $answer());
            $this->assertSame($event['draft'], $answer()->document_id, $key);

            return;
        }

        $form = $this->openForm($url);

        foreach ($event['typed'] as $name => $value) {
            $form[$name] = $name === 'amount' ? self::typedCents($value) : $value;

            if ($name === 'amount') {
                $form['lines'][1]['amount'] = self::typedCents($value);
            }
        }

        $this->askAndAnswerTwice($url, $form);
        $document = $answer()->document_id;
        $this->replayedMakes[$key] = new MadeFromSchedule($kind === 'bill' ? VendorBill::query()->findOrFail($document) : Expense::query()->findOrFail($document), $answer());
        $kind === 'bill' ? $this->replayedBills[$key] = $document : $this->replayedExpenses[$key] = $document;
        $this->assertSame(DueDates::requestKey($this->replayedSchedules[$event['schedule']]->id, $event['due_date'], $event['attempt']), $this->replayedMakes[$key]->document->request_key);
    }

    /** "Discard draft" on an invoice draft's page. */
    protected function discardOnItsPage(int $draft): void
    {
        $url = route('sales.drafts.update', $draft);
        $form = ['action' => 'discard'] + $this->openForm(route('sales.drafts.edit', $draft));
        $this->post($url, $form)->assertRedirect(route('sales'));
        $before = $this->everyTable();
        $this->post($url, $form)->assertNotFound();
        $this->assertNothingSince($before);
    }

    /** The question of an unchanged invoice draft, and its button. @return int the invoice's id */
    protected function issueOnItsQuestion(int $draft): int
    {
        $this->get(route('sales.drafts.edit', $draft))->assertOk();
        $url = route('sales.drafts.issue', $draft);
        $this->sendTwice($url, $this->openForm(route('sales.drafts.confirm', $draft)));

        return Invoice::query()->findOrFail(InvoiceDraft::query()->findOrFail($draft)->issued_invoice_id)->id;
    }

    /** "Post" on a journal draft's own page. */
    protected function postOnItsPage(int $draft): void
    {
        $this->sendTwice(route('journal.update', $draft), ['action' => 'post'] + $this->openForm(route('journal.edit', $draft)));
    }

    /** @param array<string, mixed> $event */
    protected function payOnItsForm(array $event): void
    {
        $url = route('expenses.bills.payments.store');
        $form = $this->updateForm($url, [
            'key' => md5($event['key']), 'vendor' => (string) $this->customerIds[$event['vendor']], 'date' => $event['date'], 'amount' => self::typedCents($event['amount']), 'account' => (string) $this->accountId($event['account']), 'method' => $event['method'],
        ] + $this->openForm($url));
        $this->assertEquals([$this->replayedBills[$event['applications'][0]['bill']] => self::typedCents($event['amount'])], array_filter($form['apply']), 'the bill it pays is filled in');
        $this->assertSame($event['reference'], $form['reference'], 'and the check\'s number');
        $this->askAndAnswerTwice($url, $form);
        $this->replayedBillPayments[$event['key']] = BillPayment::query()->where('request_key', md5($event['key']))->sole()->id;
    }

    /** @param array<string, mixed> $event */
    protected function transferOnItsForm(array $event): void
    {
        $url = route('expenses.transfers.store');
        $this->askAndAnswerTwice($url, $this->typedTransfer($event, $event['key']) + $this->openForm(route('expenses.transfers.create')));
        $this->replayedTransfers[$event['key']] = Transfer::query()->where('request_key', md5($event['key']))->sole()->id;
    }

    /** @param array<string, mixed> $event */
    protected function receiveOnItsForm(array $event): void
    {
        $url = route('sales.payments.store');
        $form = $this->updateForm($url, [
            'key' => md5($event['key']), 'customer' => (string) $this->customerIds[$event['contact']], 'date' => $event['date'], 'amount' => self::typedCents($event['amount']), 'method' => $event['method'], 'reference' => $event['reference'], 'account' => (string) $this->accountId($event['account']),
        ] + $this->openForm(route('sales.payments.create')));
        $this->assertEquals(array_combine(array_map(fn (array $of): int => $this->replayedInvoices[$of['invoice']], $event['applications']), array_map(static fn (array $of): string => self::typedCents($of['amount']), $event['applications'])), array_filter($form['apply']), 'the oldest invoices first');
        $this->sendTwice($url, ['action' => 'record'] + $form);
        $this->replayedPayments[$event['key']] = CustomerPayment::query()->where('request_key', md5($event['key']))->sole()->id;
    }
}
