<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Expenses\Receipts;
use App\Ledger\InsertOnlyTables;
use App\Models\Expense;
use App\Models\User;
use App\Models\VendorBill;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Every bill route, asked with every method: nothing recorded is changed, a
 * GET writes nothing, an empty form writes nothing, and nobody but the owner
 * gets in. A route added to the bills' controllers, or to their part of the
 * addresses, is in the sweep by its name.
 */
class BillRoutesTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;
    use SendsExpenseForms;

    /** Each route's gate: reading, or recording. */
    private const GATES = [
        'expenses.bills' => 'can:view-books',
        'expenses.bills.show' => 'can:view-books',
        'expenses.bills.receipt' => 'can:view-books',
        'expenses.bills.create' => 'can:record-expenses',
        'expenses.bills.store' => 'can:record-expenses',
        'expenses.bills.void' => 'can:record-expenses',
        'expenses.bills.void.store' => 'can:record-expenses',
        'expenses.owed' => 'can:view-books',
        'expenses.bills.receipts.store' => 'can:record-expenses',
        'expenses.bills.receipt.remove' => 'can:record-expenses',
        'expenses.bills.receipt.remove.store' => 'can:record-expenses',
        'expenses.bills.payments.show' => 'can:view-books',
        'expenses.bills.payments.runs.show' => 'can:view-books',
        'expenses.bills.credits.show' => 'can:view-books',
        'expenses.bills.credits.receipt' => 'can:view-books',
        'expenses.bills.refunds.show' => 'can:view-books',
        'expenses.bills.payments.create' => 'can:record-expenses',
        'expenses.bills.payments.store' => 'can:record-expenses',
        'expenses.bills.payments.run' => 'can:record-expenses',
        'expenses.bills.payments.run.store' => 'can:record-expenses',
        'expenses.bills.payments.void' => 'can:record-expenses',
        'expenses.bills.payments.void.store' => 'can:record-expenses',
        'expenses.bills.credits.create' => 'can:record-expenses',
        'expenses.bills.credits.store' => 'can:record-expenses',
        'expenses.bills.credits.use' => 'can:record-expenses',
        'expenses.bills.credits.use.store' => 'can:record-expenses',
        'expenses.bills.credits.void' => 'can:record-expenses',
        'expenses.bills.credits.void.store' => 'can:record-expenses',
        'expenses.bills.credits.receipts.store' => 'can:record-expenses',
        'expenses.bills.credits.receipt.remove' => 'can:record-expenses',
        'expenses.bills.credits.receipt.remove.store' => 'can:record-expenses',
        'expenses.bills.take-off' => 'can:record-expenses',
        'expenses.bills.take-off.store' => 'can:record-expenses',
        'expenses.bills.refunds.create' => 'can:record-expenses',
        'expenses.bills.refunds.store' => 'can:record-expenses',
        'expenses.bills.refunds.void' => 'can:record-expenses',
        'expenses.bills.refunds.void.store' => 'can:record-expenses',
        'bills-settings.edit' => 'can:record-expenses',
        'bills-settings.update' => 'can:record-expenses',
        'bills-settings.carry-in' => 'can:record-expenses',
        'bills-settings.carry-in.store' => 'can:record-expenses',
    ];

    /** @return list<RouteDefinition> */
    private static function billRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\Bills\\') || str_starts_with((string) $route->getName(), 'expenses.bills')));
    }

    private static function url(RouteDefinition $route): string
    {
        // The first of each kind, but the credit's receipt, which is the second one kept.
        return route((string) $route->getName(), array_map(static fn (string $name): int|string => match (true) {
            $name === 'run' => md5('a run'),
            $name === 'receipt' && str_contains((string) $route->getName(), '.credits.') => 2,
            default => 1,
        }, array_combine($route->parameterNames(), $route->parameterNames())));
    }

    private static function posts(RouteDefinition $route): bool
    {
        return in_array('POST', $route->methods(), true);
    }

    /** Bill 1 with its receipt; Bill 3, owed; and a run's payment, a credit with its receipt, a use of it and a refund of part of it, each the first of its kind. */
    private function aBill(): VendorBill
    {
        $this->startBillBooks();
        $bill = $this->recordBill($this->billForm(), 'a bill');
        app(Receipts::class)->attach($bill, 'bill.pdf', $this->receiptPdf(), md5('a receipt'));
        $credit = $this->recordCredit($this->creditForm(), 'a credit');
        app(Receipts::class)->attach($credit, 'credit.pdf', $this->receiptPdf(), md5('its receipt'));
        $paid = $this->recordBill($this->billForm(), 'a bill the run pays');
        $this->recordBill($this->billForm(), 'one that is owed');
        $this->useOn($credit, $paid, 500, 'a use');
        app(BillPaymentRuns::class)->record(['payment_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'method' => 'check', 'bills' => [['vendor_bill_id' => $paid->id, 'owed_minor' => 4500]]], md5('a run'));
        $this->refundCredit($this->creditRefundForm([[$credit, 700]]), 'a refund');

        return $bill;
    }

    /** The forms that would work for the owner. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        $vendor = (string) $this->vendor()->id;
        $yes = ['step' => 'confirm'];

        return [
            'expenses.bills.store' => $yes + ['key' => md5('would work'), 'vendor' => $vendor, 'number' => 'K-9', 'amount' => '1.00', 'date' => '2027-05-10', 'due' => '', 'memo' => '', 'lines' => [1 => ['account' => (string) $this->accountId('6040'), 'amount' => '1.00', 'memo' => '']]],
            'expenses.bills.payments.store' => $yes + ['key' => md5('pays'), 'vendor' => $vendor, 'date' => '2027-05-10', 'amount' => '1.00', 'account' => (string) $this->accountId('1010'), 'method' => 'check', 'apply' => [3 => '1.00']],
            'expenses.bills.payments.run.store' => $yes + ['key' => md5('runs'), 'date' => '2027-05-10', 'account' => (string) $this->accountId('1010'), 'method' => 'check', 'pay' => [3 => '1'], 'owed' => [3 => '4900'], 'check' => [$vendor => '9']],
            'expenses.bills.credits.store' => $yes + ['key' => md5('credits'), 'vendor' => $vendor, 'number' => '', 'bill' => '3', 'amount' => '1.00', 'date' => '2027-05-10', 'memo' => '', 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => '1.00', 'memo' => '']]],
            'expenses.bills.take-off.store' => $yes + ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('takes off')],
            'expenses.bills.credits.use.store' => ['action' => 'use', 'key' => md5('uses'), 'vendor' => $vendor, 'date' => '2027-05-10', 'apply' => [2 => '1.00']],
            'expenses.bills.refunds.store' => $yes + ['key' => md5('pays back'), 'vendor' => $vendor, 'date' => '2027-05-10', 'amount' => '1.00', 'account' => (string) $this->accountId('1010'), 'method' => 'check', 'draw' => ['credit-2' => '100']],
            'expenses.bills.credits.receipts.store' => ['key' => md5('one more of it'), 'file' => self::upload(['name' => 'one more.pdf', 'bytes' => $this->receiptPdf('one more')])],
            'expenses.bills.credits.receipt.remove.store' => $yes + ['key' => md5('its taken off'), 'reason' => ''],
            'expenses.bills.refunds.void.store' => $yes + ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('void refund')],
            'expenses.bills.payments.void.store' => $yes + ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('void payment')],
            'expenses.bills.credits.void.store' => $yes + ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('void credit')],
            'expenses.bills.receipts.store' => ['key' => md5('one more'), 'file' => self::upload(['name' => 'one more.pdf', 'bytes' => $this->receiptPdf('one more')])],
            'expenses.bills.receipt.remove.store' => $yes + ['key' => md5('taken off'), 'reason' => ''],
            'expenses.bills.void.store' => $yes + ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('a void')],
            'bills-settings.carry-in.store' => ['key' => md5('carried in'), 'vendor' => $vendor, 'number' => 'K-1', 'date' => '2027-04-20', 'due' => '', 'amount' => '1.00', 'memo' => ''],
            // The same date again: it is fixed once there is a bill.
            'bills-settings.update' => ['start_date' => '2027-05-01'],
        ];
    }

    public function test_each_route_asks_for_its_own_gate_behind_sign_in(): void
    {
        $gates = [];

        foreach (self::billRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', array_map(static fn (string $name): string => explode(':', $name)[0], $middleware), (string) $route->getName());
            $gates[(string) $route->getName()] = array_values(array_filter($middleware, static fn (string $name): bool => str_starts_with($name, 'can:')))[0] ?? 'none';
        }

        ksort($gates);
        $expected = self::GATES;
        ksort($expected);
        $this->assertSame($expected, $gates);
    }

    /**
     * Each kind of person the app has (signed out, signed in without the gate, the owner), each route, each method: who
     * gets in, that no GET writes a row of any table, that nobody else's working form does, and that the owner's empty
     * one does not.
     */
    public function test_each_kind_of_person_with_each_method_writes_nothing_they_may_not(): void
    {
        $this->aBill();
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $forms = $this->workingForms();
        $asks = [[], ['format' => 'csv'], ['from' => '2027-01-01', 'to' => '2027-12-31', 'void' => '1', 'format' => 'csv'], ['status' => 'open', 'vendor' => $this->vendor()->id, 'page' => '3'], ['from' => 'soon', 'to' => 'later', 'status' => 'x', 'vendor' => 'x'], ['from' => ['x'], 'status' => ['x'], 'vendor' => ['x'], 'copy' => ['x']]];
        $methods = [];

        foreach (self::billRoutes() as $route) {
            $methods[$route->uri()] = [...($methods[$route->uri()] ?? []), ...$route->methods()];
        }

        $before = $this->everyRow();
        $asked = 0;

        foreach (['signed out' => null, 'without the gate' => $other, 'the owner' => $owner] as $who => $person) {
            foreach (self::billRoutes() as $route) {
                $url = self::url($route);
                $form = $forms[$route->getName()] ?? $forms[preg_replace('/\.(create|edit)$/', '', (string) $route->getName()).'.store'] ?? [];
                unset($form['file']);

                foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $read = in_array($method, ['GET', 'HEAD'], true);

                    foreach ($read && $person !== null ? [...$asks, $form] : [$person === $owner && $method === 'POST' ? [] : $form] as $sent) {
                        // The start date taken away again is no form that does nothing: it is fixed here, and refused.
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

        $this->assertGreaterThan(250, $asked);
    }

    public function test_the_same_forms_from_the_owner_do_record_and_change_nothing_recorded_before(): void
    {
        $this->aBill();
        $forms = $this->workingForms();
        $before = $this->insertOnlyRows();
        $counts = $this->rowsWritten();

        // The void last: it is of the bill the receipts are on.
        foreach (array_keys($forms) as $name) {
            $this->post(self::url(Route::getRoutes()->getByName($name)), $forms[$name])->assertRedirect();
        }

        $posted = array_values(array_map(static fn (RouteDefinition $route): string => (string) $route->getName(), array_filter(self::billRoutes(), self::posts(...))));
        $this->assertEqualsCanonicalizing($posted, array_keys($forms), 'every form was sent');

        foreach ($this->insertOnlyRows() as $table => $rows) {
            $this->assertSame($before[$table], array_slice($rows, 0, count($before[$table])), "{$table}: what was there is as it was");
        }

        $after = $this->rowsWritten();
        $this->assertSame([2, 2, 1, 1], array_map(static fn (string $table): int => $after[$table] - $counts[$table], ['vendor_bills', 'bill_payments', 'vendor_credits', 'vendor_credit_refunds']), 'one bill recorded and one carried in, one payment and a run\'s, a credit and a refund');
        $this->assertTheBooksCheck('after every form');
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

    public function test_a_bill_that_is_not_there_and_an_id_of_another_kind_are_not_found(): void
    {
        $this->startBillBooks();
        $this->recordExpense($this->expenseForm(), 'an expense');
        app(Receipts::class)->attach(Expense::query()->sole(), 'expense.pdf', $this->receiptPdf(), md5('its receipt'));
        $carriedIn = $this->carryInABill();

        // Expense 1 and its receipt are no bill's; a carried-in bill has no void.
        foreach ([route('expenses.bills.show', 99), route('expenses.bills.void', 99), route('expenses.bills.create', ['copy' => 99]), route('expenses.bills.receipt', [1, 1]), route('expenses.bills.receipt', [99, 1]), route('expenses.bills.receipt.remove', [1, 1]), route('expenses.bills.void', $carriedIn), url('/expenses/bills/x'), url('/expenses/bills/1x')] as $url) {
            $this->get($url)->assertNotFound();
        }

        $this->post(route('expenses.bills.void.store', $carriedIn), ['step' => 'confirm', 'date' => '2027-05-10', 'reason' => 'No', 'key' => md5('no')])->assertNotFound();
        $this->post(route('expenses.bills.receipts.store', 99), ['key' => md5('no')])->assertNotFound();
        // A vendor or a status that is not there: an empty list, or every one.
        $this->get(route('expenses.bills', ['vendor' => 9999]))->assertOk()->assertSee('No bill matches.');
        $this->get(route('expenses.bills', ['status' => 'x']))->assertOk()->assertSee('1 bill');
    }

    public function test_each_page_is_under_its_own_part_of_the_rail(): void
    {
        $this->aBill();

        foreach (['Expenses' => [route('expenses.bills'), route('expenses.bills.create'), route('expenses.bills.show', 1), route('expenses.bills.void', 1), route('expenses.bills.receipt.remove', [1, 1]), route('expenses.bills.payments.create'), route('expenses.bills.payments.run'), route('expenses.bills.payments.show', 1), route('expenses.bills.payments.runs.show', md5('a run')), route('expenses.bills.credits.create'), route('expenses.bills.credits.show', 1), route('expenses.bills.credits.use'), route('expenses.bills.refunds.create'), route('expenses.bills.refunds.show', 1), route('expenses.bills.take-off', 1)], 'Settings' => [route('bills-settings.edit'), route('bills-settings.carry-in')]] as $part => $urls) {
            foreach ($urls as $url) {
                preg_match_all('~<a[^>]*aria-current="page"[^>]*>(.*?)</a>~s', (string) $this->get($url)->assertOk()->getContent(), $current);
                $this->assertSame($part, trim(strip_tags($current[1][0] ?? '')), $url);
            }
        }
    }
}
