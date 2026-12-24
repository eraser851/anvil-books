<?php

namespace Tests\Support;

use App\Banking\BankMatches;
use App\Banking\BankMatchReading;
use App\Banking\BankSuggestions;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Banking\SuggestedLine;
use App\Banking\SuggestedMatch;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankStartItem;
use App\Models\LedgerLine;
use Closure;

/**
 * Short ways to bring in bank lines and to match them with what is in the
 * books (App\Banking\BankMatches), on the small books of RecordsExpenses, and
 * to read what is suggested in few words.
 */
trait MatchesBankLines
{
    use ImportsBankFiles;

    /**
     * Bring in lines of an account as a CSV file, one that looks like another line here ticked.
     *
     * @param  list<array{0: string, 1: int, 2?: string, 3?: string}>  $lines  date, cents, words, check number
     * @return list<BankLine> in the order given
     */
    protected function bankLines(array $lines, string $code = '1010'): array
    {
        $lines = array_map(static fn (array $line): array => $line + [2 => 'LINE'], $lines);
        $import = $this->importFile($code, $this->csvFile($lines), choices: new ImportChoices(columns: $this->columns(), signsTurned: false), ticks: new ImportTicks(ticked: range(1, count($lines))))->import;
        $this->assertSame(count($lines), $import?->lines()->count(), 'every line comes in');

        return array_values($import->lines()->orderBy('id')->get()->all());
    }

    /**
     * A match's form, with each bank line's attempt as it is now.
     *
     * @param  list<BankLine>  $bank
     * @param  list<LedgerLine|BankStartItem>  $books
     * @return array<string, mixed>
     */
    protected function matchForm(array $bank, array $books = [], string $code = '1010'): array
    {
        $attempts = app(BankMatchReading::class)->attempts(array_map(static fn (BankLine $line): int => $line->id, $bank));
        $ids = static fn (string $class): array => array_values(array_map(static fn ($line): int => $line->id, array_filter($books, static fn ($line): bool => $line instanceof $class)));

        return [
            'account_id' => $this->accountId($code),
            'bank_lines' => array_map(static fn (BankLine $line): array => ['id' => $line->id, 'attempt' => $attempts[$line->id] ?? 0], $bank),
            'ledger_lines' => $ids(LedgerLine::class),
            'start_items' => $ids(BankStartItem::class),
        ];
    }

    /** @param array<string, mixed> $form */
    protected function makeMatch(array $form, ?string $key = null): BankMatch
    {
        return app(BankMatches::class)->make($form, md5($key ?? 'match '.random_int(0, PHP_INT_MAX)));
    }

    /**
     * The write is refused for exactly these reasons and changes nothing.
     *
     * @param  list<string>  $reasons
     */
    protected function assertChangesNothing(array $reasons, Closure $write, string $says = ''): void
    {
        $before = $this->digestOfTheBank();

        try {
            $write();
            $this->fail('It was not refused: '.implode(', ', $reasons));
        } catch (Refused $refused) {
            $this->assertSame($reasons, $refused->reasons(), $refused->getMessage());
            $this->assertStringContainsString($says, $refused->getMessage());
        }

        $this->assertSame($before, $this->digestOfTheBank(), implode(', ', $reasons).' changes nothing');
    }

    /**
     * What is suggested for each bank line of the account, by its id: each answer as [bank lines, money lines, start
     * items, why, whether it is the only one].
     *
     * @return array<int, list<array{list<int>, list<int>, list<int>, string, bool}>>
     */
    protected function suggested(string $code = '1010'): array
    {
        $told = [];

        foreach (app(BankSuggestions::class)->read($this->accountId($code))->lines as $line) {
            $told[$line->bankLineId] = array_map(static fn (SuggestedMatch $match): array => [$match->bankLineIds, $match->ledgerLineIds, $match->startItemIds, $match->reason->value, $match->only], $line->answers);
        }

        return $told;
    }

    protected function suggestedLine(BankLine $line, string $code = '1010'): SuggestedLine
    {
        return collect(app(BankSuggestions::class)->read($this->accountId($code))->lines)->firstOrFail(static fn (SuggestedLine $suggested): bool => $suggested->bankLineId === $line->id);
    }
}
