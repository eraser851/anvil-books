<?php

declare(strict_types=1);

/*
 * check-docs.php - checks that the docs say what is true today, for a reader who
 * was not there while the project was built.
 *
 * It fails on:
 *
 *   - a stale statement, in the Markdown files and under .github/: words that were
 *     true once and are not any more (the list is STALE_PHRASES below; "not yet on
 *     GitHub", "Pre-release 0.1", "not run yet", "has not run", "planned; not built
 *     or tested");
 *   - build-diary words, in the same files: a plan decision's number ("plan decision
 *     R10", "plan R8", "(P5)"), "plan scope", or a commit named by its hash ("commit
 *     380773c"). The history of how the project was built is in CHANGELOG.md, which
 *     is not checked;
 *   - the source address (product.json's source.url, its github.com/OWNER part)
 *     written in any other file, so the owner's name is in one place only;
 *   - with --public-release: the project's contact address (product.json's
 *     contact.email) still being the placeholder CONTACT_PLACEHOLDER, the placeholder
 *     left in any file, or CODE_OF_CONDUCT.md not giving the address. Without
 *     --public-release the placeholder is a NOTE, and passes.
 *
 * Fenced code blocks in Markdown are skipped: a command or a quoted list is not a
 * statement. Not read: vendor/, node_modules/, .git/, storage/, tests/, the built
 * front end, the lock files, the third-party license texts and this script.
 *
 * Usage:   php scripts/check-docs.php [--public-release] [--root DIR]
 * Output:  one line per problem, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 no problem, 1 at least one, 2 setup or usage error.
 *
 * See scripts/README.md.
 */

/** Words that were true once. Matched without regard to upper and lower case. */
const STALE_PHRASES = [
    'not yet on GitHub',
    'Pre-release 0.1',
    'not run yet',
    'has not run',
    'planned; not built or tested',
];

/** Build-diary words, as regular expressions, each with what it is called in a problem line. */
const DIARY_PATTERNS = [
    '/\bplan decisions?\b/i',
    '/\bplan scope\b/i',
    '/\bplan [A-Z]{1,2}[0-9]{1,2}\b/',
    '/\bcommits? `?(?=[0-9a-f]*[a-f])(?=[0-9a-f]*[0-9])[0-9a-f]{7,40}\b/',
    '/\((?:[A-Z]{1,2}[0-9]{1,2})(?:(?:, | and | to |; )[A-Z]{1,2}[0-9]{1,2})*\)/',
];

/** The project contact address until it is set in product.json (contact.email). */
const CONTACT_PLACEHOLDER = 'CONTACT-ADDRESS-NOT-SET';

const SKIPPED_FOLDERS = ['vendor', 'node_modules', '.git', 'storage', 'tests', 'bootstrap/cache', 'public/build'];

/** The third-party license texts, one folder per FrankenPHP version: not ours to change. */
const SKIPPED_FOLDER_PATTERN = '~^packages/platform/desktop/notices/[^/]+$~';

const SKIPPED_FILES = ['composer.lock', 'package-lock.json', 'scripts/check-docs.php'];

