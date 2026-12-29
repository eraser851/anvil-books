<?php

/*
 * Small jobs inside the app under test, for the browser test (tests/browser).
 * It runs with the same environment as the test's servers, so it uses the same
 * key and the same throwaway database. It never runs against a real install:
 * tests/browser/app.cjs makes the data folder and starts it.
 *
 *   php tests/browser/helper.php custom-cookie <json>
 *       The anvil_custom cookie's value for a Custom theme, encrypted as the app
 *       encrypts it, so the setup pages can be seen in a Custom theme before there
 *       is an account to save one with.
 *
 *   php tests/browser/helper.php add-person <name> <email>
 *       A second person, who is not the owner (the owner is the first account),
 *       with the password in ANVIL_BROWSER_PASSWORD. For the pages only the owner
 *       may open, which answer anyone else with the 403 page.
 *
 *   php tests/browser/helper.php failed-backup
 *       A failed backup in the run log, as the newest run, so the sidebar's backup
 *       line is the one that asks for attention ("Backup failed ...").
 *
 *   php tests/browser/helper.php replay-year <YYYY-MM-DD | today>
 *       The ledger fixture (tests/Support/LarkspurYear) posted through the services
 *       up to and including that day, for the ledger's pages with figures. Needs a
 *       database with no entries, and either no chart (setup's "Import my own chart")
 *       or the fixture's chart from an earlier run (a day before the opening entry
 *       loads the chart and the contacts only).
 *
 *   php tests/browser/helper.php replay-invoicing
 *       The invoicing fixture (tests/Support/LarkspurInvoicing) replayed through the
 *       services, as the PHP tests replay it: the ledger year, the customers, items,
 *       rates and carried-in items, then every invoice, payment, credit note, refund,
 *       void and write-off on its own day, up to April 30, 2027. The app is marked as
 *       set up and the owner (owner@example.test) gets the password in
 *       ANVIL_BROWSER_PASSWORD. It refuses unless the data folder is one the browser
 *       test made for this run (see isTheTestsDataFolder below) and its database is
 *       empty: no person, no entry, no invoice.
 *
 *   php tests/browser/helper.php replay-expenses
 *       The expenses fixture (tests/Support/LarkspurExpenses) on top of that: May to
 *       July 2027, its expenses, vendor refund, sales tax payment, transfers, receipts,
 *       voids and invoices, each on its own day. The same rules and the same refusals.
 *
 *   php tests/browser/helper.php replay-bank <none | imported | reconciled | typed | ruled | waiting>
 *       The bank fixture (tests/Support/LarkspurBank) on the expenses fixture, in stages
 *       (tests/Support/StagesLarkspurBank.php), each going on from the one before: the books
 *       with no account started; August's files in, some lines still to match; every account
 *       reconciled; one line typed after that. The first asks for an empty database, as above;
 *       the others only for the test's own data folder.
 *
 *   php tests/browser/helper.php replay-bills
 *       The bills fixture (tests/Support/LarkspurBills) on all of that: October and November
 *       2027, its bills, payments, credits and voids; then one more bill and one more credit,
 *       both open, for the forms, and three bank lines that wait: one that may pay the bill,
 *       one that may pay the credit back, and one that returns a payment. The same rules and the same refusals.
 *
 *   php tests/browser/helper.php replay-recurring
 *       The recurring documents fixture (tests/Support/LarkspurRecurring) on all of that, up to
 *       the morning of January 31, 2028, when the owner's draw, a schedule to repair (its account
 *       is retired) and the insurance are due; then, of schedules set up that day, a date in
 *       closed books, an expense that may be the one, an amount left empty, one that is retired,
 *       and an invoice and an entry with one date made into a draft and the next one due; and two
 *       journal drafts with a date to reverse on, one right and one not after its entry's. The
 *       same rules and the same refusals.
 *
 *   php tests/browser/helper.php replay-estimates
 *       The estimates fixture (tests/Support/LarkspurEstimates) on all of that, to the end of
 *       March 2028; then one line of EST-0007 copied to an invoice draft, and one more estimate,
 *       to a contact who is not a customer, copied whole. Both drafts wait. The same rules and
 *       the same refusals.
 *
 *   php tests/browser/helper.php receipt-pdf
 *       A small PDF to choose as a receipt (tests/Support/MakesReceiptFiles.php), in
 *       base64. The browser test starts programs, so it holds no file's bytes itself.
 */

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\InstallState;
use App\Banking\BankImports;
use App\Banking\ImportTicks;
use App\Bills\Bills;
use App\Bills\VendorCredits;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Expenses\Expenses;
use App\Journal\JournalDrafts;
use App\Models\Schedule;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\InteractsWithTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\Support\StagesLarkspurBank;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/test-folder.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? '';

