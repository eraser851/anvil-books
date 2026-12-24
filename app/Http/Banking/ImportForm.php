<?php

namespace App\Http\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\CsvReading;
use Anvil\Platform\Statements\Csv\DateFormat;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Http\Books\Problems;
use App\Invoicing\RequestKeys;
use Illuminate\Http\Request;

/**
 * The answers about a statement file as its pages carry them from step to
 * step (mockups/books-0.9, "A statement file"): which of the file's accounts,
 * the CSV columns by their numbers, how purchases are written, and the ticks
 * of the check page. They travel in the forms alone: between two steps the
 * server keeps the file (App\Banking\WaitingFiles) and none of the answers.
 *
 * The check page may draw hundreds of boxes, and PHP drops what passes its
 * max_input_vars without a word. So the page says which new lines it drew
 * ("1-7,9") and ends with a field of its own: a form that comes without it
 * was cut, and nothing is brought in by it.
 */
final class ImportForm
{
    /** The columns page's lists: a column's number from 1, or the answer itself for how, format and mark. */
    public const COLUMNS = ['date', 'format', 'description', 'how', 'amount', 'out', 'in', 'mark', 'check', 'balance', 'memo'];

    public const ONE = 'one';

    public const TWO = 'two';

    /** How each date format is said on the page. */
    public const FORMATS = [
        DateFormat::MonthDayYear->value => 'Month, day, year',
        DateFormat::DayMonthYear->value => 'Day, month, year',
        DateFormat::YearMonthDay->value => 'Year, month, day',
        DateFormat::MonthDayShortYear->value => 'Month, day, two-digit year',
        DateFormat::DayMonthShortYear->value => 'Day, month, two-digit year',
        DateFormat::Compact->value => 'Eight digits, year first',
        DateFormat::Named->value => 'With the month\'s name',
    ];

    /**
     * @param  array<string, string>|null  $columns  by COLUMNS' names, or null when the page was not answered yet
     * @param  bool  $checked  whether the person said the columns are right
     * @param  string  $order  a date format chosen on the dates page, or ''
     * @param  bool|null  $turned  whether a purchase is written above zero, or null when not answered
     * @param  list<int>  $drawn  the new lines the check page drew
     * @param  list<int>  $in  the new lines ticked
     * @param  list<int>  $alike  the look-alikes ticked
     * @param  array<int, int>  $anyway  lines already here ticked, with how many the page saw
     * @param  bool  $whole  whether the check page's form arrived to its end
     */
    private function __construct(
        public readonly string $key,
        public readonly ?int $which = null,
        public readonly ?array $columns = null,
        public readonly bool $checked = false,
        public readonly string $order = '',
        public readonly ?bool $turned = null,
        public readonly array $drawn = [],
        public readonly array $in = [],
        public readonly array $alike = [],
        public readonly array $anyway = [],
        public readonly bool $whole = false,
    ) {}

    public static function blank(): self
    {
        return new self(RequestKeys::make());
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $number = static fn (mixed $value): ?int => is_string($value) && preg_match('/\A[1-9]\d{0,5}\z/', $value) === 1 ? (int) $value : null;
        $numbers = static fn (mixed $value): array => array_values(array_unique(array_filter(array_map($number, is_array($value) ? $value : []))));
        $key = $text($request->input('key'));
        $given = $request->input('col');
        $columns = null;
        $anyway = [];

        if (is_array($given)) {
            foreach (self::COLUMNS as $name) {
                $columns[$name] = $text($given[$name] ?? '');
            }
        }

        foreach (is_array($request->input('anyway')) ? $request->input('anyway') : [] as $line => $held) {
            if (is_int($line) && $line > 0 && is_string($held) && preg_match('/\A\d{1,6}\z/', $held) === 1) {
                $anyway[$line] = (int) $held;
            }
        }

        $order = $text($request->input('order'));

        return new self(
            preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
            $number($request->input('which')),
            $columns,
            $request->input('checked') === '1' || $request->input('action') === 'columns',
            isset(self::FORMATS[$order]) ? $order : '',
            match ($request->input('signs')) {
                'plus' => true, 'minus' => false, default => null,
            },
            self::unpacked($text($request->input('drawn'))), $numbers($request->input('in')), $numbers($request->input('alike')), $anyway,
            $request->input('end') === '1',
        );
    }

