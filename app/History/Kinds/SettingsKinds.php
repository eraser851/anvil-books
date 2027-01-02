<?php

namespace App\History\Kinds;

use Anvil\Platform\Password\SetPassword;
use App\Checks\FaultWords;
use App\Checks\StoredCheckRecord;
use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Invoicing\DocumentNumbers;
use App\Ledger\Sequences;
use Closure;

/** Items, sales tax rates, settings, numbering, the business's details and the password, and the checks of the books. */
final class SettingsKinds
{
    private const NUMBERED = [
        Sequences::JOURNAL => 'journal entry',
        Sequences::OPENING => 'opening entry',
        DocumentNumbers::INVOICE => 'invoice',
        DocumentNumbers::CREDIT_NOTE => 'credit note',
        DocumentNumbers::CARRIED_IN_CREDIT => 'carried-in credit',
        DocumentNumbers::ESTIMATE => 'estimate',
    ];

    /** @return array<string, Kind> */
    public static function all(): array
    {
        $item = static fn (Record $r): ?Row => $r->link('Item', (string) $r->subject('item')?->name, 'sales.items.edit');
        $rate = static fn (Record $r): ?Row => $r->subject('sales_tax_rate') === null ? null : $r->link('Sales tax rates', 'The list of rates', 'sales.tax');
        $invoicing = static fn (Record $r): ?Row => $r->link('Settings', 'Invoicing', 'invoicing-settings.edit');
        $itemName = static fn (Record $r): string => (string) $r->subject('item')?->name;

        return [
            Action::ITEM_CREATED => new Kind(
                Group::Settings,
                static fn (Record $r): string => "Item {$r->is->text('name')} added",
                static fn (Record $r): array => ListKinds::listed($r->is, self::item()),
                $item,
            ),
            Action::ITEM_CHANGED => new Kind(
                Group::Settings,
                static fn (Record $r): string => ListKinds::onlyNameChanged($r)
                    ? "Item {$r->was->text('name')} renamed to {$r->is->text('name')}"
                    : 'Item'.Words::after(' ', $r->was->has('name') ? $r->was->text('name') : $itemName($r)).' changed',
                static fn (Record $r): array => $r->changes(self::item()),
                $item,
                static fn (Record $r): string => 'Item'.Words::after(' ', $r->was->has('name') ? $r->was->text('name') : $itemName($r)).(ListKinds::onlyNameChanged($r) ? ' renamed' : ' changed'),
            ),
            Action::ITEM_RETIRED => ListKinds::retired('Item', $itemName, 'retired', $item, Group::Settings),
            Action::ITEM_RESTORED => ListKinds::retired('Item', $itemName, 'brought back', $item, Group::Settings),
            Action::ITEM_DELETED => new Kind(
                Group::Settings,
                static fn (Record $r): string => 'Item'.Words::after(' ', $r->was->text('name')).' deleted',
                static fn (Record $r): array => ListKinds::listed($r->was, self::item()),
            ),

            Action::TAX_RATE_ADDED => new Kind(
                Group::Settings,
                static fn (Record $r): string => "{$r->is->text('name')} rate of {$r->is->rate('rate_millionths')} added, from {$r->is->date('starts_on')}",
                static fn (Record $r): array => ListKinds::listed($r->is, self::rate()),
                $rate,
            ),
            Action::TAX_RATE_CHANGED => new Kind(
                Group::Settings,
                static function (Record $r): string {
                    $now = $r->subject('sales_tax_rate');
                    $name = $r->was->has('name') ? $r->was->text('name') : (string) ($now->name ?? 'Sales tax');
                    $rate = $r->was->has('rate_millionths') ? $r->was->rate('rate_millionths') : ($now === null ? '' : Values::percent((int) $now->rate_millionths));

                    return "{$name} rate".Words::after(' of ', $rate).' changed';
                },
                static fn (Record $r): array => $r->changes(self::rate()),
                $rate,
            ),
            Action::TAX_RATE_REMOVED => new Kind(
                Group::Settings,
                static fn (Record $r): string => "{$r->was->text('name')} rate of {$r->was->rate('rate_millionths')} removed",
                static fn (Record $r): array => ListKinds::listed($r->was, self::rate()),
            ),

            Action::INVOICING_SETTINGS_CHANGED => new Kind(
                Group::Settings,
                static fn (Record $r): string => match ($r->is->keys()) {
                    ['note'] => 'Note printed on new invoices '.Words::verb($r, 'note'),
                    ['terms_days'] => 'Payment terms of new invoices '.Words::verb($r, 'terms_days'),
                    ['start_date'] => ($date = $r->is->date('start_date')) === '' ? 'Invoicing start date removed' : "Invoicing start date set to {$date}",
                    default => 'Invoicing settings changed',
                },
                static fn (Record $r): array => $r->changes([
                    'Payment terms' => ['terms_days', static fn (Values $of): string => $of->days('terms_days')],
                    'Note printed on new invoices' => ['note', static fn (Values $of): string => $of->text('note')],
                    'Invoicing start date' => ['start_date', static fn (Values $of): string => $of->date('start_date')],
                ]),
                $invoicing,
            ),

            Action::PAYABLES_SETTINGS_CHANGED => new Kind(
                Group::Settings,
                static fn (Record $r): string => ($date = $r->is->date('start_date')) === '' ? 'Start date for bills removed' : "Start date for bills set to {$date}",
                static fn (Record $r): array => $r->changes(['Start date for bills' => ['start_date', static fn (Values $of): string => $of->date('start_date')]]),
                static fn (Record $r): ?Row => $r->link('Settings', 'Bills', 'bills-settings.edit'),
            ),

            Action::SEQUENCE_NEXT_SET => new Kind(
                Group::Settings,
                static fn (Record $r): string => 'Next '.(($what = $r->is->oneOf('key', self::NUMBERED)) === '' ? '' : "{$what} ")."number set to {$r->is->text('next')}",
                static function (Record $r): array {
                    $r->was->leave('key', 'year');
                    $r->is->leave('key');
                    $year = $r->is->whole('year');

                    return [
                        $r->change('Next number', 'next', static fn (Values $of): string => $of->text('next')),
                        // 0 is a numbering that does not begin again each year.
                        new Row('Year', $year === null || $year === 0 ? '' : (string) $year),
                    ];
                },
            ),

            Action::BUSINESS_DETAILS_CHANGED => new Kind(
                Group::Settings,
                static function (Record $r): string {
                    $keys = array_values(array_intersect(['name', 'address', 'phone', 'email'], $r->is->keys()));

                    return 'Business '.($keys === [] ? 'details' : Words::listed($keys)).' '.Words::verb($r, ...$keys);
                },
                static fn (Record $r): array => $r->changes([
                    'Business name' => ['name', static fn (Values $of): string => $of->text('name')],
                    'Address' => ['address', static fn (Values $of): string => $of->text('address')],
                    'Phone' => ['phone', static fn (Values $of): string => $of->text('phone')],
                    'Email' => ['email', static fn (Values $of): string => $of->text('email')],
                ]),
                static fn (Record $r): ?Row => $r->link('Settings', 'Branding', 'branding.edit'),
            ),

            Action::PASSWORD_CHANGED => new Kind(
                Group::Settings,
                static fn (Record $r): string => 'Password changed; other browsers signed out',
                self::password(...),
            ),
            Action::PASSWORD_RESET => new Kind(
                Group::Settings,
                static fn (Record $r): string => match ($r->is->raw('how')) {
                    SetPassword::FROM_THE_MENU => "Password reset from this computer's menu",
                    SetPassword::ON_THE_SERVER => 'Password reset by a command on the server',
                    default => 'Password reset',
                },
                self::password(...),
            ),

            Action::LEDGER_CHECKED => new Kind(
                Group::Checks,
                static function (Record $r): string {
                    $faults = count($r->is->each('faults'));

                    return 'Ledger checked: '.match (true) {
                        $r->is->yes('passed') === 'Yes' => 'nothing wrong',
                        $faults === 0 => 'something is wrong',
                        default => Words::counted($faults, 'problem', 'problems').' found',
                    };
                },
                static fn (Record $r): array => [
                    new Row('Nothing wrong', $r->is->yesOrNo('passed')),
                    new Row('Entries', self::number($r->is, 'entries')),
                    new Row('Lines', self::number($r->is, 'lines')),
                    new Row('Debits', $r->is->money('debits')),
                    new Row('Credits', $r->is->money('credits')),
                    new Row('What was found', $r->is->joined('faults', static function (Values $of): string {
                        $of->leave('code');

                        return $of->text('sentence');
                    }, "\n")),
                ],
                static fn (Record $r): ?Row => $r->link('The check', 'About this app', 'about.show'),
            ),

            Action::DOCUMENTS_CHECKED => new Kind(
                Group::Checks,
                static function (Record $r): string {
                    $found = (int) $r->is->whole('found');
                    $ended = $r->is->each('unfinished') === [];

                    return 'Stored documents and files checked: '.match (true) {
                        $r->is->yes('passed') === 'Yes' => 'nothing wrong',
                        $found === 0 => $ended ? 'something is wrong' : 'not finished',
                        default => Words::counted($found, 'problem', 'problems').' found'.($ended ? '' : ', and not finished'),
                    };
                },
                static fn (Record $r): array => [
                    new Row('Nothing wrong', $r->is->yesOrNo('passed')),
                    new Row('Invoices', self::number($r->is, 'invoices')),
                    new Row('Credit notes', self::number($r->is, 'credit_notes')),
                    new Row('Estimates', self::number($r->is, 'estimates')),
                    new Row('Attached files', self::number($r->is, 'receipts')),
                    new Row('Bills, their payments and vendor credits', self::number($r->is, 'bills')),
                    new Row('Schedules', self::number($r->is, 'schedules')),
                    new Row('Dates of schedules answered', self::number($r->is, 'answers')),
                    new Row('Not checked to the end', $r->is->joined('unfinished', static fn (Values $of): string => $of->oneOf('part', StoredCheckRecord::PARTS))),
                    new Row('Folders that could not be opened', $r->is->joined('folders', static fn (Values $of): string => $of->oneOf('of', StoredCheckRecord::FOLDERS))),
                    new Row('What was found', $r->is->joined('faults', FaultWords::sentence(...), "\n")),
                    new Row('Found and not listed', self::unlisted($r->is)),
                ],
                static fn (Record $r): ?Row => $r->link('The check', 'About this app', 'about.show'),
            ),
        ];
    }

