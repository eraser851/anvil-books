<?php

namespace Tests\Feature\Banking;

use App\Ledger\InsertOnlyTables;
use App\Models\BankStart;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * Every route of Bank, asked with every method: each has its gate, a GET
 * writes nothing, an empty form writes nothing, and someone who may only read
 * the books changes nothing. A route added to Bank is in the sweep by its name.
 */
class BankPageRoutesTest extends TestCase
{
    use RunsOnEngines;
    use SendsBankForms;

    /** Each route's gate: reading the books, or working the bank's side. */
    private const GATES = [
        'bank' => 'can:view-books',
        'bank.account' => 'can:view-books',
        'bank.account.matched' => 'can:view-books',
        'bank.account.lines' => 'can:view-books',
        'bank.starts.show' => 'can:view-books',
        'bank.imports' => 'can:view-books',
        'bank.imports.show' => 'can:view-books',
        'bank.starts.create' => 'can:reconcile-bank',
        'bank.starts.store' => 'can:reconcile-bank',
        'bank.starts.take-off' => 'can:reconcile-bank',
        'bank.starts.take-off.store' => 'can:reconcile-bank',
        'bank.file-number' => 'can:reconcile-bank',
        'bank.file-number.forget' => 'can:reconcile-bank',
        'bank.import' => 'can:reconcile-bank',
        'bank.import.offer' => 'can:reconcile-bank',
        'bank.import.step' => 'can:reconcile-bank',
        'bank.import.answer' => 'can:reconcile-bank',
        'bank.imports.take-off' => 'can:reconcile-bank',
        'bank.imports.take-off.store' => 'can:reconcile-bank',
        'bank.lines.create' => 'can:reconcile-bank',
        'bank.lines.store' => 'can:reconcile-bank',
    ];

