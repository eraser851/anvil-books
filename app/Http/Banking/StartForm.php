<?php

namespace App\Http\Banking;

use App\Banking\BankBalance;
use App\Banking\BankStartReading;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * An account's bank start as typed (mockups/books-0.9, the bank start): the
 * date, the bank's balance as the statement prints it, the lines ticked as
 * outstanding, and items older than the books, as text. A card's balance is
 * typed as what is owed. Nothing is worked out in the browser: "Update the
 * sums", a new date and an old item added or taken away send the form back.
 */
final class StartForm
{
    /** More rows than a start may have, so that the service says when there are too many. */
    private const MOST_ROWS = 1100;

    /** Where each of the service's reasons belongs; "{n}" is an old item's number. The others are sentences of their own. */
    private const FIELDS = [
        Reasons::DATE_INVALID => 's-date',
        Reasons::START_DATE_IN_FUTURE => 's-date',
        Reasons::BEFORE_BOOKS_START => 's-date',
        Reasons::START_DOES_NOT_AGREE => 's-bank',
        Reasons::OLD_ITEM_DATE => 'o{n}-date',
        Reasons::TOO_LONG => 'o{n}-number',
        Reasons::ZERO_AMOUNT => 'o{n}-amount',
    ];

    /**
     * @param  list<int>  $ticked  ledger line ids
     * @param  list<array{date: string, number: string, amount: string}>  $rows  the old items
     * @param  bool  $everyMonth  whether the months before the newest are listed too
     * @param  int|null  $startAt  the old item (from 1) the form's focus starts on, after one was added or taken away
     */
    public function __construct(
        public readonly LedgerAccount $account,
        public readonly string $date,
        public readonly string $bank,
        public readonly array $ticked,
        public readonly array $rows,
        public readonly bool $everyMonth,
        public readonly string $key,
        public readonly ?int $startAt = null,
    ) {}

    public static function blank(LedgerAccount $account, string $date): self
    {
        return new self($account, $date, '', [], [], false, RequestKeys::make());
    }

    public static function fromRequest(Request $request, LedgerAccount $account): self
    {
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $ticked = $request->input('out');
        $given = $request->input('old');
        $rows = [];

        if (is_array($given)) {
            ksort($given);

            foreach (array_slice($given, 0, self::MOST_ROWS) as $row) {
                $row = is_array($row) ? $row : [];
                $rows[] = ['date' => $text($row['date'] ?? ''), 'number' => $text($row['number'] ?? ''), 'amount' => $text($row['amount'] ?? '')];
            }
        }

        $key = $text($request->input('key'));

        return new self(
            $account, $text($request->input('date')), $text($request->input('bank')),
            array_values(array_unique(array_map(intval(...), array_filter(is_array($ticked) ? $ticked : [], static fn (mixed $id): bool => is_string($id) && ctype_digit($id))))),
            $rows, $request->input('months') === 'all',
            preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
        );
    }

    public function withRow(): self
    {
        return $this->with([...$this->rows, ['date' => '', 'number' => '', 'amount' => '']], count($this->rows) + 1);
    }

    /** The same form without old item $number (from 1). */
    public function withoutRow(int $number): self
    {
        $rows = $this->rows;
        unset($rows[$number - 1]);

        return $this->with(array_values($rows), $rows === [] ? null : max(1, min($number, count($rows))));
    }

    public function withEveryMonth(): self
    {
        return new self($this->account, $this->date, $this->bank, $this->ticked, $this->rows, true, $this->key);
    }

    /** @param list<array{date: string, number: string, amount: string}> $rows */
    private function with(array $rows, ?int $startAt): self
    {
        return new self($this->account, $this->date, $this->bank, $this->ticked, $rows, $this->everyMonth, $this->key, $startAt);
    }

    /**
     * The fields as BankStarts::give() takes them. An amount that can't be read is a problem on its field.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        $bank = Settling::amount($this->bank, $problems, 's-bank', 'the bank\'s balance');
        $old = [];

        foreach ($this->rows as $index => $row) {
            $n = $index + 1;
            $old[] = ['date' => $row['date'], 'number' => $row['number'], 'amount_minor' => Settling::amount($row['amount'], $problems, "o{$n}-amount", "old item {$n}'s amount")];
        }

        return [
            'account_id' => $this->account->id,
            'start_date' => $this->date,
            'bank_minor' => $bank === null ? null : BankBalance::stored($bank, BankPages::isCard($this->account)),
            'outstanding' => $this->ticked,
            'old_items' => $old,
        ];
    }

    /**
     * The service's refusals, each on its field; an amount the form could not read is said once.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function refused(array $refusals, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $field = $refusal->line === null
                ? (in_array($refusal->reason, [Reasons::AMOUNT_INVALID, Reasons::AMOUNT_TOO_LARGE], true) ? 's-bank' : self::FIELDS[$refusal->reason] ?? null)
                : str_replace('{n}', (string) $refusal->line, self::FIELDS[$refusal->reason] ?? 'o{n}-amount');

            if ($field === null || $problems->field($field) === null) {
                $problems->add($refusal->sentence, $field);
            }
        }
    }

    /**
     * What may be ticked: the account's lines up to the date, newest first, of the newest month alone unless all were
     * asked for or one of an earlier month is ticked.
     *
     * @return array{lines: Collection<int, LedgerLine>, earlier: string|null} the lines, and the last day of the months left out, or null
     */
    public function lines(): array
    {
        if (! Dates::isDate($this->date)) {
            return ['lines' => new Collection, 'earlier' => null];
        }

        $lines = static fn (self $form) => BankStartReading::linesWhenGiven($form->account->id, $form->date, (int) LedgerEntry::query()->max('id'));
        $newest = $lines($this)->max('entry_date');
        $month = $newest === null ? null : substr(Dates::plain((string) $newest), 0, 8).'01';
        $all = $this->everyMonth || $month === null || $lines($this)->whereIn('id', $this->ticked)->where('entry_date', '<', $month)->exists();
        $before = $all || $month === null ? null : $lines($this)->where('entry_date', '<', $month)->max('entry_date');

        return [
            'lines' => $lines($this)->with('entry')->when(! $all, static fn ($query) => $query->where('entry_date', '>=', $month))->orderBy('entry_date')->orderBy('id')->get(),
            'earlier' => $before === null ? null : Dates::plain((string) $before),
        ];
    }
}
