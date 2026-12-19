<?php

namespace App\History;

/**
 * The kinds of line in the activity history, and the subject types they name.
 * The framework plan's section I lists what is recorded. The opening entry
 * is recorded as an entry posted (or reversed) of the kind "opening".
 */
final class Action
{
    // Subjects (activity_history.subject_type, at most 20 characters).

    public const SUBJECT_ENTRY = 'ledger_entry';

    public const SUBJECT_DRAFT = 'journal_draft';

    public const SUBJECT_LOCK = 'lock_change';

    // Actions (activity_history.action, at most 40 characters).

    /** An entry was posted (a journal entry, the opening entry, or a document's entry later). */
    public const ENTRY_POSTED = 'ledger_entry.posted';

    /** A reversal was posted. The subject is the new entry; the values name the one it reverses. */
    public const ENTRY_REVERSED = 'ledger_entry.reversed';

    public const DRAFT_CREATED = 'journal_draft.created';

    public const DRAFT_CHANGED = 'journal_draft.changed';

    public const DRAFT_DISCARDED = 'journal_draft.discarded';

    /** A draft was posted: it names its entry, and stays as the entry's source. */
    public const DRAFT_POSTED = 'journal_draft.posted';

    /** The books were closed through a month end. */
    public const BOOKS_CLOSED = 'lock.closed';

    /** A fiscal year was closed, after its checklist. */
    public const YEAR_CLOSED = 'lock.year_closed';

    /** The lock date was lowered, with a reason. */
    public const BOOKS_REOPENED = 'lock.reopened';

    public const SUBJECT_ACCOUNT = 'ledger_account';

    public const SUBJECT_CONTACT = 'contact';

    public const ACCOUNT_CREATED = 'ledger_account.created';

    /** An account's name, code, subtype, description, role or type changed; the values hold only what changed. */
    public const ACCOUNT_CHANGED = 'ledger_account.changed';

    public const ACCOUNT_RETIRED = 'ledger_account.retired';

    public const ACCOUNT_RESTORED = 'ledger_account.restored';

    /**
     * A chart was added in one go: the standard chart, the two role accounts
     * of an empty chart, or a CSV file. No subject; the accounts' own
     * "created" lines share its batch.
     */
    public const CHART_ADDED = 'chart.added';

    public const CONTACT_CREATED = 'contact.created';

    public const CONTACT_CHANGED = 'contact.changed';

    public const CONTACT_RETIRED = 'contact.retired';

    public const CONTACT_RESTORED = 'contact.restored';

    /** The whole ledger was checked from Settings › About. No subject; the values hold the result. */
    public const SUBJECT_LEDGER = 'ledger';

    public const LEDGER_CHECKED = 'ledger.checked';
}