const TEXT_EXTENSIONS = ['md', 'yml', 'yaml', 'php', 'json', 'js', 'cjs', 'mjs', 'css', 'txt', 'template', 'sh', 'ps1', 'iss', 'xml', 'toml', 'example', 'service', 'desktop'];

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-docs.php [--public-release] [--root DIR]\n");
    fwrite($stream, "  --public-release  also fail while the project contact address is the placeholder\n");
    fwrite($stream, "  --root DIR        check the repository at DIR instead of this one\n");
    fwrite($stream, "Exit codes: 0 no problem, 1 problems found, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = null;
    $public = false;
    $arguments = array_slice($argv, 1);

    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];

        if ($argument === '-h' || $argument === '--help') {
            usage();

            return 0;
        }

        if ($argument === '--public-release') {
            $public = true;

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

    if ($real === false || ! is_dir($real) || ! is_file($real.'/product.json')) {
        fwrite(STDERR, "ERROR: cannot find the repository to check (a folder with product.json).\n");

        return 2;
    }

    try {
        $product = json_decode((string) file_get_contents($real.'/product.json'), true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "ERROR: product.json cannot be read: {$e->getMessage()}\n");

        return 2;
    }

    $owner = sourceOwner(is_array($product) ? $product : []);
    $contact = is_array($product) ? ($product['contact']['email'] ?? null) : null;
    $files = textFiles($real);
    $problems = [];
    $notes = [];
    $placeholderFiles = [];

    foreach ($files as $relative => $path) {
        $text = file_get_contents($path);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$relative}.\n");

            return 2;
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $isDoc = (str_ends_with($relative, '.md') && $relative !== 'CHANGELOG.md') || str_starts_with($relative, '.github/');
        $isMarkdown = str_ends_with($relative, '.md');
        $fenced = false;

        foreach ($lines as $index => $line) {
            $number = $index + 1;

            if ($isMarkdown && preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fenced = ! $fenced;

                continue;
            }

            if ($relative !== 'product.json') {
                if ($owner !== null && preg_match('~github\.com/'.preg_quote($owner, '~').'(?![A-Za-z0-9-])~i', $line) === 1) {
                    $problems[] = "{$relative}:{$number}: the source address is written here; read it from product.json (source.url)";
                }

                if (str_contains($line, CONTACT_PLACEHOLDER)) {
                    $placeholderFiles[$relative] = true;

                    if ($public) {
                        $problems[] = "{$relative}:{$number}: the contact placeholder is still here; put the contact address in its place";
                    }
                }
            }

            if (! $isDoc || $fenced) {
                continue;
            }

            foreach (STALE_PHRASES as $phrase) {
                if (stripos($line, $phrase) !== false) {
                    $problems[] = "{$relative}:{$number}: stale statement \"{$phrase}\"";
                }
            }

            foreach (DIARY_PATTERNS as $pattern) {
                if (preg_match($pattern, $line, $match) === 1) {
                    $problems[] = "{$relative}:{$number}: build-diary words \"{$match[0]}\"; say what is true now (the history is in CHANGELOG.md)";
                }
            }
        }
    }

    // The contact address.
    if (! is_string($contact) || trim($contact) === '') {
        if ($public) {
            $problems[] = 'product.json: contact.email is missing; a public release needs the project contact address';
        } else {
            $notes[] = 'NOTE: product.json has no contact.email; a public release needs the project contact address.';
        }
    } elseif ($contact === CONTACT_PLACEHOLDER) {
        if ($public) {
            $problems[] = 'product.json: contact.email is still the placeholder '.CONTACT_PLACEHOLDER.'; a public release needs the project contact address';
        } else {
            $notes[] = 'NOTE: the contact address is still the placeholder '.CONTACT_PLACEHOLDER.' (product.json contact.email, and '.implode(', ', array_keys($placeholderFiles)).'); --public-release fails until it is set.';
        }
    } elseif (preg_match('/^[^@\s<>"]+@[^@\s<>"]+\.[^@\s<>".]+$/', $contact) !== 1) {
        $problems[] = 'product.json: contact.email is not an email address';
    } elseif ($public) {
        $conduct = @file_get_contents($real.'/CODE_OF_CONDUCT.md');

        if ($conduct === false || stripos($conduct, $contact) === false) {
            $problems[] = 'CODE_OF_CONDUCT.md: does not give the contact address in product.json';
        }
    }

    foreach ($problems as $line) {
        echo $line."\n";
    }

    foreach ($notes as $line) {
        echo $line."\n";
    }

    $count = count($files);

    if ($problems !== []) {
        echo 'FAIL: '.count($problems)." problems in {$count} files.\n";

        return 1;
    }

    echo "PASS: no stale statement, build-diary words or hard-coded source address in {$count} files".($public ? '; the contact address is set' : '').".\n";

    return 0;
}

/** The OWNER of https://github.com/OWNER/... in product.json's source.url, or null. */
function sourceOwner(array $product): ?string
{
    $url = $product['source']['url'] ?? null;

    if (! is_string($url) || preg_match('~^https://github\.com/([A-Za-z0-9-]+)(?:/|$)~i', $url, $match) !== 1) {
        return null;
    }

    return $match[1];
}

/**
 * The text files to read, by their path relative to the root (with forward slashes).
 *
 * @return array<string, string>
 */
function textFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            function (SplFileInfo $file) use ($root): bool {
                $relative = relativePath($root, $file->getPathname());

                if ($file->isDir()) {
                    return ! in_array($relative, SKIPPED_FOLDERS, true) && preg_match(SKIPPED_FOLDER_PATTERN, $relative) !== 1 && ! is_link($file->getPathname());
                }

                return true;
            }
        )
    );

    foreach ($iterator as $file) {
        if (! $file->isFile()) {
            continue;
        }

        $relative = relativePath($root, $file->getPathname());
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        if (in_array($relative, SKIPPED_FILES, true) || ! in_array($extension, TEXT_EXTENSIONS, true) || $file->getSize() > 5_000_000) {
            continue;
        }

        $files[$relative] = $file->getPathname();
    }

    ksort($files, SORT_STRING);

    return $files;
}

function relativePath(string $root, string $path): string
{
    return str_replace('\\', '/', ltrim(substr($path, strlen($root)), '\\/'));
}
