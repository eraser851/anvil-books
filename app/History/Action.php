<?php

namespace App\History;

/**
 * The kinds of line in the activity history, and the subject types they name.
 * The framework plan's section I lists what is recorded; the chart, contacts
 * and the chart import arrive with their services (order step 8).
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
}
