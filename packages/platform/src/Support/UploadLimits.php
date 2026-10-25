<?php

namespace Anvil\Platform\Support;

use Anvil\Platform\Backup\BackupFormat;

/**
 * How big a file this server lets a browser upload, as PHP is set up.
 *
 * Two PHP settings decide it, and the smaller one wins:
 *
 *  - upload_max_filesize: the largest single file. A bigger file arrives as an
 *    upload with an error, and the rest of the form is intact.
 *  - post_max_size: the largest whole request. A request bigger than this loses
 *    its entire body, so the form's security token is gone too. Laravel refuses
 *    such a request before anything else (a 413 error, see ValidatePostSize), and
 *    bootstrap/app.php turns that, on the restore page, into a message that names
 *    this limit.
 *
 * A value of 0 or -1 means no limit. The web server in front of PHP can have its
 * own limit (nginx's client_max_body_size, for one) that this class cannot see.
 *
 * Not final, so tests can stand in for it (see ini()).
 */
class UploadLimits
{
    /** Whether PHP accepts file uploads at all (the file_uploads setting). */
    public function enabled(): bool
    {
        return filter_var($this->ini('file_uploads'), FILTER_VALIDATE_BOOLEAN);
    }

    /** The largest upload this server accepts, in bytes, or null when neither setting limits it. */
    public function bytes(): ?int
    {
        $limits = array_filter([
            self::toBytes($this->ini('upload_max_filesize')),
            self::toBytes($this->ini('post_max_size')),
        ], static fn (int $bytes): bool => $bytes > 0);

        return $limits === [] ? null : min($limits);
    }

    /** The limit in words for a page, such as "64 MB", or null when there is none. */
    public function human(): ?string
    {
        $bytes = $this->bytes();

        return $bytes === null ? null : BackupFormat::size($bytes);
    }

    /** The sentence for a file that is too big. */
    public function tooBigMessage(): string
    {
        return sprintf(
            'That file is larger than this server accepts (%s), so nothing was uploaded. Ask whoever runs this server to raise "upload_max_filesize" and "post_max_size" in the PHP settings, or restore with "php artisan anvil:backup:restore" where you can run commands.',
            $this->human() ?? 'no fixed size'
        );
    }

    /**
     * PHP's shorthand for a size ("128M", "2G", "512K", "1048576", "-1") in
     * bytes. A value that is not one is 0, which means no limit.
     */
    public static function toBytes(string|false $value): int
    {
        if ($value === false || preg_match('/^\s*(-?\d+)\s*([kmg])?\s*$/i', $value, $match) !== 1) {
            return 0;
        }

        $number = (int) $match[1];

        return match (strtolower($match[2] ?? '')) {
            'k' => $number * 1024,
            'm' => $number * 1048576,
            'g' => $number * 1073741824,
            default => $number,
        };
    }

    /** A PHP setting as text, or false when PHP does not know it. */
    protected function ini(string $name): string|false
    {
        return ini_get($name);
    }
}
