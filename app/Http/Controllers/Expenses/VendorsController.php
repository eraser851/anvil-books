<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Bills\PayablesSettings;
use App\Bills\VendorPage;
use App\Expenses\VendorReading;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Expenses\VendorsCsv;
use App\Http\Sales\ReadingDates;
use App\Models\Contact;
use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Vendors (the expenses plan's section J; mockups/books-0.8, BM178 and BM179):
 * the list, with what each was paid this year and last and is owed on
 * payables, and one vendor's page: the same figures, its totals by account and
 * its documents for the dates chosen. The figures are
 * App\Expenses\VendorReading's, and, once bills have a start date, the page's
 * are App\Bills\VendorPage's: what is owed comes first, then the bills, then
 * the payments and credits (mockups/books-0.11, BM305). A vendor is a contact: its name, address and
 * default account are changed on its contact page.
 */
class VendorsController extends Controller
{
    public function __construct(private readonly PayablesSettings $settings) {}

    /** ?format=csv is the list as a CSV. */
    public function index(Request $request, VendorReading $reading): Response
    {
        $today = Clock::date();
        $vendors = $reading->all($today);
        $year = (int) substr($today, 0, 4);

        if ($request->query('format') === 'csv') {
            return JournalController::csv(VendorsCsv::contents($vendors, $year), "vendors-{$today}.csv");
        }

        return response()->view('expenses.vendors.index', ['vendors' => $vendors, 'today' => $today, 'year' => $year, 'withBills' => $this->settings->startDate() !== null]);
    }

    /** One vendor, for this calendar year unless other dates are asked for. A contact that is no vendor and that no document names has no such page. */
    public function show(Request $request, Contact $contact, VendorReading $reading, VendorPage $withBills): Response
    {
        abort_unless($contact->is_vendor || Expense::query()->where('contact_id', $contact->id)->exists() || VendorPage::names($contact->id), 404);

        $today = Clock::date();
        $year = substr($today, 0, 4);
        $problems = new Problems;
        [$from, $to] = ReadingDates::between($request, "{$year}-01-01", "{$year}-12-31", 'vd-from', 'vd-to', $problems);
        $read = $from !== null && $to !== null;
        // The day's figures stand whatever the dates; the totals and documents are drawn only for dates that can be read.
        $dates = [$contact, $read ? $from : $today, $read ? $to : $today, $today];
        $bills = $this->settings->startDate() !== null;

        return response()->view('expenses.vendors.show', [
            'vendor' => $contact,
            'today' => $today,
            'year' => (int) $year,
            'page' => $bills ? $withBills->on(...$dates) : $reading->page(...$dates),
            'withBills' => $bills,
            'read' => $read,
            'from' => ReadingDates::shown($request, 'from', $from ?? "{$year}-01-01"),
            'to' => ReadingDates::shown($request, 'to', $to ?? "{$year}-12-31"),
            'problems' => $problems,
        ], $problems->any() ? 422 : 200);
    }
}
