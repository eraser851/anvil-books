<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Ledger\InsertOnlyTables;
use App\Models\BankLine;
use App\Models\BankStart;
use App\Models\LedgerLine;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\MakesBankRules;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * Every route of Bank, asked with every method: each has its gate, a GET
 * writes nothing, an empty form writes nothing, and someone who may only read
 * the books changes nothing. A route added to Bank is in the sweep by its name.
 */
class BankPageRoutesTest extends TestCase
{
    use FinishesStatements;
    use MakesBankRules;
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
        'bank.matches.show' => 'can:view-books',
        'bank.rules' => 'can:view-books',
        'bank.match' => 'can:reconcile-bank',
        'bank.match.store' => 'can:reconcile-bank',
        'bank.confirm' => 'can:reconcile-bank',
        'bank.confirm.store' => 'can:reconcile-bank',
        'bank.matches.take-off' => 'can:reconcile-bank',
        'bank.matches.take-off.store' => 'can:reconcile-bank',
        'bank.record' => 'can:reconcile-bank',
        'bank.record.store' => 'can:reconcile-bank',
        'bank.record-each' => 'can:reconcile-bank',
        'bank.record-each.store' => 'can:reconcile-bank',
        'bank.returned' => 'can:reconcile-bank',
        'bank.returned.store' => 'can:reconcile-bank',
        'bank.rules.create' => 'can:reconcile-bank',
        'bank.rules.store' => 'can:reconcile-bank',
        'bank.rules.reorder' => 'can:reconcile-bank',
        'bank.rules.edit' => 'can:reconcile-bank',
        'bank.rules.update' => 'can:reconcile-bank',
        'bank.deposits' => 'can:view-books',
        'bank.deposits.show' => 'can:view-books',
        'bank.undeposited' => 'can:view-books',
        'bank.statements.show' => 'can:view-books',
        'bank.deposits.create' => 'can:reconcile-bank',
        'bank.deposits.store' => 'can:reconcile-bank',
        'bank.deposits.void' => 'can:reconcile-bank',
        'bank.deposits.void.store' => 'can:reconcile-bank',
        'bank.reconcile' => 'can:reconcile-bank',
        'bank.reconcile.store' => 'can:reconcile-bank',
        'bank.statements.undo' => 'can:reconcile-bank',
        'bank.statements.undo.store' => 'can:reconcile-bank',
    ];

    private string $waiting = '';

    /** @var list<BankLine> two in the books, two a rule speaks for, one a returned payment, one matched */
    private array $lines = [];

    /** @var list<LedgerLine> the first two's */
    private array $books = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
        // The start that is taken off is another account's, so that what is matched on checking does not stand in its way.
        $this->giveStart($this->startForm([], '2010'), 'start of the card');
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK 1205', 'A1']])));
        $this->waiting = basename($this->waitingAt('1010', $this->csvFile([['2027-05-06', -1200, 'MONTHLY FEE']])));
        $this->books = [$this->moneyLine('2027-05-03', -4200), $this->moneyLine('2027-05-03', -5100)];
        $this->payment(10000, '2027-05-03', '1010');
        $this->lines = $this->bankLines([['2027-05-04', -4200], ['2027-05-04', -5100], ['2027-05-05', -750, 'QUARRY PARKING 1'], ['2027-05-06', -760, 'QUARRY PARKING 2'], ['2027-05-07', -10000, 'RETURNED CHECK'], ['2027-05-07', -8800, 'SOMETHING']]);
        $this->recordFrom($this->lines[5], RecordAs::Transfer);
        $this->makeRule();
        $this->makeRule(['text' => 'QUARRY TOOLS']);
        $this->deposit($this->depositForm([$this->payment(2000)]));
        $this->payment(3000);
        // A statement before the first of the bank's lines, so that the others stay free to be matched and taken off.
        $this->finishStatement('1010', '2027-05-02');
    }

    /** @return list<RouteDefinition> */
    private static function bankRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RouteDefinition $route): bool => str_starts_with($route->getActionName(), 'App\\Http\\Controllers\\Banking\\')));
    }

    private function url(RouteDefinition $route): string
    {
        // The start's form is an account's that has none.
        $ids = ['account' => $this->accountId(str_starts_with((string) $route->getName(), 'bank.starts.') ? '1020' : '1010'), 'start' => 2, 'import' => 1, 'file' => $this->waiting, 'match' => 1, 'rule' => 1, 'deposit' => 1, 'statement' => 1, 'kind' => 'expense', 'line' => $this->lines[str_starts_with((string) $route->getName(), 'bank.returned') ? 4 : 2]->id];

        return route((string) $route->getName(), array_intersect_key($ids, array_flip($route->parameterNames())));
    }

    /** The forms that would work for the owner, in an order in which each does. @return array<string, array<string, mixed>> */
    private function workingForms(): array
    {
        $columns = ['date' => '1', 'format' => 'MM/DD/YYYY', 'description' => '2', 'how' => 'one', 'amount' => '4', 'mark' => '.', 'check' => '3'];

        $parking = ['attempt' => '0', 'date' => '2027-05-05', 'memo' => 'Parking', 'method' => 'other', 'lines' => [1 => ['account' => (string) $this->accountId('6030'), 'amount' => '7.50', 'memo' => '']]];
        $rule = ['account' => '', 'way' => 'out', 'how' => 'contains', 'amount' => '', 'kind' => 'expense', 'vendor' => '', 'to' => (string) $this->accountId('6030'), 'memo' => '', 'action' => 'save'];

        return [
            'bank.import.offer' => ['account' => (string) $this->accountId('1010'), 'file' => UploadedFile::fake()->createWithContent('x.csv', $this->csvFile([['2027-05-07', -100, 'X']]))],
            'bank.import.answer' => ['key' => md5('would import'), 'checked' => '1', 'col' => $columns, 'drawn' => '1', 'in' => ['1'], 'end' => '1', 'action' => 'import'],
            'bank.lines.store' => $this->typedLine() + ['action' => 'add'],
            'bank.file-number.forget' => ['step' => 'confirm'],
            'bank.match.store' => ['key' => md5('would match'), 'bank' => ["{$this->lines[0]->id}:0"], 'books' => ["l{$this->books[0]->id}"], 'action' => 'match'],
            'bank.confirm.store' => ['pair' => [['on' => '1', 'key' => md5('would confirm'), 'bank' => ["{$this->lines[1]->id}:0"], 'books' => ["l{$this->books[1]->id}"]]]],
            'bank.matches.take-off.store' => ['reason' => 'Would work'],
            'bank.record.store' => $parking + ['step' => 'confirm'],
            'bank.record-each.store' => ['row' => [['on' => '1', 'form' => http_build_query(['line' => $this->lines[3]->id, 'kind' => 'expense', 'rule' => 1, 'lines' => [1 => ['amount' => '7.60'] + $parking['lines'][1]]] + $parking)]]],
            'bank.returned.store' => ['payment' => '1', 'attempt' => '0', 'step' => 'confirm'],
            'bank.rules.reorder' => ['seen' => ['1', '2'], 'down' => '0'],
            'bank.rules.store' => ['text' => 'WOULD WORK'] + $rule,
            'bank.rules.update' => ['text' => 'WOULD CHANGE'] + $rule,
            'bank.imports.take-off.store' => ['reason' => 'Would work'],
            'bank.starts.store' => ['key' => md5('would start'), 'date' => '2027-04-30', 'bank' => self::typedCents($this->booksOn('1020', '2027-04-30')), 'action' => 'start'],
            'bank.starts.take-off.store' => ['step' => 'confirm', 'reason' => 'Would work'],
            'bank.deposits.store' => ['key' => md5('would deposit'), 'date' => '2027-05-08', 'account' => (string) $this->accountId('1010'), 'payments' => ['3'], 'step' => 'confirm'],
            'bank.deposits.void.store' => ['key' => md5('would void'), 'date' => '2027-05-10', 'reason' => 'Would work'],
            'bank.statements.undo.store' => ['reason' => 'Would work'],
            'bank.reconcile.store' => ['key' => md5('would finish'), 'end' => '2027-05-01', 'closing' => self::typedCents($this->bankOn('1010', '2027-05-01')), 'step' => 'confirm'],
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
        $this->assertSame(2, BankStart::query()->whereDoesntHave('removal')->count());
    }

    public function test_what_is_not_there_is_not_found_and_every_page_is_under_bank(): void
    {
        foreach ([route('bank.account', 9999), route('bank.starts.show', 99), route('bank.starts.take-off', 99), route('bank.imports.show', 99), route('bank.imports.take-off', 99), route('bank.file-number', 9999), route('bank.matches.show', 99), route('bank.match', 9999), route('bank.record', [9999, 'expense']), url("/bank/lines/{$this->lines[2]->id}/record/loan"), route('bank.returned', 9999), route('bank.rules.edit', 99), route('bank.deposits.show', 99), route('bank.deposits.void', 99), route('bank.reconcile', 9999), route('bank.reconcile', $this->accountId('6030')), route('bank.statements.show', 99), route('bank.statements.undo', 99), route('bank.import.step', str_repeat('0', 40)), url('/bank/import/x')] as $url) {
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