    private string $waiting = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK 1205', 'A1']])));
        $this->waiting = basename($this->waitingAt('1010', $this->csvFile([['2027-05-06', -1200, 'MONTHLY FEE']])));
    }

    /** @return list<RouteDefinition> */
    private static function bankRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\Banking\\')));
    }

    private function url(RouteDefinition $route): string
    {
        // The start's form is an account's that has none.
        $ids = ['account' => $this->accountId(str_starts_with((string) $route->getName(), 'bank.starts.') ? '1020' : '1010'), 'start' => 1, 'import' => 1, 'file' => $this->waiting];

        return route((string) $route->getName(), array_intersect_key($ids, array_flip($route->parameterNames())));
    }

    /** The forms that would work for the owner, in an order in which each does. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        $columns = ['date' => '1', 'format' => 'MM/DD/YYYY', 'description' => '2', 'how' => 'one', 'amount' => '4', 'mark' => '.', 'check' => '3'];

        return [
            'bank.import.offer' => ['account' => (string) $this->accountId('1010'), 'file' => UploadedFile::fake()->createWithContent('x.csv', $this->csvFile([['2027-05-07', -100, 'X']]))],
            'bank.import.answer' => ['key' => md5('would import'), 'checked' => '1', 'col' => $columns, 'drawn' => '1', 'in' => ['1'], 'end' => '1', 'action' => 'import'],
            'bank.lines.store' => $this->typedLine() + ['action' => 'add'],
            'bank.file-number.forget' => ['step' => 'confirm'],
            'bank.imports.take-off.store' => ['reason' => 'Would work'],
            'bank.starts.store' => ['key' => md5('would start'), 'date' => '2027-04-30', 'bank' => self::typedCents($this->booksOn('1020', '2027-04-30')), 'action' => 'start'],
            'bank.starts.take-off.store' => ['step' => 'confirm', 'reason' => 'Would work'],
        ];
    }

    public function test_each_route_asks_for_its_own_gate_behind_sign_in(): void
    {
        $gates = [];

        foreach (self::bankRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', array_map(static fn (string $name): string => explode(':', $name)[0], $middleware), (string) $route->getName());
            $gates[(string) $route->getName()] = array_values(array_filter($middleware, static fn (string $name): bool => str_starts_with($name, 'can:')))[0] ?? 'none';
        }

        $this->assertEqualsCanonicalizing(array_keys(self::GATES), array_keys($gates));
        $this->assertEquals(self::GATES, $gates);
    }

    public function test_every_route_with_every_method_and_no_working_form_writes_nothing(): void
    {
        $before = $this->digestOfTheBank();
        $files = $this->filesWaiting();

        foreach (self::bankRoutes() as $route) {
            foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $forms = in_array($method, ['GET', 'HEAD'], true) ? array_map(static fn (array $form): array => array_diff_key($form, ['file' => true]), array_values($this->workingForms())) : [[]];

                foreach ($forms as $form) {
                    $this->assertLessThan(500, $this->call($method, $this->url($route), $form)->getStatusCode(), "{$method} {$route->getName()}");
                    $this->assertSame($before, $this->digestOfTheBank(), "{$method} {$route->getName()} wrote something");
                }
            }
        }

        $this->assertSame($files, $this->filesWaiting());
    }

    public function test_someone_who_may_only_read_the_books_reads_and_changes_nothing(): void
    {
        $owner = User::query()->findOrFail(1);
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'A reader', 'email' => 'reader@example.test', 'password' => 'not-a-real-hash']);
        $reads = false;
        Gate::before(static function (User $user, string $gate) use (&$reads): ?bool {
            return $user->id === 2 && $reads && $gate === 'view-books' ? true : null;
        });
        $before = $this->digestOfTheBank();
        $files = $this->filesWaiting();

        foreach (['signed out', 'without a gate', 'a reader'] as $who) {
            $reads = $who === 'a reader';

            foreach (self::bankRoutes() as $route) {
                $this->flushSession();
                $who === 'signed out' ? auth()->logout() : $this->actingAs($other);
                $post = in_array('POST', $route->methods(), true);
                $response = $this->call($post ? 'POST' : 'GET', $this->url($route), $post ? $this->workingForms()[$route->getName()] : []);

                if ($who === 'signed out') {
                    $response->assertRedirect(route('login'));
                } elseif ($reads && self::GATES[$route->getName()] === 'can:view-books') {
                    // What a reader sees offers nothing they may not do.
                    $main = (string) preg_replace('~^.*?<main~s', '', (string) $response->assertOk()->getContent());

                    foreach (self::bankRoutes() as $write) {
                        if (self::GATES[$write->getName()] === 'can:reconcile-bank') {
                            $this->assertDoesNotMatchRegularExpression('~"'.preg_quote($this->url($write), '~').'["?]~', $main, "{$route->getName()} links to {$write->getName()}");
                        }
                    }
                } else {
                    $response->assertForbidden();
                }

                $this->assertSame($before, $this->digestOfTheBank(), "{$who}: {$route->getName()}");
                $this->assertSame($files, $this->filesWaiting(), "{$who}: {$route->getName()}");
            }
        }

        // The same forms, from the owner, do work: the refusals above were the gate's.
        $this->actingAs($owner);
        $routes = array_column(array_map(static fn (RouteDefinition $route): array => [(string) $route->getName(), $route], self::bankRoutes()), 1, 0);
        $insertOnly = array_sum(array_map(static fn (string $table): int => DB::table($table)->count(), InsertOnlyTables::names()));

        foreach ($this->workingForms() as $name => $form) {
            $was = $this->digestOfTheBank();
            $this->post($this->url($routes[$name]), $form)->assertRedirect();
            $name === 'bank.import.offer' ? $this->assertCount(count($files) + 1, $this->filesWaiting()) : $this->assertNotSame($was, $this->digestOfTheBank(), $name);
        }

        $this->assertGreaterThan($insertOnly, array_sum(array_map(static fn (string $table): int => DB::table($table)->count(), InsertOnlyTables::names())));
        $this->assertSame(1, BankStart::query()->whereDoesntHave('removal')->count());
    }

    public function test_what_is_not_there_is_not_found_and_every_page_is_under_bank(): void
    {
        foreach ([route('bank.account', 9999), route('bank.starts.show', 99), route('bank.starts.take-off', 99), route('bank.imports.show', 99), route('bank.imports.take-off', 99), route('bank.file-number', 9999), route('bank.import.step', str_repeat('0', 40)), url('/bank/import/x')] as $url) {
            $this->get($url)->assertNotFound();
        }

        foreach (self::bankRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $html = (string) $this->get($this->url($route))->assertOk()->getContent();
            $this->assertStrictMarkup($html, (string) $route->getName());
            preg_match('~<a[^>]*aria-current="page"[^>]*>(.*?)</a>~s', $html, $current);
            $this->assertSame('Bank', trim(strip_tags($current[1] ?? '')), (string) $route->getName());
        }
    }
}
