<?php

namespace Tests\Support;

use Anvil\Core\Clock;
use App\Ledger\Sequences;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\Process\Process;

/**
 * A second writer that is a process of its own (tests/Support/second-writer.php),
 * for what one PHP process cannot show: a second request that waits for the
 * first, and then goes on once the first commits.
 *
 * The other concurrency tests use a second connection in the same process, so
 * their second writer can only give up waiting (its lock wait is cut to one
 * second); it never carries on after the first commits. A request that read
 * something before it began to wait is the case that differs between engines:
 * on MySQL it goes on with the rows as it first saw them, and on MariaDB 11.8
 * (innodb_snapshot_isolation is on by default there) the database may refuse
 * it with "Record has changed since last read" (error 1020). Only a writer
 * that really waits and then continues shows which.
 *
 * The pattern: the test opens a transaction and writes (the first writer),
 * calls answerAfterCommitting() with what the second should do, and reads
 * the second's answer. answerAfterCommitting() starts the second process,
 * waits until it says READY, keeps the transaction open a while longer so the
 * second reaches its wait, commits, and returns the answer.
 *
 * answerAfterWriting() turns the first two about, for two writers that could
 * each wait for the other: the test holds only the lock the second will wait
 * for, the second takes its own locks and waits, and only then does the first
 * write. If it asks for a row the second holds, the database ends one of them
 * (error 1213), and the test fails whichever it was.
 *
 * answerAtTheLedger() is for a row the first should have asked for before the
 * ledger, not under it: the first runs its whole write, and the second is
 * started at the moment the first has the ledger. A first writer that holds
 * the row already makes the second wait for it; one that does not lets the
 * second take the row and wait for the ledger, and then asks for the row.
 */
trait StartsASecondWriter
{
    /** How long the first writer's transaction stays open after the second is ready. */
    private const HELD_MS = 1500;

    /** The least the second must have waited to count as having waited for the first. */
    private const WAITED_MS = 1000;

    /** @var list<Process> */
    private array $secondWriters = [];

    /** Laravel calls this after each test, because of the trait's name. */
    protected function tearDownStartsASecondWriter(): void
    {
        foreach ($this->secondWriters as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }

        $this->secondWriters = [];
    }

    /**
     * Start the second writer; it says READY when its application is up.
     *
     * @param  array<string, mixed>  $order  "do" and what the action needs (see second-writer.php)
     * @param  array<string, string>  $environment  values the second process gets on top of this one's
     */
    protected function startTheSecondWriter(array $order, array $environment = []): Process
    {
        $order += ['now' => Clock::utc()->format('Y-m-d H:i:s'), 'user' => auth()->id()];

        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/second-writer.php'), (string) json_encode($order)],
            base_path(),
            $environment + [
                'APP_ENV' => 'testing',
                'ANVIL_DATA_DIR' => $this->dataDirectory(),
                'DB_CONNECTION' => (string) config('database.default'),
            ],
        );
        $process->setTimeout(120);
        $process->start();
        $this->secondWriters[] = $process;

        $deadline = microtime(true) + 60;

