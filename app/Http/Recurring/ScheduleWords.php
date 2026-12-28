<?php

namespace App\Http\Recurring;

use Anvil\Core\Clock;
use App\Http\Bills\BillForm;
use App\Http\Bills\BillWords;
use App\Http\Books\EntryForm;
use App\Http\Books\EntryWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\DraftWords;
use App\Http\Sales\InvoiceForm;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\Schedule;
use App\Recurring\Repair;
use App\Recurring\ScheduleForms;
use Illuminate\Support\Collection;

/**
 * What the recurring pages say (mockups/books-0.12): a schedule's kind, who it
 * is with and how often it comes; what is to be repaired; and each reason
 * saving one is refused for, in the page's words and on its field. What is
 * about the document it fills in is said as that document's own form says it.
 * No rule lives here: what is refused, and why, is App\Recurring's.
 */
final class ScheduleWords
{
    /** What each kind fills in, in the order the lists give them. */
    public const KINDS = [Schedule::KIND_BILL => 'Bill', Schedule::KIND_EXPENSE => 'Expense', Schedule::KIND_INVOICE => 'Invoice', Schedule::KIND_JOURNAL => 'Journal entry'];

    /** Who may write each kind of schedule and answer its dates: whoever may write the document it fills in. */
    public const GATES = [Schedule::KIND_BILL => 'record-expenses', Schedule::KIND_EXPENSE => 'record-expenses', Schedule::KIND_INVOICE => 'manage-sales', Schedule::KIND_JOURNAL => 'post-entries'];

    /** The reasons that are about the schedule itself, each with the id of its field. */
    public const OF_THE_SCHEDULE = [
        Reasons::NAME_REQUIRED => 's-name',
        Reasons::HOW_OFTEN_INVALID => 's-every',
        Reasons::DATE_REQUIRED => 's-first',
        Reasons::DATE_INVALID => 's-first',
        Reasons::BEFORE_BOOKS_START => 's-first',
        Reasons::ANSWERED_DATE_LEFT_OUT => 's-first',
        Reasons::LAST_DATE_BEFORE_FIRST => 's-last',
        Reasons::TIMES_INVALID => 's-times',
        Reasons::LAST_DATE_AND_TIMES => 's-times',
    ];

    /** The reasons that follow from an amount that could not be read, which is said on its field already. */
    private const OF_UNREAD_AMOUNTS = [Reasons::LINES_NOT_EQUAL_AMOUNT, Reasons::UNBALANCED, Reasons::NO_LINES, Reasons::FEWER_THAN_TWO_LINES, Reasons::AMOUNT_NOT_ABOVE_ZERO];

    /** The words for a small count at the start of a sentence. */
    private const COUNTS = [1 => 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];

    /** "bill", "journal entry": what it fills in, in a sentence. */
    public static function noun(string $kind): string
    {
        return mb_strtolower(self::KINDS[$kind]);
    }

    /** What its contact is called. */
    public static function who(string $kind): string
    {
        return $kind === Schedule::KIND_INVOICE ? 'Customer' : 'Vendor';
    }

    /** "Every month", "Every 2 weeks". */
    public static function every(int $every, string $unit): string
    {
        return $every === 1 ? "Every {$unit}" : "Every {$every} {$unit}s";
    }

    /** "Every month, 12 times", "Every 2 weeks, until Nov 30, 2028": how often, and its end when it has one. */
    public static function howOften(Schedule $schedule): string
    {
        return self::every($schedule->every, $schedule->unit).match (true) {
            $schedule->times !== null => ', '.Figures::count($schedule->times, 'time', 'times'),
            $schedule->last_date !== null => ', until '.Figures::short(Dates::plain((string) $schedule->last_date)),
            default => '',
        };
    }

    /** "second", "third", "12th": which time a date is due. */
    public static function ordinal(int $number): string
    {
        return [2 => 'second', 'third', 'fourth', 'fifth'][$number] ?? $number.(in_array($number % 100, [11, 12, 13], true) ? 'th' : ([1 => 'st', 'nd', 'rd'][$number % 10] ?? 'th'));
    }

    public static function countWord(int $count): string
    {
        return self::COUNTS[$count] ?? number_format($count);
    }

