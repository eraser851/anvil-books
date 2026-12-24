<?php

namespace App\Http\Banking;

use App\Banking\MoneyItem;
use App\Invoicing\RequestKeys;
use Illuminate\Http\Request;

/**
 * What a match is to be made of, as a form carries it: each bank line with the
 * attempt it was shown with ("12:0", ruling R11), each line in the books by its
 * own name ("l45") or, when the bank start left it outstanding, by the start's
 * item ("s3", ruling R12), the reason, and the request key. Nothing is judged
 * here: App\Banking\BankMatches does that, and refuses what can't be read.
 */
final readonly class MatchForm
{
    /**
     * @param  array<int, int|null>  $bank  attempts by the bank line's id
     * @param  list<string>  $books  "l45", "s3"
     */
    public function __construct(
        public array $bank,
        public array $books,
        public string $reason,
        public string $key,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return self::fromInput($request->only(['bank', 'books', 'reason', 'key']));
    }

    /** @param array<array-key, mixed> $input */
    public static function fromInput(array $input): self
    {
        $bank = [];

        foreach (self::strings($input['bank'] ?? null) as $token) {
            preg_match('/\A(\d{1,18}):(\d{1,9})\z/', $token, $read);
            $bank[(int) ($read[1] ?? 0)] = isset($read[2]) ? (int) $read[2] : null;
        }

        $key = $input['key'] ?? null;

        return new self(
            $bank,
            array_values(array_unique(self::strings($input['books'] ?? null))),
            is_string($input['reason'] ?? null) ? trim($input['reason']) : '',
            is_string($key) && preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
        );
    }

    /**
     * A suggestion as Suggestions::toConfirm() gives one, with a key of its own.
     *
     * @param  array{account_id: int, bank_lines: list<array{id: int, attempt: int}>, ledger_lines: list<int>, start_items: list<int>}  $fields
     */
    public static function ofFields(array $fields): self
    {
        return new self(
            array_column($fields['bank_lines'], 'attempt', 'id'),
            [...array_map(static fn (int $id): string => "l{$id}", $fields['ledger_lines']), ...array_map(static fn (int $id): string => "s{$id}", $fields['start_items'])],
            '',
            RequestKeys::make(),
        );
    }

    /** What stands for a line in the books in a form. */
    public static function token(MoneyItem $item): string
    {
        return $item->isStartItem() ? "s{$item->startItemId}" : "l{$item->ledgerLineId}";
    }

    public function has(MoneyItem $item): bool
    {
        return in_array(self::token($item), $this->books, true);
    }

    /** @return list<int> the ids of one kind, 0 for one that can't be read (App\Banking\BankMatches refuses it) */
    public function ids(string $kind): array
    {
        $ids = [];

        foreach ($this->books as $token) {
            $readable = preg_match('/\A([ls])(\d{1,18})\z/', $token, $read) === 1;

            if ($readable ? $read[1] === $kind : $kind === 'l') {
                $ids[] = $readable ? (int) $read[2] : 0;
            }
        }

        return $ids;
    }

    /** @return array{account_id: int, bank_lines: list<array{id: int, attempt: int|null}>, ledger_lines: list<int>, start_items: list<int>, reason: string} as BankMatches::make() takes it */
    public function fields(int $accountId): array
    {
        return [
            'account_id' => $accountId,
            'bank_lines' => array_map(static fn (int $id, ?int $attempt): array => ['id' => $id, 'attempt' => $attempt], array_keys($this->bank), $this->bank),
            'ledger_lines' => $this->ids('l'),
            'start_items' => $this->ids('s'),
            'reason' => $this->reason,
        ];
    }

    /** @return list<array{0: string, 1: string}> name and value of each hidden field, under a name when the form holds several matches */
    public function hidden(string $under = ''): array
    {
        $name = static fn (string $field): string => $under === '' ? $field : "{$under}[{$field}]";

        return [
            [$name('key'), $this->key],
            ...array_map(static fn (int $id, ?int $attempt): array => [$name('bank').'[]', "{$id}:{$attempt}"], array_keys($this->bank), $this->bank),
            ...array_map(static fn (string $token): array => [$name('books').'[]', $token], $this->books),
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $given): array
    {
        return array_map(static fn (mixed $one): string => is_string($one) ? $one : '', is_array($given) ? array_values($given) : []);
    }
}