    /** Whose, how, and what was signed out. Nothing of the password is recorded. @return list<Row> */
    private static function password(Record $r): array
    {
        return [
            new Row('Whose password', $r->is->text('name')),
            new Row('How', $r->is->oneOf('how', [SetPassword::FROM_THE_MENU => "From this computer's menu", SetPassword::ON_THE_SERVER => 'By a command on the server'])),
            new Row('Browsers signed out', $r->is->oneOf('signed_out', ['all' => 'All of them', 'others' => 'All but the one it was changed in'])),
        ];
    }

    /** How many problems a check found beyond those it kept. */
    private static function unlisted(Values $of): string
    {
        $more = (int) $of->whole('found') - count($of->each('faults'));

        return $more > 0 ? number_format($more) : '';
    }

    private static function number(Values $of, string $key): string
    {
        $number = $of->whole($key);

        return $number === null ? '' : number_format($number);
    }

    /** @return array<string, array{string, Closure(Values): string}> */
    private static function item(): array
    {
        return [
            'Name' => ['name', static fn (Values $of): string => $of->text('name')],
            'Description' => ['description', static fn (Values $of): string => $of->text('description')],
            'Unit price' => ['unit_price_minor', static fn (Values $of): string => $of->money('unit_price_minor')],
            'Income account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
            'Taxed' => ['taxable', static fn (Values $of): string => $of->yesOrNo('taxable')],
        ];
    }

    /** @return array<string, array{string, Closure(Values): string}> */
    private static function rate(): array
    {
        return [
            'Name' => ['name', static fn (Values $of): string => $of->text('name')],
            'Rate' => ['rate_millionths', static fn (Values $of): string => $of->rate('rate_millionths')],
            'From' => ['starts_on', static fn (Values $of): string => $of->date('starts_on')],
        ];
    }
}
