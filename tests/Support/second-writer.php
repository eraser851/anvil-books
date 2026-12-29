<?php

/*
|--------------------------------------------------------------------------
| The second writer of the two-process tests
|--------------------------------------------------------------------------
|
| Started by Tests\Support\StartsASecondWriter as a process of its own, as a
| second request would be: its own PHP, its own application and its own
| database connection to the test's database (the connection values come from
| the environment, as the test's own do).
|
| It takes one argument, a JSON object: what to do ("do"), the moment the
| clock stands at ("now", UTC), the signed-in account's id ("user"), and what
| the action needs. It prints READY on a line of its own once the application
| has started and the database has answered, does the one thing through the
| app's own service, and prints one line of JSON: whether it went through
| ("ok"), what was written ("result"), the reasons when the service refused
| it ("refused"), any other error with its class, message and the database's
| own error number ("error"), how long the service call took ("waited_ms"),
| and the transaction level it was left at. It exits 0 whenever it could
| answer.
|
| Nothing in the app uses this file.
|
*/

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\BankStarts;
use App\Banking\ConfirmedMatch;
use App\Banking\Deposits;
use App\Banking\ImportChoices;
use App\Banking\ImportResult;
use App\Banking\ImportTicks;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Bills\BillPaymentRuns;
use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Bills\RunPayment;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Expenses\ExpenseVoids;
use App\Expenses\Receipts;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\Invoices;
use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\LockingReads;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\BankImportRemoval;
use App\Models\BankMatch;
use App\Models\BankMatchRemoval;
use App\Models\BankStart;
use App\Models\BankStartRemoval;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use App\Models\ScheduleOccurrence;
use App\Models\Transfer;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use App\Opening\OpeningBalances;
use App\Recurring\DueDates;
use App\Recurring\MadeFromSchedule;
use App\Recurring\Schedules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$order = json_decode((string) ($argv[1] ?? ''), true);

if (! is_array($order) || ! is_string($order['do'] ?? null)) {
    fwrite(STDERR, "second-writer.php takes one argument: a JSON object with \"do\".\n");

    exit(2);
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (is_string($order['now'] ?? null)) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse($order['now'], 'UTC'));
}

// The database answers before READY is said, so the wait measured below is the service's own.
$engine = DB::connection()->getDriverName();
DB::select('select 1');

if (is_int($order['user'] ?? null)) {
    auth()->setUser(User::query()->findOrFail($order['user']));
}

$entry = static fn (LedgerEntry $entry): array => [
    'id' => $entry->id,
    'number' => $entry->number,
    'kind' => $entry->kind,
    'created' => $entry->wasRecentlyCreated,
];

$void = static fn (DocumentVoid $void): array => [
    'id' => $void->id,
    'created' => $void->wasRecentlyCreated,
];

$document = static fn (Invoice|CreditNote $document): array => [
    'id' => $document->id,
    'number' => $document->number,
    'created' => $document->wasRecentlyCreated,
];

$payment = static fn (CustomerPayment $payment): array => [
    'id' => $payment->id,
    'created' => $payment->wasRecentlyCreated,
];

$expense = static fn (Expense $document): array => [
    'id' => $document->id,
    'kind' => $document->kind,
    'entry' => $document->entry_id,
    'created' => $document->wasRecentlyCreated,
];

$transfer = static fn (Transfer $transfer): array => [
    'id' => $transfer->id,
    'entry' => $transfer->entry_id,
    'created' => $transfer->wasRecentlyCreated,
];

$bill = static fn (VendorBill $bill): array => [
    'id' => $bill->id,
    'kind' => $bill->kind,
    'entry' => $bill->entry_id,
    'created' => $bill->wasRecentlyCreated,
];

$settles = static fn (BillPayment|VendorCredit|VendorCreditRefund|BillApplication $row): array => [
    'id' => $row->id,
    'created' => $row->wasRecentlyCreated,
];

$deposit = static fn (Deposit $deposit): array => [
    'id' => $deposit->id,
    'entry' => $deposit->entry_id,
    'created' => $deposit->wasRecentlyCreated,
];

$receipt = static fn (Receipt $receipt): array => [
    'id' => $receipt->id,
    'created' => $receipt->wasRecentlyCreated,
];

$bank = static fn (BankStart|BankStartRemoval|BankImportRemoval|BankMatch|BankMatchRemoval|Reconciliation|ReconciliationUndo $row): array => [
    'id' => $row->id,
    'created' => $row->wasRecentlyCreated,
];

$answered = static fn (ScheduleOccurrence $row): array => [
    'id' => $row->id,
    'answer' => $row->answer,
    'created' => $row->wasRecentlyCreated,
];

$made = static fn (MadeFromSchedule $made): array => [
    'id' => $made->document->id,
    'occurrence' => $made->occurrence->id,
    'created' => $made->document->wasRecentlyCreated,
];

