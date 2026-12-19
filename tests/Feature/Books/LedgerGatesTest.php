<?php

namespace Tests\Feature\Books;

use App\Models\User;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * Every page of the ledger is the owner's (the plan's gates: view-books,
 * post-entries, manage-chart, manage-contacts, close-books): each route
 * names its gate, someone else gets 403 on every one of them, every change
 * is a POST inside the web group (sessions and the CSRF check), and the
 * navigation shows the ledger only to the owner.
 */
class LedgerGatesTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    private const PREFIXES = ['journal', 'accounts', 'contacts', 'reports', 'close', 'opening', 'ledger.check'];

    /** @return list<RouteDefinition> */
    private static function ledgerRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static function (RouteDefinition $route): bool {
            $name = (string) $route->getName();

            foreach (self::PREFIXES as $prefix) {
                if ($name === $prefix || str_starts_with($name, $prefix.'.')) {
                    return true;
                }
            }

            return false;
        }));
    }

    private static function url(RouteDefinition $route): string
    {
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            $parameters[$name] = $name === 'year' ? 2026 : 1;
        }

        return route((string) $route->getName(), $parameters);
    }

    public function test_every_ledger_route_names_a_gate_and_changes_only_by_post_in_the_web_group(): void
    {
        $routes = self::ledgerRoutes();
        $this->assertCount(47, $routes);

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $gates = array_filter($middleware, static fn ($item): bool => is_string($item) && str_starts_with($item, 'can:'));
            $this->assertNotSame([], $gates, "{$route->getName()} names a gate");
            $this->assertContains('web', $middleware, "{$route->getName()} is in the web group, with its CSRF check");
            $this->assertContains('auth', $middleware, "{$route->getName()} needs a sign-in");

            $methods = array_diff($route->methods(), ['HEAD']);
            $this->assertTrue($methods === ['GET'] || $methods === ['POST'], "{$route->getName()} is a GET or a POST");
        }
    }

    public function test_someone_other_than_the_owner_gets_403_on_every_ledger_route(): void
    {
        $this->replayTheLarkspurYear();
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $this->actingAs($other);
        $checked = 0;

        foreach (self::ledgerRoutes() as $route) {
            $method = in_array('POST', $route->methods(), true) ? 'post' : 'get';
            $this->{$method}(self::url($route))->assertForbidden();
            $checked++;
        }

        $this->assertSame(47, $checked);

        // The rail offers the ledger only to someone who may see it.
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="'.route('journal').'"', $html);
        $this->assertStringNotContainsString('href="'.route('reports').'"', $html);
    }

    public function test_the_owner_sees_the_ledger_in_the_rail_and_a_change_is_never_a_get(): void
    {
        $this->replayTheLarkspurYear();
        $html = (string) $this->get(route('home'))->assertOk()->getContent();

        foreach (['journal', 'accounts', 'contacts', 'reports', 'close'] as $name) {
            $this->assertStringContainsString('href="'.route($name).'"', $html);
        }

        foreach (['close.store', 'ledger.check', 'accounts.import.confirm', 'opening.import.confirm', 'journal.store'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertNotContains('GET', $route->methods(), "{$name} changes something, so it is a POST");
        }

        foreach (['accounts.retire', 'accounts.restore', 'contacts.retire', 'contacts.restore', 'opening.import.confirm'] as $name) {
            $status = $this->get(self::url(Route::getRoutes()->getByName($name)))->getStatusCode();
            $this->assertContains($status, [404, 405], "{$name} does nothing on a GET");
        }
    }
}
