<?php

namespace App\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;

/** The person's answers about how a file is read. What is null was not answered, and is asked when the file needs it. */
final readonly class ImportChoices
{
    /**
     * @param  int|null  $account  which of the file's accounts, from 1, when it holds several
     * @param  CsvAnswers|null  $columns  a CSV file's columns; null to use the ones kept for the account
     * @param  bool|null  $signsTurned  whether the file writes a purchase above zero, so that every sign is turned
     */
    public function __construct(
        public ?int $account = null,
        public ?CsvAnswers $columns = null,
        public ?bool $signsTurned = null,
    ) {}
}
