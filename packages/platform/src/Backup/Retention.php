<?php

namespace Anvil\Platform\Backup;

/**
 * Which old backups to keep. Three rules, each "keep the newest backup of each
 * of the last N periods that have a backup":
 *
 *     daily    each of the last N days
 *     weekly   each of the last N weeks (ISO weeks, Monday first)
 *     monthly  each of the last N months
 *
 * A backup kept by any rule is kept. Days, weeks and months are counted in UTC
 * from the time in the backup's name. A period with no backup does not count,
 * so a week away from the computer does not push older backups out.
 *
 * Three backups are always kept, whatever the numbers say:
 *
 *  - the newest backup;
 *  - the newest one the run log records as successfully made, if it is still
 *    in the folder;
 *  - the newest one made just before an update, while the run log remembers it
 *    (the last 60 runs): a backup can only be restored by the version that made
 *    it, so this one is the way back to the version before the update.
 *
 * So setting every number to 0 still keeps the newest backup, and a run of
 * failed or missing backups can never delete the last good one. This class only
 * decides; BackupService deletes, and only files that BackupStore listed.
 */
final class Retention
{
    public function __construct(
        public readonly int $daily,
        public readonly int $weekly,
        public readonly int $monthly,
    ) {}

    /** The numbers in config('anvil.backup.keep'). A number that is not a whole number from 0 up is taken as its default. */
    public static function fromConfig(): self
    {
        $number = static function (string $key, int $default): int {
            $value = config('anvil.backup.keep.'.$key);

            if (is_int($value)) {
                return max(0, $value);
            }

            return is_string($value) && preg_match('/^\d{1,4}$/D', $value) === 1 ? (int) $value : $default;
        };

        return new self($number('daily', 7), $number('weekly', 4), $number('monthly', 12));
    }

    /**
     * @param  list<BackupFile>  $files  in any order
     * @param  string|null  $lastSuccess  the name of the newest backup the run log says was made
     * @param  string|null  $beforeUpdate  the name of the newest backup made just before an update
     * @return list<array{file: BackupFile, keep: bool, reasons: list<string>}> newest first
     */
    public function plan(array $files, ?string $lastSuccess = null, ?string $beforeUpdate = null): array
    {
        usort($files, static fn (BackupFile $a, BackupFile $b): int => [$b->time->getTimestamp(), $b->serial] <=> [$a->time->getTimestamp(), $a->serial]);

        $reasons = [];

        foreach ($files as $index => $file) {
            $reasons[$index] = [];
        }

        $mark = function (string $reason, int $count, callable $period) use ($files, &$reasons): void {
            $seen = [];

            foreach ($files as $index => $file) {
                $key = $period($file);

                if (isset($seen[$key])) {
                    continue;
                }

                if (count($seen) >= $count) {
                    break;
                }

                $seen[$key] = true;
                $reasons[$index][] = $reason;
            }
        };

        $mark('daily', $this->daily, static fn (BackupFile $file): string => $file->time->format('Y-m-d'));
        $mark('weekly', $this->weekly, static fn (BackupFile $file): string => $file->time->format('o-W'));
        $mark('monthly', $this->monthly, static fn (BackupFile $file): string => $file->time->format('Y-m'));

        if ($files !== []) {
            $reasons[0][] = 'newest';
        }

        foreach ($files as $index => $file) {
            if ($lastSuccess !== null && $file->name === $lastSuccess) {
                $reasons[$index][] = 'last successful';
            }

            if ($beforeUpdate !== null && $file->name === $beforeUpdate) {
                $reasons[$index][] = 'before the last update';
            }
        }

        $plan = [];

        foreach ($files as $index => $file) {
            $plan[] = ['file' => $file, 'keep' => $reasons[$index] !== [], 'reasons' => $reasons[$index]];
        }

        return $plan;
    }
}
