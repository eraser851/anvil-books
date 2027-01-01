<?php

namespace App\History;

use Anvil\Core\Clock;
use App\Banking\BankBalance;
use App\Banking\BankWords;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Models\LedgerAccount;

/**
 * The values of a record, before or after, read one at a time and as words.
 *
 * What is read is marked as told, and what is there and was never read can be
 * asked for (untold()): so a value nobody gave words to is noticed, by a test
 * and on the page, and is never shown as it is stored. A value of another kind
 * than is asked for gives nothing and stays untold.
 */
final class Values
{
    private const METHODS = ['check' => 'Check', 'debit_card' => 'Debit card', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'other' => 'Other'];

    /** @var array<string, true> */
    private array $told = [];

    /** @var array<string, list<self>> */
    private array $each = [];

    /** @param  array<string, mixed>  $values */
    public function __construct(private readonly array $values, public readonly Names $names) {}

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->values));
    }

    /** The value as it is stored, to compare it with another: not for showing. */
    public function raw(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    /** What was recorded and is not shown, on purpose: an internal number, a version, a digest. */
    public function leave(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->told[$key] = true;
        }
    }

    public function text(string $key): string
    {
        $value = $this->raw($key);

        if (! is_string($value) && ! is_int($value)) {
            return '';
        }

        $this->leave($key);

        return self::withoutDigests((string) $value);
    }

    /** The bank's words, or what is looked for in them: a long number by its last four, as every page of the bank shows it. */
    public function bankText(string $key): string
    {
        return BankWords::shown($this->text($key));
    }

    public function whole(string $key): ?int
    {
        $value = $this->raw($key);

        if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1)) {
            return null;
        }

        $this->leave($key);

        return (int) $value;
    }

    /** "$1,000.00", or nothing; also nothing for zero, when asked. */
    public function money(string $key, bool $zero = true): string
    {
        $minor = $this->whole($key);

        return $minor === null || ($minor === 0 && ! $zero) ? '' : Settling::words($minor);
    }

    /** "March 10, 2028" */
    public function date(string $key): string
    {
        $value = $this->raw($key);
        $date = is_string($value) ? Dates::plain($value) : '';

        if (! Dates::isDate($date)) {
            return '';
        }

        $this->leave($key);

        return Dates::words($date);
    }

    /** The day of a stored moment, on the business's own clock. */
    public function dayOf(string $key): string
    {
        $value = $this->raw($key);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) !== 1 || ! Dates::isDate(substr($value, 0, 10))) {
            return '';
        }

        $this->leave($key);

        return Figures::words(Clock::local($value)->format('Y-m-d'));
    }

    public function yesOrNo(string $key): string
    {
        $value = $this->raw($key);

        if (! is_bool($value)) {
            return '';
        }

        $this->leave($key);

        return $value ? 'Yes' : 'No';
    }

    /** "Yes", or nothing where it is not so. */
    public function yes(string $key): string
    {
        return $this->yesOrNo($key) === 'Yes' ? 'Yes' : '';
    }

    /** "2", "1.5": without zeros at the end. */
    public function quantity(string $key): string
    {
        $value = $this->raw($key);
        $value = is_int($value) ? (string) $value : $value;

        if (! is_string($value) || preg_match('/^-?\d{1,18}(\.\d{1,8})?$/', $value) !== 1) {
            return '';
        }

        $this->leave($key);

        return self::withoutZeros($value);
    }

    /** "8.25%" */
    public function rate(string $key): string
    {
        $millionths = $this->whole($key);

        return $millionths === null ? '' : self::percent($millionths);
    }

    /** "12 days": payment terms. */
    public function days(string $key): string
    {
        $days = $this->whole($key);

        return $days === null ? '' : Figures::count($days, 'day', 'days');
    }

    /** The words of a key that is one of a few. @param  array<string, string>  $words */
    public function oneOf(string $key, array $words): string
    {
        $value = $this->raw($key);

        if (! is_string($value) || ! isset($words[$value])) {
            return '';
        }

        $this->leave($key);

        return $words[$value];
    }

    public function contact(string $key): string
    {
        return $this->named($key, 'contact', static fn (object $contact): string => (string) $contact->name);
    }

    /** "1010 Checking" */
    public function account(string $key): string
    {
        return $this->named($key, 'account', self::accountName(...));
    }

    /** An item can be deleted once no line names it any more; a change that had it still says there was one. */
    public function item(string $key): string
    {
        $name = $this->named($key, 'item', static fn (object $item): string => (string) $item->name);

        return $name === '' && $this->whole($key) !== null ? 'An item since deleted' : $name;
    }

    /** "$5,747.65" in a bank account, "$164.20 owed" on a card: a balance as the pages of the bank say it. */
    public function balance(string $key, string $accountKey): string
    {
        $minor = $this->whole($key);
        $account = $this->names->get('account', $this->whole($accountKey));

        return match (true) {
            $minor === null => '',
            $account?->subtype === 'credit_card' => BankBalance::words((new LedgerAccount)->forceFill(['subtype' => 'credit_card']), $minor),
            default => Settling::words($minor),
        };
    }

    /** "Check 50817", "Cash": the method and its reference. */
    public function how(): string
    {
        return trim($this->oneOf('method', self::METHODS).' '.$this->text('reference'));
    }

    public function method(string $key = 'method'): string
    {
        return $this->oneOf($key, self::METHODS);
    }

    /**
     * The values of each thing in a list (the invoices a payment paid, the lines of a draft).
     *
     * @return list<self>
     */
    public function each(string $key): array
    {
        $value = $this->raw($key);

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, is_array(...)) !== $value) {
            return [];
        }

        return $this->each[$key] ??= array_map(fn (array $of): self => new self($of, $this->names), $value);
    }

    /** The values inside a value (a year's checklist), or null when there are none. */
    public function inside(string $key): ?self
    {
        $value = $this->raw($key);

        return is_array($value) && $value !== [] && ! array_is_list($value) ? ($this->each[$key] ??= [new self($value, $this->names)])[0] : null;
    }

    /**
     * Each of a list on one line: "Bill 3: $265.60; Bill 4: $96.25".
     *
     * @param  \Closure(self): string  $say
     */
    public function joined(string $key, \Closure $say, string $between = '; '): string
    {
        return implode($between, array_filter(array_map($say, $this->each($key)), static fn (string $said): bool => $said !== ''));
    }

    /** How many a list of ids holds. */
    public function count(string $key): ?int
    {
        $value = $this->raw($key);

        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $this->leave($key);

        return count($value);
    }

    /** @return list<int> */
    public function ids(string $key): array
    {
        return $this->count($key) === null ? [] : array_values(array_filter((array) $this->raw($key), is_int(...)));
    }

    /** @return list<string> what is there and was neither told nor left on purpose */
    public function untold(): array
    {
        $untold = [];

        foreach ($this->values as $key => $value) {
            if (isset($this->told[$key]) || $value === null || $value === [] || $value === '') {
                continue;
            }

            $inside = isset($this->each[$key]) ? array_merge(...array_map(static fn (self $of): array => $of->untold(), $this->each[$key])) : [''];

            foreach (array_unique($inside) as $of) {
                $untold[] = $of === '' ? (string) $key : "{$key}.{$of}";
            }
        }

        return $untold;
    }

    public static function accountName(object $account): string
    {
        return "{$account->code} {$account->name}";
    }

    public static function percent(int $millionths): string
    {
        return ($millionths < 0 ? '-' : '').self::withoutZeros(sprintf('%d.%04d', intdiv(abs($millionths), 10000), abs($millionths) % 10000)).'%';
    }

    /** The digest of a file or of a number is never shown, wherever it is written. */
    public static function withoutDigests(string $text): string
    {
        return (string) preg_replace('/(?<![0-9a-z])[0-9a-f]{64}(?![0-9a-z])/i', "\u{2026}", $text);
    }

    private static function withoutZeros(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /** @param  \Closure(object): string  $say */
    private function named(string $key, string $of, \Closure $say): string
    {
        $row = $this->names->get($of, $this->whole($key));

        return $row === null ? '' : $say($row);
    }
}
