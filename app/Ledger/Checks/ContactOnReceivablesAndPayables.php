<?php

namespace App\Ledger\Checks;

use App\Ledger\Chart;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/**
 * A line on the receivables or the payables account names a contact (section
 * E, adopted December 18, 2026), so receivables and payables by contact always
 * add up to their account.
 */
final class ContactOnReceivablesAndPayables implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $refusals = [];

        foreach ($context->entry->lines as $index => $line) {
            $account = $context->accounts[$index] ?? null;

            if ($account !== null && in_array($account->role, Chart::ROLES_THAT_NEED_A_CONTACT, true) && $line->contactId === null) {
                $refusals[] = Refusal::of(Reasons::CONTACT_REQUIRED, sprintf(
                    'Line %d is on %s %s and names no %s.',
                    PostingContext::lineNo($index),
                    $account->code,
                    $account->name,
                    $account->role === 'receivables' ? 'customer' : 'vendor',
                ), PostingContext::lineNo($index));
            }
        }

        return $refusals;
    }
}
