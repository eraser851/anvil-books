<?php

namespace App\Expenses;

use App\Bills\BillAccounts;
use App\Bills\PayablesSettings;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * A vendor's own fields: its default account (the expenses plan's section
 * B), the one the first line of a new expense to it starts with, and its
 * payment terms (the bills plan's section A), which give a new bill its due
 * date. They only fill a form: changing one changes nothing recorded. Vendors
 * are contacts marked vendors; their names and addresses stay
 * App\Contacts\Contacts', and the terms of a contact that is a customer too
 * stay App\Invoicing\Customers'.
 *
 * Refused, with nothing written: a contact that is not a vendor
 * (not_a_vendor), an account an expense's line may not name
 * (ExpenseAccounts), and terms that are not 0 to 365 days (terms_invalid). A
 * retired vendor's can still change, as a retired customer's fields can.
 *
 * A change is one transaction and one history line; nothing changed, nothing
 * written.
 */
final class Vendors
{
    public const MAX_TERMS_DAYS = 365;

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
     * Set the payment terms in whole days (0: due on the bill's date), or take
     * them away (null). Bills recorded before keep their due dates.
     *
     * @throws Refused nothing was written
     */
    public function setTerms(Contact|int $contact, ?int $days): Contact
    {
        return DB::transaction(static function () use ($contact, $days): Contact {
            $contact = Contact::query()->whereKey($contact instanceof Contact ? $contact->id : $contact)->lockForUpdate()->firstOrFail();
            $before = $contact->vendor_terms_days;

            if ($before === $days) {
                return $contact;
            }

            $refusals = [
                ...($contact->is_vendor ? [] : [Refusal::of(Reasons::NOT_A_VENDOR, "{$contact->name} is not marked a vendor. Mark it a vendor first.")]),
                ...self::termsRefusals($days),
            ];

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $contact->forceFill(['vendor_terms_days' => $days])->save();
            History::record(Action::VENDOR_CHANGED, Action::SUBJECT_CONTACT, $contact->id, ['vendor_terms_days' => $before], ['vendor_terms_days' => $days]);

            return $contact;
        });
    }

    /** @return list<Refusal> why a vendor's terms can't be this many days, whoever the vendor is */
    public static function termsRefusals(?int $days): array
    {
        return $days !== null && ($days < 0 || $days > self::MAX_TERMS_DAYS) ? [Refusal::of(Reasons::TERMS_INVALID)] : [];
    }

    /** The due date a new bill of this vendor starts with: its date plus the vendor's terms, in calendar days; its own date with no terms. */
    public function dueDate(Contact $contact, string $billDate): string
    {
        return Dates::addDays($billDate, $contact->vendor_terms_days ?? 0);
    }

    /**
     * The account the first line of a new expense to the vendor starts with:
     * its default account, or none when it has none or a line may no longer
     * name it (it was retired since, given another role, or is payables, which
     * bills keep once they have a start date).
     */
    public function startingAccount(Contact $contact): ?LedgerAccount
    {
        $account = $contact->default_account_id === null ? null : LedgerAccount::query()->find($contact->default_account_id);

        return $account !== null && ExpenseAccounts::refusals($account) === [] && ! app(PayablesSettings::class)->keeps($account) ? $account : null;
    }

    /** The same for a new bill's first line: none when a bill's line may not name it. */
    public function startingBillAccount(Contact $contact): ?LedgerAccount
    {
        $account = $this->startingAccount($contact);

        return $account !== null && BillAccounts::refusals($account) === [] ? $account : null;
    }
}
