<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Models\HistoryEntry;
use Illuminate\Support\Facades\DB;

/**
 * The ledger check as the screens use it: "Check the ledger now" in
 * Settings › About runs LedgerCheck and keeps the result as one line of the
 * activity history (ledger.checked), so About, Home and the reports can show
 * the last result without running the whole check on every page. The server
 * command (php artisan anvil:ledger:check) only reads and keeps nothing.
 *
 * A result: when it ran, whether it passed, how many entries and lines it
 * read, the whole ledger's debits and credits, and the faults' sentences.
 */
final class LedgerCheckRecord
{
    public function __construct(private readonly LedgerCheck $check) {}

    /**
     * Run the check and keep its result.
     *
     * @return array{at: string, passed: bool, entries: int, lines: int, debits: Money, credits: Money, faults: list<array{code: string, sentence: string}>}
     */
    public function run(): array
    {
        $faults = array_map(static fn (LedgerFault $fault): array => ['code' => $fault->code, 'sentence' => $fault->sentence], $this->check->run());
        $counts = $this->check->counts();
        $sides = $this->sides();

        History::record(Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, [
            'passed' => $faults === [],
            'entries' => $counts['entries'],
            'lines' => $counts['lines'],
            'debits' => $sides['debits']->minor(),
            'credits' => $sides['credits']->minor(),
            'faults' => $faults,
        ]);

        return ['at' => Clock::utc()->format('Y-m-d H:i:s'), 'passed' => $faults === [], 'entries' => $counts['entries'], 'lines' => $counts['lines']] + $sides + ['faults' => $faults];
    }

    /**
     * The last result kept, or null when the check has not been run here.
     *
     * @return array{at: string, passed: bool, entries: int, lines: int, debits: Money, credits: Money, faults: list<array{code: string, sentence: string}>}|null
     */
    public function last(): ?array
    {
        $row = HistoryEntry::query()->where('action', Action::LEDGER_CHECKED)->orderByDesc('id')->first();

        if ($row === null) {
            return null;
        }

        $values = (array) $row->new_values;

        return [
            'at' => $row->happened_at->format('Y-m-d H:i:s'),
            'passed' => (bool) ($values['passed'] ?? false),
            'entries' => (int) ($values['entries'] ?? 0),
            'lines' => (int) ($values['lines'] ?? 0),
            'debits' => Money::ofMinor((int) ($values['debits'] ?? 0)),
            'credits' => Money::ofMinor((int) ($values['credits'] ?? 0)),
            'faults' => array_values(array_map(static fn (array $fault): array => ['code' => (string) ($fault['code'] ?? ''), 'sentence' => (string) ($fault['sentence'] ?? '')], (array) ($values['faults'] ?? []))),
        ];
    }

    /** The last result, when it found a fault; null when it passed or was never run. @return array{at: string, passed: bool, entries: int, lines: int, debits: Money, credits: Money, faults: list<array{code: string, sentence: string}>}|null */
    public function lastFailed(): ?array
    {
        $last = $this->last();

        return $last !== null && ! $last['passed'] ? $last : null;
    }

    /** The whole ledger's debits and credits, as stored. @return array{debits: Money, credits: Money} */
    private function sides(): array
    {
        $debits = (int) DB::table('ledger_lines')->where('amount_minor', '>', 0)->sum('amount_minor');
        $credits = (int) DB::table('ledger_lines')->where('amount_minor', '<', 0)->sum('amount_minor');

        return ['debits' => Money::ofMinor($debits), 'credits' => Money::ofMinor(-$credits)];
    }
}
