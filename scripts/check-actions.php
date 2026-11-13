<?php

declare(strict_types=1);

/*
 * check-actions.php - checks that the workflows pin every third-party action.
 *
 * A workflow names the actions it runs on "uses:" lines. A name that ends in a
 * tag ("someone/thing@v2") is whatever that tag points at on the day of the run:
 * whoever controls the action can move the tag, and the next release build would
 * run their new code before anything is signed. A full commit hash cannot be
 * moved. So:
 *
 *   - an action under "actions/" (GitHub's own) may be named by tag;
 *   - an action in this repository ("./...") is fine as it is;
 *   - every other action, and every reusable workflow from another repository,
 *     must be named by a full 40-character commit hash, with its version in a
 *     comment on the same line, so a person can see what the hash is:
 *
 *         uses: someone/thing@0123456789abcdef0123456789abcdef01234567 # v2.1.0
 *
 *   - a container image ("docker://...") must be named by its sha256 digest.
 *
 * It reads every .yml and .yaml file in .github/workflows, and every action.yml
 * and action.yaml under .github/actions. It reads one line at a time, so a
 * "uses:" split over two lines is not seen. Lines that are comments are skipped.
 *
 * Usage:   php scripts/check-actions.php [--report] [--root DIR]
 * Output:  one line per problem, then "PASS: ..." or "FAIL: ...".
 *          With --report the same lines are printed and the summary starts
 *          with "REPORT:"; the exit code is 0 even when lines need a hash.
 * Exit:    0 every third-party action is pinned (or --report), 1 at least one
 *          is not, 2 setup or usage error.
 *
 * It never looks anything up: it cannot tell whether a hash is the right one,
 * only that the line names a hash and not a tag. See scripts/README.md.
 */

/** The owners whose actions may be named by tag: GitHub's own. */
const FIRST_PARTY_OWNERS = ['actions'];

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-actions.php [--report] [--root DIR]\n");
    fwrite($stream, "  --report    list the lines that need a commit hash, but exit with 0\n");
    fwrite($stream, "  --root DIR  check the workflows under DIR/.github instead of the repository's\n");
    fwrite($stream, "Exit codes: 0 every third-party action is pinned (or --report), 1 one is not, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = null;
    $report = false;
    $arguments = array_slice($argv, 1);

    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];

        if ($argument === '-h' || $argument === '--help') {
            usage();

            return 0;
        }

        if ($argument === '--report') {
            $report = true;

            continue;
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

    $files = workflowFiles($real);

    if ($files === []) {
        fwrite(STDERR, "ERROR: no workflow files found in .github/workflows.\n");

        return 2;
    }

    $problems = 0;
    $checked = 0;
    $thirdParty = 0;

    foreach ($files as $file) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            fwrite(STDERR, "ERROR: cannot read {$file}.\n");

            return 2;
        }

        $relative = str_replace('\\', '/', substr($file, strlen($real) + 1));

        foreach ($lines as $index => $line) {
            $used = usesOn($line);

            if ($used === null) {
                continue;
            }

            $checked++;
            [$kind, $problem] = judge($used['name'], $used['comment']);

            if ($kind === 'third-party') {
                $thirdParty++;
            }

            if ($problem !== null) {
                $problems++;
                echo $relative, ':', $index + 1, ': ', $problem, ' "', $used['name'], "\"\n";
            }
        }
    }

    $counted = sprintf('%d "uses:" lines in %d workflow files, %d of them third-party', $checked, count($files), $thirdParty);

    if ($problems === 0) {
        echo "PASS: {$counted}; every third-party action is pinned to a full commit hash.\n";

        return 0;
    }

    if ($report) {
        echo "REPORT: {$problems} lines need a full commit hash ({$counted}). Not counted as a failure, because of --report.\n";

        return 0;
    }

    echo "FAIL: {$problems} lines need a full commit hash ({$counted}).\n";

    return 1;
}

/**
 * The workflow and action files under a repository's .github folder, sorted.
 *
 * @return list<string>
 */
function workflowFiles(string $root): array
{
    $files = [];
    $workflows = $root.DIRECTORY_SEPARATOR.'.github'.DIRECTORY_SEPARATOR.'workflows';

    foreach (['yml', 'yaml'] as $extension) {
        foreach (glob($workflows.DIRECTORY_SEPARATOR.'*.'.$extension) ?: [] as $file) {
            $files[] = $file;
        }
    }

    $actions = $root.DIRECTORY_SEPARATOR.'.github'.DIRECTORY_SEPARATOR.'actions';

    if (is_dir($actions)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($actions, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile() && in_array($item->getFilename(), ['action.yml', 'action.yaml'], true)) {
                $files[] = $item->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

/**
 * What a line uses, or null when it is not a "uses:" line.
 *
 * @return array{name: string, comment: string}|null
 */
function usesOn(string $line): ?array
{
    if (preg_match('/^\s*(?:-\s+)?uses\s*:\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s#]+))\s*(?:#(.*))?$/', $line, $match) !== 1) {
        return null;
    }

    $name = $match[1] !== '' ? $match[1] : ($match[2] !== '' ? $match[2] : $match[3]);

    return ['name' => trim($name), 'comment' => trim($match[4] ?? '')];
}

/**
 * What kind of thing a "uses:" names, and what is wrong with it (or null).
 *
 * @return array{0: string, 1: string|null}
 */
function judge(string $name, string $comment): array
{
    if (str_starts_with($name, './') || str_starts_with($name, '.\\')) {
        return ['local', null];
    }

    if (str_starts_with($name, 'docker://')) {
        return preg_match('/@sha256:[0-9a-f]{64}$/', $name) === 1
            ? ['third-party', null]
            : ['third-party', 'container image is named by tag, not by its sha256 digest'];
    }

    $at = strrpos($name, '@');

    if ($at === false) {
        return ['third-party', 'action has no version at all; name it by a full commit hash'];
    }

    $owner = strtolower(explode('/', $name, 2)[0]);
    $ref = substr($name, $at + 1);

    if (in_array($owner, FIRST_PARTY_OWNERS, true)) {
        return ['first-party', null];
    }

    if (preg_match('/^[0-9a-f]{40}$/', $ref) !== 1) {
        return ['third-party', 'third-party action is named by a tag or branch, not by a full commit hash'];
    }

    if (preg_match('/\bv?\d+(\.\d+)*\b/', $comment) !== 1) {
        return ['third-party', 'third-party action is pinned, but the line has no comment that says which version the hash is'];
    }

    return ['third-party', null];
}
