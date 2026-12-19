<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\SalesTaxRate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sales › Sales tax: the rates, each with the date it starts
 * (mockups/books-0.7: sales-tax, sales-tax-empty, sales-tax-rate). A change
 * of rate is a new rate from a date; a rate entered by mistake can be
 * removed while no invoice was issued at it. The rules are SalesTaxRates'.
 */
class SalesTaxController extends Controller
{
    public function __construct(
        private readonly SalesTaxRates $rates,
        private readonly InvoicingSettings $settings,
    ) {}

    public function index(): Response
    {
        return response()->view('invoicing.tax.index', [
            'rates' => self::rows($this->rates->all()),
            'startDate' => $this->settings->startDate(),
        ]);
    }

    public function create(): Response
    {
        $rates = $this->rates->all();
        $latest = $rates === [] ? null : $rates[array_key_last($rates)];

        return $this->form(['name' => $latest === null ? 'Sales tax' : (string) $latest->name, 'rate' => '', 'starts_on' => ''], new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $text = static fn (string $key): string => is_string($request->input($key)) ? trim((string) $request->input($key)) : '';
        $values = ['name' => $text('name'), 'rate' => $text('rate'), 'starts_on' => $text('starts_on')];
        $problems = new Problems;
        $millionths = self::millionths($values['rate']);

        if ($millionths === null) {
            $problems->add('Give the rate as a percent above 0 and below 100, with up to four places, such as 8.25.', 'tr-rate');
        }

        if (! Dates::isDate($values['starts_on'])) {
            $problems->add($values['starts_on'] === '' ? 'Give the date the rate starts.' : 'Enter the start date as a whole date, such as 2027-04-01.', 'tr-start');
        }

        if ($problems->any()) {
            return $this->form($values, $problems, 422);
        }

        try {
            $rate = $this->rates->add(['name' => $values['name'], 'rate_millionths' => (int) $millionths, 'starts_on' => $values['starts_on']]);
        } catch (Refused $refused) {
            foreach ($refused->refusals() as $refusal) {
                $field = match ($refusal->reason) {
                    Reasons::NAME_REQUIRED, Reasons::TOO_LONG => 'tr-name',
                    Reasons::RATE_INVALID => 'tr-rate',
                    Reasons::DATE_INVALID, Reasons::RATE_DATE_TAKEN, Reasons::RATE_USED => 'tr-start',
                    default => null,
                };
                $problems->add($refusal->sentence, $field);
            }

            return $this->form($values, $problems, 422);
        }

        return redirect()->route('sales.tax')->with('status', sprintf('%s at %s%% is added, from %s.', $rate->name, InvoiceArithmetic::percent((int) $rate->rate_millionths), Dates::words(Dates::plain((string) $rate->starts_on))));
    }

    public function remove(SalesTaxRate $rate): RedirectResponse
    {
        try {
            $this->rates->remove($rate);
        } catch (Refused $refused) {
            return redirect()->route('sales.tax')->with('refused', $refused->refusals()[0]->sentence);
        }

        return redirect()->route('sales.tax')->with('status', 'The rate is removed.');
    }

    /** @param array{name: string, rate: string, starts_on: string} $values */
    private function form(array $values, Problems $problems, int $code = 200): Response
    {
        $today = Clock::date();
        $rates = $this->rates->all();

        return response()->view('invoicing.tax.form', [
            'values' => $values,
            'problems' => $problems,
            'rates' => self::rows($rates),
            'today' => $today,
            'now' => $this->rates->inForceOn($today),
        ], $code);
    }

    /**
     * A percent as typed ("8.25", "8.875%") in millionths of one (82500), or
     * null when it isn't a rate above 0 and below 100 with up to four places.
     */
    public static function millionths(string $typed): ?int
    {
        $typed = rtrim(trim($typed), '% ');

        if (preg_match('/^(\d{1,2})(?:\.(\d{1,4}))?$/', $typed, $match) !== 1) {
            return null;
        }

        $millionths = (int) $match[1] * 10000 + (int) str_pad($match[2] ?? '', 4, '0');

        return $millionths > 0 && $millionths <= SalesTaxRates::MAX_RATE_MILLIONTHS ? $millionths : null;
    }

    /**
     * Each rate with the words for when it is in force, earliest first.
     *
     * @param  list<SalesTaxRate>  $rates
     * @return list<array{rate: SalesTaxRate, starts_on: string, until: string|null}>
     */
    private static function rows(array $rates): array
    {
        $rows = [];

        foreach (array_values($rates) as $index => $rate) {
            $next = $rates[$index + 1] ?? null;
            $rows[] = [
                'rate' => $rate,
                'starts_on' => Dates::plain((string) $rate->starts_on),
                'until' => $next === null ? null : Dates::addDays(Dates::plain((string) $next->starts_on), -1),
            ];
        }

        return $rows;
    }
}
