<?php

namespace Tests\Support;

use Anvil\Platform\Branding;
use Anvil\Platform\LogoImage;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\TableCatalog;
use FilesystemIterator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Helpers for the export and import tests. They build an install with data in
 * it, export it, wipe the database and the data folder, and check afterwards
 * that every row and every file came back.
 *
 * The data is made to catch what an export could get wrong:
 *
 *  - two tables that exist only in the test (they are not in any migration), so
 *    the tests prove the export finds tables by itself. Their names put the
 *    wrong order first alphabetically: "aa_test_entries" points at "users" and
 *    at "zz_test_accounts", so it must come last, and "zz_test_accounts" points
 *    at itself, with a child row stored before its parent;
 *  - text that looks like numbers ("0012", "1.50", "+7", "1e3"), empty text
 *    next to null, line breaks, quotes, slashes, accents, Japanese, an emoji;
 *  - rows in the tables that are never exported (sessions and cache).
 *
 * Tests that use this need Tests\Concerns\RunsOnEngines.
 */
trait MovesAnInstall
{
    /** Tables the migrations create that an export leaves out, by design. */
    private const STATE_TABLES = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    /** Tables that are not business data and that each install keeps its own copy of. */
    private const OWN_TABLES = ['migrations', 'anvil_schema_fingerprint'];

    protected const SOURCE_DATABASE_PASSWORD = 'Source-secret-Zx9';

    protected const OWN_DATABASE_PASSWORD = 'Own-pass-9';

    private ?string $scratchFolder = null;

