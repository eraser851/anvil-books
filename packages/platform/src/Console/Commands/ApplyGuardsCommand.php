<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Core\GuardPack;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies the optional guard pack of the connection's database engine: the
 * *.sql files in database/guards/mysql or database/guards/mariadb, in name
 * order. On SQLite, or when the pack has no files, it says so and exits 0.
 * SQL from a folder that does not match the connection is never run.
 *
 * See {@see GuardPack} and docs/databases.md.
 */
#[Signature('anvil:guards:apply {--database= : The connection to apply to, instead of the default one} {--path= : The folder that holds the engine folders, instead of database/guards} {--pretend : List the files that would be applied, without running them}')]
#[Description('Apply the optional MySQL or MariaDB guard pack (extra safeguards such as triggers)')]
class ApplyGuardsCommand extends Command
{
    public function handle(): int
    {
        $name = $this->option('database');
        $name = is_string($name) && $name !== '' ? $name : null;

        $path = $this->option('path');
        $pack = new GuardPack(is_string($path) && $path !== '' ? $path : database_path('guards'));

        try {
            $connection = DB::connection($name);
            $engine = GuardPack::engineOf($connection);

            if ($engine === null) {
                $this->components->info(sprintf(
                    'Guard packs apply to MySQL and MariaDB only. This connection uses %s, so there is nothing to apply.',
                    $connection->getDriverName()
                ));

                return self::SUCCESS;
            }

            $files = $pack->files($engine);

            if ($files === []) {
                $this->components->info("The {$engine} guard pack has no .sql files. Nothing to apply.");

                return self::SUCCESS;
            }

            if ($this->option('pretend')) {
                $this->components->info("Would apply {$engine} guard files, in this order:");

                foreach ($files as $file) {
                    $this->line('  '.basename($file));
                }

                return self::SUCCESS;
            }

            $applied = $pack->apply($connection, fn (string $file) => $this->line("  Applying {$file}"));
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Applied %d %s guard file%s.',
            count($applied),
            $engine,
            count($applied) === 1 ? '' : 's'
        ));

        return self::SUCCESS;
    }
}
