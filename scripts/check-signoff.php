<?php

declare(strict_types=1);

/*
 * check-signoff.php - checks that every commit of a pull request is signed off.
 *
 * The project uses the Developer Certificate of Origin (the DCO file) instead of a
 * contributor agreement, and CONTRIBUTING.md asks for a line such as
 *
 *     Signed-off-by: Your Name <you@example.com>
 *
 * in every commit; "git commit -s" adds it. This script reads each commit after BASE
 * up to and including HEAD (git log BASE..HEAD, merge commits left out) and fails for
 * every commit without such a line: at the start of a line, with a name and an
 * address in angle brackets. It does not compare the line with the commit's author:
 * a bot that commits under one address may sign off under another.
 *
 * CI runs it on pull requests with the pull request's base and head commits.
 *
 * Usage:   php scripts/check-signoff.php [--root DIR] BASE HEAD
 * Output:  one line per commit without a sign-off, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 every commit signed off, 1 at least one is not, 2 setup or usage error.
 */

const SIGNOFF = '/^Signed-off-by: [^<>\n]*\S[^<>\n]* <[^<>\s@]+@[^<>\s]+>\s*$/m';

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-signoff.php [--root DIR] BASE HEAD\n");
    fwrite($stream, "  BASE, HEAD  the commits before and at the end of what is checked (git log BASE..HEAD)\n");
    fwrite($stream, "  --root DIR  the git repository to read instead of this one\n");
    fwrite($stream, "Exit codes: 0 every commit signed off, 1 at least one is not, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = dirname(__DIR__);
    $commits = [];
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

        // A commit is named by its hash, or a branch or tag name: nothing that git could read as an option.
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$~', $argument) !== 1) {
            fwrite(STDERR, "ERROR: not a commit: {$argument}\n");
            usage(STDERR);

            return 2;
        }

        $commits[] = $argument;
    }

    if (count($commits) !== 2) {
        usage(STDERR);

        return 2;
    }

    [$base, $head] = $commits;

    foreach ([$base, $head] as $commit) {
        [$code] = git($root, ['rev-parse', '--verify', '--quiet', $commit.'^{commit}']);

        if ($code !== 0) {
            fwrite(STDERR, "ERROR: {$commit} is not a commit in {$root}.\n");

            return 2;
        }
    }

    // Each commit as: hash, a unit separator, the whole message, a record separator.
    [$code, $output, $error] = git($root, ['log', '--no-merges', '--format=%H%x1f%B%x1e', $base.'..'.$head]);

    if ($code !== 0) {
        fwrite(STDERR, "ERROR: git log failed: {$error}\n");

        return 2;
    }

    $total = 0;
    $unsigned = 0;

    foreach (explode("\x1e", $output) as $record) {
        $record = ltrim($record, "\r\n");

        if ($record === '') {
            continue;
        }

        [$hash, $message] = array_pad(explode("\x1f", $record, 2), 2, '');
        $message = str_replace("\r\n", "\n", $message);
        $total++;

        if (preg_match(SIGNOFF, $message) === 1) {
            continue;
        }

        $unsigned++;
        $subject = strtok($message, "\n");
        $subject = $subject === false ? '' : trim($subject);
        echo substr($hash, 0, 12)." \"{$subject}\": no Signed-off-by line.\n";
    }

    if ($total === 0) {
        echo "PASS: no commits to check.\n";

        return 0;
    }

    if ($unsigned > 0) {
        echo "\n";
        echo "Every commit needs a line such as \"Signed-off-by: Your Name <you@example.com>\" (the Developer Certificate of Origin; see CONTRIBUTING.md).\n";
        echo "To sign off the last commit:     git commit --amend -s --no-edit\n";
        echo "To sign off every commit since the branch began:     git rebase --signoff <the branch you started from>\n";
        echo "Then push the branch again (git push --force-with-lease).\n";
        echo "FAIL: {$unsigned} of {$total} commits have no Signed-off-by line.\n";

        return 1;
    }

    echo "PASS: {$total} commits, each signed off.\n";

    return 0;
}

/**
 * Run git in the repository, with no shell in between.
 *
 * @param  list<string>  $arguments
 * @return array{0: int, 1: string, 2: string}
 */
function git(string $root, array $arguments): array
{
    $process = proc_open(['git', '-C', $root, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        return [127, '', 'git could not be started'];
    }

    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, trim($error)];
}
