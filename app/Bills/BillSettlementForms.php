<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Expenses\ExpenseForms;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the forms that settle bills share (the bills plan's sections B, C and
 * I), as App\Invoicing\SettlementForms is for invoicing: reading their rows,
 * locking what those name, and the rules of what is put on a bill and of what
 * is taken from a payment or a credit.
 *
 * On a bill: it is the vendor's, not void, and dated on or before the day; and
 * what the form puts on it, over all its rows, is not more than the least it
 * is owed on that day or any later one. From a payment or a credit: it is the
 * vendor's, and dated on or before the day; and what the form takes of it is
 * not more than the least that is left of it on that day or any later one, a
 * void one having nothing left.
 *
 * A row of $0.00 does nothing and is left out (a form lists every open bill);
 * one below zero is refused. A refusal carries its row, the first being 1.
 */
final class BillSettlementForms
{
    public function __construct(
        private readonly BillForms $forms,
        private readonly ExpenseForms $amounts,
        private readonly BillSettlements $settlements,
    ) {}

    /**
     * The form's rows, those of $0.00 left out: each with its place on the form, and what it does not name null.
     *
     * @return list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>
     */
    public static function rows(mixed $rows): array
    {
        $kept = [];

        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            $row = is_array($row) ? $row : [];
            $amount = SettlementForms::integer($row['amount_minor'] ?? null);

            if ($amount !== 0) {
                $kept[] = [
                    'line' => $index + 1,
                    'vendor_bill_id' => SettlementForms::integer($row['vendor_bill_id'] ?? null),
                    'from_type' => SettlementForms::text($row['from_type'] ?? null),
                    'from_id' => SettlementForms::integer($row['from_id'] ?? null),
                    'amount_minor' => $amount,
                ];
            }
        }

