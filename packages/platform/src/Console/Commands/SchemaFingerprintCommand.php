<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Core\SchemaFingerprint;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Shows, writes or checks the schema fingerprint.
 *
 *   php artisan anvil:schema:fingerprint            print the live fingerprint
 *   php artisan anvil:schema:fingerprint --check    compare the live database with
 *                                                   database/schema-fingerprint.json
 *   php artisan anvil:schema:fingerprint --write    regenerate that file from a fresh
 *                                                   migrate on a scratch SQLite database
 *
 * See {@see SchemaFingerprint} and docs/databases.md.
 */
#[Signature('anvil:schema:fingerprint {--write : Regenerate the expected-fingerprint file from a fresh migrate on a scratch in-memory SQLite database} {--check : Compare the live database with the expected-fingerprint file; exit 1 and list the differences when they do not match} {--database= : The connection to read, instead of the default one (not used by --write)} {--file= : The expected-fingerprint file, instead of database/schema-fingerprint.json}')]
#[Description('Show, write or check the schema fingerprint of the database')]
class SchemaFingerprintCommand extends Command
{
    /** The name of the throwaway connection that --write migrates. */
    private const SCRATCH_CONNECTION = 'anvil_fingerprint_scratch';

    public function handle(): int
    {
        if ($this->option('write') && $this->option('check')) {
            $this->components->error('Use --write or --check, not both.');

            return self::FAILURE;
        }

        if ($this->option('write')) {
            return $this->write();
        }

        $name = $this->option('database');
        $name = is_string($name) && $name !== '' ? $name : null;

        try {
            $connection = DB::connection($name);
            $description = SchemaFingerprint::describe($connection);
        } catch (Throwable $e) {
            $this->components->error('Cannot read the database schema: '.$e->getMessage());

            return self::FAILURE;
        }

        $fingerprint = SchemaFingerprint::hash($description);

        if (! $this->option('check')) {
            $this->line($fingerprint);

            return self::SUCCESS;
        }

        return $this->check($connection->getDriverName(), $description, $fingerprint);
    }

    /**
     * @param  array<string, mixed>  $description
     */
    private function check(string $engine, array $description, string $fingerprint): int
    {
        $path = $this->expectedPath();
        $shown = $this->relative($path);

        if (! is_file($path)) {
            $this->components->error("{$shown} does not exist. Create it with: php artisan anvil:schema:fingerprint --write");

            return self::FAILURE;
        }

        try {
            $expected = SchemaFingerprint::parseFile((string) file_get_contents($path));
        } catch (InvalidArgumentException $e) {
            $this->components->error("{$shown} cannot be used: {$e->getMessage()}. Regenerate it with: php artisan anvil:schema:fingerprint --write");

            return self::FAILURE;
        }

        if ($expected['fingerprint'] === $fingerprint) {
            $this->components->info("Schema matches {$shown} ({$engine}): {$fingerprint}");

            return self::SUCCESS;
        }

        $this->components->error("The {$engine} database does not match {$shown}.");
        $this->line("  expected  {$expected['fingerprint']}");
        $this->line("  live      {$fingerprint}");
        $this->newLine();

        $changes = SchemaFingerprint::diff($expected['description'], $description);

        foreach ($changes as $change) {
            $this->line("  {$change}");
        }

        if ($changes === []) {
            $this->line('  (the descriptions look the same; the hashes differ, so compare the files by hand)');
        }

        $this->newLine();
        $this->line('  "-" is expected but missing, "+" is in the database but not expected, "~" changed.');
        $this->line('  If the change is intended, regenerate the file with: php artisan anvil:schema:fingerprint --write');

        return self::FAILURE;
    }

    private function write(): int
    {
        $path = $this->expectedPath();
        $name = self::SCRATCH_CONNECTION;

        // The file comes from a scratch database that exists only in memory, so
        // it never depends on the state or the engine of the real database.
        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        $log = new BufferedOutput;

        try {
            $exit = Artisan::call('migrate', ['--database' => $name, '--force' => true], $log);

            if ($exit !== 0) {
                $this->components->error('The migrations failed on the scratch database:');
                $this->line($log->fetch());

                return self::FAILURE;
            }

            $description = SchemaFingerprint::describe(DB::connection($name));
        } catch (Throwable $e) {
            $this->components->error('Cannot build the fingerprint: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            DB::purge($name);
            config(["database.connections.{$name}" => null]);
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            $this->components->error("Cannot create the folder {$directory}.");

            return self::FAILURE;
        }

        if (file_put_contents($path, SchemaFingerprint::fileContents($description)) === false) {
            $this->components->error("Cannot write {$path}.");

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Wrote %s: %s (%d tables).',
            $this->relative($path),
            SchemaFingerprint::hash($description),
            count($description['tables'])
        ));

        return self::SUCCESS;
    }

    private function expectedPath(): string
    {
        $file = $this->option('file');

        return is_string($file) && $file !== '' ? $file : database_path('schema-fingerprint.json');
    }

    /** A path relative to the project folder when it is inside it, for readable messages. */
    private function relative(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $clean = str_replace('\\', '/', $path);

        return str_starts_with($clean, $base) ? substr($clean, strlen($base)) : $path;
    }
}
