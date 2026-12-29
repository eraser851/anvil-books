<?php

declare(strict_types=1);
use App\Ledger\InsertOnlyTables;

/*
 * check-ledger-writes.php - checks that no product or package code changes or
 * deletes a row of an insert-only table.
 *
 * The ledger is insert-only: nothing in Anvil Books ever updates or deletes a row
 * of ledger_entries or ledger_lines (a posted entry is corrected by a new entry
 * that reverses it), the lock changes and the activity history are only ever
 * added to, and so are invoicing's issued documents (invoices, credit notes,
 * payments, refunds, write-offs, applications and voids, and their lines),
 * expenses (with their lines, transfers, receipts and receipts' removals), the
 * bank's side (bank starts, imports with their bank lines, matches, finished
 * statements and deposits, with their lines and their removals), bills
 * (vendor bills and vendor credits with their lines, bill payments, what they
 * settled, and vendors' refunds with what they drew from), the answers to
 * schedules' dates, and issued estimates with their lines, their answers and
 * the lines of them copied to invoice drafts.
 * The models of those tables refuse it (App\Models\Concerns\InsertOnly),
 * but a query written with DB::table() does not go through a model. This script
 * refuses, anywhere in the code (the tables and models named below are those of
 * the one list, App\Ledger\InsertOnlyTables, today):
 *
 *   - a query-builder statement that names one of the tables, as a quoted name
 *     (DB::table('ledger_lines'), ->from('ledger_entries')), and changes or deletes
 *     rows: ->update(), ->updateOrInsert(), ->upsert(), ->increment(),
 *     ->decrement(), ->incrementEach(), ->decrementEach(), ->delete(),
 *     ->forceDelete(), ->truncate(), ->touch();
 *   - the same calls in a statement that names one of the tables' models
 *     (LedgerEntry, LedgerLine, LockChange, HistoryEntry, Invoice, InvoiceLine,
 *     CreditNote, CreditNoteLine, CustomerPayment, CustomerRefund, WriteOff,
 *     InvoiceApplication, DocumentVoid, CreditApplication, RefundDraw, Expense,
 *     ExpenseLine, Transfer, Receipt, ReceiptRemoval, BankStart, BankStartItem,
 *     BankStartRemoval, BankImport, BankImportRemoval, BankLine, BankMatch,
 *     BankMatchLine, BankMatchRemoval, Reconciliation, ReconciliationUndo,
 *     Deposit, DepositLine, VendorBill, VendorBillLine, VendorCredit,
 *     VendorCreditLine, BillPayment, BillApplication, VendorCreditRefund,
 *     VendorCreditDraw, ScheduleOccurrence, Estimate, EstimateLine,
 *     EstimateAnswer, EstimateInvoicing), and the model calls that change or delete:
 *     ::destroy(), ->updateQuietly(), ->deleteQuietly(),
 *     ->forceDeleteQuietly();
 *   - SQL in a string that does it: "UPDATE ledger_entries", "DELETE FROM
 *     ledger_lines", "TRUNCATE lock_changes", "REPLACE INTO activity_history".
 *
 * A statement is read whole, however many lines it takes, so a chain written over
 * several lines is found. Creating a table, dropping it in a migration's down(),
 * reading and inserting are not flagged.
 *
 * It reads the PHP files under app/, routes/, resources/views/, database/migrations/,
 * database/seeders/ and, for each package, packages/NAME/src/, routes/ and
 * resources/views/. Tests are not read: they write to these tables on purpose to
 * prove that the rules hold. Comments are left out. It does not run or understand
 * the code: a table name held in a variable, or a model in a variable
 * ($entry->update()), is not found here; the models' own refusal covers those.
 *
 * To allow one statement, put a comment with "ledger-write-ok:" and the reason on
 * the line where it starts or on the line above. Each allowed statement is printed
 * as a NOTE. An allowance with no reason, or one that allows nothing, fails.
 * Today nothing needs one.
 *
 * Usage:   php scripts/check-ledger-writes.php [--root DIR]
 * Output:  one line per problem, a NOTE per allowed statement, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 no change or delete found, 1 at least one, 2 setup or usage error.
 */

// The insert-only tables and their models come from the one list, App\Ledger\InsertOnlyTables,
// read from this repository (also when --root names another folder to check).
require_once __DIR__.'/../app/Ledger/InsertOnlyTables.php';

/** The insert-only tables. */
define('INSERT_ONLY_TABLES', InsertOnlyTables::names());

/** Their models, by class name. */
define('INSERT_ONLY_MODELS', InsertOnlyTables::models());

