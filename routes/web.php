<?php

use App\Http\Controllers\Banking\AccountLinesController;
use App\Http\Controllers\Banking\BankController;
use App\Http\Controllers\Banking\BankStartsController;
use App\Http\Controllers\Banking\DepositsController;
use App\Http\Controllers\Banking\FileNumberController;
use App\Http\Controllers\Banking\FinishedStatementsController;
use App\Http\Controllers\Banking\ImportFileController;
use App\Http\Controllers\Banking\ImportsController;
use App\Http\Controllers\Banking\MatchesController;
use App\Http\Controllers\Banking\ReconcileController;
use App\Http\Controllers\Banking\RecordingsController;
use App\Http\Controllers\Banking\ReturnsController;
use App\Http\Controllers\Banking\RuledLinesController;
use App\Http\Controllers\Banking\RulesController;
use App\Http\Controllers\Banking\TypedLinesController;
use App\Http\Controllers\Bills\BillPaymentRunsController;
use App\Http\Controllers\Bills\BillPaymentsController;
use App\Http\Controllers\Bills\BillsController;
use App\Http\Controllers\Bills\BillsSettingsController;
use App\Http\Controllers\Bills\BillVoidsController;
use App\Http\Controllers\Bills\CarriedInBillsController;
use App\Http\Controllers\Bills\CreditRefundsController;
use App\Http\Controllers\Bills\CreditUsesController;
use App\Http\Controllers\Bills\VendorCreditsController;
use App\Http\Controllers\Bills\WhatYouOweController;
use App\Http\Controllers\Books\AccountsController;
use App\Http\Controllers\Books\ChartImportController;
use App\Http\Controllers\Books\CloseController;
use App\Http\Controllers\Books\ContactsController;
use App\Http\Controllers\Books\DocumentsCheckController;
use App\Http\Controllers\Books\DraftsController;
use App\Http\Controllers\Books\EntryController;
use App\Http\Controllers\Books\HistoryController;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Books\LedgerCheckController;
use App\Http\Controllers\Books\OpeningController;
use App\Http\Controllers\Books\ReportsController;
use App\Http\Controllers\Books\SearchController;
use App\Http\Controllers\BooksSettingsController;
use App\Http\Controllers\DesignController;
use App\Http\Controllers\Expenses\CardController;
use App\Http\Controllers\Expenses\ExpensesController;
use App\Http\Controllers\Expenses\ExpenseVoidsController;
use App\Http\Controllers\Expenses\ReceiptsController;
use App\Http\Controllers\Expenses\RefundsController;
use App\Http\Controllers\Expenses\TaxPaymentsController;
use App\Http\Controllers\Expenses\TransfersController;
use App\Http\Controllers\Expenses\VendorsController;
use App\Http\Controllers\Expenses\YearTotalsController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Install\ChartController;
use App\Http\Controllers\Install\CurrencyController;
use App\Http\Controllers\Install\FiscalYearController;
use App\Http\Controllers\Recurring\DueController;
use App\Http\Controllers\Recurring\MakeController;
use App\Http\Controllers\Recurring\SchedulesController;
use App\Http\Controllers\Sales\CarryInController;
use App\Http\Controllers\Sales\CreditController;
use App\Http\Controllers\Sales\CreditNotesController;
use App\Http\Controllers\Sales\CustomersController;
use App\Http\Controllers\Sales\EstimateAnswersController;
use App\Http\Controllers\Sales\EstimateCopiesController;
use App\Http\Controllers\Sales\EstimateDraftsController;
use App\Http\Controllers\Sales\EstimatesController;
use App\Http\Controllers\Sales\InvoiceDraftsController;
use App\Http\Controllers\Sales\InvoicesController;
use App\Http\Controllers\Sales\InvoicingSettingsController;
use App\Http\Controllers\Sales\ItemsController;
use App\Http\Controllers\Sales\PaymentsController;
use App\Http\Controllers\Sales\ReceivablesController;
use App\Http\Controllers\Sales\SalesTaxController;
use App\Http\Controllers\Sales\StatementsController;
use App\Http\Controllers\Sales\VoidsController;
use App\Http\Controllers\Sales\WriteOffsController;
use App\Http\Recurring\AsksTheKindsGate;
use App\Models\Schedule;
use Illuminate\Support\Facades\Route;

// Books' own setup steps, in the shared wizard (see docs/shared-platform.md, "The setup
// steps"): the currency, the fiscal year's first month, and how to start the chart of
// accounts. The rest of /install is the platform's.
Route::prefix('install')->name('install.')->middleware('throttle:install')->group(function (): void {
    Route::middleware('install.step:currency')->group(function (): void {
        Route::get('/currency', [CurrencyController::class, 'show'])->name('currency');
        Route::post('/currency', [CurrencyController::class, 'store'])->name('currency.store');
    });

    Route::middleware('install.step:fiscal-year')->group(function (): void {
        Route::get('/fiscal-year', [FiscalYearController::class, 'show'])->name('fiscal-year');
        Route::post('/fiscal-year', [FiscalYearController::class, 'store'])->name('fiscal-year.store');
    });

    Route::middleware('install.step:chart')->group(function (): void {
        Route::get('/chart', [ChartController::class, 'show'])->name('chart');
        Route::post('/chart', [ChartController::class, 'store'])->name('chart.store');
    });
});

