<?php

namespace App\Csv;

use RuntimeException;

/** A file could not be read as CSV; the message says why in plain words. */
final class CsvException extends RuntimeException {}