/** Query-builder and Eloquent calls that change or delete rows. */
const WRITE_CALLS = ['update', 'updateOrInsert', 'upsert', 'increment', 'decrement', 'incrementEach', 'decrementEach', 'delete', 'forceDelete', 'truncate', 'touch'];

/** Model calls that change or delete rows, refused when the model is named in the statement. */
const MODEL_WRITE_CALLS = ['destroy', 'updateQuietly', 'deleteQuietly', 'forceDeleteQuietly'];

const ALLOW_MARK = 'ledger-write-ok:';

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-ledger-writes.php [--root DIR]\n");
    fwrite($stream, "  --root DIR  check the code under DIR instead of the repository's\n");
    fwrite($stream, "Exit codes: 0 no change or delete of an insert-only table, 1 at least one, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = null;
    $arguments = array_slice($argv, 1);

    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];

        if ($argument === '-h' || $argument === '--help') {
            usage();

            return 0;
        }

        if ($argument === '--root' && isset($arguments[$i + 1])) {
            $root = $arguments[++$i];

            continue;
        }

        if (str_starts_with($argument, '--root=')) {
            $root = substr($argument, 7);

            continue;
        }

        fwrite(STDERR, "ERROR: unknown argument: {$argument}\n");
        usage(STDERR);

        return 2;
    }

    $real = realpath($root ?? dirname(__DIR__));

    if ($real === false || ! is_dir($real)) {
        fwrite(STDERR, "ERROR: cannot find the folder to check.\n");

        return 2;
    }

    $files = codeFiles($real);

    if ($files === []) {
        fwrite(STDERR, "ERROR: no product or package code found (app/, routes/, resources/views/, database/, packages/*/src/).\n");

        return 2;
    }

    $problems = 0;
    $allowed = 0;

    foreach ($files as $relative => $path) {
        $text = file_get_contents($path);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$relative}.\n");

            return 2;
        }

        [$found, $notes] = checkFile($relative, str_replace("\r\n", "\n", $text));

        foreach ([...$found, ...$notes] as $line) {
            echo $line."\n";
        }

        $problems += count($found);
        $allowed += count($notes);
    }

    $count = count($files);

    if ($problems > 0) {
        echo sprintf("FAIL: %d change%s or delete%s of an insert-only table, or allowance problem%s, in %d files checked. Correct a posted entry by reversing it (see scripts/README.md).\n", $problems, $problems === 1 ? '' : 's', $problems === 1 ? '' : 's', $problems === 1 ? '' : 's', $count);

        return 1;
    }

    echo sprintf("PASS: %d files checked; no change or delete of %s (%d allowed with a reason).\n", $count, implode(', ', INSERT_ONLY_TABLES), $allowed);

    return 0;
}

/**
 * The files to read, as relative path (with forward slashes) => full path.
 *
 * @return array<string, string>
 */
function codeFiles(string $root): array
{
    $folders = ['app', 'routes', 'resources/views', 'database/migrations', 'database/seeders'];

    foreach (glob($root.'/packages/*', GLOB_ONLYDIR) ?: [] as $package) {
        foreach (['src', 'routes', 'resources/views'] as $part) {
            $folders[] = 'packages/'.basename($package).'/'.$part;
        }
    }

    $files = [];

    foreach ($folders as $folder) {
        $full = $root.'/'.$folder;

        if (! is_dir($full)) {
            continue;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), '.php')) {
                $files[str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1))] = $item->getPathname();
            }
        }
    }

    ksort($files);

    return $files;
}

/**
 * @return array{0: list<string>, 1: list<string>} the problems, and the notes for allowed statements
 */
function checkFile(string $relative, string $text): array
{
    // Line number => the reason of an allowance written on that line ('' when it has none).
    $marks = [];

    foreach (explode("\n", $text) as $index => $line) {
        $at = strpos($line, ALLOW_MARK);

        if ($at !== false) {
            $marks[$index + 1] = trim(preg_replace('/(--\}\}|\*\/)\s*$/', '', substr($line, $at + strlen(ALLOW_MARK))) ?? '');
        }
    }

    $problems = [];
    $notes = [];
    $used = [];

    foreach (statements($text) as $statement) {
        $found = writesIn($statement['tokens']);

        if ($found === []) {
            continue;
        }

        $mark = null;

        foreach ([$statement['line'], $statement['line'] - 1] as $number) {
            if (isset($marks[$number])) {
                $mark = $number;

                break;
            }
        }

        if ($mark !== null) {
            $used[$mark] = true;

            if ($marks[$mark] === '') {
                $problems[] = sprintf('%s:%d: "%s" needs a reason after it %s', $relative, $statement['line'], ALLOW_MARK, implode(' ', $found));
            } else {
                $notes[] = sprintf('NOTE: %s:%d: allowed: %s', $relative, $statement['line'], $marks[$mark]);
            }

            continue;
        }

        foreach ($found as $what) {
            $problems[] = sprintf('%s:%d: %s', $relative, $statement['line'], $what);
        }
    }

    foreach ($marks as $number => $reason) {
        if (! isset($used[$number])) {
            $problems[] = sprintf('%s:%d: "%s" allows nothing: no change or delete of an insert-only table starts on this line or the next; take it away', $relative, $number, ALLOW_MARK);
        }
    }

    return [$problems, $notes];
}

