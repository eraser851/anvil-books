<?php

namespace Anvil\Platform\Pdf;

use RuntimeException;

/**
 * A PDF could not be made.
 *
 * The message is a plain sentence that is safe to show on a page and to write
 * to a log: it never repeats the HTML, the CSS or the text of the library's own
 * error (which can quote the document).
 */
final class PdfException extends RuntimeException {}
