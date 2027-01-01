<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Http\Recurring\ScheduleWords;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;

/**
 * Schedules and the answers to their dates. The group here is not used: each
 * stands with the documents its schedule makes (Lines::inGroup()).
 */
final class ScheduleKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        $about = static fn (Record $r): ?Row => $r->link('Schedule', (string) $r->subject('schedule')?->name, 'recurring.schedules.show');

        return [
            Action::SCHEDULE_CREATED => new Kind(
                Group::Journal,
                static fn (Record $r): string => 'Schedule'.Words::after(' ', $r->is->text('name')).' added',
                static function (Record $r): array {
                    $r->is->leave('version');

                    return [
                        ...array_map(static fn (string $label, array $field): Row => new Row($label, $field[1]($r->is)), array_keys(self::fields()), array_values(self::fields())),
                        ...$r->lines($r->is, self::line(...)),
                    ];
                },
                $about,
            ),

            Action::SCHEDULE_CHANGED => new Kind(
                Group::Journal,
                static fn (Record $r): string => 'Schedule'.Words::after(' ', $r->was->text('name')).($r->was->raw('name') !== $r->is->raw('name') ? Words::after(' changed and renamed to ', $r->is->text('name')) : ' changed'),
                static function (Record $r): array {
                    $r->was->leave('version');
                    $r->is->leave('version');

                    $often = [self::every($r->was), self::every($r->is)];

                    return [
                        ...$r->changes(array_diff_key(self::fields(), ['How often' => 0])),
                        $often[0] === $often[1] ? null : Row::change('How often', ...$often),
                        ...$r->lineChanges(array_diff_key(Words::saleFields(), ['Account' => 0]) + [
                            'Account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
                            'Amount' => ['amount_minor', static fn (Values $of): string => $of->money('amount_minor')],
                            'Contact' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
                            'Memo' => ['memo', static fn (Values $of): string => $of->text('memo')],
                        ]),
                    ];
                },
                $about,
            ),

            Action::SCHEDULE_RETIRED => new Kind(
                Group::Journal,
                static fn (Record $r): string => 'Schedule'.Words::after(' ', (string) $r->subject('schedule')?->name).' retired',
                static fn (Record $r): array => [Words::retired($r)],
                $about,
            ),

            Action::SCHEDULE_DATE_ANSWERED => new Kind(
                Group::Journal,
                self::answered(...),
                static function (Record $r): array {
                    $r->is->leave('document_id', 'document_type');
                    $attempt = $r->is->whole('attempt');
                    $schedule = (string) $r->subject('schedule')?->name;

                    return [
                        new Row('Schedule', $schedule),
                        new Row('For', $r->is->date('due_date')),
                        new Row('Answer', $r->is->oneOf('answer', [ScheduleOccurrence::MADE => 'Made from the schedule', ScheduleOccurrence::LINKED => 'Linked to what was recorded already', ScheduleOccurrence::SKIPPED => 'Skipped'])),
                        self::document($r),
                        new Row('Times this date was answered', $attempt === null || $attempt < 2 ? '' : (string) $attempt),
                        new Row('Reason', $r->is->text('reason')),
                    ];
                },
                $about,
            ),
        ];
    }

    private static function answered(Record $r): string
    {
        $schedule = (string) $r->subject('schedule')?->name;
        $id = $r->is->whole('document_id');
        $type = $r->is->raw('document_type');
        $date = $r->is->date('due_date');

        if ($r->is->raw('answer') === ScheduleOccurrence::SKIPPED) {
            return 'Schedule'.Words::after(' ', $schedule).' skipped'.Words::after(' for ', $date);
        }

        if ($r->is->raw('answer') === ScheduleOccurrence::LINKED) {
            return self::name($type, $id).' linked to the schedule'.Words::after(' ', $schedule).Words::after(' for ', $date);
        }

        $from = 'from the schedule'.Words::after(' ', $schedule);
        $of = $type === 'vendor_bill' || $type === 'expense' ? $r->names->get($type, $id) : null;
        $amount = new Values(['amount' => $of->total_minor ?? $of->amount_minor ?? null], $r->names);

        return match ($type) {
            'vendor_bill' => self::name($type, $id).Words::after(' from ', $r->contactName($of?->contact_id)).' recorded'.Words::after(', ', $amount->money('amount')).", {$from}",
            'expense' => self::name($type, $id).Words::after(' of ', $amount->money('amount')).Words::after(' to ', $r->contactName($of?->contact_id))." recorded, {$from}",
            default => self::name($type, $id)." made {$from}",
        };
    }

    /** "Bill 15", "Invoice draft": a draft's number means nothing, so it is not said. */
    private static function name(mixed $type, ?int $id): string
    {
        return match ($type) {
            'vendor_bill' => Words::numbered('Bill', $id),
            'expense' => Words::numbered('Expense', $id),
            'invoice_draft' => 'Invoice draft',
            'journal_draft' => 'Journal entry draft',
            default => 'A document',
        };
    }

    /** What the date became, when it is still there. */
    private static function document(Record $r): ?Row
    {
        $id = $r->is->whole('document_id');
        $type = $r->is->raw('document_type');

        return match ($type) {
            'vendor_bill' => $r->names->get($type, $id) === null ? null : $r->link('Bill', "Bill {$id}", 'expenses.bills.show', $id),
            'expense' => $r->names->get($type, $id) === null ? null : $r->link('Expense', Words::expense($r, $id), 'expenses.show', $id),
            'invoice_draft', 'journal_draft' => Words::draftNow($r, $type, $id),
            default => null,
        };
    }

    /** @return array<string, array{string, \Closure(Values): string}> */
    private static function fields(): array
    {
        return [
            'What it makes' => ['kind', static fn (Values $of): string => $of->oneOf('kind', ScheduleWords::KINDS)],
            'Name' => ['name', static fn (Values $of): string => $of->text('name')],
            'Contact' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
            'How often' => ['unit', self::every(...)],
            'First date' => ['first_date', static fn (Values $of): string => $of->date('first_date')],
            'Last date' => ['last_date', static fn (Values $of): string => $of->date('last_date')],
            'How many times' => ['times', static fn (Values $of): string => Words::counted($of->whole('times'), 'time', 'times')],
            'Memo' => ['memo', static fn (Values $of): string => $of->text('memo')],
            'Account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
            'Method' => ['method', static fn (Values $of): string => $of->method()],
        ];
    }

    /** "Every 2 weeks" */
    private static function every(Values $of): string
    {
        $every = $of->whole('every');
        $unit = $of->oneOf('unit', [Schedule::UNIT_WEEK => 'week', Schedule::UNIT_MONTH => 'month']);

        return $every === null || $unit === '' ? '' : ScheduleWords::every($every, $unit);
    }

    private static function line(Values $line): string
    {
        $line->item('item_id');
        $line->yesOrNo('taxable');
        $at = trim($line->quantity('quantity').Words::after(' at ', $line->money('unit_price_minor')));

        return implode(', ', array_filter([
            $line->text('description'), $at, $line->account('account_id'), $line->money('amount_minor'), $line->contact('contact_id'), $line->text('memo'), $line->yes('taxable') === '' ? '' : 'taxed',
        ], static fn (string $part): bool => $part !== ''));
    }
}
