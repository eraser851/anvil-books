<?php

namespace App\Http\Bills;

use App\Bills\BillSettlements;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Collection;

/**
 * What the pages that pay and credit bills say when a service refuses
 * (mockups/books-0.11): each reason in the page's words and on its field. No
 * rule lives here, as none does in BillWords.
 *
 * Each list names every reason its services can give, with the id of its
 * field ("row" is the bill's own box; null is a sentence of its own). A test
 * walks the services' reasons so that none is in no list.
 */
final class SettlementWords
{
    /** The reasons a payment of one vendor's bills is refused for. */
    public const PAYMENT = [
        Reasons::VENDOR_REQUIRED => 'p-vendor',
        Reasons::UNKNOWN_CONTACT => 'p-vendor',
        Reasons::DATE_INVALID => 'p-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'p-date',
        Reasons::BEFORE_BOOKS_START => 'p-date',
        Reasons::BEFORE_PAYABLES_START => 'p-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'p-amount',
        Reasons::AMOUNT_TOO_LARGE => 'p-amount',
        Reasons::ACCOUNT_NOT_MONEY => 'p-account',
        Reasons::METHOD_INVALID => 'p-method',
        Reasons::TOO_LONG => 'p-memo',
        Reasons::NO_PAYABLES_ACCOUNT => null,
        Reasons::COPY_LINK_NOT_ALLOWED => null,
        Reasons::BILL_OTHER_VENDOR => 'row',
        Reasons::BILL_VOID => 'row',
        Reasons::APPLICATION_OVER_OPEN_BALANCE => 'row',
        Reasons::APPLICATION_BEFORE_DOCUMENT_DATE => 'row',
        Reasons::APPLICATIONS_OVER_PAYMENT => 'p-amount',
        Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT => 'p-keep',
    ];

    /** The reasons a run, or one vendor's payment in it, is refused for. */
    public const RUN = [
        Reasons::RUN_NEEDS_A_BILL => 'r-bills',
        Reasons::RUN_PAYS_IN_FULL => 'row',
        Reasons::DATE_INVALID => 'r-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'r-date',
        Reasons::BEFORE_BOOKS_START => 'r-date',
        Reasons::BEFORE_PAYABLES_START => 'r-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::ACCOUNT_NOT_MONEY => 'r-account',
        Reasons::METHOD_INVALID => 'r-method',
        Reasons::NO_PAYABLES_ACCOUNT => null,
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'row',
        Reasons::AMOUNT_TOO_LARGE => 'row',
        Reasons::BILL_OTHER_VENDOR => null,
        Reasons::BILL_VOID => 'row',
        Reasons::APPLICATION_OVER_OPEN_BALANCE => 'row',
        Reasons::APPLICATION_BEFORE_DOCUMENT_DATE => 'row',
        // A check's number, on the question: "ck-" and the vendor's place.
        Reasons::TOO_LONG => 'ck',
    ];

    /** The reasons a vendor credit is refused for. */
    public const CREDIT = [
        Reasons::VENDOR_REQUIRED => 'c-vendor',
        Reasons::UNKNOWN_CONTACT => 'c-vendor',
        Reasons::DATE_INVALID => 'c-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'c-date',
        Reasons::BEFORE_BOOKS_START => 'c-date',
        Reasons::BEFORE_PAYABLES_START => 'c-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::BILL_OTHER_VENDOR => 'c-bill',
        Reasons::BILL_VOID => 'c-bill',
        Reasons::APPLICATION_BEFORE_DOCUMENT_DATE => 'c-date',
        Reasons::CREDIT_OVER_BILL => 'c-amount',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'c-amount',
        Reasons::TOO_LONG => 'c-memo',
        Reasons::LINES_NOT_EQUAL_AMOUNT => 'c-amount',
        Reasons::AMOUNT_TOO_LARGE => 'c-amount',
    ] + BillWords::FORM;

    /** The reasons a refund of a vendor's credit is refused for. */
    public const REFUND = [
        Reasons::VENDOR_REQUIRED => 'f-vendor',
        Reasons::UNKNOWN_CONTACT => 'f-vendor',
        Reasons::DATE_INVALID => 'f-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'f-date',
        Reasons::BEFORE_BOOKS_START => 'f-date',
        Reasons::BEFORE_PAYABLES_START => 'f-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'f-amount',
        Reasons::AMOUNT_TOO_LARGE => 'f-amount',
        Reasons::ACCOUNT_NOT_MONEY => 'f-account',
        Reasons::METHOD_INVALID => 'f-method',
        Reasons::TOO_LONG => 'f-memo',
        Reasons::NO_PAYABLES_ACCOUNT => null,
        Reasons::CREDIT_OTHER_VENDOR => null,
        Reasons::REFUND_OVER_CREDIT => 'f-amount',
        Reasons::DRAWS_NOT_EQUAL_REFUND => 'f-amount',
        Reasons::APPLICATION_BEFORE_DOCUMENT_DATE => 'f-date',
    ];

