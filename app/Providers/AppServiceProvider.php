<?php

namespace App\Providers;

use Anvil\Core\Currency;
use Anvil\Platform\BusinessDetailsWereChanged;
use Anvil\Platform\Password\PasswordWasChanged;
use Anvil\Platform\Password\PasswordWasReset;
use App\Banking\DepositSources;
use App\Banking\EntriesAtTheBank;
use App\Banking\PaymentsInDeposits;
use App\Banking\ReversalsAtTheBank;
use App\Bills\BillSources;
use App\Bills\PayablesOnlyThroughBills;
use App\Console\Commands\DocumentsCheckCommand;
use App\Console\Commands\LedgerCheckCommand;
use App\Expenses\ExpenseSources;
use App\History\BusinessLines;
use App\History\PasswordLines;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoicingSources;
use App\Invoicing\ReceivablesOnlyThroughDocuments;
use App\Ledger\Checks\EntriesCorrectedFromTheirDocument;
use App\Ledger\EntrySources;
use App\Ledger\FiscalYear;
use App\Ledger\Gates;
use App\Ledger\LockingReads;
use App\Ledger\PostingChecks;
use App\Ledger\Sequences;
use App\Ledger\VoidChecks;
use App\Ledger\YearCloseChecks;
use App\Support\BooksSettings;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The ledger's registries: one of each, which a later version extends from its own provider
        // (a sequence and the kind it numbers, a posting rule, a year close checklist item, what an
        // entry's source is called and where it links).
        $this->app->singleton(Sequences::class, static function (): Sequences {
            $sequences = new Sequences;
            // Invoicing's own, and the estimates' EST-, given when a document is issued.
            DocumentNumbers::define($sequences);

            return $sequences;
        });
        $this->app->singleton(PostingChecks::class, static function ($app): PostingChecks {
            $checks = new PostingChecks;
            // The ledger's own: an entry a registered source posted is reversed only by that source's own correction.
            $checks->register(new EntriesCorrectedFromTheirDocument($app->make(EntrySources::class)));
            // Invoicing's own: from the invoicing start date receivables move only through its documents.
            $checks->register($app->make(ReceivablesOnlyThroughDocuments::class));
            // Bills' own: from the payables start date payables move only through its documents.
            $checks->register($app->make(PayablesOnlyThroughBills::class));
            // The bank's own: an entry matched to the bank's line, on a finished statement, or settled at the bank start is not reversed.
            $checks->register($app->make(ReversalsAtTheBank::class));

            return $checks;
        });
        $this->app->singleton(YearCloseChecks::class);
        // The extra rules a void of a document keeps to, asked by every service that voids one.
        $this->app->singleton(VoidChecks::class, static function ($app): VoidChecks {
            $checks = new VoidChecks;
            // The bank's own: a customer payment in a deposit that stands is not voided before the deposit is.
            $checks->register(new PaymentsInDeposits);
            // The same rule the posting asks, said before the question page: what the bank has is not voided.
            $checks->register($app->make(EntriesAtTheBank::class));

            return $checks;
        });
        $this->app->singleton(EntrySources::class, static function (): EntrySources {
            $sources = new EntrySources;
            // Invoicing's own: an entry posted by an invoice, a credit note, a payment, a refund or a write-off.
            InvoicingSources::register($sources);
            // Expenses' own: an entry posted by an expense, a vendor refund, a sales tax payment or a transfer.
            ExpenseSources::register($sources);
            // The bank's own: an entry posted by a deposit.
            DepositSources::register($sources);
            // Bills' own: an entry posted by a vendor's bill, a payment of bills, a vendor's credit or a refund of one.
            BillSources::register($sources);

            return $sources;
        });
        // The fiscal year from the month setup saved (January when none was saved). Made on each
        // use, not kept: Settings > General can change the month until the first entry posts.
        $this->app->bind(FiscalYear::class, static fn (): FiscalYear => new FiscalYear((new BooksSettings)->fiscalYearStartMonth()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gates::define();

        // On MariaDB, each connection has its locking reads see the newest rows, as on MySQL (see LockingReads).
        Event::listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => LockingReads::seeNewestRows($event->connection));

        foreach (DB::getConnections() as $connection) {
            LockingReads::seeNewestRows($connection);
        }

        // A password changed or reset has its line in the history.
        Event::listen(PasswordWasChanged::class, [PasswordLines::class, 'changed']);
        Event::listen(PasswordWasReset::class, [PasswordLines::class, 'reset']);

        // So has a change of the business's details.
        Event::listen(BusinessDetailsWereChanged::class, [BusinessLines::class, 'changed']);

        // The books' one currency, as setup saved it (US dollars when none was saved; see BooksSettings).
        Currency::currencyFrom(static fn (): string => (new BooksSettings)->currency());

        if ($this->app->runningInConsole()) {
            $this->commands([LedgerCheckCommand::class, DocumentsCheckCommand::class]);
        }
    }
}
