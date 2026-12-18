<?php

namespace App\Ledger;

use App\Ledger\Checks\AccountsExist;
use App\Ledger\Checks\AccountsNotRetired;
use App\Ledger\Checks\AtLeastTwoLines;
use App\Ledger\Checks\ContactOnReceivablesAndPayables;
use App\Ledger\Checks\ContactsExist;
use App\Ledger\Checks\LinesBalance;
use App\Ledger\Checks\NotBeforeBooksStart;
use App\Ledger\Checks\NotInClosedBooks;
use App\Ledger\Checks\NoZeroLine;

/**
 * The rules every entry keeps to before it posts. The built-in ones (section
 * E and the adopted contact rule) are registered here the same way a later
 * version registers its own (from its service provider: one instance lives in
 * the container), so Posting runs one list and knows no rule by name.
 */
final class PostingChecks
{
    /** @var list<PostingCheck> */
    private array $checks = [];

    public function __construct()
    {
        foreach ([
            new AtLeastTwoLines,
            new NoZeroLine,
            new LinesBalance,
            new AccountsExist,
            new AccountsNotRetired,
            new ContactsExist,
            new ContactOnReceivablesAndPayables,
            new NotInClosedBooks,
            new NotBeforeBooksStart,
        ] as $check) {
            $this->register($check);
        }
    }

    public function register(PostingCheck $check): void
    {
        $this->checks[] = $check;
    }

    /** @return list<PostingCheck> */
    public function all(): array
    {
        return $this->checks;
    }

    /**
     * Every refusal any check gives.
     *
     * @param  list<PostingCheck>  $extra  checks for this one posting only (a reversal's own)
     * @return list<Refusal>
     */
    public function run(PostingContext $context, array $extra = []): array
    {
        $refusals = [];

        foreach ([...$this->checks, ...$extra] as $check) {
            array_push($refusals, ...$check->check($context));
        }

        return $refusals;
    }
}
