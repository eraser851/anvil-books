<?php

use App\Http\Controllers\Books\AccountsController;
use App\Http\Controllers\Books\ChartImportController;
use App\Http\Controllers\Books\CloseController;
use App\Http\Controllers\Books\ContactsController;
use App\Http\Controllers\Books\DraftsController;
use App\Http\Controllers\Books\EntryController;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Books\LedgerCheckController;
use App\Http\Controllers\Books\OpeningController;
use App\Http\Controllers\Books\ReportsController;
use App\Http\Controllers\BooksSettingsController;
use App\Http\Controllers\DesignController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Install\ChartController;
use App\Http\Controllers\Install\CurrencyController;
use App\Http\Controllers\Install\FiscalYearController;
use App\Http\Controllers\Sales\CarryInController;
use App\Http\Controllers\Sales\CustomersController;
use App\Http\Controllers\Sales\InvoiceDraftsController;
use App\Http\Controllers\Sales\InvoicesController;
use App\Http\Controllers\Sales\InvoicingSettingsController;
use App\Http\Controllers\Sales\ItemsController;
use App\Http\Controllers\Sales\SalesTaxController;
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

    // Sales (the invoicing plan's section M; the approved 0.7 mockups): the invoices, a
    // draft to issued, customers, items and sales tax rates, and Settings › Invoicing with
    // its carried-in items. Reading asks view-books; every change asks manage-sales (and a
    // customer's details manage-contacts too). Every change is a POST with the page's token.
    Route::middleware('can:view-books')->group(function (): void {
        Route::get('/sales', [InvoicesController::class, 'index'])->name('sales');
        Route::get('/sales/invoices/{invoice}', [InvoicesController::class, 'show'])->name('sales.invoice')->whereNumber('invoice');
        Route::get('/sales/invoices/{invoice}/pdf', [InvoicesController::class, 'pdf'])->name('sales.invoice.pdf')->whereNumber('invoice');
        Route::get('/sales/customers', [CustomersController::class, 'index'])->name('sales.customers');
        Route::get('/sales/items', [ItemsController::class, 'index'])->name('sales.items');
        Route::get('/sales/tax', [SalesTaxController::class, 'index'])->name('sales.tax');
    });

    Route::middleware('can:manage-sales')->group(function (): void {
        Route::get('/sales/invoices/new', [InvoiceDraftsController::class, 'create'])->name('sales.drafts.create');
        Route::post('/sales/invoices/new', [InvoiceDraftsController::class, 'store'])->name('sales.drafts.store');
        Route::get('/sales/drafts/{draft}', [InvoiceDraftsController::class, 'edit'])->name('sales.drafts.edit')->whereNumber('draft');
        Route::post('/sales/drafts/{draft}', [InvoiceDraftsController::class, 'update'])->name('sales.drafts.update')->whereNumber('draft');
        Route::get('/sales/drafts/{draft}/issue', [InvoiceDraftsController::class, 'confirm'])->name('sales.drafts.confirm')->whereNumber('draft');
        Route::post('/sales/drafts/{draft}/issue', [InvoiceDraftsController::class, 'issue'])->name('sales.drafts.issue')->whereNumber('draft');
        Route::get('/sales/drafts/{draft}/preview', [InvoiceDraftsController::class, 'preview'])->name('sales.drafts.preview')->whereNumber('draft');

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
            Route::get('/sales/customers/{contact}', [CustomersController::class, 'edit'])->name('sales.customers.edit')->whereNumber('contact');
            Route::post('/sales/customers/{contact}', [CustomersController::class, 'update'])->name('sales.customers.update')->whereNumber('contact');
        });
    });

    // Settings › About: "Check the ledger now" (the result is kept; see App\Ledger\LedgerCheckRecord).
    Route::post('/settings/about/ledger-check', LedgerCheckController::class)
        ->name('ledger.check')
        ->middleware('can:view-books');

    // The design page lists every component. It is off in production unless asked for.
    if (config('anvil.design_page')) {
        Route::get('/design', DesignController::class)->name('design');
    }
});
