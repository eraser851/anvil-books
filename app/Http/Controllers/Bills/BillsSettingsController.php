<?php

namespace App\Http\Controllers\Bills;

use App\Bills\PayablesSettings;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings › Bills (mockups/books-0.11, BM306): the start date for bills,
 * fixed, said plainly, once any bill, credit or payment exists, and the way to
 * the carried-in bills. Every rule is App\Bills\PayablesSettings'.
 */
class BillsSettingsController extends Controller
{
    public function __construct(private readonly PayablesSettings $settings) {}

    public function edit(): Response
    {
        return $this->page((string) $this->settings->suggestedStartDate(), new Problems);
    }

    public function update(Request $request): Response|RedirectResponse
    {
        $typed = is_string($request->input('start_date')) ? trim((string) $request->input('start_date')) : '';

        try {
            $this->settings->setStartDate($typed);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                // Once it is fixed the page has no field for it.
                $problems->add(
                    $refusal->reason === Reasons::DATE_INVALID ? 'Enter the start date as a whole date, such as 2027-10-02.' : $refusal->sentence,
                    $refusal->reason === Reasons::START_DATE_FIXED ? null : 's-start',
                );
            }

            return $this->page($typed, $problems, 422);
        }

        return redirect()->route('bills-settings.edit')->with('status', 'Saved.');
    }

    private function page(string $typed, Problems $problems, int $code = 200): Response
    {
        return response()->view('expenses.bills.settings', [
            'typed' => $typed,
            'problems' => $problems,
            'startDate' => $this->settings->startDate(),
            'fixed' => $this->settings->isFixed(),
            'suggested' => $this->settings->suggestedStartDate(),
            'payables' => LedgerAccount::query()->where('role', 'payables')->first(),
        ], $code);
    }
}