        while (! str_contains($process->getOutput(), "READY\n")) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail("The second writer did not start:\n".$process->getOutput().$process->getErrorOutput());
            }

            usleep(20_000);
        }

        return $process;
    }

    /**
     * Wait for the second writer to finish and return its answer.
     *
     * @return array{ok: bool, result?: array<string, mixed>, refused?: list<string>, error?: array<string, mixed>, waited_ms: int, transaction_level: int}
     */
    protected function theSecondWritersAnswer(Process $process): array
    {
        $process->wait();
        $lines = array_values(array_filter(array_map('trim', explode("\n", $process->getOutput())), static fn (string $line): bool => $line !== '' && $line !== 'READY'));
        $answer = json_decode((string) end($lines), true);

        if ($process->getExitCode() !== 0 || ! is_array($answer) || ! array_key_exists('ok', $answer)) {
            $this->fail("The second writer gave no answer (exit {$process->getExitCode()}):\n".$process->getOutput().$process->getErrorOutput());
        }

        return $answer;
    }

    /**
     * With this process's transaction open (the first writer): start the
     * second writer, let it reach its wait, commit, and return its answer.
     *
     * @param  array<string, mixed>  $order
     * @return array{ok: bool, result?: array<string, mixed>, refused?: list<string>, error?: array<string, mixed>, waited_ms: int, transaction_level: int}
     */
    protected function answerAfterCommitting(array $order): array
    {
        $this->assertSame(1, DB::transactionLevel(), 'the first writer holds one open transaction');

        $process = $this->startTheSecondWriter($order);
        usleep(self::HELD_MS * 1000);
        $this->assertTrue($process->isRunning(), "The second writer did not wait for the first:\n".$process->getOutput().$process->getErrorOutput());
        DB::commit();

        return $this->theSecondWritersAnswer($process);
    }

    /**
     * With this process's transaction open and holding what the second writer
     * will wait for: start the second writer, let it take its own locks and
     * reach its wait, then write, commit, and return what was written and the
     * second's answer. A database error in the write (a deadlock, or a wait
     * that ran out) fails the test.
     *
     * @template T
     *
     * @param  array<string, mixed>  $order
     * @param  Closure(): T  $write
     * @return array{0: T, 1: array{ok: bool, result?: array<string, mixed>, refused?: list<string>, error?: array<string, mixed>, waited_ms: int, transaction_level: int}}
     */
    protected function answerAfterWriting(array $order, Closure $write, string $what): array
    {
        $this->assertSame(1, DB::transactionLevel(), 'the first writer holds one open transaction');

        $process = $this->startTheSecondWriter($order);
        usleep(self::HELD_MS * 1000);
        $this->assertTrue($process->isRunning(), "The second writer did not wait for the first:\n".$process->getOutput().$process->getErrorOutput());

        try {
            $written = $write();
        } catch (PDOException $error) {
            $this->fail("{$what}: the first writer, holding what the second waits for, must not wait for the second. The database answered: ".$error->getMessage());
        }

        DB::commit();

        return [$written, $this->theSecondWritersAnswer($process)];
    }

    /**
     * With no transaction open: run the first writer's write, which opens its
     * own, and start the second writer at the moment the first has the
     * ledger's lock; give the second time to take what locks it can and wait;
     * then let the first go on. Returns what the first returned and the
     * second's answer. A database error in the first (a deadlock) fails the test.
     *
     * @template T
     *
     * @param  array<string, mixed>  $order
     * @param  Closure(): T  $write
     * @return array{0: T, 1: array{ok: bool, result?: array<string, mixed>, refused?: list<string>, error?: array<string, mixed>, waited_ms: int, transaction_level: int}}
     */
    protected function answerAtTheLedger(array $order, Closure $write, string $what): array
    {
        $this->assertSame(0, DB::transactionLevel(), 'the first writer opens its own transaction');
        $process = null;
        $this->onceTheLedgerIsHeld(function () use ($order, &$process): void {
            $process = $this->startTheSecondWriter($order);
            usleep(self::HELD_MS * 1000);
            $this->assertTrue($process->isRunning(), "The second writer did not wait for the first:\n".$process->getOutput().$process->getErrorOutput());
        });

        try {
            $written = $write();
        } catch (PDOException $error) {
            $this->fail("{$what}: the first writer, holding the ledger, must not wait for a row the second holds. The database answered: ".$error->getMessage());
        }

        $this->assertNotNull($process, "{$what}: the first writer took the ledger");

        return [$written, $this->theSecondWritersAnswer($process)];
    }

    /** Call this once, right after the first read of the ledger's row (the journal sequence's) in a transaction. */
    protected function onceTheLedgerIsHeld(Closure $then): void
    {
        $held = false;
        DB::listen(static function (QueryExecuted $query) use (&$held, $then): void {
            if (! $held && $query->connection->transactionLevel() > 0 && str_starts_with(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'sequences') && in_array(Sequences::JOURNAL, $query->bindings, true)) {
                $held = true;
                $then();
            }
        });
    }

    /**
     * The second writer waited for the first and then went through.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed> what it wrote
     */
    protected function assertTheSecondWriterWentThrough(array $answer, string $what): array
    {
        $this->assertTrue($answer['ok'], "{$what}: the second writer, having waited, must go through. It answered: ".json_encode($answer));
        $this->assertGreaterThanOrEqual(self::WAITED_MS, $answer['waited_ms'], "{$what}: the second writer waited for the first");
        $this->assertSame(0, $answer['transaction_level'], "{$what}: nothing left open");

        return $answer['result'];
    }

    /**
     * The second writer waited for the first and was then refused by the service, for these reasons.
     *
     * @param  list<string>  $reasons
     * @param  array<string, mixed>  $answer
     */
    protected function assertTheSecondWriterWasRefused(array $reasons, array $answer, string $what): void
    {
        $this->assertSame($reasons, $answer['refused'] ?? null, "{$what}: the second writer, having waited, must be refused by the service. It answered: ".json_encode($answer));
        $this->assertGreaterThanOrEqual(self::WAITED_MS, $answer['waited_ms'], "{$what}: the second writer waited for the first");
        $this->assertSame(0, $answer['transaction_level'], "{$what}: nothing left open");
    }
}
