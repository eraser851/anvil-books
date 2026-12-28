<?php

namespace Tests\Feature\Recurring;

use App\Http\Recurring\AsksTheKindsGate;
use App\Invoicing\InvoicingSettings;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\Schedule;
use App\Models\User;
use App\Models\VendorBill;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsRecurringForms;
use Tests\TestCase;

/**
 * Every recurring route, asked with every method: a GET writes nothing, a
 * form that is empty or from somebody without the gate writes nothing, and a
 * write asks for the gate of the kind of document it fills in. A route added
 * to the recurring controllers is in the sweep by its name.
 */
class RecurringRoutesTest extends TestCase
{
    use RunsOnEngines;
    use SendsRecurringForms;

    /** The routes that ask for the gate of the schedule's kind too; the rest only read. */
    private const OF_THE_KIND = ['recurring.schedules.create', 'recurring.schedules.store', 'recurring.schedules.edit', 'recurring.schedules.update', 'recurring.schedules.retire', 'recurring.schedules.retire.store', 'recurring.make', 'recurring.make.store', 'recurring.skip', 'recurring.skip.store', 'recurring.link', 'recurring.link.store'];

    private const READING = ['recurring', 'recurring.schedules', 'recurring.schedules.new', 'recurring.schedules.show'];

    /** @return list<RouteDefinition> */
    private static function recurringRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\Recurring\\') || str_starts_with((string) $route->getName(), 'recurring')));
    }

    /** Schedule 1 fills in an expense, due May 5; Expense 1 may be the one. */
    private function anExpenseIsDue(): Schedule
    {
        $this->startScheduleBooks();
        $schedule = $this->makeSchedule(Schedule::KIND_EXPENSE);
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-04', 'amount_minor' => 12000], [['6060', 12000]]), 'the bank showed it');

        return $schedule;
    }

    private static function url(RouteDefinition $route, string $kind = 'expense', int $schedule = 1): string
    {
        return route((string) $route->getName(), array_intersect_key(['kind' => $kind, 'schedule' => $schedule, 'date' => '2027-05-05', 'attempt' => 1, 'expense' => 1], array_flip($route->parameterNames())));
    }

    /** The forms that would work for the owner, as the pages hold them. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        $new = ['name' => 'Another'] + $this->openForm(route('recurring.schedules.create', 'expense'));
        $new['lines'][1] = ['account' => (string) $this->accountId('6040'), 'amount' => '1.00', 'memo' => ''];

        return [
            'recurring.link.store' => ['yes' => '1'],
            'recurring.make.store' => ['step' => 'confirm'] + $this->openForm($this->at('recurring.make', Schedule::query()->findOrFail(1))),
            'recurring.schedules.store' => ['action' => 'save', 'account' => (string) $this->accountId('1010'), 'amount' => '1.00'] + $new,
            'recurring.schedules.update' => ['action' => 'save', 'name' => 'Renamed'] + $this->openForm(route('recurring.schedules.edit', 1)),
            'recurring.skip.store' => ['reason' => 'Would work'],
            'recurring.schedules.retire.store' => ['version' => '1'],
        ];
    }

    public function test_each_route_asks_for_reading_and_each_write_for_its_kinds_gate(): void
    {
        $found = [];

        foreach (self::recurringRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $name = (string) $route->getName();
            $this->assertContains('auth', array_map(static fn (string $each): string => explode(':', $each)[0], $middleware), $name);
            $this->assertContains('can:view-books', $middleware, $name);
            $found[in_array(AsksTheKindsGate::class, $middleware, true) ? 'kind' : 'reading'][] = $name;
            $this->assertTrue($route->methods() === ['POST'] || $route->methods() === ['GET', 'HEAD'], $name);
        }

        $this->assertEqualsCanonicalizing(self::OF_THE_KIND, $found['kind']);
        $this->assertEqualsCanonicalizing(self::READING, $found['reading']);
    }

    public function test_each_kind_of_person_with_each_method_writes_nothing_they_may_not(): void
    {
        $this->anExpenseIsDue();
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $forms = $this->workingForms();
        $asks = [[], ['kind' => 'x', 'retired' => 'x', 'from' => 'x'], ['kind' => ['x'], 'retired' => ['x'], 'from' => ['x'], 'action' => 'save']];
        $methods = [];

        foreach (self::recurringRoutes() as $route) {
            $methods[$route->uri()] = [...($methods[$route->uri()] ?? []), ...$route->methods()];
        }

        $before = $this->everyRow();
        $asked = 0;

        foreach (['signed out' => null, 'without the gate' => $other, 'the owner' => $owner] as $who => $person) {
            foreach (self::recurringRoutes() as $route) {
                $url = self::url($route);
                $name = (string) $route->getName();
                $form = $forms[$name] ?? $forms[preg_replace('/\.(create|edit)$/', '', $name).($name === 'recurring.schedules.edit' ? '.update' : '.store')] ?? [];

                foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $allowed = in_array($method, $methods[$route->uri()], true);

                    // A skip and a link have nothing in their forms: an empty one from the owner is the owner's yes.
                    if ($person === $owner && $method === 'POST' && $allowed && in_array(preg_replace('/\.store$/', '', $name), ['recurring.skip', 'recurring.link'], true)) {
                        continue;
                    }

                    foreach (in_array($method, ['GET', 'HEAD'], true) && $person !== null ? [...$asks, $form] : [$person === $owner ? [] : $form] as $sent) {
                        $this->flushSession();
                        $person === null ? auth()->logout() : $this->actingAs($person);
                        $status = $this->call($method, $url, $sent)->getStatusCode();
                        $what = "{$who}: {$method} {$url} ".json_encode($sent);
                        $asked++;

                        match (true) {
                            ! $allowed => $this->assertContains($status, [404, 405], $what),
                            $person === null => $this->assertSame(302, $status, $what),
                            $person === $other => $this->assertSame(403, $status, $what),
                            default => $this->assertContains($status, [200, 302, 404, 409, 422], $what),
                        };
                        $this->assertSame($before, $this->everyRow(), "{$what} wrote something");
                    }
                }
            }
        }

        $this->assertGreaterThan(200, $asked);
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->anExpenseIsDue();
        auth()->logout();
        $this->get(route('recurring'))->assertRedirect(route('login'));
        $this->post($this->at('recurring.skip.store', Schedule::query()->sole()))->assertRedirect(route('login'));
    }

    public function test_the_same_forms_from_the_owner_do_work(): void
    {
        $schedule = $this->anExpenseIsDue();
        $forms = $this->workingForms();
        $posted = array_map(static fn (RouteDefinition $route): string => (string) $route->getName(), array_filter(self::recurringRoutes(), static fn (RouteDefinition $route): bool => in_array('POST', $route->methods(), true)));
        $this->assertEqualsCanonicalizing(array_values($posted), array_keys($forms), 'every form is here');

        // One date has one answer, so each answer is tried on the books as they were.
        foreach (['recurring.make.store' => ['expenses', 'schedule_occurrences'], 'recurring.link.store' => ['schedule_occurrences'], 'recurring.skip.store' => ['schedule_occurrences'], 'recurring.schedules.store' => ['schedules'], 'recurring.schedules.update' => ['activity_history'], 'recurring.schedules.retire.store' => ['activity_history']] as $name => $tables) {
            DB::beginTransaction();
            $counts = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
            $this->post(self::url(Route::getRoutes()->getByName($name)), $forms[$name])->assertRedirect();

            foreach ($tables as $at => $table) {
                $this->assertSame($counts[$at] + 1, DB::table($table)->count(), "{$name}: {$table}");
            }

            DB::rollBack();
        }

        $this->assertSame([1, 1], [Schedule::query()->count(), $schedule->refresh()->version]);
    }

    /** A person who may record expenses but not sales skips no invoice, and the reverse. */
    public function test_a_write_asks_for_the_gate_of_the_kind_it_fills_in(): void
    {
        $this->startScheduleBooks();
        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $ids = [];

        foreach (Schedule::KINDS as $kind) {
            $ids[$kind] = $this->makeSchedule($kind)->id;
        }

        $this->recordExpense($this->expenseForm(), 'an expense');

        foreach (['bill' => 'record-expenses', 'expense' => 'record-expenses', 'invoice' => 'manage-sales', 'journal' => 'post-entries'] as $kind => $gate) {
            Gate::define($gate, static fn (): bool => false);
            $before = $this->everyRow();

            foreach (self::recurringRoutes() as $route) {
                $post = in_array('POST', $route->methods(), true);
                $response = $this->call($post ? 'POST' : 'GET', self::url($route, $kind, $ids[$kind]), $post ? ['step' => 'confirm', 'action' => 'save', 'version' => '1'] : []);
                in_array($route->getName(), self::READING, true) ? $response->assertOk() : $response->assertForbidden();
            }

            $this->assertSame($before, $this->everyRow(), $kind);
            // The lists still say what is due, without the buttons that would be refused.
            $this->assertStringNotContainsString('<form method="post" action="'.route('recurring.make', [$ids[$kind], '2027-05-05', 1]).'"', $this->page(route('recurring')));
            $this->assertStringNotContainsString(route('recurring.skip', [$ids[$kind], '2027-05-05', 1]), $this->page(route('recurring')));
            Gate::define($gate, static fn (User $user): bool => $user->id === 1);
        }

        $this->assertSame([0, 0, 1], [VendorBill::query()->count(), InvoiceDraft::query()->count(), Expense::query()->count()]);
    }

    public function test_what_is_not_there_is_not_found(): void
    {
        $this->anExpenseIsDue();

        foreach ([route('recurring.schedules.show', 99), route('recurring.schedules.edit', 99), route('recurring.schedules.retire', 99), route('recurring.schedules.create', 'transfer'), url('/recurring/schedules/x'), url('/recurring/schedules/1x'), url('/recurring/schedules/1/2027-05-05/x/make'), url('/recurring/schedules/1/soon/1/make'), url('/recurring/schedules/99/2027-05-05/1/skip'), route('recurring.link', [1, '2027-05-05', 1, 99])] as $url) {
            $this->get($url)->assertNotFound();
        }

        $this->post(url('/recurring/schedules/99/2027-05-05/1/make'))->assertNotFound();
        $this->post(route('recurring.schedules.store', 'transfer'))->assertNotFound();
    }

    public function test_every_page_is_under_recurring_in_the_rail_after_the_journal(): void
    {
        $schedule = $this->anExpenseIsDue();
        $urls = [route('recurring'), route('recurring.schedules'), route('recurring.schedules.new'), route('recurring.schedules.create', 'bill'), route('recurring.schedules.show', 1), route('recurring.schedules.edit', 1), route('recurring.schedules.retire', 1), $this->at('recurring.make', $schedule), $this->at('recurring.skip', $schedule), route('recurring.link', [1, '2027-05-05', 1, 1])];

        foreach ($urls as $url) {
            $html = $this->page($url);
            preg_match_all('~<a[^>]*aria-current="page"[^>]*>(.*?)</a>~s', $html, $current);
            $this->assertSame('Recurring', trim(strip_tags($current[1][0] ?? '')), $url);
        }

        $this->assertMatchesRegularExpression('/Bank Journal Recurring Accounts/', preg_replace('/\s+/', ' ', strip_tags($html)));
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
}