/**
 * The file's statements: runs of tokens that end at a ";", "{" or "}" outside
 * any parentheses or brackets, so a closure inside a call stays in its statement.
 * Comments and whitespace are left out.
 *
 * @return list<array{line: int, tokens: list<array{0: int|string, 1: string, 2: int}>}>
 */
function statements(string $text): array
{
    $statements = [];
    $current = [];
    $depth = 0;
    $line = 1;

    foreach (token_get_all($text) as $token) {
        if (is_array($token)) {
            $line = $token[2];

            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                $line += substr_count($token[1], "\n");

                continue;
            }

            $current[] = [$token[0], $token[1], $token[2]];
            $line += substr_count($token[1], "\n");

            continue;
        }

        if ($token === '(' || $token === '[') {
            $depth++;
        } elseif ($token === ')' || $token === ']') {
            $depth = max(0, $depth - 1);
        }

        if ($depth === 0 && in_array($token, [';', '{', '}'], true)) {
            if ($current !== []) {
                $statements[] = ['line' => $current[0][2], 'tokens' => $current];
            }

            $current = [];

            continue;
        }

        $current[] = [$token, $token, $line];
    }

    if ($current !== []) {
        $statements[] = ['line' => $current[0][2], 'tokens' => $current];
    }

    return $statements;
}

/**
 * What in one statement changes or deletes rows of an insert-only table.
 *
 * @param  list<array{0: int|string, 1: string, 2: int}>  $tokens
 * @return list<string>
 */
function writesIn(array $tokens): array
{
    $found = [];
    $tables = [];
    $models = [];
    $calls = [];

    foreach ($tokens as $index => [$kind, $text]) {
        if ($kind === T_CONSTANT_ENCAPSED_STRING || $kind === T_ENCAPSED_AND_WHITESPACE) {
            $content = $kind === T_CONSTANT_ENCAPSED_STRING ? substr($text, 1, -1) : $text;

            if (in_array($content, INSERT_ONLY_TABLES, true)) {
                $tables[$content] = true;
            }

            $sql = rawSqlWrite($content);

            if ($sql !== null) {
                $found[] = 'SQL that changes or deletes rows of '.$sql.': "'.trim(preg_replace('/\s+/', ' ', $content) ?? $content).'"';
            }

            continue;
        }

        if (in_array($kind, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
            $name = ltrim((string) strrchr('\\'.$text, '\\'), '\\');
            $before = $tokens[$index - 1][1] ?? '';
            $after = $tokens[$index + 1][1] ?? '';

            if (($before === '->' || $before === '?->' || $before === '::') && $after === '(') {
                $calls[] = $name;
            } elseif (in_array($name, INSERT_ONLY_MODELS, true)) {
                $models[$name] = true;
            }
        }
    }

    $named = [...array_keys($tables), ...array_keys($models)];

    if ($named !== []) {
        $writes = array_values(array_unique(array_filter($calls, static fn (string $call): bool => in_array($call, WRITE_CALLS, true)
            || ($models !== [] && in_array($call, MODEL_WRITE_CALLS, true)))));

        foreach ($writes as $call) {
            $found[] = sprintf('%s() on %s, which is insert-only', $call, implode(', ', $named));
        }
    }

    return $found;
}

/** The insert-only table a piece of SQL updates, deletes from or truncates, or null. */
function rawSqlWrite(string $sql): ?string
{
    $tables = implode('|', INSERT_ONLY_TABLES);
    $pattern = '/\b(?:update\s+(?:ignore\s+|low_priority\s+)*|delete\s+(?:low_priority\s+|quick\s+|ignore\s+)*from\s+|truncate\s+(?:table\s+)?|replace\s+into\s+)[`"\[]?('.$tables.')\b/i';

    return preg_match($pattern, $sql, $match) === 1 ? strtolower($match[1]) : null;
}
