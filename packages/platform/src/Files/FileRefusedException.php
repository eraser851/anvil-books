<?php

namespace Anvil\Platform\Files;

use RuntimeException;

/**
 * A file that FileKind or CleanImage will not take, with the reason as a name
 * (one of the constants below) and the facts an application needs to word it:
 * the kind the bytes are, the kind the name says, what the bytes look like,
 * the size in pixels. The wording is the application's own; the message here
 * is for the log only. It never holds the file's name or any of its contents.
 */
final class FileRefusedException extends RuntimeException
{
    /** The file has no bytes at all. */
    public const EMPTY = 'empty';

    /** The bytes are none of the kinds taken. Details: `named` (the kind the name says, or null) and `looks_like` (FileKind::lookalike(), or null). */
    public const UNKNOWN_KIND = 'unknown_kind';

    /** The bytes are a kind that is taken, but the name's extension is none of them. Details: `kind`. */
    public const NAME_UNKNOWN_KIND = 'name_unknown_kind';

    /** The name says one kind and the bytes are another. Details: `kind` (the bytes'), `named` (the name's). */
    public const NAME_DISAGREES = 'name_disagrees';

    /** This PHP cannot draw pictures of this kind again: no gd extension, or a gd without it. Details: `kind`. */
    public const NO_IMAGE_SUPPORT = 'no_image_support';

    /** The bytes start like a picture of the kind but their header can't be read as one. Details: `kind`. */
    public const UNREADABLE = 'unreadable';

    /** The picture has more pixels than are decoded, or than fit in the memory PHP has left. Details: `kind`, `width`, `height`, `max_pixels`. */
    public const TOO_MANY_PIXELS = 'too_many_pixels';

    /** The header was read but the picture can't be decoded: damaged, cut short, or animated. Details: `kind`. */
    public const UNDECODABLE = 'undecodable';

    /** The picture was decoded but could not be turned upright or written again. Details: `kind`. */
    public const NOT_PROCESSED = 'not_processed';

    /** Every reason, in the order the checks run. */
    public const REASONS = [
        self::EMPTY,
        self::UNKNOWN_KIND,
        self::NAME_UNKNOWN_KIND,
        self::NAME_DISAGREES,
        self::NO_IMAGE_SUPPORT,
        self::UNREADABLE,
        self::TOO_MANY_PIXELS,
        self::UNDECODABLE,
        self::NOT_PROCESSED,
    ];

    /**
     * @param  string  $reason  one of REASONS
     * @param  array<string, string|int|null>  $details  the facts for the wording, as each reason lists them
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $details = [],
    ) {
        parent::__construct('The file was refused: '.$reason.'.');
    }
}