    /**
     * What stops a date's document from being made, and what to do about it.
     *
     * @param  list<Repair>  $repairs
     */
    public static function toRepair(array $repairs, Schedule $schedule): string
    {
        $accounts = $schedule->lines->map(static fn ($line): ?LedgerAccount => $line->account)->push($schedule->account)->filter();

        return "It can't be made: ".implode(' ', array_map(static function (Repair $repair) use ($schedule, $accounts): string {
            $account = $accounts->first(static fn (LedgerAccount $account): bool => ExpenseWords::account($account) === $repair->name);
            $who = $schedule->kind === Schedule::KIND_INVOICE ? 'customer' : 'vendor';

            return match (true) {
                $account?->retired_at !== null => self::retired($repair->name, $account->retired_at).' Choose another account in the schedule, or bring the account back.',
                $account === null && $schedule->contact?->retired_at !== null => self::retired($repair->name, $schedule->contact->retired_at)." Choose another {$who} in the schedule, or bring the {$who} back.",
                default => $repair->refusal->sentence,
            };
        }, $repairs));
    }

    private static function retired(string $name, mixed $at): string
    {
        return "{$name} was retired on ".Dates::words(Clock::local($at)->format('Y-m-d')).'.';
    }

    /**
     * Why a schedule wasn't saved, each reason on its field; one about a field that has a problem already is left out.
     *
     * @param  list<Refusal>  $refusals
     * @param  Collection<int, LedgerAccount>  $chart  by id
     */
    public static function refused(array $refusals, ScheduleForm $form, Problems $problems, Collection $chart): void
    {
        $unread = $problems->any();
        $document = $form->document;

        foreach ($refusals as $refusal) {
            if ($unread && in_array($refusal->reason, self::OF_UNREAD_AMOUNTS, true)) {
                continue;
            }

            $field = self::ofTheSchedule($refusal, $form->kind);

            if ($field !== null) {
                if ($problems->field($field) === null) {
                    $problems->add(match ($refusal->reason) {
                        Reasons::DATE_INVALID => $field === 's-last' ? 'Enter the last date as a whole date, such as 2028-11-30, or leave it empty.' : 'Enter the first date as a whole date, such as 2027-12-01.',
                        default => $refusal->sentence,
                    }, $field);
                }

                continue;
            }

            match (true) {
                $document instanceof ExpenseForm => self::ofMoneyOut($refusal, $form->kind, $document, $problems, $chart),
                $document instanceof InvoiceForm => self::ofAnInvoice($refusal, $document, $problems),
                $document instanceof EntryForm => app(EntryWords::class)->entry(new Refused([$refusal]), $document, $problems),
            };
        }
    }

