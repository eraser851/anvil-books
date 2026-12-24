<?php

namespace App\Http\Controllers\Banking;

use App\Banking\BankImports;
use App\Http\Banking\BankPages;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * Taking back a "Yes, this is the account" that was wrong (the bank import
 * plan's R28): the one question before what recognizes an account's OFX and
 * QFX files is forgotten. No sheet draws it. It can be answered twice: what is
 * forgotten stays forgotten, so its form needs no request key.
 */
class FileNumberController extends Controller
{
    public function form(LedgerAccount $account): Response|RedirectResponse
    {
        $known = BankAccount::query()->where('account_id', $account->id)->whereNotNull('file_key')->first();

        if ($known === null) {
            return self::back($account);
        }

        $ending = $known->last_four === null ? 'the number it named' : "the account ending {$known->last_four}";
        $name = BankPages::account($account);

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Forget the file\'s account number?',
            'eyebrow' => $name,
            'facts' => [['Account', $name, null], ['Its files name', $known->last_four === null ? 'An account' : "An account ending {$known->last_four}", null]],
            'points' => [
                "You said yes to a file for {$ending}, and since then such files are taken for {$name} without asking.",
                'After this the next OFX or QFX file is asked about again, and that number can be another account\'s.',
                'Lines already brought in stay. If they came in on the wrong account, take their import off as well.',
                'It changes nothing in the books.',
            ],
            'posts' => null,
            'postsTitle' => '',
            'postsNote' => null,
            'action' => route('bank.file-number.forget', $account),
            'hidden' => [],
            'button' => 'Forget the number',
            'back' => 'Keep it',
        ]);
    }

    public function forget(LedgerAccount $account, BankImports $imports): RedirectResponse
    {
        abort_unless(BankAccount::query()->where('account_id', $account->id)->exists(), 404);

        if (request()->input('step') !== 'confirm') {
            return self::back($account);
        }

        $imports->forgetFileAccount($account->id);

        return self::back($account)->with('bank_news', 'The file\'s account number is forgotten. The next OFX or QFX file for '.BankPages::account($account).' is asked about again.');
    }

    private static function back(LedgerAccount $account): RedirectResponse
    {
        return redirect()->route('bank.account', $account);
    }
}
