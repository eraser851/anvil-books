<?php

namespace App\Invoicing;

use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Invoice;
use App\Models\SalesTaxRate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sales tax rates (the invoicing plan's section F and V8, Settings › Sales
 * tax): one rate at a time per install, each with the date it starts. A
 * change of rate is a new row from its start date; an invoice takes the rate
 * in force on its issue date (the latest start date on or before it) and
 * keeps its own copy. An install that charges no sales tax has no rate.
 *
 * Fields: ['name' => string (up to 60), 'rate_millionths' => int (8% is
 * 80000), 'starts_on' => 'YYYY-MM-DD'].
 *
 * Refused, with nothing written: no name (name_required), a name too long
 * (too_long), a rate that is not 1 to 999,999 millionths (rate_invalid), a
 * date that is not a date (date_invalid), a start date another rate has
 * (rate_date_taken; also a unique key), and any add, change or removal that
 * would change the rate (its name or millionths) in force on a date an
 * invoice was issued (rate_used): an issued invoice's rate is history.
 *
 * Each write is one transaction and one history line. Each method joins the
 * caller's transaction when one is open.
 */
final class SalesTaxRates
{
    public const NAME_LIMIT = 60;

    public const MAX_RATE_MILLIONTHS = 999999;

    /** The rate in force on a date, or null when none has started by then. */
    public function inForceOn(string $date): ?SalesTaxRate
    {
        return SalesTaxRate::query()->where('starts_on', '<=', Dates::require($date))->orderByDesc('starts_on')->first();
    }

    /** @return list<SalesTaxRate> every rate, earliest start first */
    public function all(): array
    {
        return SalesTaxRate::query()->orderBy('starts_on')->get()->all();
    }

    /**
     * @param  array{name: string, rate_millionths: int, starts_on: string}  $fields
     *
     * @throws Refused nothing was written
     */
    public function add(array $fields): SalesTaxRate
    {
        return $this->guarded(function () use ($fields): SalesTaxRate {
            $values = self::normalised($fields, null);
            $this->refuse($values, null);
            $this->refuseIfUsed(fn () => $this->wouldBe([...$this->current(), ['id' => 0] + $values]));

            $rate = SalesTaxRate::query()->create($values);
            History::record(Action::TAX_RATE_ADDED, Action::SUBJECT_TAX_RATE, $rate->id, null, self::describe($rate));

            return $rate;
        });
    }

    /**
     * @param  array{name?: string, rate_millionths?: int, starts_on?: string}  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(SalesTaxRate|int $rate, array $fields): SalesTaxRate
    {
        return $this->guarded(function () use ($rate, $fields): SalesTaxRate {
            $rate = $this->find($rate);
            $before = self::describe($rate);
            $values = self::normalised($fields, $rate);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $rate;
            }

            $this->refuse($values, $rate);
            $this->refuseIfUsed(fn () => $this->wouldBe(array_map(
                static fn (array $row): array => $row['id'] === $rate->id ? ['id' => $rate->id] + $values : $row,
                $this->current(),
            )));

            $rate->fill($changed)->save();
            History::record(Action::TAX_RATE_CHANGED, Action::SUBJECT_TAX_RATE, $rate->id, array_intersect_key($before, $changed), array_intersect_key(self::describe($rate), $changed));

            return $rate;
        });
    }

    /**
     * Remove a rate entered by mistake. Refused when an invoice was issued
     * while it was in force.
     *
     * @throws Refused nothing was written
     */
    public function remove(SalesTaxRate|int $rate): void
    {
        $this->guarded(function () use ($rate): void {
            $rate = $this->find($rate);
            $this->refuseIfUsed(fn () => $this->wouldBe(array_values(array_filter($this->current(), static fn (array $row): bool => $row['id'] !== $rate->id))));

            $before = self::describe($rate);
            $id = $rate->id;
            $rate->delete();
            History::record(Action::TAX_RATE_REMOVED, Action::SUBJECT_TAX_RATE, $id, $before, null);
        });
    }

    /** @return array{name: string, rate_millionths: int, starts_on: string} */
    public static function describe(SalesTaxRate $rate): array
    {
        return [
            'name' => $rate->name,
            'rate_millionths' => (int) $rate->rate_millionths,
            'starts_on' => Dates::plain((string) $rate->starts_on),
        ];
    }

