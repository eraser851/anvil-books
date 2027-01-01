<?php

namespace App\History;

use App\History\Kinds\BankKinds;
use App\History\Kinds\EstimateKinds;
use App\History\Kinds\ExpenseKinds;
use App\History\Kinds\InvoiceKinds;
use App\History\Kinds\JournalKinds;
use App\History\Kinds\ListKinds;
use App\History\Kinds\MoneyReceivedKinds;
use App\History\Kinds\ScheduleKinds;
use App\History\Kinds\SettingsKinds;

/**
 * The words of the history page: every action of Action, and how it is told.
 *
 * To add an action: name it in Action, then give it a Kind in the class of its
 * part of the books (App\History\Kinds). Tests fail for an action without one,
 * and for a value that is recorded and not told. An action this version does
 * not know (the books were open in a later one) is told by unknown().
 */
final class Kinds
{
    /** @var array<string, Kind>|null */
    private static ?array $all = null;

    /** @return array<string, Kind> by action */
    public static function all(): array
    {
        return self::$all ??= [
            ...InvoiceKinds::all(),
            ...EstimateKinds::all(),
            ...MoneyReceivedKinds::all(),
            ...ExpenseKinds::all(),
            ...JournalKinds::all(),
            ...BankKinds::all(),
            ...ScheduleKinds::all(),
            ...ListKinds::all(),
            ...SettingsKinds::all(),
        ];
    }

    public static function of(string $action): ?Kind
    {
        return self::all()[$action] ?? null;
    }

    /** A neutral sentence for a kind of record this version has no words for. */
    public static function unknown(): string
    {
        return 'A change this version has no words for';
    }

    /**
     * The actions of a group, those of schedules and receipts aside: these stand with the documents they are about (Lines::inGroup()).
     *
     * @return list<string>
     */
    public static function actionsIn(Group $group): array
    {
        return array_keys(array_filter(self::all(), static fn (Kind $kind, string $action): bool => $kind->group === $group && ! in_array($action, Lines::BY_WHAT_THEY_ARE_ABOUT, true), ARRAY_FILTER_USE_BOTH));
    }
}