    /** The field of a reason about the schedule itself, or null when it is about what it fills in. */
    private static function ofTheSchedule(Refusal $refusal, string $kind): ?string
    {
        if ($refusal->line !== null) {
            return null;
        }

        return match (true) {
            $refusal->reason === Reasons::DATE_INVALID && str_starts_with($refusal->sentence, 'The last date') => 's-last',
            $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'A schedule\'s name') => 's-name',
            $refusal->reason === Reasons::TOO_LONG => match ($kind) {
                Schedule::KIND_BILL => 'b-memo', Schedule::KIND_EXPENSE => 'x-memo', Schedule::KIND_INVOICE => 'd-memo', default => 'entry-memo',
            },
            // An empty amount is allowed, and what the lines come to is the schedule's own rule.
            $refusal->reason === Reasons::LINES_NOT_EQUAL_AMOUNT => $kind === Schedule::KIND_BILL ? 'b-amount' : 'x-amount',
            default => self::OF_THE_SCHEDULE[$refusal->reason] ?? null,
        };
    }

    /** @param Collection<int, LedgerAccount> $chart */
    private static function ofMoneyOut(Refusal $refusal, string $kind, ExpenseForm $form, Problems $problems, Collection $chart): void
    {
        $kind === Schedule::KIND_BILL
            ? BillWords::refused([$refusal], BillForm::of($form), null, $problems, $chart, null)
            : ExpenseWords::refused([$refusal], $form, $problems, $chart, null);
    }

    private static function ofAnInvoice(Refusal $refusal, InvoiceForm $form, Problems $problems): void
    {
        $row = $refusal->line === null ? null : ($form->rowOfLine()[$refusal->line] ?? $refusal->line);
        $words = $row === null ? $refusal->sentence : str_replace("Line {$refusal->line}", "Line {$row}", $refusal->sentence);

        [$field, $short] = match ($refusal->reason) {
            Reasons::CUSTOMER_REQUIRED, Reasons::NOT_A_CUSTOMER, Reasons::CUSTOMER_RETIRED => ['d-customer', null],
            Reasons::NO_LINES => ['d1-desc', null],
            Reasons::DESCRIPTION_REQUIRED => ["d{$row}-desc", 'Give a description.'],
            Reasons::QUANTITY_NOT_ABOVE_ZERO => ["d{$row}-qty", 'Give a quantity above zero, or leave it empty.'],
            Reasons::ZERO_LINE => ["d{$row}-price", 'Give a unit price, or leave it empty.'],
            Reasons::ACCOUNT_NOT_INCOME => ["d{$row}-account", 'Choose an income account that is not retired.'],
            default => [null, null],
        };

        if ($field === null) {
            DraftWords::saving([$refusal], $form->rowOfLine(), $problems);
        } elseif ($problems->field($field) === null) {
            $problems->add($refusal->reason === Reasons::CUSTOMER_REQUIRED ? 'Choose the customer.' : $words, $field, $short, null, $row);
        }
    }

    /**
     * What a change changed, a sentence for each thing.
     *
     * @param  array<string, mixed>  $before  as App\Recurring\Schedules::describe() gives them
     * @param  array<string, mixed>  $after
     * @param  Collection<int, LedgerAccount>  $chart  by id
     * @param  Collection<int, Contact>  $contacts  by id
     * @return list<string>
     */
    public static function changes(array $before, array $after, Collection $chart, Collection $contacts): array
    {
        $sentences = [];
        $say = static function (string $what, ?string $was, ?string $is, string $none) use (&$sentences): void {
            if ($was !== $is) {
                $sentences[] = sprintf('%s, until then %s, is %s.', $what, $was ?? $none, $is ?? $none);
            }
        };
        $quoted = static fn (?string $text): ?string => $text === null ? null : "\"{$text}\"";
        $contact = static fn (array $of): ?string => $of['contact_id'] === null ? null : (string) $contacts->get($of['contact_id'])?->name;
        $account = static fn (array $of): ?string => $of['account_id'] === null || ! $chart->has($of['account_id']) ? null : ExpenseWords::account($chart[$of['account_id']]);
        $amount = static fn (array $of): ?string => ($minor = ScheduleForms::total($of['kind'], $of['lines'])) === null ? null : Settling::words($minor);
        // A line without its amounts, which are said as one.
        $lines = static fn (array $of): array => array_map(static fn (array $line): array => array_diff_key($line, ['amount_minor' => 0, 'unit_price_minor' => 0, 'quantity' => 0]), $of['lines']);

        $say('The name', $quoted($before['name']), $quoted($after['name']), 'empty');
        $say('How often', self::whole($before), self::whole($after), 'not given');
        $say($after['kind'] === Schedule::KIND_INVOICE ? 'The customer' : 'The vendor', $contact($before), $contact($after), 'not named');
        $say('The account it is paid from', $account($before), $account($after), 'not given');
        $say('The method', $before['method'] === null ? null : self::method($before['method']), $after['method'] === null ? null : self::method($after['method']), 'not given');
        $say('The memo', $quoted($before['memo']), $quoted($after['memo']), 'empty');
        $say('The amount', $amount($before), $amount($after), 'asked for each time');

        if ($lines($before) !== $lines($after) || ($before['lines'] !== $after['lines'] && $amount($before) === $amount($after))) {
            $sentences[] = 'What its lines say was changed.';
        }

        return $sentences;
    }

    private static function method(string $method): string
    {
        return mb_strtolower(ExpenseWords::method($method, null));
    }

    /** "every 2 weeks from December 17, 2027, 12 times". @param array<string, mixed> $of */
    private static function whole(array $of): string
    {
        return lcfirst(self::every($of['every'], $of['unit'])).' from '.Dates::words($of['first_date']).match (true) {
            $of['times'] !== null => ', '.Figures::count($of['times'], 'time', 'times'),
            $of['last_date'] !== null => ' until '.Dates::words($of['last_date']),
            default => '',
        };
    }
}
