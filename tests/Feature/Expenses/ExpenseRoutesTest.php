<?php

namespace Tests\Feature\Expenses;

use App\Ledger\InsertOnlyTables;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Every expense route, asked with every method: nothing recorded is changed, a
 * GET writes nothing, an empty form writes nothing, and nobody but the owner
 * gets in. A route added to Expenses is in the sweep by its name.
 */
class ExpenseRoutesTest extends TestCase
{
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
    ];

    /** @return list<RouteDefinition> */
    private static function expenseRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => preg_match('/^expenses(\.|$)/', (string) $route->getName()) === 1));
    }

    private static function url(RouteDefinition $route, int $id): string
    {
        return route((string) $route->getName(), array_fill_keys($route->parameterNames(), $id));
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

        return $this->recordExpense($this->expenseForm(), 'an expense');
    }

    /** The forms that would work for the owner. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        return [
            'expenses.store' => ['step' => 'confirm'] + $this->typedExpense(['date' => '2027-05-10', 'vendor' => null, 'paid_from' => '1010', 'method' => 'cash', 'reference' => null, 'memo' => null, 'amount' => 100, 'lines' => [['account' => '6040', 'amount' => 100, 'memo' => null]]], 'would work'),
            'expenses.void.store' => ['date' => '2027-05-10', 'reason' => 'Would work', 'key' => md5('a void that would work'), 'step' => 'confirm'],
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
        $id = $this->anExpense()->id;
        $before = $this->insertOnlyRows();
        $written = $this->rowsWritten();

        foreach (self::expenseRoutes() as $route) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $url = self::url($route, $id);
                // A working form sent by GET is still only read.
                $response = $this->call($method, $url, $method === 'GET' ? ($this->workingForms()[$route->getName()] ?? []) : []);
                $this->assertLessThan(500, $response->getStatusCode(), "{$method} {$url}");
                $this->assertSame($before, $this->insertOnlyRows(), "{$method} {$url}");
                $this->assertSame($written, $this->rowsWritten(), "{$method} {$url}");
            }
        }
    }

    public function test_nobody_but_the_owner_reads_or_records_and_nothing_is_written(): void
    {
        $id = $this->anExpense()->id;
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $before = $this->rowsWritten();

        foreach ([$other, null] as $person) {
            foreach (self::expenseRoutes() as $route) {
                $this->flushSession();
                $person === null ? auth()->logout() : $this->actingAs($person);
                $post = in_array('POST', $route->methods(), true);
                $response = $this->call($post ? 'POST' : 'GET', self::url($route, $id), $post ? $this->workingForms()[$route->getName()] : []);
                $person === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
                $this->assertSame($before, $this->rowsWritten(), (string) $route->getName());
            }
        }

        // The same forms, from the owner, do record: the refusals above were the gate's.
        $this->actingAs($owner);

        foreach ($this->workingForms() as $name => $form) {
            $this->post(route($name, $name === 'expenses.store' ? [] : $id), $form)->assertRedirect();
        }

        $this->assertSame([$before['expenses'] + 1, $before['voids'] + 1], [$this->rowsWritten()['expenses'], $this->rowsWritten()['voids']]);
    }

    public function test_a_document_that_is_not_there_is_not_found(): void
    {
        $this->anExpense();

        foreach ([route('expenses.show', 99), route('expenses.void', 99), route('expenses.create', ['copy' => 99])] as $url) {
            $this->get($url)->assertNotFound();
        }
    }
}
