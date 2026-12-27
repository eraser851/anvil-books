<?php

namespace App\Bills;

use App\Models\Contact;

/**
 * The bills plan's section F, "An expense that pays a bill": a bill is a cost
 * from the day it is recorded, so paying it as an expense would count the cost
 * twice. When an expense is recorded to a vendor that has open bills, by hand
 * or from the bank's line, the person is told what is open. It is a notice: it
 * stops nothing, and nothing is kept of it.
 *
 * An open bill is one dated on or before the expense's day with something owed
 * on it then and on every later day (BillSettlements::openBills()).
 *
 * WHOSE NAME IS IN THE BANK'S WORDS. While no vendor is chosen, the words of
 * the bank's line are looked through for one. A vendor fits when its whole
 * name is there, as whole words in their order; case, runs of spaces and
 * punctuation make no difference. When exactly one of all the vendors fits, it
 * is the one; when several do, the words do not say which, and nothing is said.
 *
 * It only reads, plainly.
 */
final class OpenBillNotices
{
    public function __construct(
        private readonly BillSettlements $settlements,
        private readonly PayablesSettings $settings,
    ) {}

    /** What a vendor is owed on a day, or null when no bill of its is open. */
    public function of(Contact $vendor, string $date): ?OpenBills
    {
        $open = $this->settlements->openBills($vendor->id, $date);

        return $open === [] ? null : new OpenBills($vendor->id, $vendor->name, count($open), array_sum(array_column($open, 'owed')));
    }

    /** The same of the one vendor whose name is in the bank's words; null when none fits, several do, or it has none open. */
    public function inTheWords(string $words, string $date): ?OpenBills
    {
        $vendor = $this->named([$words])[0];

        return $vendor === null ? null : $this->of($vendor, $date);
    }

    /**
     * The same of many lines of the bank at once, for a list of them: each of the vendor chosen for it, or, with none,
     * of the one its words name. The vendors are read once, and nothing is while bills have no start date.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{words: string, date: string, vendor: int|null}>  $lines
     * @return array<TKey, OpenBills|null>
     */
    public function ofEach(array $lines): array
    {
        if ($lines === [] || $this->settings->startDate() === null) {
            return array_map(static fn (): null => null, $lines);
        }

        $chosen = Contact::query()->whereIn('id', array_filter(array_column($lines, 'vendor')))->get()->keyBy('id');
        $named = $this->named(array_map(static fn (array $line): string => $line['words'], $lines));
        $read = [];

        foreach ($lines as $key => $line) {
            $vendor = $line['vendor'] === null ? $named[$key] : $chosen->get($line['vendor']);
            $of = $vendor === null ? '' : "{$vendor->id} {$line['date']}";
            $read[$of] ??= [$vendor === null ? null : $this->of($vendor, $line['date'])];
            $lines[$key] = $read[$of][0];
        }

        return $lines;
    }

    /**
     * The one vendor whose name is in each of these words, the vendors read once for all of them.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $words
     * @return array<TKey, Contact|null> null where none fits or several do
     */
    public function named(array $words): array
    {
        $names = [];

        foreach (Contact::query()->where('is_vendor', true)->orderBy('id')->get() as $vendor) {
            $name = self::asWords($vendor->name);

            if ($name !== '  ') {
                $names[] = [$name, $vendor];
            }
        }

        return array_map(static function (string $of) use ($names): ?Contact {
            $of = self::asWords($of);
            $fit = array_values(array_filter($names, static fn (array $name): bool => str_contains($of, $name[0])));

            return count($fit) === 1 ? $fit[0][1] : null;
        }, $words);
    }

    /** " keyline parts supply ": the words alone, in lower case, a space on either side of each. */
    private static function asWords(string $text): string
    {
        return ' '.trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text, 'UTF-8'))).' ';
    }
}