    /** The reasons using a credit is refused for. */
    public const USED = [
        Reasons::VENDOR_REQUIRED => 'u-vendor',
        Reasons::UNKNOWN_CONTACT => 'u-vendor',
        Reasons::DATE_INVALID => 'u-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'u-date',
        Reasons::BEFORE_BOOKS_START => 'u-date',
        Reasons::BEFORE_PAYABLES_START => 'u-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::NOTHING_APPLIED => 'first row',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'row',
        Reasons::BILL_OTHER_VENDOR => 'row',
        Reasons::BILL_VOID => 'row',
        Reasons::APPLICATION_OVER_OPEN_BALANCE => 'row',
        Reasons::APPLICATION_BEFORE_DOCUMENT_DATE => 'row',
        Reasons::CREDIT_OTHER_VENDOR => null,
        Reasons::APPLICATION_OVER_CREDIT => 'row',
    ];

    /** The reasons taking something off a bill is refused for. */
    public const TAKE_OFF = [
        Reasons::REASON_REQUIRED => 't-reason',
        Reasons::TOO_LONG => 't-reason',
        Reasons::DATE_INVALID => 't-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 't-date',
        Reasons::BEFORE_BOOKS_START => 't-date',
        Reasons::BEFORE_PAYABLES_START => 't-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::RELEASE_BEFORE_APPLICATION => 't-date',
        Reasons::APPLICATION_ALREADY_RELEASED => null,
    ];

    /**
     * A payment's refusals, each on its field. One about a field that has a problem already is left out: it says the
     * same thing again.
     *
     * @param  list<Refusal>  $refusals
     * @param  list<int>  $rows  the bills sent to the service, in its order
     * @param  list<int>  $listed  the bills the form lists: one that is not has no box to say it at
     */
    public static function paymentRefused(array $refusals, PaymentForm $form, array $rows, array $listed, Problems $problems, ?string $closedThrough): void
    {
        $unread = array_filter($rows, static fn (int $id): bool => $problems->field("a-{$id}") !== null) !== [];

        foreach ($refusals as $refusal) {
            // With an amount on a bill that can't be read, what is left over is not known.
            if ($unread && $refusal->reason === Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT) {
                continue;
            }

            $field = match (true) {
                $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The reference') => 'p-ref',
                $refusal->line !== null => self::row($rows, $refusal->line, $listed),
                default => self::PAYMENT[$refusal->reason] ?? null,
            };
            $left = (int) $form->left();
            self::add($problems, $refusal, $field, match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => ['Choose the vendor you paid.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('a payment', 'the payment', $form->date, (string) $closedThrough),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => $refusal->line !== null ? [$refusal->sentence, null] : [$form->amount === '' ? 'Enter the amount of the payment.' : 'The amount of the payment must be above $0.00.', null],
                Reasons::ACCOUNT_NOT_MONEY => [$form->account === '' ? 'Choose the bank or card account it was paid from.' : $refusal->sentence, null],
                Reasons::METHOD_INVALID => [$form->method === '' ? 'Choose how it was paid.' : $refusal->sentence, null],
                Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT => [
                    ($form->applied() === 0 ? 'The payment pays no bill: ' : 'The payment is ').Settling::words($left).($form->applied() === 0 ? ' is left over' : ' more than it applies').'. Tick to keep it as credit, or change the amounts.', null,
                ],
                default => null,
            });
        }
    }

