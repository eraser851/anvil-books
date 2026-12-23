<?php

declare(strict_types=1);

/*
 * check-links.php - checks the relative links and images in the Markdown files.
 *
 * It reads every .md file in the repository, except in vendor, node_modules and
 * .git. For each relative link or image it checks that the target exists, with
 * exactly the same upper and lower case as on disk (GitHub's servers care about
 * case even when Windows does not). If the link has a #anchor and the target is
 * a Markdown file, it also checks that the heading or anchor exists.
 *
 * HTML in a Markdown file counts too: href, src and every picture of a srcset
 * (<a>, <img>, <source> in a <picture>), also when the tag is over several lines.
 *
 * Web addresses (https:, mailto: and so on) are not followed. Code blocks, code
 * spans and HTML comments are ignored.
 *
 * Usage:   php scripts/check-links.php [--root DIR]
 * Output:  one line per broken link, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 all links work, 1 at least one broken link, 2 setup or usage error.
 *
 * Limits: a Markdown link split over two lines is not seen (an HTML tag is),
 * and it does not check links to a heading made only with HTML.
 * See scripts/README.md.
 */

const SKIPPED_DIRECTORIES = ['vendor', 'node_modules', '.git'];

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-links.php [--root DIR]\n");
    fwrite($stream, "  --root DIR  check the Markdown files under DIR instead of the repository\n");
    fwrite($stream, "Exit codes: 0 all links work, 1 broken links found, 2 setup or usage error.\n");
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
    $files = findMarkdownFiles($root);

    if ($files === []) {
        fwrite(STDERR, "ERROR: no Markdown files were found under the folder to check.\n");

        return 2;
    }

    $parsed = [];

    foreach ($files as $file) {
        $text = file_get_contents($root.'/'.$file);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$file}.\n");

            return 2;
        }

        $parsed[$file] = parseMarkdown($text);
    }

    $checked = 0;
    $broken = [];

    foreach ($parsed as $file => $info) {
        foreach ($info['links'] as [$line, $target]) {
            if (isExternal($target) || trim($target) === '') {
                continue;
            }

            $checked++;
            $problem = checkTarget($root, $file, $target, $parsed);

            if ($problem !== null) {
                $broken[] = [$file, $line, $target, $problem];
            }
        }
    }

    foreach ($broken as [$file, $line, $target, $problem]) {
        echo "{$file}:{$line}: broken link \"{$target}\": {$problem}\n";
    }

    $fileCount = count($files);

    if ($broken !== []) {
        echo 'FAIL: '.count($broken)." broken links ({$checked} relative links checked in {$fileCount} Markdown files).\n";

        return 1;
    }

    echo "PASS: {$checked} relative links and images checked in {$fileCount} Markdown files; none broken.\n";

    return 0;
}

/** Returns the Markdown files as paths relative to the root, with forward slashes. */
function findMarkdownFiles(string $root): array
{
    $directory = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator(
        $directory,
        fn (SplFileInfo $item) => ! ($item->isDir() && in_array($item->getFilename(), SKIPPED_DIRECTORIES, true))
    );

    $files = [];

    foreach (new RecursiveIteratorIterator($filter) as $item) {
        if ($item->isFile() && preg_match('/\.(md|markdown)$/i', $item->getFilename()) === 1) {
            $files[] = substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1);
        }
    }

    sort($files);

    return $files;
}

