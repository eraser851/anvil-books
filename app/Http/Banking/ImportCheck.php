<?php

namespace App\Http\Banking;

use Anvil\Core\Clock;
use App\Banking\ImportPreview;
use App\Banking\IncomingLine;
use App\Banking\LineGroup;
use App\Banking\SortedLine;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\LedgerAccount;

/**
 * A file's lines as the check page draws them (mockups/books-0.9, "The check
 * page"): the five groups in the order of the mockups' answer 11, each cut to
 * what a page and a form can hold, and what stands beside a look-alike. How a
 * line is sorted is App\Banking\BankLineReading's.
 *
 * A long file draws the first lines of a group and says what becomes of the
 * rest: a new line comes in, any other stays out.
 */
final class ImportCheck
{
    /** The page's order (answer 11): the two groups that may need an answer first. */
    public const ORDER = [LineGroup::New, LineGroup::LooksAlike, LineGroup::AlreadyHere, LineGroup::BeforeStart, LineGroup::Reconciled];

    /** The most boxes drawn, all together well inside PHP's max_input_vars of 1,000; and lines without a box. */
    public const MOST = ['new' => 400, 'looks_alike' => 100, 'already_here' => 200, 'before_the_start' => 100, 'in_a_reconciled_statement' => 100];

    /** Lines already here shown before "Show the other". */
    public const SHOWN_FIRST = 4;

    /** @var array<string, list<SortedLine>> by the group's value, whole */
    public readonly array $groups;

    /** @var array<int, BankLine> the account's lines the look-alikes resemble */
    private readonly array $here;

    public function __construct(public readonly ImportPreview $preview, public readonly LedgerAccount $account)
    {
        $groups = [];

        foreach (self::ORDER as $group) {
            $groups[$group->value] = $preview->group($group);
        }

        $this->groups = $groups;
        $like = array_merge(...array_map(static fn (SortedLine $line): array => array_slice($line->like, 0, 3), $this->drawn(LineGroup::LooksAlike)));
        $this->here = $like === [] ? [] : BankLine::query()->with('import')->whereIn('id', $like)->get()->keyBy('id')->all();
    }

    /** @return list<SortedLine> the lines of a group the page draws */
    public function drawn(LineGroup $group): array
    {
        return array_slice($this->groups[$group->value], 0, self::MOST[$group->value]);
    }

    public function count(LineGroup $group): int
    {
        return count($this->groups[$group->value]);
    }

    /** How many lines of a group are left undrawn. */
    public function more(LineGroup $group): int
    {
        return $this->count($group) - count($this->drawn($group));
    }

    /** @return list<int> the numbers of a group's drawn lines */
    public function numbers(LineGroup $group): array
    {
        return array_map(static fn (SortedLine $line): int => $line->line->number, $this->drawn($group));
    }

    /** Nothing new, and nothing that might be. */
    public function nothingNew(): bool
    {
        return $this->groups['new'] === [] && $this->groups['looks_alike'] === [];
    }

    /** Every line resembles one already here: the same days in another format, most likely (answer 12). */
    public function allAlike(): bool
    {
        return $this->groups['looks_alike'] !== [] && $this->count(LineGroup::LooksAlike) === count($this->preview->lines);
    }

    /** Whether every look-alike came in from the other kind of file, as the same month in another format does. */
    public function otherFormat(): bool
    {
        $kinds = array_unique(array_map(static fn (BankLine $line): string => self::kind($line->import->format), $this->here));

        return $kinds !== [] && ! in_array(self::kind($this->preview->read->format), $kinds, true) && ! in_array('typed', $kinds, true);
    }

    /** @return array{0: string, 1: string}|null the first and last day of the file's lines */
    public function span(): ?array
    {
        $dates = array_map(static fn (SortedLine $line): string => $line->line->date, $this->preview->lines);

        return $dates === [] ? null : [min($dates), max($dates)];
    }

    /** @return list<BankLine> the lines already here that a line resembles */
    public function like(SortedLine $line): array
    {
        return array_values(array_filter(array_map(fn (int $id): ?BankLine => $this->here[$id] ?? null, $line->like)));
    }

