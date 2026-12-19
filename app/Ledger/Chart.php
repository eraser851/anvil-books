<?php

namespace App\Ledger;

/**
 * The fixed lists of the chart of accounts: the five types and their normal
 * sides, the subtypes and the type each belongs to, and the roles the engine
 * and later documents find an account by. People never edit these lists; the
 * chart's own rules (a subtype that matches its type, one account per role, a
 * type that does not change once posted to) are applied by the chart's
 * service, App\Ledger\ChartOfAccounts.
 */
final class Chart
{
    public const DEBIT = 'debit';

    public const CREDIT = 'credit';

    /** Each type and the side it grows on. A contra account grows on the other. */
    public const TYPES = [
        'asset' => self::DEBIT,
        'liability' => self::CREDIT,
        'equity' => self::CREDIT,
        'income' => self::CREDIT,
        'expense' => self::DEBIT,
    ];

    /** Each subtype and its type, in the order reports group them. */
    public const SUBTYPES = [
        'bank' => 'asset',
        'receivable' => 'asset',
        'other_current_asset' => 'asset',
        'fixed_asset' => 'asset',
        'accumulated_depreciation' => 'asset',
        'other_asset' => 'asset',
        'credit_card' => 'liability',
        'payable' => 'liability',
        'other_current_liability' => 'liability',
        'long_term_liability' => 'liability',
        'owners_equity' => 'equity',
        'owners_draws' => 'equity',
        'retained_earnings' => 'equity',
        'opening_balance_equity' => 'equity',
        'income' => 'income',
        'other_income' => 'income',
        'cost_of_sales' => 'expense',
        'expense' => 'expense',
        'other_expense' => 'expense',
    ];

    /** Each role and the type its account must have. At most one account has a role. */
    public const ROLES = [
        'receivables' => 'asset',
        'payables' => 'liability',
        'sales_tax_payable' => 'liability',
        'retained_earnings' => 'equity',
        'opening_balance_equity' => 'equity',
        'card_processor_clearing' => 'asset',
        'undeposited_funds' => 'asset',
        // Invoicing writes a bad debt off to this account by default (any expense account may be chosen).
        'bad_debts' => 'expense',
    ];

    /** The roles whose account's every line must name a contact. */
    public const ROLES_THAT_NEED_A_CONTACT = ['receivables', 'payables'];

    /** The subtypes whose accounts count down (a contra account) unless said otherwise. */
    public const CONTRA_SUBTYPES = ['accumulated_depreciation', 'owners_draws'];

    /** How a person reads each type. */
    public const TYPE_LABELS = [
        'asset' => 'Asset',
        'liability' => 'Liability',
        'equity' => 'Equity',
        'income' => 'Income',
        'expense' => 'Expense',
    ];

    /** How a person reads each subtype (the mockups' words). */
    public const SUBTYPE_LABELS = [
        'bank' => 'Bank',
        'receivable' => 'Receivable',
        'other_current_asset' => 'Other current asset',
        'fixed_asset' => 'Fixed asset',
        'accumulated_depreciation' => 'Accumulated depreciation',
        'other_asset' => 'Other asset',
        'credit_card' => 'Credit card',
        'payable' => 'Payable',
        'other_current_liability' => 'Other current liability',
        'long_term_liability' => 'Long-term liability',
        'owners_equity' => 'Owner\'s equity',
        'owners_draws' => 'Owner\'s draws',
        'retained_earnings' => 'Retained earnings',
        'opening_balance_equity' => 'Opening balance equity',
        'income' => 'Income',
        'other_income' => 'Other income',
        'cost_of_sales' => 'Cost of sales',
        'expense' => 'Expense',
        'other_expense' => 'Other expense',
    ];

    /** How a person reads each role. */
    public const ROLE_LABELS = [
        'receivables' => 'Receivables',
        'payables' => 'Payables',
        'sales_tax_payable' => 'Sales tax payable',
        'retained_earnings' => 'Retained earnings',
        'opening_balance_equity' => 'Opening balance equity',
        'card_processor_clearing' => 'Card processor clearing',
        'undeposited_funds' => 'Undeposited funds',
        'bad_debts' => 'Bad debts',
    ];

    /**
     * A type, subtype or role as a file or a person writes it ("Other current
     * asset", "owner's equity", "long-term liability", "other_current_asset")
     * turned into its key ("other_current_asset"): lower case, apostrophes
     * left out, spaces and hyphens as underscores. Whether the key is one of
     * the lists is the caller's question.
     */
    public static function key(string $written): string
    {
        $key = mb_strtolower(trim($written));
        $key = str_replace(['\'', "\u{2019}"], '', $key);

        return (string) preg_replace('/[\s\-_]+/u', '_', $key);
    }

    /** "an asset", "a liability": a type with its article, for sentences. */
    public static function aType(string $type): string
    {
        $word = mb_strtolower(self::TYPE_LABELS[$type] ?? $type);

        return (in_array($word[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ').$word;
    }

    /** An account's code: digits only, 3 to 6 of them. */
    public const CODE_PATTERN = '/^[0-9]{3,6}$/';

    public static function isCode(string $code): bool
    {
        return preg_match(self::CODE_PATTERN, $code) === 1;
    }

    /** The side an account of this type grows on: "debit" or "credit" (the other one for a contra account). */
    public static function normalSide(string $type, bool $contra = false): string
    {
        $side = self::TYPES[$type] ?? throw new \InvalidArgumentException("\"{$type}\" is not an account type.");

        return $contra ? ($side === self::DEBIT ? self::CREDIT : self::DEBIT) : $side;
    }

    /** Whether a subtype belongs to a type. */
    public static function subtypeFits(string $type, string $subtype): bool
    {
        return (self::SUBTYPES[$subtype] ?? null) === $type;
    }
}