/** Finds the links, images and anchors in one Markdown file. */
function parseMarkdown(string $text): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $lines = preg_split('/\r\n|\r|\n/', $text);

    $links = [];
    $anchors = [];
    $slugCounts = [];
    $fence = null;
    $inComment = false;
    $previous = '';
    $html = array_fill(0, count($lines), '');

    foreach ($lines as $index => $line) {
        $number = $index + 1;

        // Fenced code blocks: nothing inside them counts.
        if ($fence !== null) {
            $closing = '/^ {0,3}'.preg_quote($fence[0], '/').'{'.$fence[1].',}[ \t]*$/';

            if (preg_match($closing, $line) === 1) {
                $fence = null;
            }

            continue;
        }

        if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
            $fence = [$match[1][0], strlen($match[1])];
            $previous = '';

            continue;
        }

        // HTML comments.
        if ($inComment) {
            $end = strpos($line, '-->');

            if ($end === false) {
                continue;
            }

            $line = substr($line, $end + 3);
            $inComment = false;
        }

        $line = preg_replace('/<!--.*?-->/', '', $line);
        $start = strpos($line, '<!--');

        if ($start !== false) {
            $line = substr($line, 0, $start);
            $inComment = true;
        }

        // Headings give anchors. Underlined (setext) headings use the line above.
        $heading = null;

        if (preg_match('/^ {0,3}#{1,6}(?:[ \t]+(.*?))?[ \t]*$/', $line, $match) === 1) {
            $heading = preg_replace('/(^|[ \t]+)#+$/', '', $match[1] ?? '');
        } elseif ($previous !== '' && preg_match('/^ {0,3}(=+|-{2,})[ \t]*$/', $line) === 1) {
            $heading = $previous;
        }

        if ($heading !== null) {
            $slug = slugify($heading);
            $count = $slugCounts[$slug] ?? 0;
            $slugCounts[$slug] = $count + 1;
            $anchors[$count === 0 ? $slug : $slug.'-'.$count] = true;
        }

        // Code spans are blanked out, so links inside them are ignored.
        $clean = preg_replace_callback(
            '/(`+)(.+?)\1/',
            fn (array $m) => str_repeat(' ', strlen($m[0])),
            $line
        );

        foreach (inlineTargets($clean) as $target) {
            $links[] = [$number, $target];
        }

        if (preg_match('/^ {0,3}\[([^\]^][^\]]*)\]:[ \t]*(<[^>]*>|\S+)/', $clean, $match) === 1) {
            $links[] = [$number, unescapeTarget(trim($match[2], '<>'))];
        }

        $html[$index] = $clean;

        if (preg_match_all('/<[a-z][a-z0-9]*\b[^>]*?\b(?:id|name)\s*=\s*(["\'])(.*?)\1/i', $clean, $matches) > 0) {
            foreach ($matches[2] as $id) {
                $anchors[strtolower($id)] = true;
            }
        }

        $isPlainText = $heading === null
            && trim($line) !== ''
            && preg_match('/^\s*([-*+>|<]|\d+[.)]\s)/', $line) !== 1;
        $previous = $isPlainText ? trim($line) : '';
    }

    $links = [...$links, ...htmlTargets(implode("\n", $html))];
    usort($links, fn (array $a, array $b) => $a[0] <=> $b[0]);

    return ['links' => $links, 'anchors' => $anchors];
}

/**
 * Returns the line and target of every href, src and srcset in the HTML tags of a text.
 * A tag may be over several lines; the line is the one its attribute is on.
 */
function htmlTargets(string $text): array
{
    $targets = [];
    $value = '"[^"]*+"|\'[^\']*+\'';

    preg_match_all('/<[a-z][a-z0-9-]*+(?=[\s\/>])((?:'.$value.'|[^<>"\'])*+)>/i', $text, $tags, PREG_OFFSET_CAPTURE);

    foreach ($tags[1] as [$attributes, $start]) {
        // Attribute by attribute, so "src=" inside an alt text is not taken for one.
        preg_match_all('/([^\s"\'=\/]++)\s*+=\s*+('.$value.'|[^\s"\']++)/', $attributes, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            $name = strtolower($match[1][0]);

            if (! in_array($name, ['href', 'src', 'srcset'], true)) {
                continue;
            }

            $line = substr_count($text, "\n", 0, $start + $match[1][1]) + 1;
            $given = html_entity_decode(trim($match[2][0], '"\''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            foreach ($name === 'srcset' ? srcsetTargets($given) : [$given] as $target) {
                $targets[] = [$line, $target];
            }
        }
    }

    return $targets;
}

/** Returns every picture of a srcset, without its width or density ("a.png 1x, b.png 2x"). */
function srcsetTargets(string $srcset): array
{
    $targets = [];
    $offset = 0;

    while (preg_match('/\G[\s,]*([^\s,]\S*)/', $srcset, $match, 0, $offset) === 1) {
        $offset += strlen($match[0]);
        $target = rtrim($match[1], ',');

        // A comma that ends the address ends the candidate; otherwise its descriptor runs to the next comma.
        if ($target === $match[1]) {
            $offset += strcspn($srcset, ',', $offset);
        }

        $targets[] = $target;
    }

    return $targets;
}

/** Returns the destination of every [text](destination) and ![alt](destination) on a line. */
function inlineTargets(string $line): array
{
    $targets = [];
    $offset = 0;

    while (($position = strpos($line, '](', $offset)) !== false) {
        $offset = $position + 2;
        $parsed = parseDestination($line, $offset);

        if ($parsed !== null) {
            $targets[] = $parsed;
        }
    }

    return $targets;
}

/** Reads a link destination (and optional title) up to the closing bracket. */
function parseDestination(string $line, int $position): ?string
{
    $length = strlen($line);

    while ($position < $length && ($line[$position] === ' ' || $line[$position] === "\t")) {
        $position++;
    }

    $destination = '';

    if ($position < $length && $line[$position] === '<') {
        $end = strpos($line, '>', $position);

        if ($end === false) {
            return null;
        }

        $destination = substr($line, $position + 1, $end - $position - 1);
        $position = $end + 1;
    } else {
        $depth = 0;

        while ($position < $length) {
            $char = $line[$position];

            if ($char === '\\' && $position + 1 < $length) {
                $destination .= $line[$position + 1];
                $position += 2;

                continue;
            }

            if ($char === ' ' || $char === "\t") {
                break;
            }

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if ($depth === 0) {
                    break;
                }

                $depth--;
            }

            $destination .= $char;
            $position++;
        }
    }

    // An optional title, in "quotes", 'quotes' or (brackets), may follow.
    while ($position < $length && ($line[$position] === ' ' || $line[$position] === "\t")) {
        $position++;
    }

    if ($position < $length && in_array($line[$position], ['"', "'", '('], true)) {
        $close = $line[$position] === '(' ? ')' : $line[$position];
        $end = strpos($line, $close, $position + 1);

        if ($end === false) {
            return null;
        }

        $position = $end + 1;

        while ($position < $length && ($line[$position] === ' ' || $line[$position] === "\t")) {
            $position++;
        }
    }

    if ($position >= $length || $line[$position] !== ')') {
        return null;
    }

    return $destination;
}

function unescapeTarget(string $target): string
{
    return preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $target);
}

