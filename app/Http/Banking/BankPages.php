<?php

namespace App\Http\Banking;

use App\Banking\BankBalance;
use App\Banking\BankWords;
use App\Banking\MoneyItem;
use App\Banking\StatementIntake;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the Bank pages say in common (mockups/books-0.9): the tabs, a line's
 * direction in words, a balance as its statement prints it, an import's name,
 * how a match was made, and what a line in the books is called and where it
 * opens. No rule lives here.
 */
final class BankPages
{
    /** Bank's tabs, in the order of the mockups' answer 10. */
    public const TABS = [
        'bank' => 'Accounts',
        'bank.deposits' => 'Deposits',
        'bank.imports' => 'Imports',
        'bank.rules' => 'Rules',
    ];

    /** The upload limits a statement file meets, said in the form. */
    private const FORM_LIMIT = StatementIntake::MAX_BYTES;

    public static function isCard(LedgerAccount $account): bool
    {
        return $account->subtype === 'credit_card';
    }

    /** "1010 Checking" */
    public static function account(LedgerAccount $account): string
    {
        return "{$account->code} {$account->name}";
    }

    /** Which way an amount with the ledger's sign goes, in the words of the account's own statement. */
    public static function direction(LedgerAccount $account, int $minor): string
    {
        return self::isCard($account) ? ($minor < 0 ? 'charge' : 'paid or refunded') : ($minor < 0 ? 'money out' : 'money in');
    }

    /** "5,747.65", "125.00 owed": BankBalance::words() for a cell, with no symbol. */
    public static function balance(LedgerAccount $account, int $minor): string
    {
        return match (true) {
            ! self::isCard($account) => Settling::plain($minor),
            $minor > 0 => Settling::plain($minor).' owed to you',
            default => Settling::plain(-$minor).' owed',
        };
    }

    /** "$5,747.65", "−$20.00", "$125.00 owed": a balance in a sentence. */
    public static function balanceWords(LedgerAccount $account, int $minor): string
    {
        return self::isCard($account) ? BankBalance::words($account, $minor) : Settling::words($minor);
    }

    /** The bank's words for a line, a long number by its last four; its memo where it gave no other words. */
    public static function words(BankLine $line): string
    {
        return self::shown($line->description, $line->memo);
    }

    /**
     * Bank lines as the bank's side of a match draws them (bank.partials.side).
     *
     * @param  iterable<BankLine>  $lines
     * @return list<array{0: string, 1: string, 2: int, 3: null, 4: string|null}>
     */
    public static function side(iterable $lines): array
    {
        $side = [];

        foreach ($lines as $line) {
            $side[] = [self::words($line), Dates::plain($line->line_date), $line->amount_minor, null, $line->check_number];
        }

        return $side;
    }

    /** ", the bank's line of August 2, 2027, −850.00": which line a button is for, said to who can't see it beside it. */
    public static function which(BankLine ...$lines): string
    {
        return ', the bank\'s '.(count($lines) === 1 ? 'line' : 'lines').' of '.implode(' and ', array_map(static fn (BankLine $line): string => Dates::words(Dates::plain($line->line_date)).', '.Settling::plain($line->amount_minor), $lines));
    }

    public static function shown(string $description, ?string $memo = null): string
    {
        $words = trim($description) === '' ? trim((string) $memo) : $description;

        return $words === '' ? 'No words from the bank' : BankWords::shown($words);
    }

    /** "Check 1205" to stand under the bank's words, or null when they name that number themselves. */
    public static function checkBeside(?string $number, string $words): ?string
    {
        return $number === null || str_contains($words, $number) ? null : "Check {$number}";
    }

    /** Whether the bank's own number for a line, or its words, name a check or a reference: said, never chosen for the person. */
    public static function namesTheNumber(BankLine $line, ?string $reference): bool
    {
        return $reference !== null && strlen($reference) > 2
            && ($line->check_number === $reference || preg_match('/(?<!\d)'.preg_quote($reference, '/').'(?!\d)/', (string) $line->description) === 1);
    }

    /** "checking-aug-a.csv", or "Typed by hand" for lines no file held. */
    public static function importName(BankImport $import): string
    {
        return $import->file_name ?? 'Typed by hand';
    }

    /** How a match came to be. */
    public static function how(BankMatch $match): string
    {
        return match ($match->made) {
            'recorded' => $match->rule_id === null ? 'Recorded from the line' : 'Recorded from the line, as a rule suggested',
            'returned' => 'The bank returned the payment',
            default => 'Matched',
        };
    }

    /**
     * What each line in the books is called, where it opens, and its words: "Expense 28", a void as "Void of Payment 17",
     * an entry of its own by its number (its memo without the name it often starts with), and an old item of the bank start, which has no page.
     *
     * @param  list<MoneyItem>  $items
     * @return array<int, array{name: string, url: string|null, words: string, date: string, amount: int}> by the item's place in the list
     */
    public static function inTheBooks(array $items): array
    {
        $entries = array_filter(array_map(static fn (MoneyItem $item): ?LedgerEntry => $item->line?->entry, $items));
        $sources = app(EntrySources::class)->describe($entries);

        return array_map(static function (MoneyItem $item) use ($sources): array {
            $entry = $item->line?->entry;
            $source = $entry === null ? null : $sources[$entry->id] ?? null;

            $name = match (true) {
                $entry === null => $item->words(),
                $source === null => $entry->number,
                default => trim("{$source['before']} {$source['name']}"),
            };

            return [
                'name' => $name,
                'url' => $entry === null ? null : $source['url'] ?? route('journal.entry', $entry),
                'words' => $entry === null ? 'Older than the books' : Str::after((string) $entry->memo, "{$name}, "),
                'date' => $item->date,
                'amount' => $item->amountMinor,
            ];
        }, $items);
    }

    /**
     * The same for every row of a list at once, so that a long list asks the books once.
     *
     * @param  list<array{books: list<MoneyItem>}>  $rows
     * @return list<list<array{name: string, url: string|null, words: string, date: string, amount: int}>>
     */
    public static function inTheBooksOfEach(array $rows): array
    {
        $all = self::inTheBooks(array_merge(...array_column($rows, 'books')));
        $each = [];

        foreach ($rows as $row) {
            $each[] = array_splice($all, 0, count($row['books']));
        }

        return $each;
    }

    /**
     * People's names, for "by".
     *
     * @param  iterable<int|null>  $ids
     * @return array<int, string>
     */
    public static function names(iterable $ids): array
    {
        $ids = array_values(array_unique(array_filter([...$ids])));

        return $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->map(static fn (mixed $name): string => (string) $name)->all();
    }

    /** "Up to 5 MB and 20,000 lines.", and what this server takes when PHP is set to less. */
    public static function limits(): string
    {
        $php = (int) UploadedFile::getMaxFilesize();
        $lines = number_format(StatementIntake::MAX_LINES);

        return $php >= self::FORM_LIMIT
            ? "Up to 5 MB and {$lines} lines."
            : sprintf('Up to %s and %s lines: a statement can be 5 MB, but PHP on this server is set to take less (upload_max_filesize and post_max_size).', Figures::fileSize($php), $lines);
    }
}
