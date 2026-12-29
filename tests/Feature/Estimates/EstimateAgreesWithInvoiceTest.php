<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\Branding;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Dates;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Invoice;
use Carbon\CarbonInterface;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * "An estimate and an invoice of the same lines and date agree to the cent":
 * many random documents, each written and issued twice through the services,
 * once as an estimate and once as an invoice typed by hand, and the rows both
 * keep compared: every line's amount, the subtotal, what is taxable, what is
 * exempt, the rate, the tax and the total. The first list is of the edges a
 * random one may miss, with the figures worked out by hand. And where the
 * estimate is copied to an invoice on its own date, that invoice agrees too.
 */
class EstimateAgreesWithInvoiceTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private const DOCUMENTS = 150;

    /** Rates and the day each starts: the fixture's 8% is before them. */
    private const RATES = ['2027-03-01' => 86250, '2027-05-01' => 1, '2027-06-01' => 72500, '2027-07-01' => 233333, '2027-08-01' => 101999];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();

        foreach (self::RATES as $starts => $rate) {
            app(SalesTaxRates::class)->add(['name' => 'Sales tax', 'rate_millionths' => $rate, 'starts_on' => $starts]);
        }

        // What a PDF looks like is not asked here, and making one takes longer than all the rest.
        $this->app->instance(InvoicePdfs::class, new class(app(Branding::class)) extends InvoicePdfs
        {
            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                return hash('sha256', $html);
            }
        });
    }

    /** @return array{string, string, int, list<array<string, mixed>>, string|null, string|null, int|null, int, int, int, int, int} what a document kept, all but its number and its dates */
    private static function kept(Estimate|Invoice $document): array
    {
        return [
            $document->contact_name,
            Dates::plain((string) ($document instanceof Estimate ? $document->estimate_date : $document->issue_date)),
            $document->contact_id,
            $document->lines()->get()->map(static fn ($line): array => $line->only(['line_no', 'item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable', 'amount_minor']))->all(),
            $document->tax_rate_name, $document->tax_rate_millionths,
            $document->subtotal_minor, $document->taxable_minor, $document->exempt_minor, $document->tax_minor, $document->total_minor,
        ];
    }

    /**
     * The same document both ways, or the reasons each was refused for.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{Estimate|list<string>, Invoice|list<string>}
     */
    private function bothWays(int $contact, string $date, array $lines): array
    {
        $issued = static function (Closure $issue): Estimate|Invoice|array {
            try {
                return $issue();
            } catch (Refused $refused) {
                return $refused->reasons();
            }
        };
        $estimate = app(EstimateDrafts::class)->create(['contact_id' => $contact, 'estimate_date' => $date, 'lines' => $lines]);
        $invoice = app(InvoiceDrafts::class)->create(['contact_id' => $contact, 'issue_date' => $date, 'lines' => $lines]);

        return [$issued(static fn (): Estimate => app(Estimates::class)->issue($estimate)), $issued(static fn (): Invoice => app(Invoices::class)->issue($invoice))];
    }

    /** @return array<string, array{string, bool, list<array{string, int, bool}>, list<int>, array{int, int, int, int}}> date, exempt, lines (quantity, price, taxable), their amounts; taxable, exempt, tax, total */
    public static function edges(): array
    {
        return [
            'half a cent of tax goes up' => ['2027-03-01', false, [['1', 400, true]], [400], [400, 0, 35, 435]],
            'tax is worked once, on the sum' => ['2027-03-01', false, [['1', 200, true], ['1', 200, true]], [200, 200], [400, 0, 35, 435]],
            'half a cent of an amount, either way' => ['2027-02-10', false, [['1', 1000, false], ['0.5', 1, false], ['0.5', -1, false]], [1000, 1, -1], [0, 0, 0, 1000]],
            'a quantity to four places' => ['2027-02-10', false, [['1.2345', 9999, true]], [12344], [12344, 0, 988, 13332]],
            'the smallest quantity' => ['2027-02-10', false, [['0.0001', 5000, true], ['0.0001', 14999, true]], [1, 1], [2, 0, 0, 2]],
            'a taxable discount lowers the tax' => ['2027-02-10', false, [['1', 10000, true], ['1', -1234, true]], [10000, -1234], [8766, 0, 701, 9467]],
            'an untaxed discount does not' => ['2027-02-10', false, [['1', 10000, true], ['1', -1234, false]], [10000, -1234], [10000, 0, 800, 9566]],
            'the same for someone exempt' => ['2027-02-10', true, [['1', 10000, true], ['1', -1234, true]], [10000, -1234], [0, 8766, 0, 8766]],
            'taxable lines that come to nothing' => ['2027-02-10', false, [['1', 1000, true], ['1', -1000, true], ['1', 500, false]], [1000, -1000, 500], [0, 0, 0, 500]],
            'the smallest rate there is' => ['2027-05-01', false, [['1', 500000, true]], [500000], [500000, 0, 1, 500001]],
            'the day before a rate starts' => ['2027-02-28', false, [['1', 400, true]], [400], [400, 0, 32, 432]],
            'the largest price' => ['2027-02-10', false, [['1', 99999999999, true]], [99999999999], [99999999999, 0, 8000000000, 107999999999]],
        ];
    }

    /**
     * @param  list<array{string, int, bool}>  $lines
     * @param  list<int>  $amounts
     * @param  array{int, int, int, int}  $figures
     */
    #[DataProvider('edges')]
    public function test_the_edges_worked_by_hand_are_the_same_on_both(string $date, bool $exempt, array $lines, array $amounts, array $figures): void
    {
        $this->travelTo("{$date} 12:00:00");
        Contact::query()->whereKey($this->customerIds['westbrook'])->update(['tax_exempt' => $exempt]);
        [$estimate, $invoice] = $this->bothWays($this->customerIds['westbrook'], $date, array_map(fn (array $line): array => ['description' => 'Work', 'quantity' => $line[0], 'unit_price_minor' => $line[1], 'taxable' => $line[2], 'account_id' => $this->accountId('4020')], $lines));

        foreach ([$estimate, $invoice] as $document) {
            $this->assertIsObject($document);
            $this->assertSame([$amounts, array_sum($amounts), $figures], [$document->lines()->pluck('amount_minor')->all(), $document->subtotal_minor, [$document->taxable_minor, $document->exempt_minor, $document->tax_minor, $document->total_minor]]);
        }

        $this->assertSame(self::kept($invoice), self::kept($estimate));
    }

    public function test_an_estimate_and_an_invoice_of_the_same_lines_contact_and_date_agree_to_the_cent(): void
    {
        $random = new Randomizer(new Mt19937(20271231));
        $dates = ['2027-02-01', '2027-02-28', ...array_keys(self::RATES)];
        $contacts = array_values(Contact::query()->where('is_customer', true)->whereNull('retired_at')->orderBy('id')->pluck('tax_exempt', 'id')->map(static fn (mixed $exempt): bool => (bool) $exempt)->sortDesc()->keys()->take(4)->all());
        $accounts = [$this->accountId('4020'), $this->accountId('4030')];
        $items = array_values($this->itemIds);
        $came = ['issued' => 0, 'exempt' => 0, 'taxed' => 0, 'discount' => 0, 'refused' => 0, 'rates' => []];

        for ($n = 0; $n < self::DOCUMENTS; $n++) {
            $date = $dates[$n % count($dates)];
            $this->travelTo("{$date} 12:00:00");
            $lines = [];

            for ($i = $random->getInt(1, 7); $i > 0; $i--) {
                $quantity = $random->getInt(1, 10 ** $random->getInt(1, 6));
                $lines[] = [
                    'item_id' => $random->getInt(1, 3) === 1 ? $items[$random->getInt(0, count($items) - 1)] : null, 'description' => "Line {$i}",
                    'quantity' => intdiv($quantity, 10000).'.'.str_pad((string) ($quantity % 10000), 4, '0', STR_PAD_LEFT),
                    'unit_price_minor' => $random->getInt(1, 10 ** $random->getInt(2, 6)) * ($random->getInt(1, 6) === 1 ? -1 : 1),
                    'account_id' => $accounts[$random->getInt(0, 1)], 'taxable' => $random->getInt(1, 3) !== 1,
                ];
            }

            $contact = $contacts[$random->getInt(0, count($contacts) - 1)];
            [$estimate, $invoice] = $this->bothWays($contact, $date, $lines);
            $said = "document {$n}, {$date}: ".json_encode($lines);

            if (is_array($estimate) || is_array($invoice)) {
                $this->assertSame($invoice, $estimate, "refused both ways, for the same reasons: {$said}");
                $came['refused']++;

                continue;
            }

            $this->assertSame(self::kept($invoice), self::kept($estimate), $said);
            $copied = app(EstimateCopies::class)->toInvoiceDraft($estimate, range(1, count($lines)), false, md5("copy {$n}"));
            $this->assertSame(self::kept($estimate), self::kept(app(Invoices::class)->issue($copied)), "its copy, issued the same day: {$said}");
            $came['issued']++;
            $came['exempt'] += $estimate->exempt_minor > 0 ? 1 : 0;
            $came['taxed'] += $estimate->tax_minor > 0 ? 1 : 0;
            $came['discount'] += $estimate->lines()->where('amount_minor', '<', 0)->exists() ? 1 : 0;
            $came['rates'][(int) $estimate->tax_rate_millionths] = true;
        }

        foreach (['issued' => 60, 'exempt' => 10, 'taxed' => 40, 'discount' => 20, 'refused' => 10] as $what => $least) {
            $this->assertGreaterThanOrEqual($least, $came[$what], $what);
        }

        $this->assertCount(count(self::RATES) + 1, array_diff_key($came['rates'], [0 => true]), 'every rate was used');
    }
}