    /**
     * A run's refusals on its form: what stops all of it, and what stops one vendor's payment.
     *
     * @param  array{refusals: list<Refusal>, payments: list<array<string, mixed>>}  $asked  BillPaymentRuns::preview()
     * @param  list<int>  $listed  the bills the form lists
     */
    public static function runRefused(array $asked, RunForm $form, array $listed, Problems $problems, ?string $closedThrough): void
    {
        foreach ($asked['refusals'] as $refusal) {
            self::add($problems, $refusal, self::RUN[$refusal->reason] ?? null, match ($refusal->reason) {
                Reasons::RUN_NEEDS_A_BILL => ['Tick at least one bill to pay.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('a payment', 'the payments', $form->date, (string) $closedThrough),
                Reasons::ACCOUNT_NOT_MONEY => [$form->account === '' ? 'Choose the bank or card account they are paid from.' : $refusal->sentence, null],
                Reasons::METHOD_INVALID => [$form->method === '' ? 'Choose how they are paid.' : $refusal->sentence, null],
                default => null,
            }, $refusal->reason !== Reasons::RUN_NEEDS_A_BILL || $listed === [] ? null : "r-bill-{$listed[0]}");
        }

        foreach ($asked['payments'] as $payment) {
            $bills = array_map(static fn (array $of): int => $of['bill']->id, $payment['bills']);

            foreach ($payment['refusals'] as $refusal) {
                $field = self::row($bills, $refusal->line ?? 1, $listed, 'r-bill-');
                self::add($problems, $refusal, $field, null);
            }
        }
    }

    /**
     * A new credit's refusals, each on its field.
     *
     * @param  list<Refusal>  $refusals
     * @param  array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}|null  $of  the bill it is for, as VendorCredits::billsFor() has it
     * @param  Collection<int, LedgerAccount>  $chart  by id
     */
    public static function creditRefused(array $refusals, CreditForm $form, ?array $of, Problems $problems, Collection $chart, ?string $closedThrough): void
    {
        $rows = $form->typed->rowOfLine();

        foreach ($refusals as $refusal) {
            if ($refusal->line !== null && in_array($refusal->reason, BillWords::LIKE_AN_EXPENSES, true)) {
                ExpenseWords::refused([$refusal], $form->typed, $problems, $chart, $closedThrough);

                continue;
            }

            $row = $refusal->line === null ? null : ($rows[$refusal->line] ?? $refusal->line);
            $field = $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The vendor\'s number')
                ? 'c-number' : (str_replace('{n}', (string) $row, (string) (self::CREDIT[$refusal->reason] ?? '')) ?: null);
            self::add($problems, $refusal, $field, match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => ['Choose the vendor the credit is from.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('a credit', 'the credit', $form->typed->date, (string) $closedThrough),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => [$form->typed->amount === '' ? 'Enter the amount of the credit.' : 'The amount of the credit must be above $0.00.', null],
                Reasons::NO_LINES => ['The credit has no line. Choose an account and give an amount on line 1.', 'Choose what the credit takes off.'],
                Reasons::LINES_NOT_EQUAL_AMOUNT => BillWords::notEqual($form->typed, 'credit'),
                Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL => [$refusal->sentence, BillWords::notOnABill($chart->get((int) ($form->typed->rows[(int) $row - 1]['account'] ?? 0)), 'credit')],
                Reasons::CREDIT_OVER_BILL => $of === null ? null : self::overItsBill($of, (int) Settling::amount($form->typed->amount, new Problems, '', '')),
                default => null,
            }, null, $row);
        }
    }

    /**
     * A refund's refusals, each on its field.
     *
     * @param  list<Refusal>  $refusals
     * @param  int  $held  what the vendor holds on the refund's date
     */
    public static function refundRefused(array $refusals, CreditRefundForm $form, int $held, Problems $problems, ?string $closedThrough): void
    {
        foreach ($refusals as $refusal) {
            // With no vendor or no date there is no credit to measure against: only that is said.
            if (in_array($refusal->reason, [Reasons::REFUND_OVER_CREDIT, Reasons::DRAWS_NOT_EQUAL_REFUND], true) && ($form->contact() === null || ! Dates::isDate($form->date))) {
                continue;
            }

            $field = $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The reference') ? 'f-ref' : (self::REFUND[$refusal->reason] ?? null);
            $wanted = (int) Settling::amount($form->amount, new Problems, '', '');
            self::add($problems, $refusal, $field, match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => ['Choose the vendor who paid you back.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('a refund', 'the refund', $form->date, (string) $closedThrough),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => [$form->amount === '' ? 'Enter the amount of the refund.' : 'The amount of the refund must be above $0.00.', null],
                Reasons::ACCOUNT_NOT_MONEY => [$form->account === '' ? 'Choose the bank or card account it came into.' : $refusal->sentence, null],
                Reasons::METHOD_INVALID => [$form->method === '' ? 'Choose how it was paid back.' : $refusal->sentence, null],
                Reasons::REFUND_OVER_CREDIT, Reasons::DRAWS_NOT_EQUAL_REFUND => $wanted <= $held ? null : [
                    sprintf('%s\'s credit on %s is %s. The refund of %s is %s more.', (string) $form->contact()?->name, Dates::words($form->date), Settling::words($held), Settling::words($wanted), Settling::words($wanted - $held)),
                    'At most '.Settling::words($held).' can be refunded.',
                ],
                default => null,
            });
        }
    }

