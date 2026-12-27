<?php

namespace App\Http\Bills;

use App\Expenses\ExpenseAccounts;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Support\Collection;

/**
 * What the bill pages say (mockups/books-0.11): each reason a bill service
 * refuses with, in the page's words and on its field, and a status's mark. No
 * rule lives here: what is refused, and why, is the services'.
 *
 * FORM, CARRIED_IN and VOID name every reason the services can give, with the
 * id of the field it belongs to ("l{n}-..." is line n's; null is a sentence of
 * its own). A reason in none would be shown in the service's own words, on no
 * field; a test walks the services' reasons so that none is.
 */
final class BillWords
{
    /** How each status is marked (App\Bills\Payables). */
    public const CHIPS = ['open' => 'accent', 'part_paid' => 'accent', 'overdue' => 'warn', 'paid' => 'ok', 'void' => 'off'];

    /** The reasons a new bill is refused for. */
    public const FORM = [
        Reasons::VENDOR_REQUIRED => 'b-vendor',
        Reasons::UNKNOWN_CONTACT => 'b-vendor',
        Reasons::VENDOR_RETIRED => 'b-vendor',
        Reasons::DATE_INVALID => 'b-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'b-date',
        Reasons::BEFORE_BOOKS_START => 'b-date',
        Reasons::BEFORE_PAYABLES_START => 'b-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::DUE_BEFORE_ISSUE => 'b-due',
        Reasons::DUPLICATE_BILL_NUMBER => 'b-number',
        Reasons::TOO_LONG => 'b-memo',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'b-amount',
        Reasons::AMOUNT_TOO_LARGE => 'b-amount',
        Reasons::NO_PAYABLES_ACCOUNT => null,
        Reasons::COPY_LINK_NOT_ALLOWED => null,
        Reasons::NO_LINES => 'l1-account',
        Reasons::TOO_MANY_LINES => null,
        Reasons::LINES_NOT_EQUAL_AMOUNT => 'b-amount',
        Reasons::UNKNOWN_ACCOUNT => 'l{n}-account',
        Reasons::RETIRED_ACCOUNT => 'l{n}-account',
        Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL => 'l{n}-account',
        Reasons::AMOUNT_INVALID => 'l{n}-amount',
        Reasons::ZERO_LINE => 'l{n}-amount',
        // The receipts have no field on the form: they are chosen where the bill is recorded (ExpenseWords::RECEIPT).
        Reasons::RECEIPT_KIND => null,
        Reasons::RECEIPT_LIMIT => null,
        Reasons::RECEIPT_NAME_DISAGREES => null,
        Reasons::RECEIPT_PICTURES_UNAVAILABLE => null,
        Reasons::RECEIPT_PICTURE_REFUSED => null,
        Reasons::RECEIPT_TOO_LARGE => null,
        Reasons::RECEIPT_NOT_AVAILABLE => null,
    ];

    /** The reasons a carried-in bill or credit is refused for. */
    public const CARRIED_IN = [
        Reasons::VENDOR_REQUIRED => 'ci-vendor',
        Reasons::UNKNOWN_CONTACT => 'ci-vendor',
        Reasons::DATE_REQUIRED => 'ci-date',
        Reasons::DATE_INVALID => 'ci-date',
        Reasons::CARRIED_IN_NOT_BEFORE_START => 'ci-date',
        Reasons::NO_PAYABLES_START_DATE => null,
        Reasons::DUE_BEFORE_ISSUE => 'ci-due',
        Reasons::DUPLICATE_BILL_NUMBER => 'ci-number',
        Reasons::TOO_LONG => 'ci-memo',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'ci-amount',
        Reasons::AMOUNT_TOO_LARGE => 'ci-amount',
    ];

    /** The reasons a void is refused for. */
    public const VOID = [
        Reasons::DATE_INVALID => 'v-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'v-date',
        Reasons::VOID_BEFORE_DOCUMENT_DATE => 'v-date',
        Reasons::VOID_BEFORE_APPLICATION => 'v-date',
        Reasons::REASON_REQUIRED => 'v-reason',
        Reasons::TOO_LONG => 'v-reason',
        Reasons::VOID_BEFORE_REFUND_VOID => 'v-date',
        Reasons::BILL_HAS_APPLICATIONS => null,
        Reasons::CREDIT_WAS_REFUNDED => null,
        Reasons::CARRIED_IN_ITEM => null,
        Reasons::ALREADY_VOID => null,
        // What the bank has of a payment's or a refund's entry: the sentence begins with a link to it.
        Reasons::ENTRY_MATCHED => null,
        Reasons::ENTRY_RECONCILED => null,
        Reasons::ENTRY_SETTLED => null,
    ];