$imported = static fn (ImportResult $result): array => [
    'id' => $result->import?->id,
    'created' => $result->import?->wasRecentlyCreated,
    'new' => $result->counts->new,
    'already_here' => $result->counts->alreadyHere,
];

$reorder = static function (array $wanted, array $seen): array {
    app(BankRules::class)->reorder($wanted, $seen);

    return ['ids' => app(BankRules::class)->inOrder()->modelKeys()];
};

// A file is given before the wait too, as a page before the form would have it: its columns are the ones kept for the account.
$waiting = $order['do'] === 'import_file' ? app(BankImports::class)->offer((int) $order['account'], 'second.csv', (string) base64_decode((string) $order['bytes'], true))->id : '';

fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$started = hrtime(true);

try {
    $result = match ($order['do']) {
        'ping' => ['engine' => $engine, 'snapshot_isolation' => LockingReads::setting(DB::connection())],
        'post' => $entry(app(Posting::class)->post(new EntryInput(
            new Source((string) $order['source_type'], (int) $order['source'], 'posted'),
            (string) $order['date'],
            (string) $order['memo'],
            'journal',
            array_map(static fn (array $line): LineInput => new LineInput((int) $line[0], (int) $line[1], $line[2] ?? null), $order['lines']),
        ))),
        'reverse' => $entry(app(Reversal::class)->reverse((int) $order['entry'], (string) $order['date'], $order['memo'] ?? null)),
        'post_draft' => $entry($posted = app(JournalDrafts::class)->post((int) $order['draft'], $order['version'] ?? null)) + ['reversed_by' => $posted->reversedBy?->number],
        'save_draft' => ['version' => app(JournalDrafts::class)->update((int) $order['draft'], (int) $order['version'], (string) $order['date'], (string) $order['memo'], $order['lines'], $order['reverse_on'] ?? null)->version],
        'void_invoice' => $void(app(DocumentVoids::class)->voidInvoice((int) $order['invoice'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'void_credit_note' => $void(app(DocumentVoids::class)->voidCreditNote((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'void_payment' => $void(app(DocumentVoids::class)->voidPayment((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'void_refund' => $void(app(DocumentVoids::class)->voidRefund((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'void_write_off' => $void(app(DocumentVoids::class)->voidWriteOff((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'issue_invoice' => $document(app(Invoices::class)->issue((int) $order['draft'])),
        'issue_estimate' => ['number' => ($estimate = app(Estimates::class)->issue((int) $order['draft'], $order['version'] ?? null))->number, 'id' => $estimate->id, 'created' => $estimate->wasRecentlyCreated],
        'answer_estimate' => ['id' => ($said = app(EstimateAnswers::class)->record((int) $order['estimate'], $order['fields'], (string) $order['key']))->id, 'answer' => $said->answer, 'created' => $said->wasRecentlyCreated],
        'copy_estimate' => ['id' => ($copied = app(EstimateCopies::class)->toInvoiceDraft((int) $order['estimate'], $order['lines'], (bool) ($order['again'] ?? false), (string) $order['key']))->id, 'created' => $copied->wasRecentlyCreated],
        'change_estimate_draft' => ['version' => app(EstimateDrafts::class)->update((int) $order['draft'], (int) $order['version'], $order['fields'])->version],
        'credit_note' => $document(app(CreditNotes::class)->issue((int) $order['invoice'], $order['fields'], (string) $order['key'])),
        'correct_opening' => $entry(app(OpeningBalances::class)->correct(
            (string) $order['date'],
            array_map(static fn (array $line): LineInput => new LineInput((int) $line[0], (int) $line[1], $line[2] ?? null), $order['lines']),
        )),
        'payment' => $payment(app(CustomerPayments::class)->record($order['fields'], (string) $order['key'])),
        'void_expense' => $void(app(ExpenseVoids::class)->voidExpense((int) $order['expense'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'transfer' => $transfer(app(Transfers::class)->record($order['fields'], (string) $order['key'])),
        'void_transfer' => $void(app(ExpenseVoids::class)->voidTransfer((int) $order['transfer'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'attach_receipt' => $receipt(app(Receipts::class)->attach(Expense::query()->findOrFail((int) $order['expense']), (string) $order['name'], (string) file_get_contents((string) $order['file']), (string) $order['key'])),
        'record_bill' => $bill(app(Bills::class)->record($order['fields'], (string) $order['key'])),
        'carry_in_bill' => $bill(app(CarriedIn::class)->bill($order['fields'], (string) $order['key'])),
        'void_bill' => $void(app(BillVoids::class)->voidBill((int) $order['bill'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'record_bill_payment' => $settles(app(BillPayments::class)->record($order['fields'], (string) $order['key'])),
        'pay_run' => array_map(static fn (RunPayment $of): array => ['id' => $of->payment?->id, 'created' => $of->payment?->wasRecentlyCreated, 'refused' => $of->refused?->reasons()], app(BillPaymentRuns::class)->record($order['fields'], (string) $order['key'])),
        'record_vendor_credit' => $settles(app(VendorCredits::class)->record($order['fields'], (string) $order['key'])),
        'use_vendor_credit' => $settles(app(CreditUses::class)->record($order['fields'], (string) $order['key'])[0]),
        'take_off_bill' => $settles(app(CreditUses::class)->takeOff((int) $order['application'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'refund_vendor_credit' => $settles(app(VendorCreditRefunds::class)->record($order['fields'], (string) $order['key'])),
        'void_bill_payment' => $void(app(BillVoids::class)->voidPayment((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'vendor_refund' => $expense(app(VendorRefunds::class)->record($order['fields'], (string) $order['key'])),
        'bank_start' => $bank(app(BankStarts::class)->give($order['fields'], (string) $order['key'])),
        'take_off_bank_start' => $bank(app(BankStarts::class)->takeOff((int) $order['start'], $order['reason'] ?? null)),
        'import_file' => $imported(app(BankImports::class)->import($waiting, new ImportChoices, new ImportTicks, (string) $order['key'])),
        'take_off_import' => $bank(app(BankImports::class)->takeOff((int) $order['import'], $order['reason'] ?? null)),
        'match_bank_lines' => $bank(app(BankMatches::class)->make($order['fields'], (string) $order['key'])),
        'take_off_match' => $bank(app(BankMatches::class)->takeOff((int) $order['match'], $order['reason'] ?? null)),
        'record_from_line' => $bank(app(BankRecordings::class)->record((int) $order['line'], RecordAs::from((string) $order['kind']), $order['fields'], (int) $order['attempt'])),
        'reorder_rules' => $reorder($order['wanted'], $order['seen']),
        'make_rule' => ['id' => app(BankRules::class)->make($order['fields'])->id],
        'record_lines' => array_map(static fn (ConfirmedMatch $of): array => ['id' => $of->match?->id, 'created' => $of->match?->wasRecentlyCreated, 'refused' => $of->refused?->reasons()], app(BankRecordings::class)->recordEach($order['forms'])),
        'return_payment' => $bank(app(ReturnedPayments::class)->record((int) $order['line'], (int) $order['document'], (int) $order['attempt'])),
        'return_bill_payment' => $bank(app(ReturnedPayments::class)->record((int) $order['line'], BillPayment::query()->findOrFail((int) $order['document']), (int) $order['attempt'])),
        'finish_statement' => $bank(app(Reconciliations::class)->finish($order['fields'], (string) $order['key'])),
        'undo_statement' => $bank(app(Reconciliations::class)->undo((int) $order['statement'], $order['reason'] ?? null)),
        'deposit' => $deposit(app(Deposits::class)->record($order['fields'], (string) $order['key'])),
        'void_deposit' => $void(app(Deposits::class)->void((int) $order['document'], (string) $order['date'], (string) $order['reason'], (string) $order['key'])),
        'change_schedule' => ['version' => app(Schedules::class)->change((int) $order['schedule'], (int) $order['version'], $order['fields'])->version],
        'retire_schedule' => ['version' => app(Schedules::class)->retire((int) $order['schedule'], (int) $order['version'])->version],
        'make_schedule' => ['id' => app(Schedules::class)->create((string) $order['kind'], $order['fields'], (string) $order['form_key'])->id],
        'make_date' => $made(app(DueDates::class)->make((int) $order['schedule'], (string) $order['due'], (int) $order['attempt'], $order['typed'] ?? [])),
        'skip_date' => $answered(app(DueDates::class)->skip((int) $order['schedule'], (string) $order['due'], (int) $order['attempt'], $order['reason'] ?? null)),
        'link_date' => $answered(app(DueDates::class)->link((int) $order['schedule'], (string) $order['due'], (int) $order['attempt'], (int) $order['expense'])),
        default => throw new InvalidArgumentException("second-writer.php does not know how to \"{$order['do']}\"."),
    };

    $answer = ['ok' => true, 'result' => $result];
} catch (Refused $refused) {
    $answer = ['ok' => false, 'refused' => $refused->reasons()];
} catch (Throwable $error) {
    $answer = ['ok' => false, 'error' => [
        'class' => $error::class,
        'message' => mb_substr($error->getMessage(), 0, 700),
        'database_error' => $error instanceof PDOException ? ($error->errorInfo[1] ?? null) : null,
    ]];
}

$answer['waited_ms'] = intdiv(hrtime(true) - $started, 1_000_000);
$answer['transaction_level'] = DB::transactionLevel();

fwrite(STDOUT, json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE)."\n");

exit(0);
