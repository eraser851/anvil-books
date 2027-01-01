<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Importer;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\WritesEstimateRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * Estimates travel: a backup of an install with a row in every one of their
 * tables, and with the business's phone and email in its settings, restored into a new, empty install, holds exactly the same rows in
 * every table, and so does an export imported into one. On MySQL and MariaDB
 * the same holds with the guard pack applied before the restore, and the pack
 * still refuses a change of an issued estimate, of an answer and of what was
 * copied to an invoice after it.
 */
class EstimatesTransferTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;
    use WritesEstimateRows;
    use WritesTheLarkspurLedger;

    private const BUSINESS = ['name' => 'Larkspur Piano Service', 'address' => null, 'phone' => '(555) 555-0142', 'email' => 'office@example.com'];

    /** @return array<string, mixed> every exported table's rows */
    private function anInstall(): array
    {
        app(SettingsStore::class)->write(['business' => self::BUSINESS, 'timezone' => 'America/Chicago', 'chart_of_accounts' => 'empty']);
        DB::table('users')->insert(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        $this->writeTheLarkspurLedger();
        $counts = $this->writeEstimateRows();
        $rows = $this->snapshot();

        foreach ($counts as $table => $count) {
            $this->assertCount($count, $rows[$table], "{$table} before the move");
        }

        return $rows;
    }

    private function aNewInstall(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder();
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);
        $this->assertSame([], array_filter(array_map('count', $this->snapshot())), 'the new install is empty');
    }

    /** @param array<string, mixed> $before */
    private function assertItAllCameBack(array $before): void
    {
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(self::BUSINESS, app(SettingsStore::class)->business(), 'the phone and the email of the settings file');

        $this->assertContains('(555) 555-0142', array_column($before['estimates'], 'seller_phone'), 'there was a copy to carry');
    }

    /** @return array<string, array{bool}> */
    public static function packs(): array
    {
        return ['without the guard pack' => [false], 'with the guard pack applied first' => [true]];
    }

    #[DataProvider('packs')]
    public function test_a_backup_restored_into_a_new_install_holds_identical_rows(bool $pack): void
    {
        if ($pack) {
            $this->requireMysqlFamily();
        }

        $key = $this->useKeyFile();
        $before = $this->anInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);
        $this->aNewInstall();

        if ($pack) {
            [$exit, $output] = $this->artisanRun('anvil:guards:apply');
            $this->assertSame(0, $exit, $output);
        }

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);
        $this->assertSame(0, $exit, $output);
        $this->assertItAllCameBack($before);

        if ($pack) {
            foreach (['estimates' => 'notes', 'estimate_answers' => 'note', 'estimate_invoicings' => 'draft_line_no'] as $table => $column) {
                try {
                    DB::table($table)->update([$column => $column === 'draft_line_no' ? 9 : 'Changed']);
                    $this->fail("The pack should still refuse a change to {$table}.");
                } catch (PDOException $error) {
                    $this->assertStringContainsString('insert-only', $error->getMessage());
                }
            }
        }
    }

    public function test_an_export_imported_into_a_new_install_holds_identical_rows(): void
    {
        $before = $this->anInstall();
        $zip = $this->exportInstall();
        $this->aNewInstall();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertItAllCameBack($before);
    }
}
