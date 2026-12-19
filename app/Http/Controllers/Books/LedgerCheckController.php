<?php

namespace App\Http\Controllers\Books;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerCheckRecord;
use Illuminate\Http\RedirectResponse;

/**
 * "Check the ledger now" in Settings › About (mockups/books-0.6,
 * settings-about): runs the ledger check, keeps its result, and goes back to
 * the panel, which shows it.
 */
class LedgerCheckController extends Controller
{
    public function __invoke(LedgerCheckRecord $check): RedirectResponse
    {
        $result = $check->run();

        return redirect()->to(route('about.show').'#ledger-check')
            ->with('ledger-check-status', $result['passed'] ? 'The ledger check passed.' : 'The ledger check found a problem.');
    }
}
