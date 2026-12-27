<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What settles bills (the bills plan's section I): bill_applications read and
 * written, as App\Invoicing\Settlements reads and writes invoicing's. Every
 * application is a dated, insert-only row: a bill, what pays it (a payment or
 * a vendor credit of either kind), the amount (plus to apply, minus to take
 * off) and the date. A row that takes another off names it, and carries its
 * bill and its source.
 *
 * Read from them, on any date:
 *  - what is owed on a bill: its total less every application dated on or
 *    before the date, from its own date until its void's date;
 *  - what is left of a source, a payment or a credit: its amount less what it
 *    has applied and less what the vendor's refunds not void by then drew from
 *    it, from its own date until its void's date.
 *
 * owedOnEach() and leftOfEach() give the first two for many at once, by the same
 * rules, in a fixed number of queries, for the readings (Payables, VendorPage).
 *
 * "More than is owed" and "more than is left" are measured on the date of the
 * change and on every later date on which anything is already recorded, so
 * lowestOwedFrom() and lowestLeftFrom() look at each of those: both figures
 * move only on such dates, so the lowest of them is the lowest of any later
 * day.
 *
 * Unlike a customer's credit, a vendor's is never drawn by a rule: the form
 * names the credit or the payment it uses, and held() lists them oldest first.
 *
 * The writers (apply(), takeOff(), takeOffAllFrom()) join the caller's
 * transaction. The caller holds the vendor's contact row, which every writer
 * of these tables holds, and then the ledger's, so what it read is still true.
 */
final class BillSettlements
{
    /** The longest reason a row keeps; a void's own may be longer. */
    public const REASON_LIMIT = 200;

    /** The document each source is, by from_type. */
    private const SOURCES = [BillApplication::FROM_PAYMENT => BillPayment::class, BillApplication::FROM_CREDIT => VendorCredit::class];

    /** What an application or a draw calls the source (from_type). */
    public static function typeOf(BillPayment|VendorCredit $source): string
    {
        return $source instanceof BillPayment ? BillApplication::FROM_PAYMENT : BillApplication::FROM_CREDIT;
    }

    /** The payment or the credit a from_type and an id name, if there is one. */
    public static function source(?string $type, ?int $id): BillPayment|VendorCredit|null
    {
        return $id === null || ! isset(self::SOURCES[$type]) ? null : self::SOURCES[$type]::query()->find($id);
    }

    /** What is owed on a bill on a date: nothing before its own, or from its void's. */
    public function owedOn(VendorBill $bill, string $date): int
    {
        $void = self::voidDate(VendorBill::DOCUMENT_TYPE, $bill->id);

        if (Dates::plain((string) $bill->bill_date) > $date || ($void !== null && $void <= $date)) {
            return 0;
        }

        return $bill->total_minor - self::sumTo($this->applicationsTo($bill->id), $date);
    }

    /**
     * What is owed on many bills on a date, by id, as owedOn() gives it for one.
     *
     * @param  iterable<VendorBill>  $bills
     * @return array<int, int>
     */
    public function owedOnEach(iterable $bills, string $date): array
    {
        Dates::require($date);
        [$totals, $owed] = [[], []];

        foreach ($bills as $bill) {
            $totals[$bill->id] = Dates::plain((string) $bill->bill_date) > $date ? 0 : $bill->total_minor;
        }

        foreach (array_chunk(array_keys($totals), 500) as $ids) {
            $applied = BillApplication::query()->toBase()->whereIn('vendor_bill_id', $ids)->where('applied_date', '<=', $date)
                ->groupBy('vendor_bill_id')->select('vendor_bill_id', DB::raw('SUM(amount_minor) AS total'))->pluck('total', 'vendor_bill_id')->all();
            $voids = self::voidDates(VendorBill::DOCUMENT_TYPE, $ids, $date);

            foreach ($ids as $id) {
                $owed[$id] = isset($voids[$id]) || $totals[$id] === 0 ? 0 : $totals[$id] - Money::ofMinor((string) ($applied[$id] ?? 0))->minor();
            }
        }

        return $owed;
    }

    /**
     * What is left of every payment and credit on a date, of every vendor or one, as leftOn() gives it for one; those with nothing left are left out.
     *
     * @return list<array{type: string, id: int, contact_id: int, left: int}> the credits by id, then the payments
     */
    public function leftOfEach(string $date, ?int $contactId = null): array
    {
        Dates::require($date);
        $taken = [];
        $applied = DB::table('bill_applications')->where('applied_date', '<=', $date)
            ->groupBy('from_type', 'from_id')->select('from_type', 'from_id', DB::raw('SUM(amount_minor) AS total'))->get();
        // A void refund gives back what it drew, from its void's date.
        $drawn = DB::table('vendor_credit_draws')
            ->join('vendor_credit_refunds', 'vendor_credit_refunds.id', '=', 'vendor_credit_draws.refund_id')
            ->where('vendor_credit_refunds.refund_date', '<=', $date)
            ->whereNotIn('vendor_credit_refunds.id', DB::table('voids')->select('document_id')->where('document_type', VendorCreditRefund::DOCUMENT_TYPE)->where('void_date', '<=', $date))
            ->groupBy('vendor_credit_draws.from_type', 'vendor_credit_draws.from_id')
            ->select('vendor_credit_draws.from_type', 'vendor_credit_draws.from_id', DB::raw('SUM(vendor_credit_draws.amount_minor) AS total'))->get();

        foreach ([...$applied, ...$drawn] as $row) {
            $taken[$row->from_type][(int) $row->from_id] = ($taken[$row->from_type][(int) $row->from_id] ?? 0) + Money::ofMinor((string) $row->total)->minor();
        }

        $left = [];

        foreach ([BillApplication::FROM_CREDIT => 'credit_date', BillApplication::FROM_PAYMENT => 'payment_date'] as $type => $column) {
            $sources = self::SOURCES[$type]::query()->where($column, '<=', $date)
                ->whereNotIn('id', DB::table('voids')->select('document_id')->where('document_type', self::SOURCES[$type]::DOCUMENT_TYPE)->where('void_date', '<=', $date));

            if ($contactId !== null) {
                $sources->where('contact_id', $contactId);
            }

            foreach ($sources->orderBy('id')->get() as $source) {
                $rest = self::amountOf($source) - ($taken[$type][$source->id] ?? 0);

                if ($rest !== 0) {
                    $left[] = ['type' => $type, 'id' => $source->id, 'contact_id' => $source->contact_id, 'left' => $rest];
                }
            }
        }

        return $left;
    }

    /** The least owed on a bill on a date, or its own when that is later, and on any later date. */
    public function lowestOwedFrom(VendorBill $bill, string $date): int
    {
        $from = max($date, Dates::plain((string) $bill->bill_date));
        $dates = [self::voidDate(VendorBill::DOCUMENT_TYPE, $bill->id), ...self::datesOf($this->applicationsTo($bill->id))];

        return min(array_map(fn (string $on): int => $this->owedOn($bill, $on), self::onOrAfter($dates, $from)));
    }

    /** What is left of a payment or a credit on a date: nothing before its own, or from its void's. */
    public function leftOn(BillPayment|VendorCredit $source, string $date): int
    {
        $void = self::voidDate($source::DOCUMENT_TYPE, $source->id);

        if (self::dateOf($source) > $date || ($void !== null && $void <= $date)) {
            return 0;
        }

        $left = self::amountOf($source) - self::sumTo($this->applicationsFrom($source), $date);

        foreach ($this->drawsOn($source) as $draw) {
            if ($draw['date'] <= $date && ($draw['void'] === null || $draw['void'] > $date)) {
                $left -= $draw['amount'];
            }
        }

        return $left;
    }

    /** The least left of a payment or a credit on a date, or its own when that is later, and on any later date. */
    public function lowestLeftFrom(BillPayment|VendorCredit $source, string $date): int
    {
        $from = max($date, self::dateOf($source));
        $dates = [self::voidDate($source::DOCUMENT_TYPE, $source->id), ...self::datesOf($this->applicationsFrom($source))];

        foreach ($this->drawsOn($source) as $draw) {
            array_push($dates, $draw['date'], $draw['void']);
        }

        return min(array_map(fn (string $on): int => $this->leftOn($source, $on), self::onOrAfter($dates, $from)));
    }

    /**
     * The vendor's bills still owed on a date and every later date, oldest due first: by due date, then the bill's own
     * date, then the one recorded first. Each with the least it is owed. A bill dated later is not among them.
     *
     * @return list<array{bill: VendorBill, owed: int}>
     */
    public function openBills(int $contactId, string $date): array
    {
        Dates::require($date);
        $open = [];

        foreach (VendorBill::query()->where('contact_id', $contactId)->orderBy('id')->get() as $bill) {
            $owed = Dates::plain((string) $bill->bill_date) > $date ? 0 : $this->lowestOwedFrom($bill, $date);

            if ($owed > 0) {
                $open[] = ['bill' => $bill, 'owed' => $owed];
            }
        }

        $by = static fn (VendorBill $bill): array => [Dates::plain((string) $bill->due_date), Dates::plain((string) $bill->bill_date), $bill->id];
        usort($open, static fn (array $a, array $b): int => $by($a['bill']) <=> $by($b['bill']));

        return $open;
    }

    /**
     * What a vendor holds of ours on a date and every later date, oldest first: its credits and what its payments left
     * over, by their dates, a credit before a payment of the same day, then the one recorded first. Each with the least
     * that is left of it.
     *
     * @return list<array{source: BillPayment|VendorCredit, left: int}>
     */
    public function held(int $contactId, string $date): array
    {
        Dates::require($date);
        $held = [];

        foreach (self::SOURCES as $type => $model) {
            foreach ($model::query()->where('contact_id', $contactId)->orderBy('id')->get() as $source) {
                $left = self::dateOf($source) > $date ? 0 : $this->lowestLeftFrom($source, $date);

                if ($left > 0) {
                    $held[] = ['source' => $source, 'left' => $left, 'by' => [self::dateOf($source), $type, $source->id]];
                }
            }
        }

        // "credit" comes before "payment".
        usort($held, static fn (array $a, array $b): int => $a['by'] <=> $b['by']);

        return array_map(static fn (array $of): array => ['source' => $of['source'], 'left' => $of['left']], $held);
    }

    /**
     * Why a vendor may not be retired on a date (the bills plan's section J, "Retiring a vendor"): something is owed on
     * its bills, or it holds a credit. As a customer's (App\Invoicing\Customers::retireRefusals()), it is read on the
     * date and on the latest date of anything recorded of it, so what waits in a later document holds it back too. What
     * the ledger alone holds for it, from before the payables start date, does not.
     *
     * @return list<Refusal>
     */
    public function retireRefusals(Contact $contact, string $date): array
    {
        Dates::require($date);
        $bills = VendorBill::query()->where('contact_id', $contact->id)->orderBy('id')->get();
        $sources = [...VendorCredit::query()->where('contact_id', $contact->id)->orderBy('id')->get()->all(), ...BillPayment::query()->where('contact_id', $contact->id)->orderBy('id')->get()->all()];

        foreach (array_unique([$date, max($date, $this->latestDate($contact->id, $bills->all(), $sources))]) as $on) {
            [$owed, $names, $credit] = [0, [], 0];

            foreach ($bills as $bill) {
                $of = $this->owedOn($bill, $on);

                if ($of !== 0) {
                    $owed += $of;
                    $names[] = $bill->label();
                }
            }

            foreach ($sources as $source) {
                $credit += $this->leftOn($source, $on);
            }

            if ($owed === 0 && $credit === 0) {
                continue;
            }

            $said = array_filter([
                $owed === 0 ? null : sprintf('It is owed %s on %s, on %s.', Money::ofMinor($owed)->format(), Dates::words($on), self::list($names)),
                $credit === 0 ? null : ($owed === 0
                    ? sprintf('It holds a credit of %s on %s.', Money::ofMinor($credit)->format(), Dates::words($on))
                    : sprintf('It holds a credit of %s too.', Money::ofMinor($credit)->format())),
            ]);
            $then = match (true) {
                $owed !== 0 && $credit !== 0 => 'Use its credit or record its refund, and record what is paid, then retire it.',
                $owed !== 0 => 'Record what is paid, then retire it.',
                default => 'Use the credit on a bill or record its refund, then retire it.',
            };

            return [Refusal::of(Reasons::VENDOR_HAS_BALANCE, "{$contact->name} wasn't retired. ".implode(' ', $said).' '.$then)];
        }

        return [];
    }

    /** The credits for a bill that are not void, by id. @return list<VendorCredit> */
    public function creditsFor(int $billId): array
    {
        return array_values(VendorCredit::query()->where('vendor_bill_id', $billId)->orderBy('id')->get()
            ->filter(static fn (VendorCredit $credit): bool => self::voidDate(VendorCredit::DOCUMENT_TYPE, $credit->id) === null)->all());
    }

    /**
     * Put an amount of a payment or a credit on a bill, on a date. The caller has checked it fits.
     *
     * @param  int  $line  its place among the rows of the form, from 1
     */
    public function apply(int $billId, string $fromType, int $fromId, int $amount, string $date, string $requestKey, int $line): BillApplication
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('An application is above zero; takeOff() writes the row that takes one off.');
        }

        return $this->write(['vendor_bill_id' => $billId, 'from_type' => $fromType, 'from_id' => $fromId, 'amount_minor' => $amount, 'reason' => null, 'releases_application_id' => null], $date, $requestKey, $line);
    }

    /** Take an application off again, on a date: the bill is owed it, and its source has it left, from then. The caller has checked it stands. */
    public function takeOff(BillApplication $application, string $date, string $reason, string $requestKey, int $line = 1): BillApplication
    {
        return $this->write([
            'vendor_bill_id' => $application->vendor_bill_id,
            'from_type' => $application->from_type,
            'from_id' => $application->from_id,
            'amount_minor' => -$application->amount_minor,
            'reason' => mb_substr($reason, 0, self::REASON_LIMIT),
            'releases_application_id' => $application->id,
        ], $date, $requestKey, $line);
    }

    /**
     * Take off everything a payment or a credit still has on bills, in the order it was applied: the source is voided.
     *
     * @return list<BillApplication> the rows written
     */
    public function takeOffAllFrom(BillPayment|VendorCredit $source, string $date, string $reason, string $requestKey): array
    {
        $rows = [];

        foreach ($this->standing($this->applicationsFrom($source)) as $index => $application) {
            $rows[] = $this->takeOff($application, $date, $reason, $requestKey, $index + 1);
        }

        return $rows;
    }

    /** @return list<BillApplication> every row of a bill, in the order recorded */
    public function applicationsTo(int $billId): array
    {
        return array_values(BillApplication::query()->where('vendor_bill_id', $billId)->orderBy('id')->get()->all());
    }

    /** @return list<BillApplication> every row of a payment or a credit, in the order recorded */
    public function applicationsFrom(BillPayment|VendorCredit $source): array
    {
        return array_values($source->applications()->get()->all());
    }

    /** The last day anything was applied from a payment or a credit, or taken off again; null when nothing was. */
    public function lastApplicationFrom(BillPayment|VendorCredit $source): ?string
    {
        $dates = self::datesOf($this->applicationsFrom($source));

        return $dates === [] ? null : max($dates);
    }

    /**
     * The applications among the rows that nothing has taken off.
     *
     * @param  list<BillApplication>  $rows  every row of one bill or of one source
     * @return list<BillApplication>
     */
    public function standing(array $rows): array
    {
        $released = array_filter(array_map(static fn (BillApplication $row): ?int => $row->releases_application_id, $rows), static fn (?int $id): bool => $id !== null);

        return array_values(array_filter($rows, static fn (BillApplication $row): bool => $row->releases_application_id === null && ! in_array($row->id, $released, true)));
    }

    /**
     * What the vendor's refunds drew from a payment or a credit, with each refund's date and its void's.
     *
     * @return list<array{refund: VendorCreditRefund, amount: int, date: string, void: string|null}>
     */
    public function drawsOn(BillPayment|VendorCredit $source): array
    {
        return array_values($source->draws()->with('refund')->get()->map(static function (VendorCreditDraw $draw): array {
            /** @var VendorCreditRefund $refund */
            $refund = $draw->refund;

            return ['refund' => $refund, 'amount' => $draw->amount_minor, 'date' => Dates::plain((string) $refund->refund_date), 'void' => self::voidDate(VendorCreditRefund::DOCUMENT_TYPE, $refund->id)];
        })->all());
    }

    /** The day a document was voided, or null. */
    public static function voidDate(string $documentType, int $documentId): ?string
    {
        $void = DocumentVoid::query()->where('document_type', $documentType)->where('document_id', $documentId)->value('void_date');

        return $void === null ? null : Dates::plain((string) $void);
    }

    /**
     * The days documents were voided, by id: those voided on or before a date, or whenever.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function voidDates(string $documentType, array $ids, ?string $through = null): array
    {
        $dates = [];

        foreach (array_chunk($ids, 500) as $some) {
            $voids = DocumentVoid::query()->where('document_type', $documentType)->whereIn('document_id', $some);

            foreach (($through === null ? $voids : $voids->where('void_date', '<=', $through))->get(['document_id', 'void_date']) as $void) {
                $dates[$void->document_id] = Dates::plain((string) $void->void_date);
            }
        }

        return $dates;
    }

    /** A payment's or a credit's own date. */
    public static function dateOf(BillPayment|VendorCredit $source): string
    {
        return Dates::plain((string) ($source instanceof BillPayment ? $source->payment_date : $source->credit_date));
    }

    /** What a payment or a credit is of. */
    public static function amountOf(BillPayment|VendorCredit $source): int
    {
        return $source instanceof BillPayment ? $source->amount_minor : $source->total_minor;
    }

    /** "Bill 3", "Bill 3 and Bill 4", "Bill 3, Bill 4, Bill 5 and 2 more". @param non-empty-list<string> $names */
    public static function list(array $names): string
    {
        $more = count($names) - 3;

        return match (true) {
            $more > 0 => implode(', ', array_slice($names, 0, 3)).' and '.$more.' more',
            count($names) === 1 => $names[0],
            default => implode(', ', array_slice($names, 0, -1)).' and '.$names[count($names) - 1],
        };
    }

    /** @param array<string, mixed> $row */
    private function write(array $row, string $date, string $requestKey, int $line): BillApplication
    {
        return BillApplication::query()->create($row + [
            'applied_date' => Dates::require($date),
            'request_key' => $requestKey,
            'line_no' => $line,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);
    }

    /**
     * The latest date of anything of the vendor's: its documents, what was applied, its refunds and their voids; the earliest date there is when it has none.
     *
     * @param  array<int, VendorBill>  $bills
     * @param  list<BillPayment|VendorCredit>  $sources
     */
    private function latestDate(int $contactId, array $bills, array $sources): string
    {
        $dates = ['0001-01-01'];

        foreach ($bills as $bill) {
            array_push($dates, Dates::plain((string) $bill->bill_date), self::voidDate(VendorBill::DOCUMENT_TYPE, $bill->id), ...self::datesOf($this->applicationsTo($bill->id)));
        }

        foreach ($sources as $source) {
            array_push($dates, self::dateOf($source), self::voidDate($source::DOCUMENT_TYPE, $source->id));
        }

        foreach (VendorCreditRefund::query()->where('contact_id', $contactId)->get() as $refund) {
            array_push($dates, Dates::plain((string) $refund->refund_date), self::voidDate(VendorCreditRefund::DOCUMENT_TYPE, $refund->id));
        }

        return max(array_filter($dates, static fn (?string $on): bool => $on !== null));
    }

    /** @param list<BillApplication> $rows */
    private static function sumTo(array $rows, string $date): int
    {
        $sum = 0;

        foreach ($rows as $row) {
            if (Dates::plain((string) $row->applied_date) <= $date) {
                $sum += $row->amount_minor;
            }
        }

        return $sum;
    }

    /** @param list<BillApplication> $rows @return list<string> */
    private static function datesOf(array $rows): array
    {
        return array_map(static fn (BillApplication $row): string => Dates::plain((string) $row->applied_date), $rows);
    }

    /**
     * @param  list<string|null>  $dates
     * @return non-empty-list<string> the date and every later one, once each
     */
    private static function onOrAfter(array $dates, string $from): array
    {
        return array_values(array_unique([$from, ...array_filter($dates, static fn (?string $date): bool => $date !== null && $date > $from)]));
    }
}
