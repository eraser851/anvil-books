<?php

declare(strict_types=1);

/*
 * check-templates.php - lints the build templates.
 *
 * It reads every file under build/ (the container templates) and under
 * packages/platform/desktop/ (the desktop build, shared by the apps on the
 * platform) whose name contains ".template", plus every file called build.sh. A template must hold no fixed value that belongs in a
 * {{PLACEHOLDER}}. A file fails if it contains:
 *
 *   - an absolute user path (C:\Users\, /home/ or /Users/), or any other
 *     Windows drive path;
 *   - a hard-coded port number, other than inside a placeholder, in a host:port
 *     address, a --port style flag, a PORT=number setting or a 80:80 mapping;
 *   - a URL with a literal host name or address (only 127.0.0.1 is allowed),
 *     or an IP address other than 127.0.0.1;
 *   - a hard-coded version number such as 1.2.3;
 *   - an email address;
 *   - a placeholder that is not in the table under "Placeholders" in
 *     packages/platform/desktop/README.md;
 *   - an unclosed or malformed "{{".
 *
 * A placeholder that is in the table but that no template uses is reported as a
 * NOTE and does not fail the check.
 *
 * Usage:   php scripts/check-templates.php [--root DIR]
 * Output:  one line per problem, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 all templates pass, 1 at least one problem, 2 setup or usage error.
 *
 * See scripts/README.md.
 */

const BUILD_FOLDERS = ['build', 'packages/platform/desktop'];
const PLACEHOLDER_LIST = 'packages/platform/desktop/README.md';

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-templates.php [--root DIR]\n");
    fwrite($stream, "  --root DIR  check the templates under DIR/build and DIR/packages/platform/desktop instead of the repository\n");
    fwrite($stream, "Exit codes: 0 all templates pass, 1 problems found, 2 setup or usage error.\n");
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

    $root = rtrim(str_replace('\\', '/', $real), '/');
    $allowed = readPlaceholderList($root);

    if ($allowed === null) {
        fwrite(STDERR, 'ERROR: cannot read a placeholder list from '.PLACEHOLDER_LIST.' (a table under a "Placeholders" heading).'."\n");

        return 2;
    }

    $files = findTemplates($root);

    if ($files === []) {
        fwrite(STDERR, 'ERROR: no template files were found under '.implode('/ or ', BUILD_FOLDERS)."/.\n");

        return 2;
    }

    $used = [];
    $problems = [];
    $lineCount = 0;

    foreach ($files as $file) {
        $text = file_get_contents($root.'/'.$file);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$file}.\n");

            return 2;
        }

        if (str_contains($text, "\0")) {
            $problems[] = [$file, 0, 'contains a NUL byte; templates must be plain text', ''];

            continue;
        }

        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);

        foreach (preg_split('/\r\n|\r|\n/', $text) as $index => $line) {
            $lineCount++;

            foreach (lintLine($line, $allowed, $used) as [$message, $snippet]) {
                $problems[] = [$file, $index + 1, $message, $snippet];
            }
        }
    }

    foreach ($problems as [$file, $number, $message, $snippet]) {
        $shown = $snippet === '' ? '' : ' "'.shorten($snippet).'"';
        echo "{$file}:{$number}: {$message}{$shown}\n";
    }

    foreach (array_keys($allowed) as $name) {
        if (! isset($used[$name])) {
            echo 'NOTE: placeholder {{'.$name.'}} is in the list but no template uses it.'."\n";
        }
    }

    $fileCount = count($files);

    if ($problems !== []) {
        echo 'FAIL: '.count($problems)." problems in {$fileCount} template files checked ({$lineCount} lines).\n";

        return 1;
    }

    echo "PASS: {$fileCount} template files checked ({$lineCount} lines); no fixed paths, ports, hosts, versions or addresses, and every placeholder is on the list.\n";

    return 0;
}

function shorten(string $text): string
{
    $text = trim($text);

    return strlen($text) > 60 ? substr($text, 0, 57).'...' : $text;
}

/** Returns the placeholder names in the README's "Placeholders" table as [name => true], or null if there are none. */
function readPlaceholderList(string $root): ?array
{
    $path = $root.'/'.PLACEHOLDER_LIST;
    $text = is_file($path) ? file_get_contents($path) : false;

    if ($text === false) {
        return null;
    }

    $names = [];
    $inSection = false;

    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        if (preg_match('/^#{1,6}\s+(.*?)\s*#*\s*$/', $line, $heading) === 1) {
            $inSection = strcasecmp(trim($heading[1]), 'Placeholders') === 0;

            continue;
        }

        if ($inSection && preg_match('/^\|\s*`\{\{([A-Z][A-Z0-9_]*)\}\}`\s*\|/', $line, $match) === 1) {
            $names[$match[1]] = true;
        }
    }

    return $names === [] ? null : $names;
}

