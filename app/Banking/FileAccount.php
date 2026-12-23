<?php

namespace App\Banking;

use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\StatementAccount;
use LogicException;
use SensitiveParameter;

/**
 * The account a statement file is for, as Books knows it again: a keyed digest
 * of the file's ids and the last four characters of the number, never the
 * number (T5, R24).
 *
 * A plain digest would not hide a card number: its last four are beside it and
 * its first digits name the bank, so the rest can be found by trying. This one
 * is an HMAC under a key made from the application's own, which is in no export
 * and no backup. So on another computer, or after the application's key is
 * replaced, no kept digest is known again, and each account's next OFX or QFX
 * file asks once more which account it is.
 */
final readonly class FileAccount
{
    private function __construct(
        public string $key,
        public ?string $lastFour,
        #[SensitiveParameter] private string $number,
    ) {}

    /** Null for a CSV file, which names no account. */
    public static function of(AccountStatement $statement): ?self
    {
        $account = $statement->account;

        return $account === null ? null : new self(self::digest((string) $statement->kind, $account), $account->lastFour() ?: null, $account->number);
    }

    /** A file's name with the account's number in it cut to its last four: banks do name files by it. */
    public function hideIn(string $fileName): string
    {
        $characters = mb_str_split((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $this->number));

        if ($this->lastFour === null || count($characters) <= mb_strlen($this->lastFour)) {
            return $fileName;
        }

        return (string) preg_replace('/'.implode('[\s._-]*', $characters).'/iu', "\u{2026}{$this->lastFour}", $fileName);
    }

    private static function digest(string $kind, StatementAccount $account): string
    {
        $secret = (string) config('app.key');

        if ($secret === '') {
            throw new LogicException('An account\'s digest needs the application\'s key.');
        }

        return hash_hmac(
            'sha256',
            (string) json_encode([$kind, $account->bankId, $account->branchId, $account->number, $account->type], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            hash_hmac('sha256', 'anvil-books: the account a statement file is for', $secret, true),
        );
    }
}
