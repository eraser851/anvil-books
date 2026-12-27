<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Receipts;
use App\Ledger\InsertOnlyTables;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Every expense route, asked with every method: nothing recorded is changed, a
 * GET writes nothing, an empty form writes nothing, and nobody but the owner
 * gets in. A route added to Expenses is in the sweep by its name; the receipts of
 * bills are in the bills' own (Tests\Feature\Bills\BillRoutesTest).
 */
class ExpenseRoutesTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;
    use SendsExpenseForms;

    /** Each route's gate: reading, or recording. */
    private const GATES = [
        'expenses' => 'can:view-books',
        'expenses.show' => 'can:view-books',
        'expenses.create' => 'can:record-expenses',
        'expenses.store' => 'can:record-expenses',
        'expenses.void' => 'can:record-expenses',
        'expenses.void.store' => 'can:record-expenses',
        'expenses.refunds.create' => 'can:record-expenses',
        'expenses.refunds.store' => 'can:record-expenses',
        'sales.tax.payments.create' => 'can:record-expenses',
        'sales.tax.payments.store' => 'can:record-expenses',
        'accounts.card' => 'can:view-books',
        'expenses.vendors' => 'can:view-books',
        'expenses.vendors.show' => 'can:view-books',
        'expenses.totals' => 'can:view-books',
        'expenses.receipt' => 'can:view-books',
        'expenses.receipts.store' => 'can:record-expenses',
        'expenses.receipt.remove' => 'can:record-expenses',
        'expenses.receipt.remove.store' => 'can:record-expenses',
        'expenses.transfers' => 'can:view-books',
        'expenses.transfers.show' => 'can:view-books',
        'expenses.transfers.create' => 'can:record-expenses',
        'expenses.transfers.store' => 'can:record-expenses',
        'expenses.transfers.void' => 'can:record-expenses',
        'expenses.transfers.void.store' => 'can:record-expenses',
        'expenses.transfers.receipt' => 'can:view-books',
        'expenses.transfers.receipts.store' => 'can:record-expenses',
        'expenses.transfers.receipt.remove' => 'can:record-expenses',
        'expenses.transfers.receipt.remove.store' => 'can:record-expenses',
    ];

    /** @return list<RouteDefinition> */
    private static function expenseRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\Expenses\\') && ! str_starts_with((string) $route->getName(), 'expenses.bills.')));
    }

    /** A route's address with a document, an account, a vendor and a receipt that are there: a transfer's receipt is the second. */
    private function url(RouteDefinition $route): string
    {
        $ids = ['account' => $this->accountId('2010'), 'contact' => $this->vendor()->id, 'receipt' => str_starts_with((string) $route->getName(), 'expenses.transfers.') ? 2 : 1];

        return route((string) $route->getName(), array_replace(array_fill_keys($route->parameterNames(), 1), array_intersect_key($ids, array_flip($route->parameterNames()))));
    }

    /** The name of the route a form's page sends to. */
    private static function formOf(string $name): string
    {
        return match (true) {
            str_ends_with($name, '.store') => $name,
            str_ends_with($name, '.create') => substr($name, 0, -6).'store',
            default => "{$name}.store",
        };
    }

    /** @return array<string, list<string>> */
    private function insertOnlyRows(): array
    {
        $rows = [];

        foreach (InsertOnlyTables::names() as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))->all();
        }

        return $rows;
    }

    private function anExpense(): Expense
    {
        $this->startExpenseBooks();
        $this->collectTax(100, '2027-05-01', 1);
        $expense = $this->recordExpense($this->expenseForm(), 'an expense');
        $transfer = $this->recordTransfer($this->transferForm(), 'a transfer');
        app(Receipts::class)->attach($expense, 'expense.pdf', $this->receiptPdf(), md5('a receipt'));
        app(Receipts::class)->attach($transfer, 'transfer.pdf', $this->receiptPdf(), md5('a receipt of a transfer'));

        return $expense;
    }

    /** The forms that would work for the owner. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        $document = ['date' => '2027-05-10', 'vendor' => 'Keyline Parts Supply', 'paid_from' => '1010', 'method' => 'cash', 'reference' => null, 'memo' => null, 'amount' => 100, 'lines' => [['account' => '6040', 'amount' => 100, 'memo' => null]]];
        $yes = ['step' => 'confirm'];
        $void = ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('a void that would work')];
        $file = fn (string $words): array => ['key' => md5($words), 'file' => self::upload(['name' => "{$words}.pdf", 'bytes' => $this->receiptPdf($words)])];

        return [
            'expenses.store' => $yes + $this->typedExpense($document, 'would work'),
            'expenses.refunds.store' => $yes + $this->typedRefund(['refunds' => null] + $document, 'a refund would work'),
            'sales.tax.payments.store' => $yes + $this->typedTaxPayment(['tax_from' => '2027-01-01', 'tax_to' => '2027-03-31', 'tax_paid_over' => 100] + $document, 'a tax payment would work'),
            'expenses.transfers.store' => $yes + $this->typedTransfer(['date' => '2027-05-10', 'from' => '1010', 'to' => '2010', 'amount' => 100, 'reference' => null, 'memo' => null], 'a transfer would work'),
            'expenses.receipts.store' => $file('one more'),
            'expenses.transfers.receipts.store' => $file('another'),
            'expenses.receipt.remove.store' => $yes + ['key' => md5('taken off'), 'reason' => ''],
            'expenses.transfers.receipt.remove.store' => $yes + ['key' => md5('taken off too'), 'reason' => ''],
            'expenses.void.store' => $yes + $void,
            'expenses.transfers.void.store' => $yes + ['key' => md5('a void of a transfer')] + $void,
        ];
    }

    public function test_each_route_asks_for_its_own_gate_behind_sign_in(): void
    {
        $gates = [];

        foreach (self::expenseRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', array_map(static fn (string $name): string => explode(':', $name)[0], $middleware), (string) $route->getName());
            $gates[(string) $route->getName()] = array_values(array_filter($middleware, static fn (string $name): bool => str_starts_with($name, 'can:')))[0] ?? 'none';
        }

        ksort($gates);
        $expected = self::GATES;
        ksort($expected);
        $this->assertSame($expected, $gates);
    }

    public function test_every_route_with_every_method_changes_nothing_recorded_and_an_empty_form_writes_nothing(): void
    {
        $this->anExpense();
        $before = $this->insertOnlyRows();
        $written = $this->rowsWritten();
        $forms = array_map(static fn (array $form): array => array_diff_key($form, ['file' => true]), $this->workingForms());

        foreach (self::expenseRoutes() as $route) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $url = $this->url($route);
                // A working form sent by GET is still only read.
                $form = $method === 'GET' ? ($forms[self::formOf((string) $route->getName())] ?? []) : [];
                $response = $this->call($method, $url, $form);
                $this->assertLessThan(500, $response->getStatusCode(), "{$method} {$url}");
                $this->assertSame($before, $this->insertOnlyRows(), "{$method} {$url}");
                $this->assertSame($written, $this->rowsWritten(), "{$method} {$url}");
            }
        }
    }

    public function test_nobody_but_the_owner_reads_or_records_and_nothing_is_written(): void
    {
        $this->anExpense();
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $before = $this->rowsWritten();

        foreach ([$other, null] as $person) {
            foreach (self::expenseRoutes() as $route) {
                $this->flushSession();
                $person === null ? auth()->logout() : $this->actingAs($person);
                $post = in_array('POST', $route->methods(), true);
                $response = $this->call($post ? 'POST' : 'GET', $this->url($route), $post ? $this->workingForms()[$route->getName()] : []);
                $person === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
                $this->assertSame($before, $this->rowsWritten(), (string) $route->getName());
            }
        }

        // The same forms, from the owner, do record: the refusals above were the gate's.
        $this->actingAs($owner);

        $forms = $this->workingForms();

        foreach (self::expenseRoutes() as $route) {
            if (in_array('POST', $route->methods(), true)) {
                $this->post($this->url($route), $forms[$route->getName()])->assertRedirect();
                unset($forms[$route->getName()]);
            }
        }

        $this->assertSame([], $forms);
        $after = $this->rowsWritten();
        $added = static fn (string $table): int => $after[$table] - $before[$table];
        $this->assertSame([3, 1, 2, 2, 2], array_map($added, ['expenses', 'transfers', 'voids', 'receipts', 'receipt_removals']));
    }

    /**
     * Each kind of person the app has (signed out, signed in without the gate, the owner), each route, each method: who
     * gets in, and that no GET writes a row of any table of the database, whatever it asks for.
     */
    public function test_each_kind_of_person_with_each_method_and_no_get_writes_anything(): void
    {
        $this->anExpense();
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $forms = array_map(static fn (array $form): array => array_diff_key($form, ['file' => true]), $this->workingForms());
        $asks = [[], ['format' => 'csv'], ['from' => '2027-01-01', 'to' => '2027-12-31', 'void' => '1', 'format' => 'csv'], ['year' => '2026'], ['vendor' => $this->vendor()->id, 'card' => $this->accountId('2010')], ['from' => 'soon', 'to' => 'later', 'year' => 'x']];
        $methods = [];

        foreach (self::expenseRoutes() as $route) {
            $methods[$route->uri()] = [...($methods[$route->uri()] ?? []), ...$route->methods()];
        }

        $before = $this->everyRow();
        $asked = 0;

        foreach (['signed out' => null, 'without the gate' => $other, 'the owner' => $owner] as $who => $person) {
            foreach (self::expenseRoutes() as $route) {
                $url = $this->url($route);

                foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $read = in_array($method, ['GET', 'HEAD'], true);
                    // A working form, sent by every method that has no such route; the owner's POSTs that work are the test above's.
                    $form = $forms[self::formOf((string) $route->getName())] ?? [];

                    foreach ($read && $person !== null ? [...$asks, $form] : [$person === $owner && $method === 'POST' ? [] : $form] as $sent) {
                        $this->flushSession();
                        $person === null ? auth()->logout() : $this->actingAs($person);
                        $status = $this->call($method, $url, $sent)->getStatusCode();
                        $what = "{$who}: {$method} {$url} ".json_encode($sent);
                        $asked++;

                        match (true) {
                            ! in_array($method, $methods[$route->uri()], true) => $this->assertContains($status, [404, 405], $what),
                            $person === null => $this->assertSame(302, $status, $what),
                            $person === $other => $this->assertSame(403, $status, $what),
                            default => $this->assertContains($status, [200, 302, 422], $what),
                        };
                        $this->assertSame($before, $this->everyRow(), "{$what} wrote something");
                    }
                }
            }
        }

        $this->assertGreaterThan(500, $asked);
    }

    /** @return array<string, string> every table of the database but the sessions and the cache: its rows, as one mark */
    private function everyRow(): array
    {
        $rows = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (! in_array($table['name'], ['sessions', 'cache', 'cache_locks'], true) && ! str_starts_with($table['name'], 'sqlite_')) {
                $found = DB::table($table['name'])->get()->map(static fn (object $row): string => serialize((array) $row))->all();
                sort($found);
                $rows[$table['name']] = count($found).' '.hash('sha256', implode("\n", $found));
            }
        }

        return $rows;
    }

    public function test_a_document_that_is_not_there_is_not_found(): void
    {
        $this->anExpense();

        foreach ([route('expenses.show', 99), route('expenses.void', 99), route('expenses.create', ['copy' => 99]), route('expenses.refunds.create', ['expense' => 99]),
            route('expenses.transfers.show', 99), route('expenses.transfers.void', 99), route('expenses.transfers.create', ['card' => 99]), route('expenses.transfers.create', ['card' => $this->accountId('1010')]),
            route('expenses.receipt', [1, 99]), route('expenses.receipt.remove', [1, 99]), route('expenses.receipt', [99, 1]), route('accounts.card', 9999), route('accounts.card', $this->accountId('1010')), route('expenses.vendors.show', 9999)] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_each_page_is_under_its_own_part_of_the_rail(): void
    {
        $this->startExpenseBooks();
        $this->recordTransfer($this->transferForm(), 'a transfer');
        $pages = [
            'Accounts' => [route('accounts.card', $this->accountId('2010'))],
            'Sales' => [route('sales.tax.payments.create')],
            'Expenses' => [route('expenses.refunds.create'), route('expenses.transfers'), route('expenses.transfers.create'), route('expenses.transfers.show', 1), route('expenses.vendors'), route('expenses.vendors.show', $this->vendor()), route('expenses.totals')],
        ];

        foreach ($pages as $part => $urls) {
            foreach ($urls as $url) {
                preg_match_all('~<a[^>]*aria-current="page"[^>]*>(.*?)</a>~s', (string) $this->get($url)->assertOk()->getContent(), $current);
                $this->assertSame($part, trim(strip_tags($current[1][0] ?? '')), $url);
            }
        }
    }
}