    /**
     * What is refused of using a credit, each on its field.
     *
     * @param  list<Refusal>  $refusals
     * @param  list<int>  $rows  the bill of each use sent to the service, in its order
     * @param  list<int>  $listed  the bills the form lists
     * @param  int  $held  what the vendor holds on the date
     */
    public static function useRefused(array $refusals, UseForm $form, array $rows, array $listed, int $held, Problems $problems, ?string $closedThrough): void
    {
        foreach ($refusals as $refusal) {
            // With no vendor or no date nothing could be asked for: only that is said.
            if ($refusal->reason === Reasons::NOTHING_APPLIED && ($form->contact() === null || ! Dates::isDate($form->date))) {
                continue;
            }

            $field = match (true) {
                $refusal->reason === Reasons::NOTHING_APPLIED => $listed === [] ? null : "a-{$listed[0]}",
                $refusal->line !== null => self::row($rows, $refusal->line, $listed),
                default => self::USED[$refusal->reason] ?? null,
            };
            $wanted = $form->applied();
            self::add($problems, $refusal, $field, match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => ['Choose the vendor.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('the use of a credit', 'it', $form->date, (string) $closedThrough),
                Reasons::APPLICATION_OVER_CREDIT => $wanted <= $held ? null : [
                    sprintf('%s\'s credit on %s is %s. The amounts come to %s, %s more.', (string) $form->contact()?->name, Dates::words($form->date), Settling::words($held), Settling::words($wanted), Settling::words($wanted - $held)),
                    'The amounts are '.Settling::words($wanted - $held).' more than the credit.',
                ],
                default => null,
            });
        }
    }

    /** @param list<Refusal> $refusals why something can't be taken off a bill */
    public static function takeOffRefused(array $refusals, string $date, Problems $problems, ?string $closedThrough): void
    {
        foreach ($refusals as $refusal) {
            self::add($problems, $refusal, self::TAKE_OFF[$refusal->reason] ?? null, match ($refusal->reason) {
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('this', 'it', $date, (string) $closedThrough),
                default => null,
            });
        }
    }

    /** @return array{0: string, 1: string} a date in closed books, in the summary's words and the field's */
    public static function closed(string $a, string $the, string $date, string $through): array
    {
        return [
            sprintf('The books are closed through %s, so %s can\'t be dated %s. Date it on a day after %s, or reopen %s first.', Dates::words($through), $a, Dates::words($date), Dates::words($through), ExpenseWords::month($date, $through)),
            'The books are closed through '.Dates::words($through).". Date {$the} after it.",
        ];
    }

    /** @param array{0: string, 1: string|null}|null $words the summary's and the field's (the summary's when null); the service's own sentence when there are none */
    private static function add(Problems $problems, Refusal $refusal, ?string $field, ?array $words, ?string $anchor = null, ?int $line = null): void
    {
        if ($field !== null && $problems->field($field) !== null) {
            return;
        }

        if ($refusal->reason === Reasons::NO_PAYABLES_START_DATE) {
            BillWords::noStartDate($problems);

            return;
        }

        [$text, $short] = $words ?? [$refusal->reason === Reasons::DATE_INVALID ? 'Enter the date as a whole date, such as 2027-10-08.' : $refusal->sentence, null];
        $problems->add($text, $field, $short, null, $line, $field === null ? null : $anchor);
    }

    /**
     * The box of the bill a refusal's line is about, or null when the form does not list the bill.
     *
     * @param  list<int>  $rows
     * @param  list<int>  $listed
     */
    private static function row(array $rows, int $line, array $listed, string $prefix = 'a-'): ?string
    {
        $bill = $rows[$line - 1] ?? null;

        return $bill !== null && in_array($bill, $listed, true) ? "{$prefix}{$bill}" : null;
    }

    /**
     * @param  array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}  $of
     * @return array{0: string, 1: string}
     */
    private static function overItsBill(array $of, int $wanted): array
    {
        ['bill' => $bill, 'credits' => $credits, 'credited_minor' => $credited] = $of;
        $name = $bill->label();
        $total = Settling::words($bill->total_minor);
        $names = $credits === [] ? '' : BillSettlements::list(array_map(static fn (VendorCredit $credit): string => $credit->label(), $credits));

        return [
            $credits === [] ? sprintf('The credit of %s is more than %s, which is of %s. Lower it, or record it with no bill.', Settling::words($wanted), $name, $total) : sprintf(
                '%s already took %s off %s. With this %s its credits would come to %s, more than the bill\'s %s. Lower this one, or record it with no bill.',
                $names, Settling::words($credited), $name, Settling::words($wanted), Settling::words($credited + $wanted), $total,
            ),
            sprintf('At most %s%s can be credited on %s.', Settling::words($of['room_minor']), $credits === [] ? '' : ' more', $name),
        ];
    }
}
