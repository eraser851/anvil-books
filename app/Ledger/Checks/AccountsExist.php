<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** Every line names an account of the chart (section E). */
final class AccountsExist implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $refusals = [];

        foreach ($context->entry->lines as $index => $line) {
            if (($context->accounts[$index] ?? null) === null) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, sprintf(
                    'Line %d names %s, which is not in the chart.',
                    PostingContext::lineNo($index),
                    is_string($line->account) ? "account {$line->account}" : 'an account',
                ), PostingContext::lineNo($index));
            }
        }

        return $refusals;
    }
}