    /** The reasons that name the documents in the way, each of which is linked to. */
    public const NAMES_DOCUMENTS = [Reasons::BILL_HAS_APPLICATIONS, Reasons::CREDIT_WAS_REFUNDED];

    /** The reasons a line's refusal is said for in an expense's own words. */
    public const LIKE_AN_EXPENSES = [Reasons::UNKNOWN_ACCOUNT, Reasons::RETIRED_ACCOUNT, Reasons::AMOUNT_INVALID, Reasons::ZERO_LINE, Reasons::TOO_LONG, Reasons::AMOUNT_TOO_LARGE];

    /**
     * A new bill's refusals, each on its field. One about a field that has a problem already (an amount that can't be
     * read) is left out: it says the same thing again.
     *
     * @param  list<Refusal>  $refusals
     * @param  Collection<int, LedgerAccount>  $chart  by id
     */
    public static function refused(array $refusals, BillForm $form, ?VendorBill $same, Problems $problems, Collection $chart, ?string $closedThrough): void
    {
        $rows = $form->typed->rowOfLine();

        foreach ($refusals as $refusal) {
            if ($refusal->line !== null && in_array($refusal->reason, self::LIKE_AN_EXPENSES, true)) {
                ExpenseWords::refused([$refusal], $form->typed, $problems, $chart, $closedThrough);

                continue;
            }

            $row = $refusal->line === null ? null : ($rows[$refusal->line] ?? $refusal->line);
            $field = match (true) {
                $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The vendor\'s number') => 'b-number',
                $refusal->reason === Reasons::DATE_INVALID && self::isOfTheDueDate($refusal) => 'b-due',
                default => str_replace('{n}', (string) $row, (string) (self::FORM[$refusal->reason] ?? '')) ?: null,
            };

            if ($field !== null && $problems->field($field) !== null) {
                continue;
            }

            if ($refusal->reason === Reasons::NO_PAYABLES_START_DATE) {
                self::noStartDate($problems);

                continue;
            }

            [$words, $short] = match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => ['Choose the vendor the bill is from.', null],
                Reasons::DATE_INVALID => self::unreadDate($refusal),
                Reasons::DATE_IN_CLOSED_BOOKS => [
                    sprintf('The books are closed through %s, so a bill can\'t be dated %s. Date it on a day after %s, or reopen %s first.', Dates::words((string) $closedThrough), Dates::words($form->typed->date), Dates::words((string) $closedThrough), ExpenseWords::month($form->typed->date, (string) $closedThrough)),
                    'The books are closed through '.Dates::words((string) $closedThrough).'. Date the bill after it.',
                ],
                Reasons::DUPLICATE_BILL_NUMBER => self::sameNumber($refusal, $same, $form->vendor()),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => [$form->typed->amount === '' ? 'Enter the amount of the bill.' : 'The amount of the bill must be above $0.00.', null],
                Reasons::NO_LINES => ['The bill has no line. Choose an account and give an amount on line 1.', 'Choose what the bill is for.'],
                Reasons::LINES_NOT_EQUAL_AMOUNT => self::notEqual($form->typed),
                Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL => [$refusal->sentence, self::notOnABill($chart->get((int) ($form->typed->rows[(int) $row - 1]['account'] ?? 0)))],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, $field, $short, null, $row);
        }
    }

    /**
     * A carried-in bill's or credit's refusals, each on its field; one about a field that has a problem already is left out.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function carriedInRefused(array $refusals, ?VendorBill $same, ?Contact $vendor, bool $credit, string $amount, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $field = match (true) {
                $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The vendor\'s number') => 'ci-number',
                $refusal->reason === Reasons::DATE_INVALID && self::isOfTheDueDate($refusal) => 'ci-due',
                default => self::CARRIED_IN[$refusal->reason] ?? null,
            };

            if ($field !== null && $problems->field($field) !== null) {
                continue;
            }

            if ($refusal->reason === Reasons::NO_PAYABLES_START_DATE) {
                self::noStartDate($problems);

                continue;
            }

            [$words, $short] = match ($refusal->reason) {
                Reasons::VENDOR_REQUIRED => [$credit ? 'Choose the vendor the credit is from.' : 'Choose the vendor the bill is from.', null],
                Reasons::DATE_INVALID => self::unreadDate($refusal),
                Reasons::DUPLICATE_BILL_NUMBER => self::sameNumber($refusal, $same, $vendor),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => [match (true) {
                    $amount !== '' => 'The amount must be above $0.00.',
                    $credit => 'Enter what you can still use of the credit.',
                    default => 'Enter what is still owed on the bill.',
                }, null],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, $field, $short);
        }
    }

    /**
     * A void's refusals, each on its field: of a bill, a payment, a credit or a refund of one. What the bank or another
     * document stands in the way of links to it.
     *
     * @param  list<Refusal>  $refusals
     * @param  string  $dated  the document's date
     */
    public static function voidRefused(array $refusals, int $entryId, string $dated, int $amount, string $date, Problems $problems, ?string $closedThrough): void
    {
        $atTheBank = app(AtTheBank::class)->leads($refusals, $entryId);

        foreach ($refusals as $index => $refusal) {
            [$words, $short] = match ($refusal->reason) {
                Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-06-04.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => [
                    sprintf(
                        'The books are closed through %s, so a void can\'t be dated %s. Date it on a day after %s%s.',
                        Dates::words((string) $closedThrough), Dates::words($date), Dates::words((string) $closedThrough),
                        $dated > (string) $closedThrough ? '' : sprintf(': %s keeps the %s, and the void counts in the month it is dated', ExpenseWords::month($dated, $date), Settling::words($amount)),
                    ),
                    'The books are closed through '.Dates::words((string) $closedThrough).'. Date the void after it.',
                ],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, self::VOID[$refusal->reason] ?? null, $short, lead: $atTheBank[$index] ?? null, documents: in_array($refusal->reason, self::NAMES_DOCUMENTS, true));
        }
    }

    /** What the due date's field says: where the date in it comes from. */
    public static function dueHelp(?Contact $vendor): string
    {
        $days = $vendor?->vendor_terms_days;

        return match (true) {
            $vendor === null => 'Left empty, the vendor\'s terms give it.',
            $days === null => "The bill date: {$vendor->name} has no payment terms.",
            $days === 0 => "The bill date, by {$vendor->name}'s terms.",
            default => Figures::count($days, 'day', 'days')." after the bill date, {$vendor->name}'s terms.",
        }.($vendor === null ? '' : ' Type over it if the bill says another day.');
    }

    /** What the vendor's field says: what choosing one fills. */
    public static function vendorHelp(?Contact $vendor, ?LedgerAccount $starts): string
    {
        return match (true) {
            $vendor === null => 'Choosing one, then Update totals, starts the first line with its default account and gives the due date.',
            $starts === null => 'It has no default account a bill can start with.',
            default => 'Its default account, '.ExpenseWords::account($starts).', starts the first line.',
        };
    }

    public static function noStartDate(Problems $problems): void
    {
        $lead = 'Bills have no start date yet';
        $problems->add("{$lead}, so nothing can be recorded or carried in. It is set in Settings, Bills.", lead: ['text' => $lead, 'href' => route('bills-settings.edit')]);
    }

    private static function isOfTheDueDate(Refusal $refusal): bool
    {
        return str_starts_with($refusal->sentence, 'The due date');
    }

    /** @return array{0: string, 1: null} */
    private static function unreadDate(Refusal $refusal): array
    {
        return [self::isOfTheDueDate($refusal) ? 'Enter the due date as a whole date, such as 2027-11-05, or leave it empty.' : 'Enter the date as a whole date, such as 2027-10-06.', null];
    }

    /** @return array{0: string, 1: string|null} the number is the vendor's other bill's; which one is beside the tick */
    private static function sameNumber(Refusal $refusal, ?VendorBill $same, ?Contact $vendor): array
    {
        return $same === null ? [$refusal->sentence, null] : [
            "{$same->label()} from {$vendor?->name} already has the number {$same->number}. Check the number, or tick that this is another bill.",
            "{$same->label()}, of ".Dates::words(Dates::plain((string) $same->bill_date)).', already has this number.',
        ];
    }

    /** @return array{0: string, 1: string} the lines do not add up, for the summary and for the amount's field */
    public static function notEqual(ExpenseForm $typed, string $noun = 'bill'): array
    {
        $left = $typed->placed()['left'] ?? 0;
        $by = Settling::words(abs($left)).($left > 0 ? ' short of' : ' more than');

        return ["The lines are {$by} the {$noun}. Change a line, or the amount, so they agree.", "The lines are {$by} this amount."];
    }

    public static function notOnABill(?LedgerAccount $account, string $noun = 'bill'): string
    {
        return $account !== null && in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true)
            ? 'One of your own money accounts. Choose what the '.$noun.' is for.'
            : 'A '.$noun.'\'s line can\'t be on this account. Choose another.';
    }
}
