<?php

namespace App\Ledger;

/**
 * The names of the ledger's refusals, each with a plain sentence. The first
 * thirteen are the fixture's (tests/Support/LarkspurYear/year.json,
 * conventions.refusal_reasons): the plan's section E and F refusals and the
 * contact rule adopted on December 18, 2026. The rest were added where the
 * plan and the fixture are silent (see docs/databases.md, "What posts").
 * A check may give a more specific sentence than the one here.
 */
final class Reasons
{
    // The fixture's names.

    public const FEWER_THAN_TWO_LINES = 'fewer_than_two_lines';

    public const ZERO_AMOUNT = 'zero_amount';

    public const UNBALANCED = 'unbalanced';

    public const UNKNOWN_ACCOUNT = 'unknown_account';

    public const RETIRED_ACCOUNT = 'retired_account';

    public const BEFORE_BOOKS_START = 'before_books_start';

    public const DATE_IN_CLOSED_BOOKS = 'date_in_closed_books';

    public const REVERSAL_BEFORE_ORIGINAL = 'reversal_before_original';

    public const ALREADY_REVERSED = 'already_reversed';

    public const OPENING_ENTRY_LOCKED = 'opening_entry_locked';

    public const NOT_A_MONTH_END = 'not_a_month_end';

    public const REASON_REQUIRED = 'reason_required';

    public const CONTACT_REQUIRED = 'contact_required';

    // Added here, where the plan and the fixture say nothing.

    /** A line names a contact that does not exist. */
    public const UNKNOWN_CONTACT = 'unknown_contact';

    /** A close or a year close would not move the lock date later. */
    public const NOT_LATER_THAN_LOCK = 'not_later_than_lock';

    /** A reopen would not move the lock date earlier. */
    public const NOT_EARLIER_THAN_LOCK = 'not_earlier_than_lock';

    /** A close or a year close through a date after today. */
    public const PERIOD_NOT_ENDED = 'period_not_ended';

    /** A plain close through a fiscal year's last day: the year close, with its checklist, does that. */
    public const YEAR_END_NEEDS_YEAR_CLOSE = 'year_end_needs_year_close';

    /** A year close whose checklist does not pass. */
    public const CHECKLIST_FAILED = 'checklist_failed';

    /** A posted draft cannot be changed or discarded. */
    public const DRAFT_POSTED = 'draft_posted';

    /** A draft was changed elsewhere (another tab) since it was read. */
    public const DRAFT_CHANGED_ELSEWHERE = 'draft_changed_elsewhere';

    /** A draft has no date, so it cannot post. */
    public const DATE_REQUIRED = 'date_required';

    private const SENTENCES = [
        self::FEWER_THAN_TWO_LINES => 'The entry has fewer than two lines.',
        self::ZERO_AMOUNT => 'A line is $0.00.',
        self::UNBALANCED => 'The lines do not add up to zero: debits and credits differ.',
        self::UNKNOWN_ACCOUNT => 'A line names an account that is not in the chart.',
        self::RETIRED_ACCOUNT => 'A line names an account retired on or before today.',
        self::BEFORE_BOOKS_START => 'The entry is dated before the books\' start date, the date of the opening entry.',
        self::DATE_IN_CLOSED_BOOKS => 'The entry is dated on or before the date the books are closed through.',
        self::REVERSAL_BEFORE_ORIGINAL => 'A reversal is dated before the entry it reverses.',
        self::ALREADY_REVERSED => 'The entry has been reversed already; an entry is reversed once.',
        self::OPENING_ENTRY_LOCKED => 'The opening entry cannot be reversed once its date is in closed books; correct it with ordinary entries.',
        self::NOT_A_MONTH_END => 'The books close through the last day of a month only.',
        self::REASON_REQUIRED => 'Reopening the books needs a reason.',
        self::CONTACT_REQUIRED => 'A line on receivables or payables must name a customer or vendor.',
        self::UNKNOWN_CONTACT => 'A line names a contact that does not exist.',
        self::NOT_LATER_THAN_LOCK => 'The books are already closed through that date or later.',
        self::NOT_EARLIER_THAN_LOCK => 'Reopening moves the closed-through date earlier; the books are not closed through a later date.',
        self::PERIOD_NOT_ENDED => 'The books can be closed only through a date that has passed.',
        self::YEAR_END_NEEDS_YEAR_CLOSE => 'That is the last day of a fiscal year: close the year, which runs its checklist first.',
        self::CHECKLIST_FAILED => 'The year close checklist does not pass.',
        self::DRAFT_POSTED => 'The draft is posted: it is the source of its entry and does not change.',
        self::DRAFT_CHANGED_ELSEWHERE => 'The draft was changed somewhere else since it was opened.',
        self::DATE_REQUIRED => 'The entry needs a date.',
    ];

    /** The fixture's thirteen names. @var list<string> */
    public const FIXTURE = [
        self::FEWER_THAN_TWO_LINES, self::ZERO_AMOUNT, self::UNBALANCED, self::UNKNOWN_ACCOUNT, self::RETIRED_ACCOUNT,
        self::BEFORE_BOOKS_START, self::DATE_IN_CLOSED_BOOKS, self::REVERSAL_BEFORE_ORIGINAL, self::ALREADY_REVERSED,
        self::OPENING_ENTRY_LOCKED, self::NOT_A_MONTH_END, self::REASON_REQUIRED, self::CONTACT_REQUIRED,
    ];

    public static function sentence(string $reason): string
    {
        return self::SENTENCES[$reason] ?? throw new \InvalidArgumentException("\"{$reason}\" is not a refusal reason.");
    }

    /** @return list<string> every name */
    public static function all(): array
    {
        return array_keys(self::SENTENCES);
    }
}
