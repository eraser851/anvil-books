<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\SalesTaxPayments;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Sales\Settling;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sales › Sales tax › Record a payment (the expenses plan's section F;
 * mockups/books-0.8, BM173 and BM174): the tax agency, the dates the payment
 * covers with the summary's figures for them, the tax collected and paid over,
 * and other lines. The rules are App\Expenses\SalesTaxPayments'; its page and
 * its void are an expense's.
 */
class TaxPaymentsController extends MoneyOutController
{
    protected const KIND = Expense::KIND_SALES_TAX_PAYMENT;

    public function __construct(
        private readonly SalesTaxPayments $payments,
        private readonly SalesTaxSummary $summary,
        Lock $lock,
    ) {
        parent::__construct($lock);
    }

    /**
     * The form for the dates asked for (?from=&to=), or the last whole quarter; the tax paid over starts as the net tax
     * those dates charged, or what the account holds when that is less. It is left empty when a payment that stands covers
     * any of those dates already.
     */
    public function create(Request $request): Response
    {
        $today = Clock::date();
        [$from, $to] = [$request->query('from'), $request->query('to')];

        if (! is_string($from) || ! is_string($to) || ! Dates::isDate($from) || ! Dates::isDate($to) || $to < $from) {
            [$from, $to] = self::lastQuarter($today);
        }

        $payable = SalesTaxPayments::payable();
        $over = $payable === null || self::paidFor($from, $to) ? 0 : min($this->summary->between($from, $to)['net']['tax'], SalesTaxPayments::holds($payable, $today));

        return $this->page(ExpenseForm::taxPayment($today, self::lastAgency(), $from, $to, $over > 0 ? Settling::typed($over) : ''), new Problems);
    }

    protected function preview(array $fields): array
    {
        return $this->payments->preview($fields);
    }

    protected function write(array $fields, string $key): Expense
    {
        return $this->payments->record($fields, $key);
    }

    protected function page(ExpenseForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();
        $payable = SalesTaxPayments::payable();
        ['tax_from' => $from, 'tax_to' => $to] = $form->more;
        $covers = Dates::isDate($from) && Dates::isDate($to) && $from <= $to;

        return response()->view('expenses.tax-payment', [
            'form' => $form,
            'totals' => $form->taxTotals(),
            'problems' => $problems,
            'chart' => $chart,
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'methods' => ExpenseChoices::methods(),
            'closedThrough' => $this->lock->closedThrough(),
            'payable' => $payable,
            'net' => $covers ? $this->summary->between($from, $to)['net']['tax'] : null,
            'holds' => $payable !== null && Dates::isDate($form->date) ? SalesTaxPayments::holds($payable, $form->date) : null,
        ], $code);
    }

    private static function paidFor(string $from, string $to): bool
    {
        return Expense::query()->where('kind', Expense::KIND_SALES_TAX_PAYMENT)->where('tax_from', '<=', $to)->where('tax_to', '>=', $from)
            ->whereNotIn('id', DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->select('document_id'))->exists();
    }

    /** The agency paid last, while it may still be paid; or none. */
    public static function lastAgency(): string
    {
        $id = Expense::query()->where('kind', Expense::KIND_SALES_TAX_PAYMENT)->orderByDesc('expense_date')->orderByDesc('id')->value('contact_id');

        return $id !== null && Contact::query()->whereKey($id)->whereNull('retired_at')->exists() ? (string) $id : '';
    }

    /** @return array{0: string, 1: string} the calendar quarter that ended last before a date */
    public static function lastQuarter(string $today): array
    {
        $year = (int) substr($today, 0, 4);
        $quarter = intdiv((int) substr($today, 5, 2) - 1, 3);
        [$year, $quarter] = $quarter === 0 ? [$year - 1, 4] : [$year, $quarter];

        return [sprintf('%04d-%02d-01', $year, $quarter * 3 - 2), Dates::monthEnd(sprintf('%04d-%02d-01', $year, $quarter * 3))];
    }
}