    /**
     * A transaction in which the rates and the issued invoices are read
     * locked, and the unique start date's refusal is named, not thrown raw.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(callable $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw Refused::because(Reasons::RATE_DATE_TAKEN);
        }
    }

    /** @return list<array{id: int, name: string, rate_millionths: int, starts_on: string}> the rates as they stand, locked */
    private function current(): array
    {
        return SalesTaxRate::query()->orderBy('id')->lockForUpdate()->get()
            ->map(static fn (SalesTaxRate $rate): array => ['id' => $rate->id] + self::describe($rate))
            ->all();
    }

    /**
     * Whether the rates, as they would be, give the same rate as now on every
     * date an invoice was issued.
     *
     * @param  list<array{id: int, name: string, rate_millionths: int, starts_on: string}>  $rates
     * @return list<string> the issue dates whose rate would change
     */
    private function wouldBe(array $rates): array
    {
        $now = $this->current();
        $dates = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->distinct()->orderBy('issue_date')->pluck('issue_date')
            ->map(static fn (mixed $date): string => Dates::plain((string) $date))->unique()->values()->all();

        $changed = [];

        foreach ($dates as $date) {
            if (self::rateOn($now, $date) !== self::rateOn($rates, $date)) {
                $changed[] = $date;
            }
        }

        return $changed;
    }

    /**
     * @param  callable(): list<string>  $datesChanged
     *
     * @throws Refused
     */
    private function refuseIfUsed(callable $datesChanged): void
    {
        $dates = $datesChanged();

        if ($dates !== []) {
            throw Refused::because(Reasons::RATE_USED, sprintf(
                'An invoice dated %s was issued at the rate in force then, so that rate can\'t change. Add a new rate from a later date instead.',
                Dates::words($dates[0]),
            ));
        }
    }

    /**
     * The name and rate in force on a date among these rates, as text, or null.
     *
     * @param  list<array{id: int, name: string, rate_millionths: int, starts_on: string}>  $rates
     */
    private static function rateOn(array $rates, string $date): ?string
    {
        $found = null;

        foreach ($rates as $rate) {
            if ($rate['starts_on'] <= $date && ($found === null || $rate['starts_on'] > $found['starts_on'])) {
                $found = $rate;
            }
        }

        return $found === null ? null : $found['name']."\n".$found['rate_millionths'];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{name: string, rate_millionths: mixed, starts_on: string}
     */
    private static function normalised(array $fields, ?SalesTaxRate $existing): array
    {
        return [
            'name' => array_key_exists('name', $fields) ? trim((string) $fields['name']) : (string) $existing?->name,
            'rate_millionths' => array_key_exists('rate_millionths', $fields) ? $fields['rate_millionths'] : $existing?->rate_millionths,
            'starts_on' => array_key_exists('starts_on', $fields) ? trim((string) $fields['starts_on']) : Dates::plain((string) $existing?->starts_on),
        ];
    }

    /**
     * @param  array{name: string, rate_millionths: mixed, starts_on: string}  $values
     *
     * @throws Refused
     */
    private function refuse(array $values, ?SalesTaxRate $existing): void
    {
        $refusals = [];

        if ($values['name'] === '') {
            $refusals[] = Refusal::of(Reasons::NAME_REQUIRED, 'Give the rate a name, such as "Sales tax".');
        } elseif (mb_strlen($values['name']) > self::NAME_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'A rate\'s name is at most '.self::NAME_LIMIT.' characters.');
        }

        $rate = $values['rate_millionths'];

        if (! is_int($rate) || $rate < 1 || $rate > self::MAX_RATE_MILLIONTHS) {
            $refusals[] = Refusal::of(Reasons::RATE_INVALID);
        }

        if (! Dates::isDate($values['starts_on'])) {
            $refusals[] = Refusal::of(Reasons::DATE_INVALID);
        } elseif (SalesTaxRate::query()->where('starts_on', $values['starts_on'])->when($existing !== null, static fn ($query) => $query->whereKeyNot($existing->id))->exists()) {
            $refusals[] = Refusal::of(Reasons::RATE_DATE_TAKEN, sprintf('Another sales tax rate starts on %s. One rate is in force at a time: change that one, or choose another date.', Dates::words($values['starts_on'])));
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    private function find(SalesTaxRate|int $rate): SalesTaxRate
    {
        return SalesTaxRate::query()->whereKey($rate instanceof SalesTaxRate ? $rate->id : $rate)->lockForUpdate()->firstOrFail();
    }
}