/** Turns heading text into the anchor name GitHub gives it. */
function slugify(string $heading): string
{
    $heading = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $heading);
    $heading = preg_replace('/\[([^\]]*)\]\[[^\]]*\]/', '$1', $heading);
    $heading = preg_replace('/<[^>]+>/', '', $heading);
    $heading = mb_strtolower(trim($heading));
    $heading = preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} \-]/u', '', $heading);

    return str_replace(' ', '-', $heading);
}

function isExternal(string $target): bool
{
    $target = trim($target);

    return preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]+:/', $target) === 1 || str_starts_with($target, '//');
}

/** Returns why a relative link is broken, or null if it works. */
function checkTarget(string $root, string $file, string $target, array $parsed): ?string
{
    $target = trim($target);
    $fragment = '';
    $hash = strpos($target, '#');

    if ($hash !== false) {
        $fragment = substr($target, $hash + 1);
        $target = substr($target, 0, $hash);
    }

    $query = strpos($target, '?');

    if ($query !== false) {
        $target = substr($target, 0, $query);
    }

    $path = rawurldecode($target);
    $fragment = rawurldecode($fragment);
    $targetFile = $file;

    if ($path !== '') {
        $stack = [];

        if (! str_starts_with($path, '/')) {
            $folder = dirname($file);
            $stack = $folder === '.' ? [] : explode('/', $folder);
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($stack === []) {
                    return 'points outside the repository';
                }

                array_pop($stack);

                continue;
            }

            $stack[] = $segment;
        }

        [$state, $actual] = lookup($root, $stack);

        if ($state === 'missing') {
            return 'no such file or folder';
        }

        if ($state === 'case') {
            return "upper and lower case differ from the real name ({$actual})";
        }

        $targetFile = implode('/', $stack);
    }

    // Anchors can only be checked in Markdown files that were read.
    if ($fragment !== '' && isset($parsed[$targetFile]) && ! isset($parsed[$targetFile]['anchors'][strtolower($fragment)])) {
        return "no heading or anchor named #{$fragment} in {$targetFile}";
    }

    return null;
}

/** Looks up a path one segment at a time, matching case exactly. */
function lookup(string $root, array $segments): array
{
    static $listings = [];

    $current = $root;
    $real = [];

    foreach ($segments as $segment) {
        if (! isset($listings[$current])) {
            $listings[$current] = is_dir($current) ? (scandir($current) ?: []) : [];
        }

        if (in_array($segment, $listings[$current], true)) {
            $real[] = $segment;
            $current .= '/'.$segment;

            continue;
        }

        foreach ($listings[$current] as $entry) {
            if (strcasecmp($entry, $segment) === 0) {
                return ['case', implode('/', [...$real, $entry])];
            }
        }

        return ['missing', ''];
    }

    return ['ok', implode('/', $real)];
}