        return $kept;
    }

    /** What the rows add up to, those that can't be read or are below zero left out. @param list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}> $rows */
    public static function sum(array $rows): int
    {
        return array_sum(array_map(static fn (array $row): int => max(0, (int) $row['amount_minor']), $rows));
    }

    /**
     * The bills with these ids, by id: read plainly for a question, or locked in id order for the record it asks about.
     *
     * @param  list<int|null>  $ids
     * @return Collection<int, VendorBill>
     */
    public static function bills(array $ids, bool $locked = false): Collection
    {
        return self::named(VendorBill::query(), $ids, $locked);
    }

    /**
     * The payments and the credits the rows name, by type and id: "payment 4". Locked, the payments come first.
     *
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @return array<string, BillPayment|VendorCredit>
     */
    public static function sources(array $rows, bool $locked = false): array
    {
        $sources = [];

        foreach ([BillApplication::FROM_PAYMENT => BillPayment::query(), BillApplication::FROM_CREDIT => VendorCredit::query()] as $type => $query) {
            foreach (self::named($query, array_column(array_filter($rows, static fn (array $row): bool => $row['from_type'] === $type), 'from_id'), $locked) as $id => $source) {
                $sources["{$type} {$id}"] = $source;
            }
        }

        return $sources;
    }

    /**
     * The payables start date, the lock date and the books' start.
     *
     * @param  string  $what  "a payment"
     * @param  string  $the  "the payment"
     * @return list<Refusal>
     */
    public function dates(?string $date, string $what, string $the): array
    {
        return [...$this->forms->fromStart($date, $the, ''), ...($date === null ? [] : $this->amounts->dates($date, $what))];
    }

    /**
     * The rules of what is put on bills (see the class).
     *
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @param  Collection<int, VendorBill>  $bills  the rows' bills, by id
     * @return list<Refusal>
     */
    public function onBills(int $contactId, string $date, array $rows, Collection $bills): array
    {
        $refusals = [];
        $wanted = [];

        foreach ($rows as $row) {
            $line = $row['line'];
            $bill = $row['vendor_bill_id'] === null ? null : $bills->get($row['vendor_bill_id']);

            if ($bill === null || $bill->contact_id !== $contactId) {
                $refusals[] = Refusal::of(Reasons::BILL_OTHER_VENDOR, $bill === null ? 'A bill chosen does not exist.' : "{$bill->label()} is not one of this vendor's.", $line);

                continue;
            }

            if ($row['amount_minor'] === null || $row['amount_minor'] < 0) {
                $refusals[] = Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, "The amount for {$bill->label()} must be above \$0.00.", $line);

                continue;
            }

            $void = self::billVoid($bill, $line);
            $wanted[$bill->id] = ($wanted[$bill->id] ?? 0) + $row['amount_minor'];
            $from = max($date, Dates::plain((string) $bill->bill_date));
            $owed = $this->settlements->lowestOwedFrom($bill, $from);
            array_push($refusals, ...$void);

            if ($void === [] && $wanted[$bill->id] > $owed) {
                $refusals[] = Refusal::of(Reasons::APPLICATION_OVER_OPEN_BALANCE, sprintf(
                    '%s is owed %s on %s%s. %s is %s more.',
                    $bill->label(),
                    Money::ofMinor($owed)->format(),
                    Dates::words($from),
                    $owed < $this->settlements->owedOn($bill, $from) ? ', less what is applied to it later' : '',
                    Money::ofMinor($wanted[$bill->id])->format(),
                    Money::ofMinor($wanted[$bill->id] - $owed)->format(),
                ), $line);
            }

            array_push($refusals, ...self::beforeBill($bill, $date, $line));
        }

        return $refusals;
    }

    /**
     * The rules of what is taken from payments and credits (see the class).
     *
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @param  array<string, BillPayment|VendorCredit>  $sources  as sources() gives them
     * @param  string  $over  the reason when it is more than is left
     * @param  bool  $amountsTold  whether onBills() has already refused the amounts that are not above zero
     * @return list<Refusal>
     */
    public function fromSources(int $contactId, string $date, array $rows, array $sources, string $over, bool $amountsTold): array
    {
        $refusals = [];
        $wanted = [];

        foreach ($rows as $row) {
            $line = $row['line'];
            $name = "{$row['from_type']} {$row['from_id']}";
            $source = $sources[$name] ?? null;

            if ($source === null || $source->contact_id !== $contactId) {
                $refusals[] = Refusal::of(Reasons::CREDIT_OTHER_VENDOR, $source === null ? 'A credit or a payment chosen does not exist.' : "{$source->label()} is not one of this vendor's.", $line);

                continue;
            }

            if ($row['amount_minor'] === null || $row['amount_minor'] < 0) {
                if (! $amountsTold) {
                    $refusals[] = Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, "The amount from {$source->label()} must be above \$0.00.", $line);
                }

                continue;
            }

            $sourceDate = BillSettlements::dateOf($source);
            $from = max($date, $sourceDate);
            $wanted[$name] = ($wanted[$name] ?? 0) + $row['amount_minor'];
            $left = $this->settlements->lowestLeftFrom($source, $from);

            if ($wanted[$name] > $left) {
                $void = BillSettlements::voidDate($source::DOCUMENT_TYPE, $source->id);
                $refusals[] = Refusal::of($over, match (true) {
                    $void !== null => sprintf('%s was voided on %s, so nothing is left of it.', $source->label(), Dates::words($void)),
                    $left === 0 && $this->settlements->leftOn($source, $from) === 0 => sprintf('Nothing is left of %s on %s.', $source->label(), Dates::words($from)),
                    default => sprintf(
                        '%s is left of %s on %s%s. %s is %s more.',
                        Money::ofMinor($left)->format(),
                        $source->label(),
                        Dates::words($from),
                        $left < $this->settlements->leftOn($source, $from) ? ', less what is taken from it later' : '',
                        Money::ofMinor($wanted[$name])->format(),
                        Money::ofMinor($wanted[$name] - $left)->format(),
                    ),
                }, $line);
            }

            if ($date < $sourceDate) {
                $refusals[] = Refusal::of(Reasons::APPLICATION_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s: nothing can be taken from it before that.', $source->label(), Dates::words($sourceDate)), $line);
            }
        }

        return $refusals;
    }

    /** @return list<Refusal> a void bill takes nothing */
    public static function billVoid(VendorBill $bill, ?int $line = null): array
    {
        $void = BillSettlements::voidDate(VendorBill::DOCUMENT_TYPE, $bill->id);

        return $void === null ? [] : [Refusal::of(Reasons::BILL_VOID, sprintf('%s was voided on %s, so nothing can be applied to it.', $bill->label(), Dates::words($void)), $line)];
    }

    /** @return list<Refusal> nothing is put on a bill before its date */
    public static function beforeBill(VendorBill $bill, string $date, ?int $line = null): array
    {
        $billDate = Dates::plain((string) $bill->bill_date);

        return $date >= $billDate ? [] : [Refusal::of(Reasons::APPLICATION_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s: nothing can be applied to it before that.', $bill->label(), Dates::words($billDate)), $line)];
    }

    /**
     * @template T of VendorBill|BillPayment|VendorCredit
     *
     * @param  Builder<T>  $query
     * @param  list<int|null>  $ids
     * @return Collection<int, T>
     */
    private static function named(Builder $query, array $ids, bool $locked): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null)));
        sort($ids);

        return $ids === [] ? new Collection : $query->whereIn('id', $ids)->orderBy('id')->when($locked, static fn (Builder $query) => $query->lockForUpdate())->get()->keyBy('id')->toBase();
    }
}
