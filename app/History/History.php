<?php

namespace App\History;

use Anvil\Core\Clock;
use App\Models\HistoryEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Writes and reads the activity history, in the same shape as Anvil Keep's
 * (the framework plan's F16): who did it (whoever is signed in; nobody for the
 * command line), what (an action from Action), the subject by type and id,
 * and what it was before and became after. Lines are only ever added.
 *
 * Every material write of the ledger's services adds exactly one line, in the
 * same database transaction as the write, so a write that is rolled back
 * leaves no line behind.
 */
final class History
{
    /**
     * Add one line.
     *
     * @param  array<string, mixed>|null  $before  what the subject was (only what changed, for a change)
     * @param  array<string, mixed>|null  $after  what it became
     * @param  bool  $byNobody  nobody who was signed in did it, whoever this browser belongs to
     */
    public static function record(string $action, string $subjectType, ?int $subjectId, ?array $before, ?array $after, ?string $batch = null, bool $byNobody = false): HistoryEntry
    {
        return HistoryEntry::query()->create([
            'happened_at' => Clock::utc(),
            'user_id' => $byNobody ? null : auth()->id(),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'batch' => $batch,
            'old_values' => $before,
            'new_values' => $after,
        ]);
    }

    /** A new batch id, for changes made together. */
    public static function batch(): string
    {
        return (string) Str::uuid();
    }

    /**
     * One subject's lines, newest first.
     *
     * @return Collection<int, HistoryEntry>
     */
    public static function of(string $subjectType, int $subjectId): Collection
    {
        return HistoryEntry::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->orderByDesc('happened_at')
            ->orderByDesc('id')
            ->get();
    }
}
