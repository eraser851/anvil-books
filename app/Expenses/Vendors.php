<?php

namespace App\Expenses;

use App\History\Action;
use App\History\History;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * A vendor's own field for expenses (the expenses plan's section B): its
 * default account, the one the first line of a new expense to it starts with.
 * It only fills a form: changing it changes nothing recorded. Vendors are
 * contacts marked vendors; their names and addresses stay
 * App\Contacts\Contacts'.
 *
 * Refused, with nothing written: a contact that is not a vendor
 * (not_a_vendor), and an account an expense's line may not name
 * (ExpenseAccounts). A retired vendor's can still change, as a retired
 * customer's fields can.
 *
 * A change is one transaction and one history line; nothing changed, nothing
 * written.
 */
final class Vendors
{
    /**
     * Set the default account, or take it away (null).
     *
     * @throws Refused nothing was written
     */
    public function setDefaultAccount(Contact|int $contact, ?int $accountId): Contact
    {
        return DB::transaction(static function () use ($contact, $accountId): Contact {
            $contact = Contact::query()->whereKey($contact instanceof Contact ? $contact->id : $contact)->lockForUpdate()->firstOrFail();
            $before = $contact->default_account_id;

            if ($before === $accountId) {
                return $contact;
            }

            $refusals = $contact->is_vendor ? [] : [Refusal::of(Reasons::NOT_A_VENDOR, "{$contact->name} is not marked a vendor. Mark it a vendor first.")];

            if ($accountId !== null) {
                array_push($refusals, ...ExpenseAccounts::refusals(LedgerAccount::query()->find($accountId)));
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $contact->forceFill(['default_account_id' => $accountId])->save();
            History::record(Action::VENDOR_CHANGED, Action::SUBJECT_CONTACT, $contact->id, ['default_account_id' => $before], ['default_account_id' => $accountId]);

            return $contact;
        });
    }

    /**
     * The account the first line of a new expense to the vendor starts with:
     * its default account, or none when it has none or a line may no longer
     * name it (it was retired since, or given another role).
     */
    public function startingAccount(Contact $contact): ?LedgerAccount
    {
        $account = $contact->default_account_id === null ? null : LedgerAccount::query()->find($contact->default_account_id);

        return $account !== null && ExpenseAccounts::refusals($account) === [] ? $account : null;
    }
}
