<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use App\Csv\CsvException;
use App\Csv\CsvTable;
use App\Csv\CsvWriter;
use App\Csv\ImportPreview;
use App\Csv\ImportRow;
use App\History\Action;
use App\History\History;
use App\Models\LedgerAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The chart of accounts as a CSV file (the framework plan's sections D and
 * I): exported, and imported with a preview first.
 *
 * The file: a first row naming the columns, then one account per row. Code,
 * name, type and subtype are needed; "counts down" (yes or no; left empty,
 * accumulated depreciation and owner's draws count down), role, description
 * and "retired on" (YYYY-MM-DD) may be given. A type, subtype or role may be
 * written as the app shows it ("Other current asset", "Owner's equity") or as
 * its key ("other_current_asset"). The export writes every column, so
 * exporting a chart and importing it into an empty install gives the same chart.
 *
 * The preview reads every row against the chart's rules (ChartOfAccounts) and
 * against the file's other rows, writing nothing: a row is ready, already
 * there (the same code with the same name, type, subtype and contra, and the
 * same role and description when the file has those columns: the import adds
 * nothing for it), or refused with every reason. An import
 * never changes an account that exists: the same code with anything
 * different is code_used. A role another account holds is role_taken.
 *
 * Importing is all or nothing (the approved mockup: "Nothing is added until
 * every row is ready"): with any row refused, nothing is written and the
 * refusal names every row. Otherwise the ready rows are added in one
 * transaction, one history line each and one for the import, in one batch.
 * Importing the same file again adds nothing (every row is already there).
 */
final class ChartCsv
{
    /** The columns a file may have, each by the names it may go by. */
    public const COLUMNS = [
        'code' => ['code', 'account code', 'number', 'account number'],
        'name' => ['name', 'account name', 'account'],
        'type' => ['type', 'account type'],
        'subtype' => ['subtype', 'sub type', 'detail type'],
        'counts down' => ['counts down', 'contra'],
        'role' => ['role'],
        'description' => ['description'],
        'retired on' => ['retired on', 'retired'],
    ];

    public const REQUIRED = ['code', 'name', 'type', 'subtype'];

    public function __construct(private readonly ChartOfAccounts $chart) {}

    /** The whole chart, by code, retired accounts included. */
    public function export(): string
    {
        $csv = new CsvWriter(array_keys(self::COLUMNS));

        foreach (LedgerAccount::query()->orderBy('code')->get() as $account) {
            $csv->row([
                $account->code,
                $account->name,
                mb_strtolower(Chart::TYPE_LABELS[$account->type]),
                mb_strtolower(Chart::SUBTYPE_LABELS[$account->subtype]),
                $account->contra ? 'yes' : 'no',
                $account->role === null ? null : mb_strtolower(Chart::ROLE_LABELS[$account->role]),
                $account->description,
                $account->retired_at === null ? null : Clock::local($account->retired_at)->format('Y-m-d'),
            ]);
        }

        return $csv->contents();
    }

    /**
     * What importing the file would do, writing nothing.
     *
     * @throws Refused file_unreadable: not a CSV file, or a needed column missing
     */
    public function preview(string $bytes): ImportPreview
    {
        try {
            $table = CsvTable::read($bytes, self::COLUMNS, self::REQUIRED);
        } catch (CsvException $unreadable) {
            throw Refused::because(Reasons::FILE_UNREADABLE, $unreadable->getMessage());
        }

        $existing = LedgerAccount::query()->get();
        $byCode = $existing->keyBy('code');
        $roleHolders = $existing->whereNotNull('role')->keyBy('role');
        $codesSeen = [];
        $rolesSeen = [];
        $rows = [];

        foreach ($table->rows as $number => $cells) {
            $refusals = [];
            $values = [
                'code' => trim($cells['code']),
                'name' => trim($cells['name']),
                'type' => Chart::key($cells['type']),
                'subtype' => Chart::key($cells['subtype']),
                'role' => trim($cells['role'] ?? '') === '' ? null : Chart::key($cells['role']),
                'description' => trim($cells['description'] ?? '') === '' ? null : trim($cells['description']),
            ];

            $contra = self::yesOrNo($cells['counts down'] ?? '');

            if ($contra === false && ! in_array(mb_strtolower(trim($cells['counts down'] ?? '')), ['no', 'n', 'false', '0'], true)) {
                $refusals[] = Refusal::of(Reasons::NOT_YES_OR_NO, sprintf('"Counts down" is yes or no, not "%s".', $cells['counts down']));
            }

            $values['contra'] = $contra ?? in_array($values['subtype'], Chart::CONTRA_SUBTYPES, true);

            $retiredOn = trim($cells['retired on'] ?? '');

            if ($retiredOn !== '' && ! Dates::isDate($retiredOn)) {
                $refusals[] = Refusal::of(Reasons::DATE_INVALID, sprintf('"Retired on" is a date written as YYYY-MM-DD, not "%s".', $retiredOn));
            }

            $values['retired_on'] = $retiredOn === '' ? null : $retiredOn;

            if ($values['retired_on'] !== null && $values['role'] !== null) {
                $refusals[] = Refusal::of(Reasons::RETIRE_ROLE_HELD, 'A retired account can\'t hold a role. Give the role to another account in the file.');
            }

            $unchanged = false;
            $holder = $byCode[$values['code']] ?? null;

            if ($holder !== null && $this->same($holder, $values, $table->columns)) {
                $unchanged = true;
            } else {
                $refusals = [...$refusals, ...$this->chart->refusals(array_diff_key($values, ['retired_on' => true]), null)];

                if ($values['role'] !== null && isset(Chart::ROLES[$values['role']]) && isset($roleHolders[$values['role']])) {
                    $other = $roleHolders[$values['role']];
                    $refusals[] = Refusal::of(Reasons::ROLE_TAKEN, "{$other->code} {$other->name} holds the role ".Chart::ROLE_LABELS[$values['role']].' already. One account holds each role.');
                }
            }

            if (isset($codesSeen[$values['code']])) {
                $refusals[] = Refusal::of(Reasons::CODE_REPEATED, "Code {$values['code']} is on row {$codesSeen[$values['code']]} already. Each code is used once.");
            } else {
                $codesSeen[$values['code']] = $number;
            }

            $roleTakenAlready = in_array(Reasons::ROLE_TAKEN, array_map(static fn (Refusal $refusal): string => $refusal->reason, $refusals), true);

            if ($values['role'] !== null && isset($rolesSeen[$values['role']]) && ! $roleTakenAlready) {
                $refusals[] = Refusal::of(Reasons::ROLE_TAKEN, 'Row '.$rolesSeen[$values['role']].' gives the role '.(Chart::ROLE_LABELS[$values['role']] ?? $values['role']).' already. One account holds each role.');
            } elseif ($values['role'] !== null) {
                $rolesSeen[$values['role']] = $number;
            }

            $rows[] = new ImportRow($number, $cells, $values, self::unique($refusals), $unchanged);
        }

        return new ImportPreview($rows);
    }

    /**
     * Import the file: every ready row added, or nothing at all.
     *
     * @return list<LedgerAccount> the accounts added (none when the file adds nothing new)
     *
     * @throws Refused file_unreadable, or the refused rows' reasons, each sentence with its row
     */
    public function import(string $bytes): array
    {
        return DB::transaction(function () use ($bytes): array {
            $preview = $this->preview($bytes);
            $preview->requireReady();

            if ($preview->ready() === []) {
                return [];
            }

            $batch = History::batch();
            $added = [];

            foreach ($preview->ready() as $row) {
                $account = $this->chart->create(array_diff_key($row->values, ['retired_on' => true]), $batch);

                if ($row->values['retired_on'] !== null) {
                    // A new account has no lines and (the preview made sure) no role: it is retired as the file says, from that day.
                    $account->forceFill(['retired_at' => CarbonImmutable::parse($row->values['retired_on'].' 00:00:00', Clock::zone())->utc()])->save();
                    History::record(Action::ACCOUNT_RETIRED, Action::SUBJECT_ACCOUNT, $account->id, ['retired_at' => null], ['retired_at' => $account->retired_at?->format('Y-m-d H:i:s')], $batch);
                }

                $added[] = $account;
            }

            History::record(Action::CHART_ADDED, Action::SUBJECT_ACCOUNT, null, null, ['from' => 'CSV file', 'accounts' => count($added), 'already_there' => count($preview->unchanged())], $batch);

            return $added;
        });
    }

    /**
     * Whether a row says what the account already is. A column the file
     * does not have (role, description) is not compared.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $columns
     */
    private function same(LedgerAccount $account, array $values, array $columns): bool
    {
        return $account->name === $values['name']
            && $account->type === $values['type']
            && $account->subtype === $values['subtype']
            && $account->contra === $values['contra']
            && (! in_array('role', $columns, true) || $account->role === $values['role'])
            && (! in_array('description', $columns, true) || $account->description === $values['description']);
    }

    /** true, false, or null for an empty cell; false also for a cell that is neither (the caller tells them apart). */
    private static function yesOrNo(string $cell): ?bool
    {
        $cell = mb_strtolower(trim($cell));

        return $cell === '' ? null : in_array($cell, ['yes', 'y', 'true', '1'], true);
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return list<Refusal>
     */
    private static function unique(array $refusals): array
    {
        $seen = [];

        return array_values(array_filter($refusals, static function (Refusal $refusal) use (&$seen): bool {
            $key = $refusal->reason.'|'.$refusal->sentence;

            return ! isset($seen[$key]) && ($seen[$key] = true);
        }));
    }
}
