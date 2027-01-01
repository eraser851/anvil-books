<?php

namespace App\History;

/**
 * What the history can be narrowed to (rulings R291 and R302), in the order of
 * the list. Every kind of record stands under one of them (Kinds). The value
 * is what the page's address says.
 */
enum Group: string
{
    case Invoices = 'invoices';
    case Estimates = 'estimates';
    case MoneyReceived = 'money-received';
    case Expenses = 'expenses';
    case Journal = 'journal';
    case Bank = 'bank';
    case Accounts = 'accounts';
    case Settings = 'settings';
    case Checks = 'checks';

    /** As the list on the page says it. */
    public function label(): string
    {
        return match ($this) {
            self::Invoices => 'Invoices and credit notes',
            self::Estimates => 'Estimates',
            self::MoneyReceived => 'Money received',
            self::Expenses => 'Expenses and bills',
            self::Journal => 'Transfers and journal',
            self::Bank => 'Bank',
            self::Accounts => 'Accounts and contacts',
            self::Settings => 'Settings and security',
            self::Checks => 'Checks of the books',
        };
    }

    /** "changes to invoices and credit notes", "check of the books": its records in a sentence, one or many of them. */
    public function counted(int $count): string
    {
        $noun = $count === 1 ? 'change' : 'changes';

        return match ($this) {
            self::Journal => "{$noun} to transfers and the journal",
            self::Bank => "bank {$noun}",
            self::Checks => ($count === 1 ? 'check' : 'checks').' of the books',
            default => "{$noun} to ".lcfirst($this->label()),
        };
    }
}