/** Returns the files to lint as paths relative to the root, with forward slashes. */
function findTemplates(string $root): array
{
    $files = [];

    foreach (BUILD_FOLDERS as $relative) {
        $folder = $root.'/'.$relative;

        if (! is_dir($folder)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $name = $item->getFilename();

            if (str_contains($name, '.template') || $name === 'build.sh') {
                $files[] = substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1);
            }
        }
    }

    sort($files);

    return $files;
}

/**
 * The fixed-value rules. Each is a message and the patterns that trigger it.
 * They run on a line in which every well-formed placeholder has been replaced
 * by "_PH_", so a placeholder can never trigger a rule.
 */
function rules(): array
{
    return [
        ['absolute user path (C:\Users\, /home/ or /Users/); use a placeholder or a standard variable', [
            '~(?<![A-Za-z0-9])[A-Za-z]:[\\\\/]+Users[\\\\/]|/home/|/Users/~i',
        ]],
        ['absolute Windows drive path; use a placeholder or a standard variable', [
            '~(?<![A-Za-z0-9])[A-Za-z]:\\\\(?!Users\\\\)~i',
        ]],
        ['hard-coded port number; use a {{PLACEHOLDER}}', [
            '~(?:127\.\d{1,3}\.\d{1,3}\.\d{1,3}|0\.0\.0\.0|localhost|\[[0-9a-f:]+\]|[a-z0-9-]+(?:\.[a-z0-9-]+)+):[0-9]{2,5}\b~i',
            '~(?<![\w-])--?(?:port|listen-port|http-port|bind-port)(?:\s+|=|:)["\']?[0-9]{1,5}\b~i',
            '~(?<![A-Za-z0-9])(?:[A-Za-z0-9]+_)*port\s*[=:]\s*["\']?[0-9]{2,5}\b~i',
            '~(?<=[\s"\'=]):[0-9]{2,5}\b~',
            '~(?<![\w.:\[-])[0-9]{2,5}:[0-9]{2,5}(?![\w:.])~',
            '~\bEXPOSE\s+[0-9]+~',
        ]],
        ['URL with a literal host name or address; use a {{PLACEHOLDER}} (only 127.0.0.1 may be written out)', [
            '~\b(?:https?|ftp|wss?|ssh|git)://(?!127\.0\.0\.1(?![0-9.]))(?!_PH_)[^\s"\'<>)]+~i',
        ]],
        ['IP address other than 127.0.0.1', [
            '~(?<![0-9.])(?!127\.0\.0\.1(?![0-9.]))[0-9]{1,3}(?:\.[0-9]{1,3}){3}(?![0-9.])~',
        ]],
        ['hard-coded version number; use {{VERSION}}', [
            '~(?<![0-9.\w])v?[0-9]+\.[0-9]+\.[0-9]+(?![0-9]|\.[0-9])~',
        ]],
        ['email address', [
            '~[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}~',
        ]],
    ];
}

/**
 * Checks one line. Returns a list of [message, matched text]. Adds every
 * well-formed placeholder name it sees to $used.
 */
function lintLine(string $line, array $allowed, array &$used): array
{
    $problems = [];

    if (preg_match_all('/\{\{([A-Z][A-Z0-9_]*)\}\}/', $line, $matches) > 0) {
        foreach (array_unique($matches[1]) as $name) {
            $used[$name] = true;

            if (! isset($allowed[$name])) {
                $problems[] = ['placeholder {{'.$name.'}} is not on the list in '.PLACEHOLDER_LIST, ''];
            }
        }
    }

    $masked = preg_replace('/\{\{[A-Z][A-Z0-9_]*\}\}/', '_PH_', $line);

    if (str_contains($masked, '{{')) {
        $problems[] = ['unclosed or malformed "{{" (write a placeholder as {{NAME}}: capital letters, digits and underscores)', ''];
    }

    foreach (rules() as [$message, $patterns]) {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $masked, $match) === 1) {
                $problems[] = [$message, $match[0]];

                break;
            }
        }
    }

    return $problems;
}