// Books' own pages need a signed-in person. Setup, signing in, the health check and the
// Settings pages are the shared platform's (packages/platform/routes/web.php and
// packages/ui/routes/web.php).
Route::middleware('auth')->group(function (): void {
    Route::get('/', HomeController::class)->name('home');

    // The books' part of Settings > General (the currency, shown only, and the fiscal
    // year's first month, which changes until the first entry posts): for the owner only,
    // like the rest of the page.
    Route::post('/settings/general/books', [BooksSettingsController::class, 'update'])
        ->name('general.books.update')
        ->middleware('can:manage-general');

    // The ledger's pages (the framework plan's section M; the approved 0.6 mockups). Each
    // route asks its gate (App\Ledger\Gates; the owner only, today). Every change is a POST
    // with the page's token.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/search', SearchController::class)->name('search');

        Route::get('/settings/history', [HistoryController::class, 'index'])->name('history');
        Route::get('/settings/history/{record}', [HistoryController::class, 'show'])->name('history.show')->where('record', '[0-9]{1,18}');

        Route::get('/journal', [JournalController::class, 'index'])->name('journal');
        Route::get('/journal/export', [JournalController::class, 'export'])->name('journal.export');
        Route::get('/journal/entries/{entry}', [EntryController::class, 'show'])->name('journal.entry')->whereNumber('entry');

        Route::get('/accounts', [AccountsController::class, 'index'])->name('accounts');
        Route::get('/accounts/export', [ChartImportController::class, 'export'])->name('accounts.export');

        Route::get('/contacts', [ContactsController::class, 'index'])->name('contacts');
        Route::get('/contacts/{contact}', [ContactsController::class, 'show'])->name('contacts.show')->whereNumber('contact');

        Route::get('/reports', [ReportsController::class, 'trialBalance'])->name('reports');
        Route::get('/reports/general-ledger', [ReportsController::class, 'generalLedger'])->name('reports.ledger');
        Route::get('/reports/balance-sheet', [ReportsController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('/reports/income-statement', [ReportsController::class, 'incomeStatement'])->name('reports.income-statement');
        Route::get('/reports/by-contact', [ReportsController::class, 'byContact'])->name('reports.by-contact');

        Route::get('/close', [CloseController::class, 'index'])->name('close');
        Route::get('/close/year/{year}', [CloseController::class, 'year'])->name('close.year')->whereNumber('year');

        Route::get('/accounts/opening', [OpeningController::class, 'index'])->name('opening');
    });

    Route::middleware('can:post-entries')->group(function (): void {
        Route::get('/journal/drafts', [DraftsController::class, 'index'])->name('journal.drafts');
        Route::get('/journal/new', [DraftsController::class, 'create'])->name('journal.create');
        Route::post('/journal/new', [DraftsController::class, 'store'])->name('journal.store');
        Route::get('/journal/drafts/{draft}', [DraftsController::class, 'edit'])->name('journal.edit')->whereNumber('draft');
        Route::post('/journal/drafts/{draft}', [DraftsController::class, 'update'])->name('journal.update')->whereNumber('draft');
        Route::get('/journal/drafts/{draft}/post', [DraftsController::class, 'confirm'])->name('journal.confirm')->whereNumber('draft');
        Route::post('/journal/drafts/{draft}/post', [DraftsController::class, 'post'])->name('journal.post')->whereNumber('draft');
        Route::get('/journal/entries/{entry}/reverse', [EntryController::class, 'reverseForm'])->name('journal.reverse')->whereNumber('entry');
        Route::post('/journal/entries/{entry}/reverse', [EntryController::class, 'reverse'])->name('journal.reverse.store')->whereNumber('entry');

        Route::get('/accounts/opening/form', [OpeningController::class, 'form'])->name('opening.form');
        Route::post('/accounts/opening/form', [OpeningController::class, 'store'])->name('opening.store');
        Route::get('/accounts/opening/import', [OpeningController::class, 'importForm'])->name('opening.import');
        Route::post('/accounts/opening/import', [OpeningController::class, 'preview'])->name('opening.import.preview');
        Route::post('/accounts/opening/import/confirm', [OpeningController::class, 'confirm'])->name('opening.import.confirm');
    });

    Route::middleware('can:manage-chart')->group(function (): void {
        Route::get('/accounts/new', [AccountsController::class, 'create'])->name('accounts.create');
        Route::post('/accounts/new', [AccountsController::class, 'store'])->name('accounts.store');
        Route::post('/accounts/standard', [AccountsController::class, 'standard'])->name('accounts.standard');
        Route::get('/accounts/{account}', [AccountsController::class, 'edit'])->name('accounts.edit')->whereNumber('account');
        Route::post('/accounts/{account}', [AccountsController::class, 'update'])->name('accounts.update')->whereNumber('account');
        Route::post('/accounts/{account}/retire', [AccountsController::class, 'retire'])->name('accounts.retire')->whereNumber('account');
        Route::post('/accounts/{account}/restore', [AccountsController::class, 'restore'])->name('accounts.restore')->whereNumber('account');
        Route::get('/accounts/import', [ChartImportController::class, 'form'])->name('accounts.import');
        Route::post('/accounts/import', [ChartImportController::class, 'preview'])->name('accounts.import.preview');
        Route::post('/accounts/import/confirm', [ChartImportController::class, 'confirm'])->name('accounts.import.confirm');
    });

    Route::middleware('can:manage-contacts')->group(function (): void {
        Route::get('/contacts/new', [ContactsController::class, 'create'])->name('contacts.create');
        Route::post('/contacts/new', [ContactsController::class, 'store'])->name('contacts.store');
        Route::post('/contacts/{contact}', [ContactsController::class, 'update'])->name('contacts.update')->whereNumber('contact');
        Route::post('/contacts/{contact}/retire', [ContactsController::class, 'retire'])->name('contacts.retire')->whereNumber('contact');
        Route::post('/contacts/{contact}/restore', [ContactsController::class, 'restore'])->name('contacts.restore')->whereNumber('contact');
    });

    Route::middleware('can:close-books')->group(function (): void {
        Route::post('/close', [CloseController::class, 'close'])->name('close.store');
        Route::post('/close/year/{year}', [CloseController::class, 'closeYear'])->name('close.year.store')->whereNumber('year');
        Route::get('/close/reopen', [CloseController::class, 'reopenForm'])->name('close.reopen');
        Route::post('/close/reopen', [CloseController::class, 'reopen'])->name('close.reopen.store');
    });

    // Recurring (docs/recurring.md; the recurring documents plan's section L; mockups/books-0.12): what is due, making it,
    // skipping it, "This is the one", and the schedules. Reading asks view-books; every form and change also asks the
    // gate of the document the schedule fills in (AsksTheKindsGate): record-expenses, manage-sales or post-entries.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/recurring', [DueController::class, 'index'])->name('recurring');
        Route::get('/recurring/schedules', [SchedulesController::class, 'index'])->name('recurring.schedules');
        Route::get('/recurring/schedules/new', [SchedulesController::class, 'kinds'])->name('recurring.schedules.new');
        Route::get('/recurring/schedules/{schedule}', [SchedulesController::class, 'show'])->name('recurring.schedules.show')->whereNumber('schedule');

        Route::middleware(AsksTheKindsGate::class)->group(function (): void {
            Route::get('/recurring/schedules/new/{kind}', [SchedulesController::class, 'create'])->name('recurring.schedules.create')->whereIn('kind', Schedule::KINDS);
            Route::post('/recurring/schedules/new/{kind}', [SchedulesController::class, 'store'])->name('recurring.schedules.store')->whereIn('kind', Schedule::KINDS);
            Route::get('/recurring/schedules/{schedule}/change', [SchedulesController::class, 'edit'])->name('recurring.schedules.edit')->whereNumber('schedule');
            Route::post('/recurring/schedules/{schedule}/change', [SchedulesController::class, 'update'])->name('recurring.schedules.update')->whereNumber('schedule');
            Route::get('/recurring/schedules/{schedule}/retire', [SchedulesController::class, 'retireForm'])->name('recurring.schedules.retire')->whereNumber('schedule');
            Route::post('/recurring/schedules/{schedule}/retire', [SchedulesController::class, 'retire'])->name('recurring.schedules.retire.store')->whereNumber('schedule');

            // One date of a schedule, at the attempt the page was opened for.
            Route::prefix('/recurring/schedules/{schedule}/{date}/{attempt}')
                ->where(['schedule' => '[0-9]{1,18}', 'date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}', 'attempt' => '[1-9][0-9]{0,8}', 'expense' => '[0-9]{1,18}'])
                ->group(function (): void {
                    Route::get('/make', [MakeController::class, 'create'])->name('recurring.make');
                    Route::post('/make', [MakeController::class, 'store'])->name('recurring.make.store');
                    Route::get('/skip', [DueController::class, 'skipForm'])->name('recurring.skip');
                    Route::post('/skip', [DueController::class, 'skip'])->name('recurring.skip.store');
                    Route::get('/link/{expense}', [DueController::class, 'linkForm'])->name('recurring.link');
                    Route::post('/link/{expense}', [DueController::class, 'link'])->name('recurring.link.store');
                });
        });
    });

    // Sales (the invoicing plan's section M; the approved 0.7 mockups): the invoices, a
    // draft to issued, the estimates, customers and a customer's page, receivables and statements, items,
    // sales tax rates and the summary, and Settings › Invoicing with its carried-in items.
    // Reading asks view-books; every change asks manage-sales (and a customer's details
    // manage-contacts too). Every change is a POST with the page's token.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/sales', [InvoicesController::class, 'index'])->name('sales');
        Route::get('/sales/invoices/{invoice}', [InvoicesController::class, 'show'])->name('sales.invoice')->whereNumber('invoice');
        Route::get('/sales/invoices/{invoice}/pdf', [InvoicesController::class, 'pdf'])->name('sales.invoice.pdf')->whereNumber('invoice');
        Route::get('/sales/estimates', [EstimatesController::class, 'index'])->name('sales.estimates');
        Route::get('/sales/estimates/{estimate}', [EstimatesController::class, 'show'])->name('sales.estimates.show')->whereNumber('estimate');
        Route::get('/sales/estimates/{estimate}/pdf', [EstimatesController::class, 'pdf'])->name('sales.estimates.pdf')->whereNumber('estimate');
        Route::get('/sales/customers', [CustomersController::class, 'index'])->name('sales.customers');
        Route::get('/sales/customers/{contact}', [CustomersController::class, 'show'])->name('sales.customer')->whereNumber('contact');
        Route::get('/sales/receivables', [ReceivablesController::class, 'index'])->name('sales.receivables');
        Route::get('/sales/statement', [StatementsController::class, 'show'])->name('sales.statement');
        Route::get('/sales/statement/pdf', [StatementsController::class, 'pdf'])->name('sales.statement.pdf');
        Route::get('/sales/items', [ItemsController::class, 'index'])->name('sales.items');
        Route::get('/sales/tax', [SalesTaxController::class, 'index'])->name('sales.tax');
        Route::get('/sales/payments/{payment}', [PaymentsController::class, 'show'])->name('sales.payment')->whereNumber('payment');
        Route::get('/sales/payments/{payment}/receipt', [PaymentsController::class, 'receipt'])->name('sales.payment.receipt')->whereNumber('payment');
        Route::get('/sales/credit-notes/{creditNote}', [CreditNotesController::class, 'show'])->name('sales.credit-note')->whereNumber('creditNote');
        Route::get('/sales/credit-notes/{creditNote}/pdf', [CreditNotesController::class, 'pdf'])->name('sales.credit-note.pdf')->whereNumber('creditNote');
        Route::get('/sales/refunds/{refund}', [CreditController::class, 'refund'])->name('sales.refund')->whereNumber('refund');
        Route::get('/sales/write-offs/{writeOff}', [WriteOffsController::class, 'show'])->name('sales.write-off')->whereNumber('writeOff');
    });

    // Expenses (the expenses plan's section K; the approved 0.8 mockups): the list, a new expense, a
    // refund, a sales tax payment, a transfer, a document's page, its receipts and its void, the vendors, the year totals, a card's page. Reading asks view-books; every form and change asks record-expenses.
    // Every change is a POST with the page's token, asked about once before it is recorded.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/expenses', [ExpensesController::class, 'index'])->name('expenses');
        Route::get('/expenses/{expense}', [ExpensesController::class, 'show'])->name('expenses.show')->whereNumber('expense');
        Route::get('/expenses/vendors', [VendorsController::class, 'index'])->name('expenses.vendors');
        Route::get('/expenses/vendors/{contact}', [VendorsController::class, 'show'])->name('expenses.vendors.show')->whereNumber('contact');
        Route::get('/expenses/totals', [YearTotalsController::class, 'show'])->name('expenses.totals');
        Route::get('/expenses/transfers', [TransfersController::class, 'index'])->name('expenses.transfers');
        Route::get('/expenses/transfers/{transfer}', [TransfersController::class, 'show'])->name('expenses.transfers.show')->whereNumber('transfer');
        Route::get('/accounts/{account}/card', [CardController::class, 'show'])->name('accounts.card')->whereNumber('account');
        // A receipt's file: only of the document its address names, and only while it is kept with it.
        Route::get('/expenses/{document}/receipts/{receipt}', [ReceiptsController::class, 'show'])->defaults('type', 'expense')->name('expenses.receipt')->whereNumber(['document', 'receipt']);
        Route::get('/expenses/transfers/{document}/receipts/{receipt}', [ReceiptsController::class, 'show'])->defaults('type', 'transfer')->name('expenses.transfers.receipt')->whereNumber(['document', 'receipt']);

        // Vendors' bills (the bills plan's section G; the approved 0.11 mockups).
        Route::get('/expenses/bills', [BillsController::class, 'index'])->name('expenses.bills');
        Route::get('/expenses/bills/{bill}', [BillsController::class, 'show'])->name('expenses.bills.show')->whereNumber('bill');
        Route::get('/expenses/bills/{document}/receipts/{receipt}', [ReceiptsController::class, 'show'])->defaults('type', 'vendor_bill')->name('expenses.bills.receipt')->whereNumber(['document', 'receipt']);
        Route::get('/expenses/bills/payments/{payment}', [BillPaymentsController::class, 'show'])->name('expenses.bills.payments.show')->whereNumber('payment');
        Route::get('/expenses/bills/payments/runs/{run}', [BillPaymentRunsController::class, 'show'])->name('expenses.bills.payments.runs.show')->where('run', '[0-9a-f]{32}');
        Route::get('/expenses/bills/credits/{credit}', [VendorCreditsController::class, 'show'])->name('expenses.bills.credits.show')->whereNumber('credit');
        Route::get('/expenses/bills/credits/{document}/receipts/{receipt}', [ReceiptsController::class, 'show'])->defaults('type', 'vendor_credit')->name('expenses.bills.credits.receipt')->whereNumber(['document', 'receipt']);
        Route::get('/expenses/owed', [WhatYouOweController::class, 'index'])->name('expenses.owed');
        Route::get('/expenses/bills/credit-refunds/{refund}', [CreditRefundsController::class, 'show'])->name('expenses.bills.refunds.show')->whereNumber('refund');
    });

    Route::middleware('can:record-expenses')->group(function (): void {
        Route::get('/expenses/new', [ExpensesController::class, 'create'])->name('expenses.create');
        Route::post('/expenses/new', [ExpensesController::class, 'store'])->name('expenses.store');
        Route::get('/expenses/{expense}/void', [ExpenseVoidsController::class, 'form'])->name('expenses.void')->whereNumber('expense');
        Route::post('/expenses/{expense}/void', [ExpenseVoidsController::class, 'store'])->name('expenses.void.store')->whereNumber('expense');
        Route::get('/expenses/refunds/new', [RefundsController::class, 'create'])->name('expenses.refunds.create');
        Route::post('/expenses/refunds/new', [RefundsController::class, 'store'])->name('expenses.refunds.store');
        Route::get('/sales/tax/payments/new', [TaxPaymentsController::class, 'create'])->name('sales.tax.payments.create');
        Route::post('/sales/tax/payments/new', [TaxPaymentsController::class, 'store'])->name('sales.tax.payments.store');
        Route::get('/expenses/transfers/new', [TransfersController::class, 'create'])->name('expenses.transfers.create');
        Route::post('/expenses/transfers/new', [TransfersController::class, 'store'])->name('expenses.transfers.store');
        Route::get('/expenses/transfers/{transfer}/void', [ExpenseVoidsController::class, 'transferForm'])->name('expenses.transfers.void')->whereNumber('transfer');
        Route::post('/expenses/transfers/{transfer}/void', [ExpenseVoidsController::class, 'transferStore'])->name('expenses.transfers.void.store')->whereNumber('transfer');

        Route::get('/expenses/bills/new', [BillsController::class, 'create'])->name('expenses.bills.create');
        Route::post('/expenses/bills/new', [BillsController::class, 'store'])->name('expenses.bills.store');
        Route::get('/expenses/bills/payments/new', [BillPaymentsController::class, 'create'])->name('expenses.bills.payments.create');
        Route::post('/expenses/bills/payments/new', [BillPaymentsController::class, 'store'])->name('expenses.bills.payments.store');
        Route::get('/expenses/bills/payments/run', [BillPaymentRunsController::class, 'create'])->name('expenses.bills.payments.run');
        Route::post('/expenses/bills/payments/run', [BillPaymentRunsController::class, 'store'])->name('expenses.bills.payments.run.store');
        Route::get('/expenses/bills/credits/new', [VendorCreditsController::class, 'create'])->name('expenses.bills.credits.create');
        Route::post('/expenses/bills/credits/new', [VendorCreditsController::class, 'store'])->name('expenses.bills.credits.store');
        Route::get('/expenses/bills/credits/use', [CreditUsesController::class, 'create'])->name('expenses.bills.credits.use');
        Route::post('/expenses/bills/credits/use', [CreditUsesController::class, 'store'])->name('expenses.bills.credits.use.store');
        Route::get('/expenses/bills/uses/{application}/take-off', [CreditUsesController::class, 'takeOffForm'])->name('expenses.bills.take-off')->whereNumber('application');
        Route::post('/expenses/bills/uses/{application}/take-off', [CreditUsesController::class, 'takeOff'])->name('expenses.bills.take-off.store')->whereNumber('application');
        Route::get('/expenses/bills/credit-refunds/new', [CreditRefundsController::class, 'create'])->name('expenses.bills.refunds.create');
        Route::post('/expenses/bills/credit-refunds/new', [CreditRefundsController::class, 'store'])->name('expenses.bills.refunds.store');
        foreach (['vendor_bill' => ['/expenses/bills/{bill}', 'expenses.bills'], 'bill_payment' => ['/expenses/bills/payments/{payment}', 'expenses.bills.payments'], 'vendor_credit' => ['/expenses/bills/credits/{credit}', 'expenses.bills.credits'], 'vendor_credit_refund' => ['/expenses/bills/credit-refunds/{refund}', 'expenses.bills.refunds']] as $type => [$path, $name]) {
            Route::get("{$path}/void", [BillVoidsController::class, 'form'])->defaults('type', $type)->name("{$name}.void")->whereNumber(['bill', 'payment', 'credit', 'refund']);
            Route::post("{$path}/void", [BillVoidsController::class, 'store'])->defaults('type', $type)->name("{$name}.void.store")->whereNumber(['bill', 'payment', 'credit', 'refund']);
        }
        Route::get('/settings/bills', [BillsSettingsController::class, 'edit'])->name('bills-settings.edit');
        Route::post('/settings/bills', [BillsSettingsController::class, 'update'])->name('bills-settings.update');
        Route::get('/settings/bills/carried-in', [CarriedInBillsController::class, 'show'])->name('bills-settings.carry-in');
        Route::post('/settings/bills/carried-in', [CarriedInBillsController::class, 'store'])->name('bills-settings.carry-in.store');
        foreach (['expense' => ['/expenses', 'expenses'], 'transfer' => ['/expenses/transfers', 'expenses.transfers'], 'vendor_bill' => ['/expenses/bills', 'expenses.bills'], 'vendor_credit' => ['/expenses/bills/credits', 'expenses.bills.credits']] as $type => [$path, $name]) {
            Route::post("{$path}/{document}/receipts", [ReceiptsController::class, 'store'])->defaults('type', $type)->name("{$name}.receipts.store")->whereNumber('document');
            Route::get("{$path}/{document}/receipts/{receipt}/remove", [ReceiptsController::class, 'confirm'])->defaults('type', $type)->name("{$name}.receipt.remove")->whereNumber(['document', 'receipt']);
            Route::post("{$path}/{document}/receipts/{receipt}/remove", [ReceiptsController::class, 'remove'])->defaults('type', $type)->name("{$name}.receipt.remove.store")->whereNumber(['document', 'receipt']);
        }
    });

    Route::middleware('can:manage-sales')->group(function (): void {
        Route::get('/sales/invoices/new', [InvoiceDraftsController::class, 'create'])->name('sales.drafts.create');
        Route::post('/sales/invoices/new', [InvoiceDraftsController::class, 'store'])->name('sales.drafts.store');
        Route::get('/sales/drafts/{draft}', [InvoiceDraftsController::class, 'edit'])->name('sales.drafts.edit')->whereNumber('draft');
        Route::post('/sales/drafts/{draft}', [InvoiceDraftsController::class, 'update'])->name('sales.drafts.update')->whereNumber('draft');
        Route::get('/sales/drafts/{draft}/issue', [InvoiceDraftsController::class, 'confirm'])->name('sales.drafts.confirm')->whereNumber('draft');
        Route::post('/sales/drafts/{draft}/issue', [InvoiceDraftsController::class, 'issue'])->name('sales.drafts.issue')->whereNumber('draft');
        Route::get('/sales/drafts/{draft}/preview', [InvoiceDraftsController::class, 'preview'])->name('sales.drafts.preview')->whereNumber('draft');

        // Estimates (mockups/books-0.13): a draft to issued, the answer to one, the draft that replaces one, and its lines copied to an invoice draft.
        Route::get('/sales/estimates/new', [EstimateDraftsController::class, 'create'])->name('sales.estimates.drafts.create');
        Route::post('/sales/estimates/new', [EstimateDraftsController::class, 'store'])->name('sales.estimates.drafts.store');
        Route::get('/sales/estimates/drafts/{estimateDraft}', [EstimateDraftsController::class, 'edit'])->name('sales.estimates.drafts.edit')->whereNumber('estimateDraft');
        Route::post('/sales/estimates/drafts/{estimateDraft}', [EstimateDraftsController::class, 'update'])->name('sales.estimates.drafts.update')->whereNumber('estimateDraft');
        Route::get('/sales/estimates/drafts/{estimateDraft}/issue', [EstimateDraftsController::class, 'confirm'])->name('sales.estimates.drafts.confirm')->whereNumber('estimateDraft');
        Route::post('/sales/estimates/drafts/{estimateDraft}/issue', [EstimateDraftsController::class, 'issue'])->name('sales.estimates.drafts.issue')->whereNumber('estimateDraft');
        Route::get('/sales/estimates/drafts/{estimateDraft}/preview', [EstimateDraftsController::class, 'preview'])->name('sales.estimates.drafts.preview')->whereNumber('estimateDraft');
        Route::get('/sales/estimates/{estimate}/answer', [EstimateAnswersController::class, 'create'])->name('sales.estimates.answer')->whereNumber('estimate');
        Route::post('/sales/estimates/{estimate}/answer', [EstimateAnswersController::class, 'store'])->name('sales.estimates.answer.store')->whereNumber('estimate');
        Route::post('/sales/estimates/{estimate}/replace', [EstimatesController::class, 'replace'])->name('sales.estimates.replace')->whereNumber('estimate');
        Route::get('/sales/estimates/{estimate}/invoice', [EstimateCopiesController::class, 'create'])->name('sales.estimates.copy')->whereNumber('estimate');
        Route::post('/sales/estimates/{estimate}/invoice', [EstimateCopiesController::class, 'store'])->name('sales.estimates.copy.store')->whereNumber('estimate');

        // Settling and correcting: payments, credit, refunds, credit notes, write-offs and voids. A void, a
        // write-off, a refund and a credit note ask once on a page of their own before they are recorded.
        Route::get('/sales/payments/new', [PaymentsController::class, 'create'])->name('sales.payments.create');
        Route::post('/sales/payments/new', [PaymentsController::class, 'store'])->name('sales.payments.store');
        Route::get('/sales/credit/apply', [CreditController::class, 'applyForm'])->name('sales.credit.apply');
        Route::post('/sales/credit/apply', [CreditController::class, 'apply'])->name('sales.credit.apply.store');
        Route::get('/sales/refunds/new', [CreditController::class, 'refundForm'])->name('sales.refunds.create');
        Route::post('/sales/refunds/new', [CreditController::class, 'pay'])->name('sales.refunds.store');
        Route::get('/sales/invoices/{invoice}/credit-note', [CreditNotesController::class, 'create'])->name('sales.credit-notes.create')->whereNumber('invoice');
        Route::post('/sales/invoices/{invoice}/credit-note', [CreditNotesController::class, 'store'])->name('sales.credit-notes.store')->whereNumber('invoice');
        Route::get('/sales/invoices/{invoice}/write-off', [WriteOffsController::class, 'create'])->name('sales.write-offs.create')->whereNumber('invoice');
        Route::post('/sales/invoices/{invoice}/write-off', [WriteOffsController::class, 'store'])->name('sales.write-offs.store')->whereNumber('invoice');
        Route::get('/sales/invoices/{invoice}/void', [VoidsController::class, 'invoiceForm'])->name('sales.invoice.void')->whereNumber('invoice');
        Route::post('/sales/invoices/{invoice}/void', [VoidsController::class, 'invoice'])->name('sales.invoice.void.store')->whereNumber('invoice');
        Route::get('/sales/credit-notes/{creditNote}/void', [VoidsController::class, 'creditNoteForm'])->name('sales.credit-note.void')->whereNumber('creditNote');
        Route::post('/sales/credit-notes/{creditNote}/void', [VoidsController::class, 'creditNote'])->name('sales.credit-note.void.store')->whereNumber('creditNote');
        Route::get('/sales/payments/{payment}/void', [VoidsController::class, 'paymentForm'])->name('sales.payment.void')->whereNumber('payment');
        Route::post('/sales/payments/{payment}/void', [VoidsController::class, 'payment'])->name('sales.payment.void.store')->whereNumber('payment');
        Route::get('/sales/refunds/{refund}/void', [VoidsController::class, 'refundForm'])->name('sales.refund.void')->whereNumber('refund');
        Route::post('/sales/refunds/{refund}/void', [VoidsController::class, 'refund'])->name('sales.refund.void.store')->whereNumber('refund');
        Route::get('/sales/write-offs/{writeOff}/undo', [VoidsController::class, 'writeOffForm'])->name('sales.write-off.undo')->whereNumber('writeOff');
        Route::post('/sales/write-offs/{writeOff}/undo', [VoidsController::class, 'writeOff'])->name('sales.write-off.undo.store')->whereNumber('writeOff');

        Route::get('/sales/items/new', [ItemsController::class, 'create'])->name('sales.items.create');
        Route::post('/sales/items/new', [ItemsController::class, 'store'])->name('sales.items.store');
        Route::get('/sales/items/{item}', [ItemsController::class, 'edit'])->name('sales.items.edit')->whereNumber('item');
        Route::post('/sales/items/{item}', [ItemsController::class, 'update'])->name('sales.items.update')->whereNumber('item');
        Route::post('/sales/items/{item}/retire', [ItemsController::class, 'retire'])->name('sales.items.retire')->whereNumber('item');
        Route::post('/sales/items/{item}/restore', [ItemsController::class, 'restore'])->name('sales.items.restore')->whereNumber('item');

        Route::get('/sales/tax/new', [SalesTaxController::class, 'create'])->name('sales.tax.create');
        Route::post('/sales/tax/new', [SalesTaxController::class, 'store'])->name('sales.tax.store');
        Route::post('/sales/tax/{rate}/remove', [SalesTaxController::class, 'remove'])->name('sales.tax.remove')->whereNumber('rate');

        Route::get('/settings/invoicing', [InvoicingSettingsController::class, 'edit'])->name('invoicing-settings.edit');
        Route::post('/settings/invoicing', [InvoicingSettingsController::class, 'update'])->name('invoicing-settings.update');
        Route::get('/settings/invoicing/carried-in', [CarryInController::class, 'show'])->name('invoicing-settings.carry-in');
        Route::post('/settings/invoicing/carried-in', [CarryInController::class, 'store'])->name('invoicing-settings.carry-in.store');

        Route::middleware('can:manage-contacts')->group(function (): void {
            Route::get('/sales/customers/new', [CustomersController::class, 'create'])->name('sales.customers.create');
            Route::post('/sales/customers/new', [CustomersController::class, 'store'])->name('sales.customers.store');
            Route::get('/sales/customers/{contact}/edit', [CustomersController::class, 'edit'])->name('sales.customers.edit')->whereNumber('contact');
            Route::post('/sales/customers/{contact}', [CustomersController::class, 'update'])->name('sales.customers.update')->whereNumber('contact');
        });
    });

    // Bank (the bank import plan; the approved 0.9 mockups): the accounts, a bank start, a statement file from choosing it to
    // what came in, the imports, a typed line, an account's lines (matching them, recording what they are, and the rules that suggest it), the deposits, and agreeing a statement. Reading asks view-books; every form and change asks reconcile-bank.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/bank', [BankController::class, 'index'])->name('bank');
        Route::get('/bank/accounts/{account}', [AccountLinesController::class, 'toMatch'])->name('bank.account')->whereNumber('account');
        Route::get('/bank/accounts/{account}/matched', [AccountLinesController::class, 'matched'])->name('bank.account.matched')->whereNumber('account');
        Route::get('/bank/accounts/{account}/lines', [AccountLinesController::class, 'all'])->name('bank.account.lines')->whereNumber('account');
        Route::get('/bank/starts/{start}', [BankStartsController::class, 'show'])->name('bank.starts.show')->whereNumber('start');
        Route::get('/bank/deposits', [DepositsController::class, 'index'])->name('bank.deposits');
        Route::get('/bank/deposits/{deposit}', [DepositsController::class, 'show'])->name('bank.deposits.show')->whereNumber('deposit');
        Route::get('/bank/undeposited', [DepositsController::class, 'undeposited'])->name('bank.undeposited');
        Route::get('/bank/statements/{statement}', [FinishedStatementsController::class, 'show'])->name('bank.statements.show')->whereNumber('statement');
        Route::get('/bank/matches/{match}', [MatchesController::class, 'show'])->name('bank.matches.show')->whereNumber('match');
        Route::get('/bank/rules', [RulesController::class, 'index'])->name('bank.rules');
        Route::get('/bank/imports', [ImportsController::class, 'index'])->name('bank.imports');
        Route::get('/bank/imports/{import}', [ImportsController::class, 'show'])->name('bank.imports.show')->whereNumber('import');
    });

    Route::middleware('can:reconcile-bank')->group(function (): void {
        Route::get('/bank/accounts/{account}/start', [BankStartsController::class, 'create'])->name('bank.starts.create')->whereNumber('account');
        Route::post('/bank/accounts/{account}/start', [BankStartsController::class, 'store'])->name('bank.starts.store')->whereNumber('account');
        Route::get('/bank/starts/{start}/take-off', [BankStartsController::class, 'takeOffForm'])->name('bank.starts.take-off')->whereNumber('start');
        Route::post('/bank/starts/{start}/take-off', [BankStartsController::class, 'takeOff'])->name('bank.starts.take-off.store')->whereNumber('start');
        Route::get('/bank/accounts/{account}/file-number', [FileNumberController::class, 'form'])->name('bank.file-number')->whereNumber('account');
        Route::post('/bank/accounts/{account}/file-number', [FileNumberController::class, 'forget'])->name('bank.file-number.forget')->whereNumber('account');
        Route::get('/bank/import', [ImportFileController::class, 'choose'])->name('bank.import');
        Route::post('/bank/import', [ImportFileController::class, 'offer'])->name('bank.import.offer');
        Route::get('/bank/import/{file}', [ImportFileController::class, 'step'])->name('bank.import.step')->where('file', '[0-9a-f]{40}');
        Route::post('/bank/import/{file}', [ImportFileController::class, 'answer'])->name('bank.import.answer')->where('file', '[0-9a-f]{40}');
        Route::get('/bank/imports/{import}/take-off', [ImportsController::class, 'takeOffForm'])->name('bank.imports.take-off')->whereNumber('import');
        Route::post('/bank/imports/{import}/take-off', [ImportsController::class, 'takeOff'])->name('bank.imports.take-off.store')->whereNumber('import');
        Route::get('/bank/lines/new', [TypedLinesController::class, 'create'])->name('bank.lines.create');
        Route::post('/bank/lines/new', [TypedLinesController::class, 'store'])->name('bank.lines.store');
        Route::get('/bank/accounts/{account}/match', [MatchesController::class, 'create'])->name('bank.match')->whereNumber('account');
        Route::post('/bank/accounts/{account}/match', [MatchesController::class, 'store'])->name('bank.match.store')->whereNumber('account');
        Route::get('/bank/accounts/{account}/confirm', [MatchesController::class, 'question'])->name('bank.confirm')->whereNumber('account');
        Route::post('/bank/accounts/{account}/confirm', [MatchesController::class, 'confirm'])->name('bank.confirm.store')->whereNumber('account');
        Route::get('/bank/matches/{match}/take-off', [MatchesController::class, 'takeOffForm'])->name('bank.matches.take-off')->whereNumber('match');
        Route::post('/bank/matches/{match}/take-off', [MatchesController::class, 'takeOff'])->name('bank.matches.take-off.store')->whereNumber('match');
        Route::get('/bank/lines/{line}/record/{kind}', [RecordingsController::class, 'create'])->name('bank.record')->whereNumber('line');
        Route::post('/bank/lines/{line}/record/{kind}', [RecordingsController::class, 'store'])->name('bank.record.store')->whereNumber('line');
        Route::get('/bank/accounts/{account}/record', [RuledLinesController::class, 'question'])->name('bank.record-each')->whereNumber('account');
        Route::post('/bank/accounts/{account}/record', [RuledLinesController::class, 'store'])->name('bank.record-each.store')->whereNumber('account');
        Route::get('/bank/lines/{line}/returned', [ReturnsController::class, 'pick'])->name('bank.returned')->whereNumber('line');
        Route::post('/bank/lines/{line}/returned', [ReturnsController::class, 'store'])->name('bank.returned.store')->whereNumber('line');
        Route::get('/bank/deposits/new', [DepositsController::class, 'create'])->name('bank.deposits.create');
        Route::post('/bank/deposits/new', [DepositsController::class, 'store'])->name('bank.deposits.store');
        Route::get('/bank/deposits/{deposit}/void', [DepositsController::class, 'voidForm'])->name('bank.deposits.void')->whereNumber('deposit');
        Route::post('/bank/deposits/{deposit}/void', [DepositsController::class, 'void'])->name('bank.deposits.void.store')->whereNumber('deposit');
        Route::get('/bank/accounts/{account}/reconcile', [ReconcileController::class, 'show'])->name('bank.reconcile')->whereNumber('account');
        Route::post('/bank/accounts/{account}/reconcile', [ReconcileController::class, 'store'])->name('bank.reconcile.store')->whereNumber('account');
        Route::get('/bank/statements/{statement}/undo', [FinishedStatementsController::class, 'undoForm'])->name('bank.statements.undo')->whereNumber('statement');
        Route::post('/bank/statements/{statement}/undo', [FinishedStatementsController::class, 'undo'])->name('bank.statements.undo.store')->whereNumber('statement');
        Route::get('/bank/rules/new', [RulesController::class, 'create'])->name('bank.rules.create');
        Route::post('/bank/rules/new', [RulesController::class, 'store'])->name('bank.rules.store');
        Route::post('/bank/rules/order', [RulesController::class, 'reorder'])->name('bank.rules.reorder');
        Route::get('/bank/rules/{rule}', [RulesController::class, 'edit'])->name('bank.rules.edit')->whereNumber('rule');
        Route::post('/bank/rules/{rule}', [RulesController::class, 'update'])->name('bank.rules.update')->whereNumber('rule');
    });

    // Settings › About: "Check the ledger now" (the result is kept; see App\Ledger\LedgerCheckRecord).
    Route::post('/settings/about/ledger-check', LedgerCheckController::class)
        ->name('ledger.check')
        ->middleware('can:view-books');
    // And "Check stored documents and files" (see App\Checks\StoredCheckRecord).
    Route::post('/settings/about/documents-check', DocumentsCheckController::class)
        ->name('documents.check')
        ->middleware('can:view-books');

    // The design page lists every component. It is off in production unless asked for.
    if (config('anvil.design_page')) {
        Route::get('/design', DesignController::class)->name('design');
    }
});