    /**
     * A small valid PNG (one transparent pixel), as Branding keeps a logo: drawn
     * by LogoImage, the way an uploaded logo is. An import draws the logo again,
     * and drawing this one again gives the same bytes, so a round trip can be
     * compared byte for byte. (Without the gd extension it is the picture as it
     * is, and an import leaves the logo out.)
     */
    protected function tinyPng(): string
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);

        return LogoImage::isAvailable() ? LogoImage::reencodeBytes($png) : $png;
    }

    /**
     * The names among these that fillInstall() fills (users and the two test
     * tables), in the order given. Every other table an export carries (the
     * ledger's, and whatever a later migration adds) is empty in these tests;
     * the ledger's own round trip is tests/Feature/Ledger.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    protected function filledTablesOnly(array $names): array
    {
        return array_values(array_filter($names, static fn (string $name): bool => in_array($name, ['users', 'zz_test_accounts', 'aa_test_entries'], true)));
    }

    /** How many tables an export carries now: the three fillInstall() fills and every table the migrations add. */
    protected function exportedTableCount(): int
    {
        return count(TableCatalog::read(DB::connection())->names());
    }

    /** Create the two tables that only this test knows about. */
    protected function makeTransferTables(): void
    {
        Schema::create('zz_test_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('zz_test_accounts');
            $table->string('code', 20);
            $table->string('title');
            $table->decimal('balance', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->binary('stamp')->nullable();
            $table->timestamps();
        });

        Schema::create('aa_test_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('account_id')->nullable()->constrained('zz_test_accounts');
            $table->string('reference', 40)->unique();
            $table->decimal('amount', 12, 2);
            $table->date('booked_on');
            $table->boolean('cleared')->default(false);
            $table->dateTime('posted_at')->nullable();
        });
    }

    /** Put rows in every table, and write the data-folder files an installed app has. */
    protected function fillInstall(): void
    {
        $now = '2026-10-20 12:00:00';

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Zoë Müller 日本語', 'email' => 'zoe@example.test', 'email_verified_at' => $now, 'password' => Hash::make('Known password one'), 'remember_token' => 'abcdefghij', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => "Lee\r\nLine two", 'email' => 'lee@example.test', 'email_verified_at' => null, 'password' => Hash::make('Known password two'), 'remember_token' => null, 'created_at' => null, 'updated_at' => null],
            ['id' => 7, 'name' => '😀 "quoted" \\back\\ /forward/ <tag> & more', 'email' => 'sam@example.test', 'email_verified_at' => null, 'password' => Hash::make('Known password three'), 'remember_token' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Row 1 points at row 3 and row 4 at row 1: in primary key order a child comes before its parent.
        $accounts = [
            ['id' => 3, 'parent_id' => null, 'code' => '1000', 'title' => 'Assets', 'balance' => '0', 'notes' => '', 'stamp' => "\x00\x01stamp\x7f"],
            ['id' => 1, 'parent_id' => 3, 'code' => '0012', 'title' => 'Cash', 'balance' => '1234.50', 'notes' => null, 'stamp' => null],
            ['id' => 2, 'parent_id' => null, 'code' => '1.50', 'title' => 'Liabilities', 'balance' => '-0.10', 'notes' => "two\nlines\n", 'stamp' => null],
            ['id' => 4, 'parent_id' => 1, 'code' => '+7', 'title' => 'Petty cash', 'balance' => '1.50', 'notes' => 'NULL', 'stamp' => null],
        ];

        foreach ($accounts as $account) {
            DB::table('zz_test_accounts')->insert($account + ['created_at' => $now, 'updated_at' => null]);
        }

        // No two differ only by letter case: MySQL compares a unique index without regard to case.
        $references = ['0012', '1.50', ' 12 ', '1e3', '+7', '-0', '', 'null', '(none)', '0x1A'];

        foreach ($references as $index => $reference) {
            DB::table('aa_test_entries')->insert([
                'id' => $index + 1,
                'user_id' => [1, 2, 7][$index % 3],
                'account_id' => [null, 1, 2, 3, 4][$index % 5],
                'reference' => $reference,
                'amount' => ['0012.00', '1.50', '99999999.99', '0.01', '-5.00'][$index % 5],
                'booked_on' => '2026-03-0'.(($index % 9) + 1),
                'cleared' => $index % 2,
                'posted_at' => $index % 2 === 0 ? $now : null,
            ]);
        }

        // State that belongs to this install only, and is never exported.
        DB::table('sessions')->insert(['id' => 'session-one', 'user_id' => 1, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'payload', 'last_activity' => 1]);
        DB::table('cache')->insert(['key' => 'cached', 'value' => 'value', 'expiration' => 9999999999]);

        app(SettingsStore::class)->write([
            'database' => ['driver' => 'mysql', 'host' => 'source-host.example.test', 'port' => 3306, 'database' => 'source_books', 'username' => 'source_user', 'password' => self::SOURCE_DATABASE_PASSWORD],
            'business' => ['name' => 'Harbor Studio', 'address' => "1 Dock Road\nTown"],
            'timezone' => 'America/Chicago',
            'chart_of_accounts' => 'template',
        ]);

        app(Branding::class)->saveAccent('#2b6644');
        app(Branding::class)->saveLogo($this->tinyPng());
    }

    /**
     * Every table the export carries, as rows of strings (null stays null) in
     * primary key order. Read here without any of the export code, so a
     * mistake in the export cannot hide itself.
     *
     * @return array<string, list<array<string, string|null>>>
     */
    protected function snapshot(): array
    {
        $snapshot = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $name = (string) $table['name'];

            if (in_array($name, [...self::STATE_TABLES, ...self::OWN_TABLES], true)) {
                continue;
            }

            $query = DB::table($name);

            foreach ($this->primaryKey($name) as $column) {
                $query->orderBy($column);
            }

            $snapshot[$name] = $query->get()
                ->map(static fn (object $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, (array) $row))
                ->all();
        }

        ksort($snapshot);

        return $snapshot;
    }

    /** @return list<string> */
    private function primaryKey(string $table): array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! empty($index['primary'])) {
                return array_map('strval', $index['columns']);
            }
        }

        return [];
    }

    /**
     * Everything an import could change, so a test can prove a refused import
     * changed nothing: all the exported tables, how many rows the state tables
     * and the install's own tables hold, and every file in the data folder.
     *
     * @return array<string, mixed>
     */
    protected function stateOfInstall(): array
    {
        $counts = [];

        foreach ([...self::STATE_TABLES, ...self::OWN_TABLES] as $table) {
            $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
        }

        return ['rows' => $this->snapshot(), 'counts' => $counts, 'files' => $this->dataFolderFiles()];
    }

    /**
     * Every file in the data folder: path inside it => SHA-1 of its contents.
     *
     * @return array<string, string>
     */
    protected function dataFolderFiles(): array
    {
        $files = [];
        $base = rtrim($this->dataDirectory(), '/\\');

        if (! is_dir($base)) {
            return $files;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile()) {
                $files[str_replace('\\', '/', substr($item->getPathname(), strlen($base) + 1))] = sha1_file($item->getPathname());
            }
        }

        unset($items, $item);
        ksort($files);

        return $files;
    }

    /** A folder outside the data folder (and outside public/) for exports a test makes. Removed after the test. */
    protected function scratch(): string
    {
        if ($this->scratchFolder === null) {
            $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-transfer-'.bin2hex(random_bytes(6));
            mkdir($folder, 0700, true);
            $this->scratchFolder = $folder;

            $this->beforeApplicationDestroyed(function () use ($folder): void {
                $this->deleteTree($folder);
            });
        }

        return $this->scratchFolder;
    }

    /** Export the install as it is, into the scratch folder. Returns the file's path. */
    protected function exportInstall(): string
    {
        return app(Exporter::class)->export($this->scratch().DIRECTORY_SEPARATOR.'export-'.bin2hex(random_bytes(4)).'.zip')->path;
    }

    /** The database settings of the install that imports. They are not the ones the export came from. */
    protected function ownDatabaseSection(): array
    {
        return ['driver' => 'mysql', 'host' => 'own-host.example.test', 'port' => 3306, 'database' => 'own_books', 'username' => 'own_user', 'password' => self::OWN_DATABASE_PASSWORD];
    }

    /**
     * Turn the install into a fresh one: a new database with the migrations
     * run and the two test tables made again, and an empty data folder that
     * holds only this install's own settings.json (a database section and
     * nothing else), as a new install that has not finished setup would.
     */
    protected function wipeInstall(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->makeTransferTables();
        $this->clearDataFolder();

        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);
    }

    /**
     * Delete everything in the data folder except the named files and folders.
     *
     * @param  list<string>  $keep
     */
    protected function clearDataFolder(array $keep = []): void
    {
        foreach (scandir($this->dataDirectory()) ?: [] as $name) {
            if ($name === '.' || $name === '..' || in_array($name, $keep, true)) {
                continue;
            }

            $this->deleteTree($this->dataDirectory().DIRECTORY_SEPARATOR.$name);
        }
    }

    /**
     * The entries of a ZIP file: name => contents.
     *
     * @return array<string, string>
     */
    protected function zipEntries(string $zipPath): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::RDONLY), 'the test could not open '.$zipPath);

        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $entries[$name] = (string) $zip->getFromIndex($index);
        }

        $zip->close();

        return $entries;
    }

    /**
     * Copy a ZIP with changes: $change gets the entries (name => contents) by
     * reference and may add, change or remove any. Returns the new file.
     *
     * @param  callable(array<string, string>&): void  $change
     */
    protected function rewriteZip(string $zipPath, callable $change): string
    {
        $entries = $this->zipEntries($zipPath);
        $change($entries);

        $target = $this->scratch().DIRECTORY_SEPARATOR.'changed-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $this->assertTrue($zip->close());

        return $target;
    }

    /**
     * The manifest of a set of entries, as an array.
     *
     * @param  array<string, string>  $entries
     * @return array<string, mixed>
     */
    protected function manifestOf(array $entries): array
    {
        return json_decode($entries['manifest.json'], true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * Put a manifest back into a set of entries.
     *
     * @param  array<string, string>  $entries
     * @param  array<string, mixed>  $manifest
     */
    protected function putManifest(array &$entries, array $manifest): void
    {
        $entries['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Change the rows of one table inside a set of entries and keep the
     * manifest honest (row count and checksum), so the only thing wrong with
     * the result is what the test put there.
     *
     * @param  array<string, string>  $entries
     * @param  callable(list<array<string, string|null>>): list<array<string, string|null>>  $change
     */
    protected function changeRows(array &$entries, string $table, callable $change): void
    {
        $path = 'tables/'.$table.'.jsonl';
        $lines = $entries[$path] === '' ? [] : explode("\n", rtrim($entries[$path], "\n"));
        $rows = array_map(static fn (string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR), $lines);

        $text = '';

        foreach ($change($rows) as $row) {
            $text .= json_encode((object) $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        }

        $entries[$path] = $text;

        $manifest = $this->manifestOf($entries);

        foreach ($manifest['tables'] as &$entry) {
            if ($entry['name'] === $table) {
                $entry['rows'] = substr_count($text, "\n");
            }
        }

        unset($entry);
        $manifest['files'][$path] = hash('sha256', $text);
        $this->putManifest($entries, $manifest);
    }

    /**
     * Replace one file inside a set of entries (or remove it, with null) and
     * keep the manifest honest, so the only thing wrong is what the test put there.
     *
     * @param  array<string, string>  $entries
     */
    protected function replaceFile(array &$entries, string $path, ?string $contents): void
    {
        $manifest = $this->manifestOf($entries);

        if ($contents === null) {
            unset($entries[$path], $manifest['files'][$path]);
        } else {
            $entries[$path] = $contents;
            $manifest['files'][$path] = hash('sha256', $contents);
        }

        $this->putManifest($entries, $manifest);
    }

    /** Delete a file or a folder and everything in it. Quiet when it is not there. */
    protected function deleteTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        $paths = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            $paths[$item->getPathname()] = $item->isDir() && ! $item->isLink();
        }

        unset($items, $item);

        foreach ($paths as $child => $isDirectory) {
            $isDirectory ? @rmdir($child) : @unlink($child);
        }

        @rmdir($path);
    }
}
