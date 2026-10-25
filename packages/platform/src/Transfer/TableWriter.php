<?php

namespace Anvil\Platform\Transfer;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Inserts the rows of one table in batches, and counts them.
 *
 * Every value goes in as a string (or null), exactly as the export holds it;
 * the database converts it to the column's own type, as it does for any
 * value sent as text. A batch stays under 900 bound values, which every
 * supported engine accepts. When the database refuses a batch (a rule it
 * enforces, such as a foreign key or a unique index), the reason is logged
 * without values, and the person is told which table it was.
 */
final class TableWriter
{
    /** Bound values in one INSERT. */
    private const MAX_PARAMETERS = 900;

    /** @var list<array<string, string|null>> */
    private array $buffer = [];

    private int $count = 0;

    private readonly int $batch;

    public function __construct(
        private readonly Connection $database,
        private readonly string $table,
        int $columns,
    ) {
        $this->batch = max(1, intdiv(self::MAX_PARAMETERS, max(1, $columns)));
    }

    /**
     * Queue a row; a full batch is inserted at once.
     *
     * @param  array<string, string|null>  $row
     *
     * @throws TransferException
     */
    public function add(array $row): void
    {
        $this->buffer[] = $row;
        $this->count++;

        if (count($this->buffer) >= $this->batch) {
            $this->flush();
        }
    }

    /**
     * Insert what is queued and return how many rows were added in all.
     *
     * @throws TransferException
     */
    public function finish(): int
    {
        $this->flush();

        return $this->count;
    }

    private function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        try {
            $this->database->table($this->table)->insert($this->buffer);
        } catch (QueryException $exception) {
            // The message of a database error can name the host and the user, and the
            // rows it was given; only its kind and its code are kept.
            Log::error('An import was refused by the database.', [
                'table' => $this->table,
                'error' => $exception::class,
                'code' => (string) $exception->getCode(),
            ]);

            throw new TransferException('The database refused the rows of the table "'.$this->table.'" (they break one of its rules, for example a foreign key or a unique index), so nothing was imported.');
        }

        $this->buffer = [];
    }
}