    /** The same answers, but the one about signs, to be asked again. */
    public function askingSigns(): self
    {
        return new self($this->key, $this->which, $this->columns, $this->checked, $this->order);
    }

    /** What the person ticked and unticked. */
    public function ticks(): ImportTicks
    {
        return new ImportTicks(array_values(array_diff($this->drawn, $this->in)), $this->alike, $this->anyway);
    }

    /** The lists of the columns page as they stand: what was chosen, or else what the file was read by. @return array<string, string> */
    public function shownColumns(CsvReading $csv): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        $read = $csv->columns;
        $place = array_flip($read->headings);
        $number = static fn (?string $heading): string => $heading === null ? '' : (string) ($place[$heading] + 1);

        return [
            'date' => $number($read->date), 'format' => $this->order !== '' ? $this->order : (string) $read->dateFormat?->value, 'description' => $number($read->description),
            'how' => $read->out !== null || $read->in !== null ? self::TWO : self::ONE,
            'amount' => $number($read->amount), 'out' => $number($read->out), 'in' => $number($read->in), 'mark' => $read->decimalMark ?? '.',
            'check' => $number($read->checkNumber), 'balance' => $number($read->balance), 'memo' => $number($read->memo),
        ];
    }

    /**
     * The columns as the reader takes them, or null with a problem on each list that is not answered, or whose answer
     * can't be right by the file's first rows: a wrong column is said here, where it can be changed, before the whole
     * file is read by it.
     */
    public function answers(CsvReading $csv, Problems $problems): ?CsvAnswers
    {
        $shown = $this->shownColumns($csv);
        $headings = $csv->columns->headings;
        $two = $shown['how'] === self::TWO;
        $heading = static fn (string $name): ?string => ctype_digit($shown[$name]) ? $headings[(int) $shown[$name] - 1] ?? null : null;
        $wanted = ['date' => 'the column of the dates', 'description' => 'the column of the bank\'s words', ...($two ? ['out' => 'the column of money out', 'in' => 'the column of money in'] : ['amount' => 'the column of the amounts'])];
        $format = DateFormat::tryFrom($shown['format']);

        foreach ($wanted as $name => $what) {
            if ($heading($name) === null) {
                $problems->add("Choose {$what}.", "c-{$name}");
            }
        }

        if ($format === null) {
            $problems->add('Choose how the dates are written.', 'c-format');
        }

        if (! in_array($shown['mark'], ['.', ','], true)) {
            $problems->add('Choose what stands before the cents.', 'c-mark');
        }

        if ($two && $heading('out') !== null && $heading('out') === $heading('in')) {
            $problems->add('Money out and money in are two columns. Choose another for one of them, or "One column".', 'c-in');
        }

        if ($problems->any()) {
            return null;
        }

        $answers = new CsvAnswers(
            $headings, $csv->columns->hasHeadings, $heading('date'), $format, $heading('description'),
            $two ? null : $heading('amount'), $two ? $heading('out') : null, $two ? $heading('in') : null, $shown['mark'],
            $heading('memo'), $heading('check'), $heading('balance'),
        );
        self::tryFirstRows($answers, $csv, $problems);

        return $problems->any() ? null : $answers;
    }

    public function choices(?CsvAnswers $answers): ImportChoices
    {
        return new ImportChoices($this->which, $answers, $this->turned);
    }

    /**
     * The answers so far as hidden fields, for the next step's form.
     *
     * @param  list<string>  $without  the names of those the form asks itself
     * @return array<string, string>
     */
    public function hidden(array $without = []): array
    {
        $fields = ['key' => $this->key, 'which' => (string) $this->which, 'signs' => $this->turned === null ? '' : ($this->turned ? 'plus' : 'minus'), 'checked' => $this->checked ? '1' : ''];

        foreach (in_array('col', $without, true) ? [] : $this->columns ?? [] as $name => $value) {
            $fields["col[{$name}]"] = $value;
        }

        return array_filter(array_diff_key($fields, array_flip($without)), static fn (string $value): bool => $value !== '');
    }

    /** "1-7,9" for 1 to 7 and 9. @param list<int> $numbers */
    public static function packed(array $numbers): string
    {
        sort($numbers);
        $runs = [];

        foreach ($numbers as $number) {
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last][1] === $number - 1) {
                $runs[$last][1] = $number;
            } else {
                $runs[] = [$number, $number];
            }
        }

        return implode(',', array_map(static fn (array $run): string => $run[0] === $run[1] ? (string) $run[0] : "{$run[0]}-{$run[1]}", $runs));
    }

    /** @return list<int> */
    private static function unpacked(string $packed): array
    {
        $numbers = [];

        foreach (preg_match('/\A\d{1,5}(-\d{1,5})?(,\d{1,5}(-\d{1,5})?)*\z/', $packed) === 1 ? explode(',', $packed) : [] as $run) {
            [$from, $to] = [...explode('-', $run), $run];
            $numbers += array_fill_keys(range((int) $from, max((int) $from, (int) $to)), true);
        }

        return array_keys($numbers);
    }

    /** Try what differs from the reading at hand on the file's first rows. A cell left empty says nothing. */
    private static function tryFirstRows(CsvAnswers $answers, CsvReading $csv, Problems $problems): void
    {
        $read = $csv->columns;
        $place = array_flip($answers->headings);
        $cell = static fn (array $row, ?string $heading): string => $heading === null ? '' : trim((string) ($row[$place[$heading]] ?? ''));
        $amounts = array_filter(['amount' => $answers->amount, 'out' => $answers->out, 'in' => $answers->in]);
        $sameDates = [$answers->date, $answers->dateFormat] === [$read->date, $read->dateFormat];
        $sameAmounts = [$answers->amount, $answers->out, $answers->in, $answers->decimalMark] === [$read->amount, $read->out, $read->in, $read->decimalMark];

        foreach ($csv->firstRows as $line => $row) {
            $date = $cell($row, $answers->date);

            if (! $sameDates && $date !== '' && $answers->dateFormat?->read($date) === null && $problems->field('c-format') === null && $problems->field('c-date') === null) {
                $problems->add("Line {$line} of the file has \"".BankPages::shown($date).'" where you chose the date, which can\'t be read that way.', DateFormat::anyReads($date) ? 'c-format' : 'c-date');
            }

            foreach ($sameAmounts ? [] : $amounts as $name => $heading) {
                $amount = $cell($row, $heading);

                if ($amount === '' || $problems->field("c-{$name}") !== null) {
                    continue;
                }

                if (preg_match('/\A[\p{Sc}\p{Zs}()+\-\x{2212}.,\'\d]*\d[\p{Sc}\p{Zs}()+\-\x{2212}.,\'\d]*(CR|DR)?\z/iu', $amount) !== 1) {
                    $problems->add("Line {$line} of the file has \"".BankPages::shown($amount).'" where you chose the amount, which is not one.', "c-{$name}");
                } elseif (preg_match($answers->decimalMark === '.' ? '/,\d{2}\D*\z/' : '/\.\d{2}\D*\z/', $amount) === 1 && $problems->field('c-mark') === null) {
                    $problems->add("Line {$line} of the file has \"{$amount}\": its cents stand after a ".($answers->decimalMark === '.' ? 'comma.' : 'point.'), 'c-mark');
                }
            }

            if (! $sameAmounts && $answers->out !== null && $cell($row, $answers->out) === '' && $cell($row, $answers->in) === '' && $problems->field('c-out') === null && $problems->field('c-in') === null) {
                $problems->add("Line {$line} of the file has nothing in either of the two columns you chose for its amount.", 'c-out');
            }
        }
    }
}
