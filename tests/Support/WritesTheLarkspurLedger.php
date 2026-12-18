<?php

namespace Tests\Support;

use App\Ledger\Fingerprint;
use Illuminate\Support\Facades\DB;

/**
 * Writes the ledger fixture (tests/Support/LarkspurYear) straight into the
 * ledger's tables, row by row, with DB::table(): the chart, the contacts, the
 * 112 posted entries and their lines (as expected.json numbers them, reversals
 * included), a posted draft for every journal entry, the two sequences, the
 * lock changes and a history line for every entry.
 *
 * This is not the posting engine (tests/Feature/Ledger/LarkspurReplayTest posts
 * the same year through the services): it writes the rows as the engine would,
 * quickly, so the table, guard pack, export, import and backup tests have a
 * real ledger to carry. The fingerprints are the engine's own chain
 * (App\Ledger\Fingerprint), and each posting and lock change has its own
 * second on its day, in the fixture's order, so `anvil:ledger:check` passes
 * on what is written here.
 */
trait WritesTheLarkspurLedger
{
    /** @return array<string, mixed> */
    protected static function larkspurYear(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/year.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected static function larkspurExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurYear/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * When each posting and each lock change happened, in the fixture's order:
     * noon on its day, plus a second for each one earlier that day, so no two
     * share a moment and the ledger check can order them.
     *
     * @return array<string, string> the entry's or lock change's key => "2026-01-01 12:00:00"
     */
    protected static function larkspurTimes(): array
    {
        $year = self::larkspurYear();
        $times = [];
        $perDay = [];
        $stamp = static function (string $day) use (&$perDay): string {
            $second = $perDay[$day] = ($perDay[$day] ?? -1) + 1;

            return sprintf('%s 12:%02d:%02d', $day, intdiv($second, 60), $second % 60);
        };

        foreach ($year['entries'] as $entry) {
            $times[$entry['key']] = $stamp($entry['posted_on']);

            foreach ($year['lock_changes'] as $change) {
                if ($change['after_entry'] === $entry['key']) {
                    $times[$change['key']] = $stamp($change['changed_on']);
                }
            }
        }

        return $times;
    }

    /**
     * Write the whole fixture. Returns how many rows went into each table.
     *
     * @return array<string, int>
     */
    protected function writeTheLarkspurLedger(bool $withLockChanges = true): array
    {
        $year = self::larkspurYear();
        $expected = self::larkspurExpected();
        $stamp = '2026-01-01 12:00:00';

        $accounts = [];
        $accountIds = [];

        foreach ($year['accounts'] as $index => $account) {
            $id = $index + 1;
            $accountIds[$account['code']] = $id;
            $accounts[] = [
                'id' => $id,
                'code' => $account['code'],
                'name' => $account['name'],
                'type' => $account['type'],
                'subtype' => $account['subtype'],
                'contra' => $account['contra'],
                'role' => $account['role'],
                'description' => null,
                'retired_at' => isset($account['retired_on']) ? $account['retired_on'].' 00:00:00' : null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        $contacts = [];
        $contactIds = [];

        foreach ($year['contacts'] as $index => $contact) {
            $id = $index + 1;
            $contactIds[$contact['name']] = $id;
            $contacts[] = [
                'id' => $id,
                'name' => $contact['name'],
                'is_customer' => $contact['is_customer'],
                'is_vendor' => $contact['is_vendor'],
                'email' => null,
                'phone' => null,
                'address' => null,
                'note' => null,
                'retired_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        $entries = [];
        $lines = [];
        $drafts = [];
        $draftLines = [];
        $history = [];
        $entryIds = [];
        $previous = Fingerprint::GENESIS;
        $counts = ['J-' => 0, 'OB-' => 0];
        $times = self::larkspurTimes();

        foreach ($expected['entries'] as $entry) {
            // expected.json names the entry a reversal reverses by its number.
            $entryIds[$entry['number']] = $entry['id'];
            $counts[str_starts_with($entry['number'], 'OB-') ? 'OB-' : 'J-']++;

            $entries[] = [
                'id' => $entry['id'],
                'number' => $entry['number'],
                'entry_date' => $entry['date'],
                'kind' => $entry['kind'],
                'source_type' => $entry['source']['type'],
                'source_id' => $entry['source']['id'],
                'source_event' => $entry['source']['event'],
                'memo' => $entry['memo'],
                'reverses_entry_id' => $entry['reverses'] === null ? null : $entryIds[$entry['reverses']],
                'posted_at' => $times[$entry['key']],
                'posted_by' => 1,
            ];

            $ownLines = [];

            foreach ($entry['lines'] as $line) {
                $ownLines[] = [
                    'entry_id' => $entry['id'],
                    'line_no' => $line['line_no'],
                    'account_id' => $accountIds[$line['account']],
                    'amount_minor' => $line['debit'] - $line['credit'],
                    'contact_id' => $line['contact'] === null ? null : $contactIds[$line['contact']],
                    'memo' => null,
                    'entry_date' => $entry['date'],
                ];
            }

            // The engine's own fingerprint, chained to the entry before.
            $last = array_key_last($entries);
            $entries[$last]['fingerprint'] = $previous = Fingerprint::of($entries[$last], $ownLines, $previous);
            array_push($lines, ...$ownLines);

            if ($entry['source']['type'] === 'journal_draft') {
                $draftId = $entry['source']['id'];
                $drafts[] = [
                    'id' => $draftId,
                    'entry_date' => $entry['date'],
                    'memo' => $entry['memo'],
                    'version' => 1,
                    'posted_entry_id' => $entry['id'],
                    'created_by' => 1,
                    'created_at' => $entry['posted_on'].' 11:00:00',
                    'updated_at' => $entry['posted_on'].' 12:00:00',
                ];

                foreach ($entry['lines'] as $line) {
                    $draftLines[] = [
                        'draft_id' => $draftId,
                        'line_no' => $line['line_no'],
                        'account_id' => $accountIds[$line['account']],
                        'amount_minor' => $line['debit'] - $line['credit'],
                        'contact_id' => $line['contact'] === null ? null : $contactIds[$line['contact']],
                        'memo' => null,
                    ];
                }
            }

            $history[] = [
                'happened_at' => $times[$entry['key']],
                'user_id' => 1,
                'action' => 'ledger_entry.posted',
                'subject_type' => 'ledger_entry',
                'subject_id' => $entry['id'],
                'batch' => null,
                'old_values' => null,
                'new_values' => json_encode(['number' => $entry['number'], 'memo' => $entry['memo']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
        }

        $locks = [];

        foreach ($withLockChanges ? $year['lock_changes'] : [] as $change) {
            $locks[] = [
                'closed_through' => $change['closed_through'],
                'kind' => $change['kind'],
                'fiscal_year' => $change['fiscal_year'],
                'reason' => $change['reason'],
                'checklist' => $change['checklist'] === null ? null : json_encode($change['checklist'], JSON_THROW_ON_ERROR),
                'changed_by' => 1,
                'changed_at' => $times[$change['key']],
            ];
        }

        $sequences = [
            ['key' => 'journal', 'prefix' => 'J-', 'next_number' => $counts['J-'] + 1, 'padding' => 4, 'yearly' => false, 'year' => 0, 'created_at' => $stamp, 'updated_at' => $stamp],
            ['key' => 'opening', 'prefix' => 'OB-', 'next_number' => $counts['OB-'] + 1, 'padding' => 4, 'yearly' => false, 'year' => 0, 'created_at' => $stamp, 'updated_at' => $stamp],
        ];

        $tables = [
            'ledger_accounts' => $accounts,
            'contacts' => $contacts,
            'ledger_entries' => $entries,
            'ledger_lines' => $lines,
            'journal_drafts' => $drafts,
            'journal_draft_lines' => $draftLines,
            'lock_changes' => $locks,
            'sequences' => $sequences,
            'activity_history' => $history,
        ];

        foreach ($tables as $table => $rows) {
            // In posting order, a few rows at a time: SQLite takes at most 999 values in one statement.
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        return array_map('count', $tables);
    }
}
