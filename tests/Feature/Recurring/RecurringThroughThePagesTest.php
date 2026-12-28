<?php

namespace Tests\Feature\Recurring;

use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\CustomerPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerAccount;
use App\Models\LockChange;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\MadeFromSchedule;
use App\Recurring\SchedulesCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * The two months of the recurring fixture done through the pages alone, as a
 * person would: the form, its question, the button. Each form is sent twice,
 * the second time with nothing recorded (a schedule's change is refused, as it
 * names the version before it; a discarded draft is not found; the journal's
 * form saves its draft over again), and every table is then compared row by row
 * with the same months replayed through the services
 * (Tests\Support\ReplaysLarkspurRecurring).
 *
 * Every event of the fixture and its year close are done here: nothing of these
 * months goes through a service. Where a schedule was made from a document, its
 * form is opened with "Repeat this" and typed over. The months before them are
 * the earlier fixtures', which have tests like this one of their own.
 */
class RecurringThroughThePagesTest extends TestCase
{
    use ReplaysLarkspurRecurring {
        replayRecurring as private replayThroughTheServices;
        closeTheYearFromTheFixture as private closeThroughTheServices;
    }
    use RunsOnEngines;
    use SendsBillForms;

    private bool $throughThePages = false;

    /** @var list<string> the events sent as forms */
    private array $sent = [];