if ($command === 'custom-cookie' && isset($argv[2])) {
    $encrypter = app('encrypter');
    echo $encrypter->encrypt(CookieValuePrefix::create('anvil_custom', $encrypter->getKey()).$argv[2], false);
    exit(0);
}

if ($command === 'receipt-pdf') {
    echo base64_encode((new class
    {
        use MakesReceiptFiles;

        public function pdf(): string
        {
            return $this->receiptPdf('felts');
        }
    })->pdf());
    exit(0);
}

if ($command === 'add-person' && isset($argv[2], $argv[3])) {
    $password = (string) getenv('ANVIL_BROWSER_PASSWORD');

    if (strlen($password) < 12) {
        fwrite(STDERR, "ANVIL_BROWSER_PASSWORD must hold a password of 12 characters or more.\n");
        exit(2);
    }

    DB::table('users')->insert([
        'name' => $argv[2],
        'email' => $argv[3],
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    exit(0);
}

if ($command === 'failed-backup') {
    app(BackupRuns::class)->record([
        'at' => Clock::utc()->format('Y-m-d\TH:i:s\Z'),
        'trigger' => 'scheduled',
        'status' => BackupRuns::STATUS_FAILED,
        'file' => null,
        'bytes' => null,
        'error' => 'The backups folder could not be written to.',
    ]);
    exit(0);
}

if ($command === 'replay-year' && isset($argv[2]) && ($argv[2] === 'today' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[2]) === 1)) {
    // The ledger fixture's chart, contacts, entries and lock changes, posted through the
    // services on their own days (the clock moved for each step, as the PHP tests do),
    // up to and including the day given, so nothing is dated after the server's today.
    $through = $argv[2] === 'today' ? Clock::date() : $argv[2];
    $replay = new class($app)
    {
        use InteractsWithAuthentication;
        use InteractsWithTime;
        use ReplaysTheLarkspurYear;

        public function __construct(public $app) {}

        public function run(string $through): int
        {
            $year = self::larkspurYear();
            $byKey = array_column($year['entries'], null, 'key');
            $this->signInTheOwner();

            if (DB::table('ledger_entries')->exists()) {
                fwrite(STDERR, "The ledger already has entries; replay-year starts before the first one.\n");
                exit(2);
            }

            if (DB::table('ledger_accounts')->exists()) {
                // A second run (the first one stopped before the opening entry): the
                // fixture's chart and contacts are there already.
                $this->accountIds = DB::table('ledger_accounts')->pluck('id', 'code')->map(fn ($id) => (int) $id)->all();
                $byName = DB::table('contacts')->pluck('id', 'name');
                foreach ($year['contacts'] as $contact) {
                    $this->contactIds[$contact['key']] = (int) $byName[$contact['name']];
                }
            } else {
                $this->loadTheLarkspurChart();
            }
            $ids = [];

            foreach ($year['entries'] as $entry) {
                if ($entry['posted_on'] > $through) {
                    break;
                }
                $this->stepOn($entry['posted_on']);
                $ids[$entry['key']] = $this->postLarkspurEntry($entry, $ids)->id;

                foreach ($year['not_posted'] as $index => $attempt) {
                    if ($attempt['after'] === $entry['key'] && $attempt['attempted_on'] <= $through) {
                        $this->stepOn($attempt['attempted_on']);
                        $this->attemptLarkspurCase($attempt, $ids, $byKey, $index + 1);
                    }
                }

                foreach ($year['lock_changes'] as $change) {
                    if ($change['after_entry'] === $entry['key'] && $change['changed_on'] <= $through) {
                        $this->stepOn($change['changed_on']);
                        $this->makeLarkspurLockChange($change);
                    }
                }
            }
            $this->travelBack();

            return count($ids);
        }
    };
    echo $replay->run($through)." entries\n";
    exit(0);
}

$stage = $command === 'replay-bank' && in_array($argv[2] ?? '', ['none', 'imported', 'reconciled', 'typed', 'ruled', 'waiting'], true) ? $argv[2] : null;

if (in_array($command, ['replay-invoicing', 'replay-expenses', 'replay-bills', 'replay-recurring', 'replay-estimates'], true) || $stage !== null) {
    if (! isTheTestsDataFolder()) {
        fwrite(STDERR, "{$command} runs only on a data folder the browser test made for this run (tests/browser/app.cjs): the folder's .anvil-browser-test file must hold this run's ANVIL_BROWSER_TOKEN, and the database must be SQLite in that folder.\n");
        exit(2);
    }

    $password = (string) getenv('ANVIL_BROWSER_PASSWORD');

    if (strlen($password) < 12) {
        fwrite(STDERR, "ANVIL_BROWSER_PASSWORD must hold a password of 12 characters or more.\n");
        exit(2);
    }

    if (! in_array($stage, ['imported', 'reconciled', 'typed', 'ruled', 'waiting'], true) && (DB::table('users')->exists() || DB::table('ledger_entries')->exists() || DB::table('invoices')->exists())) {
        fwrite(STDERR, "The database is not empty; {$command} starts on a new one.\n");
        exit(2);
    }

    $replay = $stage !== null ? new class($app, $stage)
    {
        use InteractsWithAuthentication;
        use InteractsWithTime;
        use StagesLarkspurBank;

        public function __construct(public $app, private string $stage) {}

        public function run(): void
        {
            $this->stageOfTheBank($this->stage, dirname((string) config('database.connections.sqlite.database')).DIRECTORY_SEPARATOR.'bank-stage.json');
            $this->travelBack();
        }
    }
    : ($command === 'replay-expenses' ? new class($app)
    {
        use InteractsWithAuthentication;
        use InteractsWithTime;
        use ReplaysLarkspurExpenses;

        public function __construct(public $app) {}

        public function run(): void
        {
            $this->replayLarkspurExpenses();
            $this->travelBack();
        }
    }
        : ($command === 'replay-bills' ? new class($app)
        {
            use InteractsWithAuthentication;
            use InteractsWithTime;
            use ReplaysLarkspurBills;

            public function __construct(public $app) {}

            public function run(): void
            {
                $this->replayLarkspurBills();
                // On its last day every credit is used and one bill is owed. For the forms that use a credit, have one
                // paid back and pay several vendors, one more bill and one more credit of the same vendor's.
                $of = ['contact_id' => $this->customerIds['keyline'], 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => 9625, 'memo' => 'Key bushings']]];
                app(Bills::class)->record($of + ['number' => 'K-30960', 'bill_date' => '2027-11-22', 'total_minor' => 9625], md5('one more bill'));
                app(VendorCredits::class)->record($of + ['number' => 'KC-0611', 'credit_date' => '2027-11-22', 'total_minor' => 9625, 'memo' => 'Key bushings sent back'], md5('one more credit'));
                // And for the bank's pages of bills, three lines nothing in the books agrees with.
                app(BankImports::class)->type($this->accountId('1010'), array_map(static fn (string $words, int $amount): array => ['date' => '2027-11-22', 'description' => $words, 'check_number' => null, 'amount_minor' => $amount], ['KEYLINE PARTS SUPPLY 1122', 'KEYLINE PARTS SUPPLY REFUND', 'RETURNED ITEM'], [-9625, 9625, 16800]), new ImportTicks, md5('three more lines'));
                $this->travelBack();
            }
        }
            : ($command === 'replay-recurring' ? new class($app)
            {
                use InteractsWithAuthentication;
                use InteractsWithTime;
                use ReplaysLarkspurRecurring;

                public function __construct(public $app) {}

                public function run(): void
                {
                    // January 31, 2028, before anything is answered that day.
                    $morning = new RuntimeException('The morning of January 31.');

                    try {
                        $this->replayLarkspurRecurring(static fn (array $event) => $event['key'] === 'skip-draw-jan-28' ? throw $morning : null);
                    } catch (RuntimeException $stopped) {
                        if ($stopped !== $morning) {
                            throw $stopped;
                        }
                    }

                    $money = fn (string $name, string $first, ?int $amount, string $vendor = 'cedar'): array => [
                        'name' => $name, 'every' => 1, 'unit' => 'month', 'first_date' => $first, 'contact_id' => $this->customerIds[$vendor], 'memo' => null,
                        'account_id' => $this->accountId('1010'), 'method' => 'other', 'amount_minor' => $amount, 'lines' => [['account_id' => $this->accountId('6010'), 'amount_minor' => $amount, 'memo' => null]],
                    ];
                    $schedules = app(Schedules::class);
                    // In closed books (2027 is closed); an expense that may be the one; an amount left empty; and one that has stopped.
                    $bill = static fn (array $fields): array => array_diff_key($fields, ['account_id' => 0, 'method' => 0]);
                    $schedules->create(Schedule::KIND_BILL, $bill($money('Storage', '2027-12-20', 4500)));
                    $schedules->create(Schedule::KIND_EXPENSE, $money('Window cleaning', '2028-01-29', 3800));
                    app(Expenses::class)->record(['expense_date' => '2028-01-28', 'memo' => 'Front windows'] + array_diff_key($money('', '', 3800), array_flip(['name', 'every', 'unit', 'first_date'])), md5('the windows'));
                    $schedules->create(Schedule::KIND_BILL, $bill($money('Heating', '2028-01-30', null)));
                    $schedules->retire($schedules->create(Schedule::KIND_EXPENSE, $money('Old storage', '2028-02-01', 4000)), 1);
                    $weekly = $schedules->create(Schedule::KIND_INVOICE, ['name' => 'Weekly tuning', 'every' => 1, 'unit' => 'week', 'first_date' => '2028-01-23', 'contact_id' => $this->customerIds['pinecrest'], 'lines' => [['item_id' => null, 'description' => 'Piano tuning', 'quantity' => '1', 'unit_price_minor' => 16500, 'account_id' => $this->accountId('4010'), 'taxable' => false]]]);
                    app(DueDates::class)->make($weekly, '2028-01-23', 1);
                    $used = $schedules->create(Schedule::KIND_JOURNAL, ['name' => 'Supplies used', 'every' => 1, 'unit' => 'week', 'first_date' => '2028-01-24', 'memo' => 'Supplies used', 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => 1200, 'memo' => null], ['account_id' => $this->accountId('6040'), 'amount_minor' => -1200, 'memo' => null]]]);
                    app(DueDates::class)->make($used, '2028-01-24', 1);

                    // A cost of January whose bill comes in February, to be reversed on the 1st; and one whose date to reverse on is not after its own.
                    foreach (['2028-02-01', '2028-01-31'] as $reverseOn) {
                        app(JournalDrafts::class)->create('2028-01-31', 'Bookkeeping, not yet billed', [['account_id' => $this->accountId('6100'), 'amount_minor' => 15000, 'memo' => 'Bookkeeping, January 2028, by the hours'], ['account_id' => $this->accountId('2300'), 'amount_minor' => -15000]], null, $reverseOn);
                    }

                    $this->travelBack();
                }
            }
                : ($command === 'replay-estimates' ? new class($app)
                {
                    use InteractsWithAuthentication;
                    use InteractsWithTime;
                    use ReplaysLarkspurEstimates;

                    public function __construct(public $app) {}

                    public function run(): void
                    {
                        $this->replayLarkspurEstimates();
                        // On its last day every copied draft is issued or discarded. For the pages that say a line is on a draft, and that an invoice makes its contact a customer:
                        $copies = app(EstimateCopies::class);
                        $copies->toInvoiceDraft($this->replayedEstimates['est-0007'], [1], false, md5('one line of the family\'s'));
                        $draft = app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds['oxbrindle'], 'estimate_date' => '2028-03-31', 'good_until' => '2028-04-30', 'lines' => [['item_id' => null, 'description' => 'Piano tuning', 'quantity' => '1', 'unit_price_minor' => 16500, 'account_id' => $this->accountId('4010'), 'taxable' => false]]]);
                        $copies->toInvoiceDraft(app(Estimates::class)->issue($draft), [1], false, md5('the hall\'s tuning'));
                        $this->travelBack();
                    }
                }
                    : new class($app)
                    {
                        use InteractsWithAuthentication;
                        use InteractsWithTime;
                        use ReplaysLarkspurInvoicing;

                        public function __construct(public $app) {}

                        public function run(): void
                        {
                            $this->replayLarkspurInvoicing();
                            $this->travelBack();
                        }
                    }))));
    $replay->run();

    // Once: a password changed under a signed-in browser would sign it out.
    if ($stage === null || $stage === 'none') {
        DB::table('users')->where('id', 1)->update(['password' => Hash::make($password)]);
    }

    app(InstallState::class)->markInstalled();
    // The ids the browser test opens pages by.
    $ids = fn (string $table): array => DB::table($table)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    echo json_encode([
        'invoices' => DB::table('invoices')->whereNotNull('number')->orderBy('id')->pluck('id', 'number')->map(fn ($id): int => (int) $id)->all(),
        'creditNotes' => DB::table('credit_notes')->orderBy('id')->pluck('id', 'number')->map(fn ($id): int => (int) $id)->all(),
        'contacts' => DB::table('contacts')->orderBy('id')->pluck('id', 'name')->map(fn ($id): int => (int) $id)->all(),
        'payments' => $ids('customer_payments'),
        'refunds' => $ids('customer_refunds'),
        'writeOffs' => $ids('write_offs'),
        'accounts' => DB::table('ledger_accounts')->orderBy('id')->pluck('id', 'code')->map(fn ($id): int => (int) $id)->all(),
        // The bills fixture's run of October 8, 2027, by its form's key.
        'run' => md5('run-oct'),
        // By what each is called: the schedules; and the bills and expenses, oldest first.
        'schedules' => DB::table('schedules')->orderBy('id')->pluck('id', 'name')->map(fn ($id): int => (int) $id)->all(),
        'bills' => $ids('vendor_bills'),
        'expenses' => $ids('expenses'),
        // Journal drafts with a date to reverse on; and the newest entry posted with one, with its reversal.
        'reverseOn' => DB::table('journal_drafts')->whereNotNull('reverse_on')->whereNull('posted_entry_id')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        'together' => DB::table('ledger_entries')->where('reverses_entry_id', $posted = DB::table('journal_drafts')->whereNotNull('reverse_on')->max('posted_entry_id'))->pluck('id')->prepend($posted)->map(fn ($id): int => (int) $id)->all(),
        // The estimates by number; and the drafts still to issue, of estimates and of invoices, oldest first.
        'estimates' => DB::table('estimates')->orderBy('id')->pluck('id', 'number')->map(fn ($id): int => (int) $id)->all(),
        'estimateDrafts' => DB::table('estimate_drafts')->whereNull('issued_estimate_id')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        'invoiceDrafts' => DB::table('invoice_drafts')->whereNull('issued_invoice_id')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        // The newest line of each wording.
        'bankLines' => DB::table('bank_lines')->orderBy('id')->pluck('id', 'description')->map(fn ($id): int => (int) $id)->all(),
    ] + ($stage === null ? [] : [
        // The matches that stand, with what each recorded.
        'matches' => DB::table('bank_matches')->whereNotIn('id', DB::table('bank_match_removals')->select('bank_match_id'))->orderBy('id')->get(['id', 'made', 'document_type', 'document_id'])->all(),
        'deposits' => $ids('deposits'),
        // Each account's first statement, by the account's code.
        'statements' => DB::table('reconciliations')->join('ledger_accounts', 'ledger_accounts.id', '=', 'reconciliations.account_id')->orderByDesc('reconciliations.id')->pluck('reconciliations.id', 'ledger_accounts.code')->map(fn ($id): int => (int) $id)->all(),
    ]), JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

fwrite(STDERR, "Usage: php tests/browser/helper.php custom-cookie <json> | add-person <name> <email> | failed-backup | replay-year <YYYY-MM-DD | today> | replay-invoicing | replay-expenses | replay-bank <stage> | replay-bills | replay-recurring | replay-estimates | receipt-pdf\n");
exit(2);
