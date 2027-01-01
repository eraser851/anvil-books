<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Ledger\Chart;
use Closure;

/** The chart of accounts and the contacts, with what is kept of customers and vendors. */
final class ListKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        $account = static fn (Record $r): ?Row => ($found = $r->subject('account')) === null ? null : $r->link('Account', Values::accountName($found), 'accounts.edit');
        $contact = static fn (Record $r): ?Row => $r->link('Contact', $r->contactName($r->id()), 'contacts.show');
        $customer = static fn (Record $r): ?Row => $r->link('Customer', $r->contactName($r->id()), 'contacts.show');
        $vendor = static fn (Record $r): ?Row => $r->link('Vendor', $r->contactName($r->id()), 'contacts.show');

        return [
            Action::ACCOUNT_CREATED => new Kind(
                Group::Accounts,
                static fn (Record $r): string => "Account {$r->is->text('code')} {$r->is->text('name')} added",
                static fn (Record $r): array => self::listed($r->is, self::account()),
                $account,
            ),
            Action::ACCOUNT_CHANGED => new Kind(
                Group::Accounts,
                static fn (Record $r): string => self::onlyNameChanged($r)
                    ? "Account {$r->subject('account')?->code} renamed to {$r->is->text('name')}"
                    : trim('Account '.($r->was->has('code') ? $r->was->text('code') : (string) $r->subject('account')?->code).' '.($r->was->has('name') ? $r->was->text('name') : (string) $r->subject('account')?->name)).' changed',
                static fn (Record $r): array => $r->changes(self::account()),
                $account,
                static fn (Record $r): string => "Account {$r->subject('account')?->code} ".(self::onlyNameChanged($r) ? 'renamed' : 'changed'),
            ),
            Action::ACCOUNT_RETIRED => self::retired('Account', static fn (Record $r): string => ($found = $r->subject('account')) === null ? '' : Values::accountName($found), 'retired', $account),
            Action::ACCOUNT_RESTORED => self::retired('Account', static fn (Record $r): string => ($found = $r->subject('account')) === null ? '' : Values::accountName($found), 'brought back', $account),

            Action::CHART_ADDED => new Kind(
                Group::Accounts,
                static fn (Record $r): string => match ($r->is->raw('from')) {
                    'standard chart' => 'Standard chart of accounts added',
                    'empty chart' => 'Smallest chart of accounts added',
                    'CSV file' => 'Chart of accounts added from a CSV file',
                    default => 'Accounts added to the chart',
                }.Words::after(', ', Words::counted($r->is->whole('accounts'), 'account', 'accounts')),
                static fn (Record $r): array => [
                    new Row('Where they came from', $r->is->oneOf('from', ['standard chart' => 'The standard chart', 'empty chart' => 'The smallest chart: only the accounts the books cannot do without', 'CSV file' => 'A CSV file'])),
                    new Row('Accounts added', (string) $r->is->whole('accounts')),
                    new Row('There already', (string) $r->is->whole('already_there')),
                ],
                static fn (Record $r): ?Row => $r->link('Accounts', 'The chart of accounts', 'accounts'),
            ),

            Action::CONTACT_CREATED => new Kind(
                Group::Accounts,
                static fn (Record $r): string => "Contact {$r->is->text('name')} added",
                static fn (Record $r): array => array_filter(self::listed($r->is, self::contact()), static fn (Row $row): bool => $row->text !== 'No'),
                $contact,
            ),
            Action::CONTACT_CHANGED => new Kind(
                Group::Accounts,
                static fn (Record $r): string => self::onlyNameChanged($r)
                    ? "Contact {$r->was->text('name')} renamed to {$r->is->text('name')}"
                    : 'Contact'.Words::after(' ', $r->was->has('name') ? $r->was->text('name') : $r->contactName($r->id())).' changed',
                static fn (Record $r): array => $r->changes(self::contact()),
                $contact,
                static fn (Record $r): string => 'Contact'.Words::after(' ', $r->was->has('name') ? $r->was->text('name') : $r->contactName($r->id())).(self::onlyNameChanged($r) ? ' renamed' : ' changed'),
            ),
            Action::CONTACT_BECAME_CUSTOMER => new Kind(
                Group::Accounts,
                static fn (Record $r): string => (($name = $r->contactName($r->id())) === '' ? 'A contact' : $name).' became a customer',
                static function (Record $r): array {
                    $r->is->leave('invoice_id', 'number');

                    return [$r->change('Customer', 'is_customer', static fn (Values $of): string => $of->yesOrNo('is_customer'))];
                },
                $contact,
            ),
            Action::CONTACT_RETIRED => self::retired('Contact', static fn (Record $r): string => $r->contactName($r->id()), 'retired', $contact),
            Action::CONTACT_RESTORED => self::retired('Contact', static fn (Record $r): string => $r->contactName($r->id()), 'brought back', $contact),

            Action::CUSTOMER_CHANGED => new Kind(
                Group::Accounts,
                static function (Record $r): string {
                    $name = ($name = $r->contactName($r->id())) === '' ? 'a customer' : $name;
                    $keys = $r->is->keys();

                    return match (true) {
                        $keys === ['terms_days'] => "Payment terms of {$name} ".self::set($r, 'terms_days'),
                        in_array('terms_days', $keys, true) => "Payment terms and sales tax of {$name} changed",
                        in_array('tax_exempt', $keys, true) => ucfirst($name).($r->is->yes('tax_exempt') === 'Yes' ? ' marked exempt from sales tax' : ' no longer exempt from sales tax'),
                        default => "Sales tax exemption of {$name} changed",
                    };
                },
                static fn (Record $r): array => $r->changes([
                    'Payment terms' => ['terms_days', static fn (Values $of): string => $of->days('terms_days')],
                    'Exempt from sales tax' => ['tax_exempt', static fn (Values $of): string => $of->yesOrNo('tax_exempt')],
                    'Note about the exemption' => ['tax_exempt_note', static fn (Values $of): string => $of->text('tax_exempt_note')],
                ]),
                $customer,
            ),
            Action::VENDOR_CHANGED => new Kind(
                Group::Accounts,
                static function (Record $r): string {
                    $name = ($name = $r->contactName($r->id())) === '' ? 'a vendor' : $name;

                    return $r->is->has('vendor_terms_days')
                        ? "Payment terms of {$name} ".self::set($r, 'vendor_terms_days')
                        : "Default account of {$name} ".self::set($r, 'default_account_id');
                },
                static fn (Record $r): array => $r->changes([
                    'Default account' => ['default_account_id', static fn (Values $of): string => $of->account('default_account_id')],
                    'Payment terms' => ['vendor_terms_days', static fn (Values $of): string => $of->days('vendor_terms_days')],
                ]),
                $vendor,
            ),
        ];
    }

    /** @param  Closure(Record): string  $name  @param Closure(Record): (Row|null) $about */
    public static function retired(string $what, Closure $name, string $verb, Closure $about, Group $group = Group::Accounts): Kind
    {
        return new Kind(
            $group,
            static fn (Record $r): string => $what.Words::after(' ', $name($r))." {$verb}",
            static fn (Record $r): array => [Words::retired($r)],
            $about,
        );
    }

    /**
     * @param  array<string, array{string, Closure(Values): string}>  $fields
     * @return list<Row>
     */
    public static function listed(Values $of, array $fields): array
    {
        return array_map(static fn (string $label): Row => new Row($label, $fields[$label][1]($of)), array_keys($fields));
    }

    /** "set", where a value is given for the first time; "changed" or "removed" otherwise. */
    private static function set(Record $r, string $key): string
    {
        return ($verb = Words::verb($r, $key)) === 'added' ? 'set' : $verb;
    }

    public static function onlyNameChanged(Record $r): bool
    {
        return $r->was->keys() === ['name'] && $r->is->keys() === ['name'];
    }

    /** @return array<string, array{string, Closure(Values): string}> */
    private static function account(): array
    {
        return [
            'Number' => ['code', static fn (Values $of): string => $of->text('code')],
            'Name' => ['name', static fn (Values $of): string => $of->text('name')],
            'Type' => ['type', static fn (Values $of): string => $of->oneOf('type', Chart::TYPE_LABELS)],
            'Kind' => ['subtype', static fn (Values $of): string => $of->oneOf('subtype', Chart::SUBTYPE_LABELS)],
            'Counts down' => ['contra', static fn (Values $of): string => $of->yes('contra')],
            'Used by the app as' => ['role', static fn (Values $of): string => $of->oneOf('role', Chart::ROLE_LABELS)],
            'Description' => ['description', static fn (Values $of): string => $of->text('description')],
        ];
    }

    /** @return array<string, array{string, Closure(Values): string}> */
    private static function contact(): array
    {
        return [
            'Name' => ['name', static fn (Values $of): string => $of->text('name')],
            'Customer' => ['is_customer', static fn (Values $of): string => $of->yesOrNo('is_customer')],
            'Vendor' => ['is_vendor', static fn (Values $of): string => $of->yesOrNo('is_vendor')],
            'Email' => ['email', static fn (Values $of): string => $of->text('email')],
            'Phone' => ['phone', static fn (Values $of): string => $of->text('phone')],
            'Address' => ['address', static fn (Values $of): string => $of->text('address')],
            'Note' => ['note', static fn (Values $of): string => $of->text('note')],
        ];
    }
}