    public function test_the_fixtures_months_done_through_the_pages_are_the_same_rows(): void
    {
        $this->replayLarkspurRecurring();
        $this->assertSame([], $this->sent);
        $services = $this->everyTable();
        $this->migrateFreshOnTheSelectedEngine();

        $this->throughThePages = true;
        $this->replayLarkspurRecurring();
        $pages = $this->everyTable();

        $this->assertSame(array_keys($services), array_keys($pages));

        foreach ($services as $table => $rows) {
            $this->assertSame([[], []], [array_values(array_diff($rows, $pages[$table])), array_values(array_diff($pages[$table], $rows))], $table);
            $this->assertCount(count($rows), $pages[$table], $table);
        }

        $events = array_column(self::recurringFixture()['events'], 'key');
        array_splice($events, (int) array_search('post-insurance-dec', $events, true) + 1, 0, ['close-2027']);
        $this->assertSame($events, $this->sent, 'every event, and the close, in the fixture\'s order');
        $this->assertSame([5, 14], [Schedule::query()->count(), ScheduleOccurrence::query()->count()]);
        $this->assertSame([], app(SchedulesCheck::class)->run());

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
        }
    }

    /** @return array<string, list<string>> every table's rows but those of sessions, jobs and the like, in one order */
    private function everyTable(): array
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
    private function assertNothingSince(array $before): void
    {
        foreach ($this->everyTable() as $table => $rows) {
            $this->assertSame([[], []], [array_values(array_diff($before[$table], $rows)), array_values(array_diff($rows, $before[$table]))], "{$table}, after ".end($this->sent).' was sent twice');
            $this->assertCount(count($before[$table]), $rows);
        }
    }

    /** Send a form the second time: it leads where the first did, and no row of the books is written. */
    private function again(TestResponse $first, callable $send): void
    {
        $before = $this->everyTable();
        $send()->assertRedirect((string) $first->headers->get('Location'));
        $this->assertNothingSince($before);
    }

    /** Send a form twice. @param array<string, mixed> $form */
    private function sendTwice(string $url, array $form): TestResponse
    {
        $first = $this->post($url, $form)->assertRedirect();
        $this->again($first, fn (): TestResponse => $this->post($url, $form));

        return $first;
    }

    /** The question of a form answered twice. @param array<string, mixed> $form */
    private function askAndAnswerTwice(string $url, array $form): TestResponse
    {
        return $this->sendTwice($url, ['step' => 'confirm'] + $this->formFields($this->askThe($url, $form)));
    }

    /** @param array<string, mixed> $change */
    protected function closeTheYearFromTheFixture(array $change): void
    {
        if (! $this->throughThePages) {
            $this->closeThroughTheServices($change);

            return;
        }

        $this->sent[] = $change['key'];
        $this->get(route('close.year', $change['fiscal_year']))->assertOk()->assertSee('Close 2027 through December 31, 2027');
        $this->sendClose($change['fiscal_year']);
        $this->assertSame([2027], LockChange::query()->whereNotNull('fiscal_year')->where('fiscal_year', '>=', 2027)->pluck('fiscal_year')->all());
    }

    private function sendClose(int $year): void
    {
        $this->post(route('close.year.store', $year))->assertRedirect(route('close'));
        $before = $this->everyTable();
        $this->post(route('close.year.store', $year))->assertRedirect();
        $this->assertNothingSince($before);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<int, int>  $drafts
     */
    private function replayRecurring(array $event, array &$drafts): void
    {
        if (! $this->throughThePages) {
            if ($event['type'] === 'post_draft') {
                // "Post" on a journal draft's page saves the form and posts what was saved, so here the draft is saved first too.
                $draft = JournalDraft::query()->with('lines')->findOrFail($this->replayedMakes[$event['draft_of']]->document->id);
                app(JournalDrafts::class)->update($draft, 1, Dates::plain((string) $draft->entry_date), $draft->memo, $draft->lines->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all());
            }

            $this->replayThroughTheServices($event, $drafts);

            return;
        }

        $key = $event['key'];
        $this->sent[] = $key;

        match ($event['type']) {
            'schedule' => $this->setUpOnItsForm($event),
            'change_schedule' => $this->changeOnItsForm($event),
            'retire_schedule' => $this->retireOnItsQuestion($event),
            'retire_account' => $this->sendTwice(route('accounts.retire', LedgerAccount::query()->where('code', $event['account'])->sole()), []),
            'make' => $this->makeFromTheList($event),
            'link' => $this->linkFromTheList($event),
            'skip' => $this->skipFromTheList($event),
            'discard_draft' => $this->discardOnItsPage($event),
            'issue_invoice' => $this->issueOnItsQuestion($event),
            'post_draft' => $this->postOnItsPage($event),
            'reversing_entry' => $this->accrueOnTheJournal($event),
            'bill' => $this->billOnItsForm($event),
            'bill_payment' => $this->payOnItsForm($event),
            'void' => $this->voidOnItsPage($event),
            'transfer' => $this->transferOnItsForm($event),
            'typed_lines' => $this->typeTheLineAtTheBank($event),
            'expense' => $this->recordAtTheBank($event),
            'payment' => $this->receiveOnItsForm($event),
        };
    }

    /** "Repeat this" on the document it was made from, or an empty form; typed over with what the fixture says. @param array<string, mixed> $event */
    private function setUpOnItsForm(array $event): void
    {
        $from = $event['made_from'] === null ? null : ($this->replayedBills[$event['made_from']] ?? $this->replayedExpenses[$event['made_from']] ?? $this->replayedInvoices[$event['made_from']]);
        $url = route('recurring.schedules.create', $event['kind']);
        $form = $this->openForm($from === null ? $url : "{$url}?from={$from}");
        $contact = $event['contact'] === null ? '' : (string) $this->customerIds[$event['contact']];
        $fill = $event['fill'];

        if ($from !== null) {
            $this->assertSame([$contact, (string) $from], [$form['vendor'] ?? $form['customer'], $form['from']], "{$event['key']}: filled from its document");
        }

        $lines = [];

        foreach ($fill['lines'] as $index => $line) {
            $lines[$index + 1] = match (true) {
                isset($line['item']) => ['item' => (string) $this->itemIds[$line['item']], 'shown_item' => (string) $this->itemIds[$line['item']], 'description' => $line['description'], 'quantity' => '1', 'unit_price' => self::typedCents($line['unit_price']), 'account' => (string) $this->accountId($line['account'])],
                $event['kind'] === 'journal' => $this->journalLine($line),
                default => ['account' => (string) $this->accountId($line['account']), 'amount' => $line['amount'] === null ? '' : self::typedCents($line['amount']), 'memo' => (string) $line['memo']],
            };
        }

        $typed = [
            'form_key' => RequestKeys::asFormKey(md5($event['key'])), 'name' => $event['name'], 'every' => (string) $event['every'], 'unit' => $event['unit'], 'first_date' => $event['first_date'], 'last_date' => (string) $event['last_date'], 'times' => (string) $event['times'],
            'memo' => (string) $fill['memo'], 'lines' => $lines,
        ] + match ($event['kind']) {
            'bill' => ['vendor' => $contact, 'amount' => self::typedCents($fill['amount'])],
            'expense' => ['vendor' => $contact, 'account' => (string) $this->accountId($fill['paid_from']), 'method' => $fill['method'], 'amount' => $fill['amount'] === null ? '' : self::typedCents($fill['amount'])],
            'invoice' => ['customer' => $contact],
            default => [],
        };
        $this->sendTwice($url, ['action' => 'save'] + $typed + $form);
        $this->replayedSchedules[$event['key']] = Schedule::query()->where('form_key', $typed['form_key'])->sole();
    }

    /** @param array<string, mixed> $line @return array<string, string> */
    private function journalLine(array $line): array
    {
        return [
            'account' => (string) $this->accountId($line['account']), 'debit' => $line['amount'] > 0 ? self::typedCents($line['amount']) : '', 'credit' => $line['amount'] < 0 ? self::typedCents(-$line['amount']) : '',
            'contact' => $line['contact'] === null ? '' : (string) $this->customerIds[$line['contact']], 'memo' => (string) $line['memo'],
        ];
    }

    /** @param array<string, mixed> $event */
    private function changeOnItsForm(array $event): void
    {
        $url = route('recurring.schedules.edit', $this->replayedSchedules[$event['schedule']]);
        $form = $this->openForm($url);
        $form['amount'] = $form['lines'][1]['amount'] = self::typedCents($event['changes']['amount']);
        $this->post($url, ['action' => 'save'] + $form)->assertRedirect();
        // Sent again it names the version before the change: refused, and shown as it is now.
        $before = $this->everyTable();
        $this->post($url, ['action' => 'save'] + $form)->assertStatus(409);
        $this->assertNothingSince($before);
    }

    /** @param array<string, mixed> $event */
    private function retireOnItsQuestion(array $event): void
    {
        $url = route('recurring.schedules.retire', $this->replayedSchedules[$event['schedule']]);
        $this->sendTwice($url, $this->openForm($url));
    }

    /** The due list as it is drawn has the address a date is made at. @param array<string, mixed> $event */
    private function onTheList(string $route, array $event, mixed ...$more): string
    {
        $url = route($route, [$this->replayedSchedules[$event['schedule']], $event['due_date'], $event['attempt'], ...$more]);
        $this->get(route('recurring'))->assertOk()->assertSee('"'.e($url).'"', false);

        return $url;
    }

    /** @param array<string, mixed> $event */
    private function makeFromTheList(array $event): void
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

    /** @param array<string, mixed> $event */
    private function linkFromTheList(array $event): void
    {
        $url = $this->onTheList('recurring.link', $event, $this->replayedExpenses[$event['document']]);
        $this->sendTwice($url, $this->openForm($url));
    }

    /** @param array<string, mixed> $event */
    private function skipFromTheList(array $event): void
    {
        $url = $this->onTheList('recurring.skip', $event);
        $this->sendTwice($url, ['reason' => (string) $event['reason']] + $this->openForm($url));
    }

    /** @param array<string, mixed> $event */
    private function discardOnItsPage(array $event): void
    {
        $draft = $this->replayedMakes[$event['draft_of']]->document->id;
        $url = route('sales.drafts.update', $draft);
        $form = ['action' => 'discard'] + $this->openForm(route('sales.drafts.edit', $draft));
        $this->post($url, $form)->assertRedirect(route('sales'));
        $before = $this->everyTable();
        $this->post($url, $form)->assertNotFound();
        $this->assertNothingSince($before);
    }

    /** The question of an unchanged draft, and its button. @param array<string, mixed> $event */
    private function issueOnItsQuestion(array $event): void
    {
        $draft = $this->replayedMakes[$event['draft_of']]->document->id;
        $this->get(route('sales.drafts.edit', $draft))->assertOk();
        $url = route('sales.drafts.issue', $draft);
        $this->sendTwice($url, $this->openForm(route('sales.drafts.confirm', $draft)));
        $this->replayedInvoices[$event['key']] = Invoice::query()->findOrFail(InvoiceDraft::query()->findOrFail($draft)->issued_invoice_id)->id;
    }

    /** "Post" on the draft's own page. @param array<string, mixed> $event */
    private function postOnItsPage(array $event): void
    {
        $draft = $this->replayedMakes[$event['draft_of']]->document->id;
        $this->sendTwice(route('journal.update', $draft), ['action' => 'post'] + $this->openForm(route('journal.edit', $draft)));
    }

    /** An entry with "Reverse on": the form, the one question that shows both, "Post both". @param array<string, mixed> $event */
    private function accrueOnTheJournal(array $event): void
    {
        $lines = [];

        foreach ($event['lines'] as $index => $line) {
            $lines[$index + 1] = $this->journalLine($line);
        }

        $form = ['form_key' => RequestKeys::asFormKey(md5($event['key'])), 'date' => $event['date'], 'reverse_on' => $event['reverse_on'], 'memo' => $event['memo'], 'lines' => $lines] + $this->openForm(route('journal.create'));
        $entries = DB::table('ledger_entries')->count();
        $send = fn (): TestResponse => $this->post(route('journal.store'), ['action' => 'post'] + $form);
        $asked = $send();
        $draft = JournalDraft::query()->where('form_key', $form['form_key'])->sole();
        $asked->assertRedirect(route('journal.confirm', $draft));

        // Sent again, the same draft is saved over with the same words, as any draft of the journal is: its next version, and one line of history.
        DB::beginTransaction();
        $send()->assertRedirect(route('journal.confirm', $draft));
        $this->assertSame([2, 1, $entries], [$draft->fresh()->version, JournalDraft::query()->where('form_key', $form['form_key'])->count(), DB::table('ledger_entries')->count()]);
        DB::rollBack();

        $this->assertSame([$event['draft'], $entries], [$draft->id, DB::table('ledger_entries')->count()], 'asking posts nothing');
        $this->sendTwice(route('journal.post', $draft), $this->openForm(route('journal.confirm', $draft)));
        $this->assertSame($entries + 2, DB::table('ledger_entries')->count());
    }

    /** @param array<string, mixed> $event */
    private function billOnItsForm(array $event): void
    {
        $url = route('expenses.bills.store');
        $form = $this->updateForm($url, ['key' => md5($event['key']), 'vendor' => (string) $this->customerIds[$event['vendor']], 'date' => $event['date']] + $this->openForm($url), 'totals');
        $line = $event['lines'][0];
        $this->assertCount(1, $event['lines']);
        $this->assertSame($event['due_date'], $form['due'], 'the vendor\'s terms give the due date');
        $this->askAndAnswerTwice($url, [
            'number' => $event['number'], 'amount' => self::typedCents($event['amount']), 'memo' => $event['memo'],
            'lines' => [1 => ['account' => (string) $this->accountId($line['account']), 'amount' => self::typedCents($line['amount']), 'memo' => (string) $line['memo']]],
        ] + $form);
        $this->replayedBills[$event['key']] = VendorBill::query()->where('request_key', md5($event['key']))->sole()->id;
    }

    /** @param array<string, mixed> $event */
    private function payOnItsForm(array $event): void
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
    private function voidOnItsPage(array $event): void
    {
        $this->voidThroughThePages(route('expenses.bills.void', $this->replayedBills[$event['document']]), $event['date'], $event['reason'], md5($event['key']));
        $this->replayedVoids[$event['key']] = DocumentVoid::query()->where('request_key', md5($event['key']))->sole()->id;
    }

    /** @param array<string, mixed> $event */
    private function transferOnItsForm(array $event): void
    {
        $url = route('expenses.transfers.store');
        $this->askAndAnswerTwice($url, $this->typedTransfer($event, $event['key']) + $this->openForm(route('expenses.transfers.create')));
        $this->replayedTransfers[$event['key']] = Transfer::query()->where('request_key', md5($event['key']))->sole()->id;
    }

    /** @param array<string, mixed> $event */
    private function typeTheLineAtTheBank(array $event): void
    {
        $line = $event['lines'][0];
        $this->sendTwice(route('bank.lines.store'), [
            'key' => md5($event['key']), 'account' => (string) $this->accountId($event['account']), 'date' => $line['date'], 'way' => $line['amount'] < 0 ? 'out' : 'in', 'amount' => self::typedCents(abs($line['amount'])), 'check' => '', 'words' => $line['description'],
        ] + $this->openForm(route('bank.lines.create')));
        $this->typedBillLines[$event['key']] = BankLine::query()->latest('id')->firstOrFail()->id;
    }

    /** "Record as" an expense, on the bank's line. @param array<string, mixed> $event */
    private function recordAtTheBank(array $event): void
    {
        $url = route('bank.record', [$this->typedBillLines[$event['from_line']['import']], 'expense']);
        $line = $event['lines'][0];
        $form = ['vendor' => (string) $this->customerIds[$event['vendor']], 'memo' => $event['memo'], 'lines' => [1 => ['account' => (string) $this->accountId($line['account']), 'amount' => self::typedCents($line['amount']), 'memo' => (string) $line['memo']]]] + $this->openForm($url);
        $this->askAndAnswerTwice($url, $form);
        $match = BankMatch::query()->latest('id')->firstOrFail();
        $this->replayedExpenses[$event['key']] = (int) $match->document_id;
        $this->replayedMatches[$event['key']] = $match->id;
    }

    /** @param array<string, mixed> $event */
    private function receiveOnItsForm(array $event): void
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