    /** "typed by hand", "from checking-aug-a.csv" */
    public static function from(BankLine $line): string
    {
        return $line->import->file_name === null ? 'typed by hand' : "from {$line->import->file_name}";
    }

    /** What a look-alike shares with the line beside it, and what it does not. */
    public function note(SortedLine $line): string
    {
        $like = $this->like($line);
        $kinds = array_values(array_unique(array_map(static fn (BankLine $here): string => self::kind($here->import->format), $like)));
        $same = array_filter($like, static fn (BankLine $here): bool => IncomingLine::words($here->description) === IncomingLine::words($line->line->description)) !== [];
        $other = count($kinds) === 1 && $kinds[0] !== self::kind($this->preview->read->format) ? $kinds[0] : null;

        return match (true) {
            $other === 'typed' => 'Same date and amount; typed by hand. If it is the same line, leave it unticked.',
            $other !== null => 'Same date and amount; came in from '.($other === 'csv' ? 'a CSV file.' : 'an OFX or QFX file.'),
            $same => 'Same date and amount. If it is the same line, leave it unticked.',
            default => 'Same date and amount; other words. If it is the same line, leave it unticked.',
        };
    }

    /** @return list<string> a sentence for each new line whose bank id was used before, five at most */
    public function reusedIds(): array
    {
        $sentences = [];
        $named = static fn (SortedLine $line): string => sprintf('%s of %s, %s,', BankPages::shown($line->line->description, $line->line->memo), Dates::words($line->line->date), Settling::plain($line->line->amountMinor));

        foreach ($this->groups['new'] as $line) {
            if ($line->flag !== SortedLine::ID_USED_BEFORE || count($sentences) === 5) {
                continue;
            }

            $first = current(array_filter($this->preview->lines, static fn (SortedLine $other): bool => $other->line->number !== $line->line->number
                && $other->line->fitid !== null && $line->line->fitid !== null && mb_strtolower($other->line->fitid) === mb_strtolower($line->line->fitid)));
            $sentences[] = sprintf(
                '%s carries the id the bank gave %s. Their dates or amounts differ, so they are two lines.',
                $named($line),
                $first === false ? 'another line that is already here' : $named($first),
            );
        }

        return $sentences;
    }

    /** The day this very file was brought in before, by its fingerprint, or null. */
    public function importedBefore(): ?string
    {
        $file = $this->preview->file;
        $import = $file === null ? null : BankImport::query()->where('account_id', $this->account->id)->where('sha256', hash('sha256', $file->bytes))->whereDoesntHave('removal')->orderByDesc('id')->first();

        return $import === null ? null : Clock::local($import->imported_at)->format('Y-m-d');
    }

    /** @return list<string> what else the file holds that is not read, or not kept */
    public function notRead(): array
    {
        $left = $this->preview->read->leftOut;
        $zero = $this->preview->read->zeroLines;
        $say = static fn (int $count, string $one, string $many): ?string => match (true) {
            $count === 0 => null, $count === 1 => $one, default => sprintf($many, number_format($count)),
        };

        return array_values(array_filter([
            $say($zero, 'One line of the file is of 0.00. It moves no money and is left out.', '%s lines of the file are of 0.00. They move no money and are left out.'),
            $say($left['pending_lines'] ?? 0, 'One line is still pending at the bank and is left out: it comes in once the bank has posted it.', '%s lines are still pending at the bank and are left out: they come in once the bank has posted them.'),
            $say($left['investment_accounts'] ?? 0, 'The file also holds an investment account, which is not read.', 'The file also holds %s investment accounts, which are not read.'),
            $say($left['failed_statements'] ?? 0, 'The bank could not give one of the statements the file was to hold.', 'The bank could not give %s of the statements the file was to hold.'),
            $say($left['balances_not_read'] ?? 0, 'One balance in the balance column can\'t be read and is passed over.', '%s balances in the balance column can\'t be read and are passed over.'),
        ]));
    }

    private static function kind(string $format): string
    {
        return $format === 'qfx' ? 'ofx' : $format;
    }
}
