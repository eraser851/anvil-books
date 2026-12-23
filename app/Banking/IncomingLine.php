<?php

namespace App\Banking;

use Anvil\Platform\Statements\StatementLine;

/**
 * One line of a file or of a typed form, as its bank_lines row will be: the
 * amount with the ledger's sign, the texts cut to what a row keeps, and its
 * identity (section D), which is worked from what is kept, so a stored row can
 * be checked against its own.
 *
 * The identity of a line with the bank's own id is that id, without case, with
 * its date and amount. Without one it is the date, the amount, the words with
 * case and runs of spaces evened out, and the check number. The account is not
 * in it: the key of bank_lines is account, identity and ordinal.
 */
final readonly class IncomingLine
{
    /** The most characters kept of a description and of a memo: far more than a bank writes, and well inside a text column. */
    public const TEXT_LIMIT = 2000;

    public const CHECK_NUMBER_LIMIT = 100;

    public const FITID_LIMIT = 255;

    public string $identity;

    /** @param  int  $number  which line of the file or the form it is, from 1 */
    private function __construct(
        public int $number,
        public string $date,
        public int $amountMinor,
        public string $description,
        public ?string $memo,
        public ?string $checkNumber,
        public ?string $fitid,
    ) {
        $this->identity = self::identityOf($fitid, $date, $amountMinor, $description, $checkNumber);
    }

    /** @param  bool  $turned  whether the person said the file's signs are the other way round */
    public static function ofFile(StatementLine $line, bool $turned): self
    {
        return new self(
            $line->number, $line->date, $turned ? -$line->amountMinor : $line->amountMinor,
            self::cut($line->description, self::TEXT_LIMIT) ?? '', self::cut($line->memo, self::TEXT_LIMIT),
            self::cut($line->checkNumber, self::CHECK_NUMBER_LIMIT), self::id($line->bankId),
        );
    }

    public static function typed(int $number, string $date, int $amountMinor, string $description, ?string $checkNumber): self
    {
        return new self($number, $date, $amountMinor, $description, null, $checkNumber, null);
    }

    public static function identityOf(?string $fitid, string $date, int $amountMinor, string $description, ?string $checkNumber): string
    {
        return hash('sha256', $fitid !== null
            ? 'id|'.mb_strtolower($fitid, 'UTF-8')."|{$date}|{$amountMinor}"
            : "counted|{$date}|{$amountMinor}|".self::words($description).'|'.($checkNumber ?? ''));
    }

    /** A description as two are compared: case and runs of spaces evened out. */
    public static function words(string $description): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $description)), 'UTF-8');
    }

    /** What two lines that look alike share. */
    public function dayAndAmount(): string
    {
        return "{$this->date}|{$this->amountMinor}";
    }

    private static function cut(?string $text, int $limit): ?string
    {
        $text = $text === null ? '' : trim(mb_substr($text, 0, $limit));

        return $text === '' ? null : $text;
    }

    /** The bank's id. One too long for its column keeps its beginning and a digest of the whole, so two such ids stay two. */
    private static function id(?string $id): ?string
    {
        $id = $id === null ? '' : trim($id);

        return match (true) {
            $id === '' => null,
            mb_strlen($id) <= self::FITID_LIMIT => $id,
            default => mb_substr($id, 0, self::FITID_LIMIT - 65).'#'.hash('sha256', mb_strtolower($id, 'UTF-8')),
        };
    }
}
