<?php

namespace App\Ledger\Checks;

use Anvil\Core\Clock;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/**
 * No line names a retired account (section E). The test is the day of
 * posting, not the entry's date (the fixture's conventions.retired_accounts):
 * an account retired on or before today takes no new line, whatever date the
 * entry carries.
 */
final class AccountsNotRetired implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $refusals = [];

        foreach ($context->entry->lines as $index => $line) {
            $account = $context->accounts[$index] ?? null;

            if ($account?->retired_at === null) {
                continue;
            }

            $retiredOn = Clock::local($account->retired_at)->format('Y-m-d');

            if ($retiredOn <= $context->today) {
                $refusals[] = Refusal::of(Reasons::RETIRED_ACCOUNT, sprintf(
                    'Line %d names %s %s, retired on %s.',
                    PostingContext::lineNo($index),
                    $account->code,
                    $account->name,
                    $retiredOn,
                ), PostingContext::lineNo($index));
            }
        }

        return $refusals;
    }
}
