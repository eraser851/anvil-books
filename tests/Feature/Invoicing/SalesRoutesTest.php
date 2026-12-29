<?php

namespace Tests\Feature\Invoicing;

use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Ledger\InsertOnlyTables;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksInvoicingInvariants;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * "An issued document cannot be changed by any route" (the invoicing plan's
 * "Done when", order step 13), through the pages, on the replayed fixture:
 *
 *  - every Sales route with every method and the fixture's ids, the owner
 *    signed in, leaves every row of every insert-only table as it was; a
 *    table is only ever added to, and only by a POST; no route fails; the
 *    invariants and the documents check hold after;
 *  - a refused request on each change route (every POST: an empty form, and
 *    a void dated in closed books confirmed) writes nothing at all: no row
 *    of any table, no number, no stored file;
 *  - someone other than the owner gets 403 on every Sales route, and
 *    nothing at all is written.
 *
 * (That a model refuses to change or delete a row of these tables is
 * Tests\Feature\Ledger\InsertOnlyModelsTest's.)
 */
class SalesRoutesTest extends TestCase
{
    use ChecksInvoicingInvariants;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    /** Change routes that, sent an empty form, do what they are for: they change a row of a table that may change (an item) and add its history line, nothing else. */
    private const EMPTY_FORM_CHANGES = ['sales.items.retire', 'sales.items.restore'];

    private int $second = 0;

    /** @return list<RouteDefinition> */
    private static function salesRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static function (RouteDefinition $route): bool {
            $name = (string) $route->getName();

            return $name === 'sales' || str_starts_with($name, 'sales.') || str_starts_with($name, 'invoicing-settings.');
        }));
    }

    /** @return array<string, int> each route parameter and the fixture's id for it */
    private function fixtureIds(): array
    {
        // The fixture has no estimate: one is issued, and a draft is left with nobody chosen, so no empty form issues it.
        $drafts = app(EstimateDrafts::class);
        $lines = [['description' => 'Action regulation', 'quantity' => '1', 'unit_price_minor' => 34000, 'account_id' => $this->accountId('4020'), 'taxable' => false]];
        $estimate = app(Estimates::class)->issue($drafts->create(['contact_id' => $this->customerIds['westbrook'], 'estimate_date' => '2027-04-30', 'lines' => $lines]));

        return [
            'estimate' => $estimate->id,
            'estimateDraft' => $drafts->create(['estimate_date' => '2027-04-30', 'lines' => $lines])->id,
            'invoice' => $this->replayedInvoices['inv-1051'],
            'contact' => $this->customerIds['westbrook'],
            'payment' => $this->replayedPayments['pay-westbrook-mar'],
            'draft' => (int) DB::table('invoice_drafts')->orderBy('id')->value('id'),
            'creditNote' => (int) DB::table('credit_notes')->where('kind', 'credit_note')->orderBy('id')->value('id'),
            'refund' => (int) DB::table('customer_refunds')->orderBy('id')->value('id'),
            'writeOff' => (int) DB::table('write_offs')->orderBy('id')->value('id'),
            'item' => (int) reset($this->itemIds),
            'rate' => (int) DB::table('sales_tax_rates')->orderBy('id')->value('id'),
        ];
    }

    private function url(RouteDefinition $route, array $ids): string
    {
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            $this->assertArrayHasKey($name, $ids, "the sweep has a fixture id for {{$name}}");
            $parameters[$name] = $ids[$name];
        }

        return route((string) $route->getName(), $parameters);
    }

    private function nextMoment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-05-03 09:00:00', 'UTC')->addSeconds($this->second++));
    }

    /** @return array<string, list<string>> every row of every insert-only table, in id order */
    private function insertOnlyRows(): array
    {
        $rows = [];

        foreach (InsertOnlyTables::names() as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))->all();
        }

        return $rows;
    }

    /** Each insert-only table is what it was, with rows added after it at most. @return list<string> the tables added to */
    private function assertOnlyAddedTo(array $before, string $what): array
    {
        $added = [];

        foreach ($this->insertOnlyRows() as $table => $rows) {
            $this->assertSame($before[$table], array_slice($rows, 0, count($before[$table])), "{$what}: no row of {$table} changed or went");

            if (count($rows) > count($before[$table])) {
                $added[] = $table;
            }
        }

        return $added;
    }

    public function test_every_sales_route_with_every_method_leaves_every_insert_only_row_as_it_was(): void
    {
        $this->replayLarkspurInvoicing();
        $owner = User::query()->findOrFail(1);
        $ids = $this->fixtureIds();
        $before = $this->insertOnlyRows();
        $errors = [];
        $sent = 0;

        foreach (self::salesRoutes() as $route) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $this->flushSession();
                $this->actingAs($owner);
                $this->nextMoment();
                $url = $this->url($route, $ids);
                $response = $this->call($method, $url);
                $sent++;

                if ($response->getStatusCode() >= 500) {
                    $errors[] = "{$method} {$url}: {$response->getStatusCode()}";
                }

                $added = $this->assertOnlyAddedTo($before, "{$method} {$url}");
                $this->assertTrue($added === [] || $method === 'POST', "{$method} {$url} adds nothing");
                $rightful = $method === 'POST' && in_array($route->getName(), self::EMPTY_FORM_CHANGES, true) ? ['activity_history'] : [];
                $this->assertContains($added, [[], $rightful], "{$method} {$url}, with no form, adds nothing but the history line of a rightful change: ".implode(', ', $added));
                $before = $this->insertOnlyRows();
            }
        }

        $this->assertSame(375, $sent, 'seventy-five routes, five methods each');
        $this->assertSame([], $errors, 'no Sales route fails on the fixture\'s ids');

        // A void confirmed with a form that works adds, and only adds.
        $this->flushSession();
        $this->actingAs($owner);
        $this->nextMoment();
        $this->post(route('sales.payment.void.store', ['payment' => $ids['payment']]), ['date' => '2027-05-03', 'reason' => 'Bounced', 'key' => md5('a void through the page'), 'step' => 'confirm'])->assertRedirect();
        $this->assertSame(['ledger_entries', 'ledger_lines', 'activity_history', 'applications', 'voids'], $this->assertOnlyAddedTo($before, 'a void'));

        $this->assertTheInvoicingInvariantsHold('after the sweep', ['2027-04-30', '2027-05-03']);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_refused_request_on_each_change_route_writes_nothing_at_all(): void
    {
        $this->replayLarkspurInvoicing();
        $owner = User::query()->findOrFail(1);
        $ids = $this->fixtureIds();
        $refused = 0;
        $changed = [];

        foreach (self::salesRoutes() as $route) {
            if (! in_array('POST', $route->methods(), true)) {
                continue;
            }

            $this->flushSession();
            $this->actingAs($owner);
            $this->nextMoment();
            $url = $this->url($route, $ids);
            $before = $this->invoicingSnapshot();
            $insertOnly = $this->insertOnlyRows();
            $response = $this->post($url, []);
            $this->assertLessThan(500, $response->getStatusCode(), $url);

            if (in_array($route->getName(), self::EMPTY_FORM_CHANGES, true)) {
                $this->assertSame(['activity_history'], $this->assertOnlyAddedTo($insertOnly, "POST {$url}"), "{$route->getName()} adds its history line, and nothing else");
                $changed[] = (string) $route->getName();

                continue;
            }

            $this->assertNothingAtAllWritten($before, "an empty form to {$route->getName()} is refused and writes nothing");
            $refused++;
        }

        $this->assertSame(self::EMPTY_FORM_CHANGES, $changed);
        $this->assertSame(27, $refused, 'every other change route of the twenty-nine');

        // A void dated in closed books, confirmed: the service refuses it, and nothing at all is written.
        $voids = [
            'sales.invoice.void.store' => ['invoice' => $ids['invoice']],
            'sales.credit-note.void.store' => ['creditNote' => $ids['creditNote']],
            'sales.payment.void.store' => ['payment' => $ids['payment']],
            'sales.refund.void.store' => ['refund' => $ids['refund']],
            'sales.write-off.undo.store' => ['writeOff' => $ids['writeOff']],
        ];

        foreach ($voids as $name => $parameters) {
            $this->flushSession();
            $this->actingAs($owner);
            $this->nextMoment();
            $before = $this->invoicingSnapshot();
            $this->post(route($name, $parameters), ['date' => '2027-03-15', 'reason' => 'Dated in closed books', 'key' => md5("refused {$name}"), 'step' => 'confirm'])->assertStatus(422);
            $this->assertNothingAtAllWritten($before, "{$name}, dated in closed books, is refused and writes nothing");
        }
    }

    public function test_someone_other_than_the_owner_is_refused_on_every_sales_route_and_nothing_is_written(): void
    {
        $this->replayLarkspurInvoicing();
        $ids = $this->fixtureIds();
        $other = User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']);
        $before = $this->invoicingSnapshot();

        foreach (self::salesRoutes() as $route) {
            $this->flushSession();
            $this->actingAs($other);
            $this->nextMoment();
            $method = in_array('POST', $route->methods(), true) ? 'POST' : 'GET';
            // With a form that would work for the owner where there is one.
            $form = str_ends_with((string) $route->getName(), '.void.store') || str_ends_with((string) $route->getName(), '.undo.store')
                ? ['date' => '2027-05-03', 'reason' => 'Not theirs to void', 'key' => md5('not the owner '.$route->getName()), 'step' => 'confirm']
                : [];
            $this->call($method, $this->url($route, $ids), $form)->assertForbidden();
            $this->assertNothingAtAllWritten($before, "{$method} {$route->getName()} by someone other than the owner");
        }
    }
}
