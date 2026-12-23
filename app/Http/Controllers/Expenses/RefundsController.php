<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\VendorRefunds;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\FormWords;
use App\Http\Sales\Settling;
use App\Ledger\Lock;
use App\Models\DocumentVoid;
use App\Models\Expense;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Recording a vendor refund (the expenses plan's section G; mockups/books-0.8,
 * BM164 and BM165): the expense form turned around, for an expense or for none.
 * The rules are App\Expenses\VendorRefunds'; its page and its void are an
 * expense's (ExpensesController, ExpenseVoidsController).
 */
class RefundsController extends MoneyOutController
{
    protected const KIND = Expense::KIND_VENDOR_REFUND;

    public function __construct(private readonly VendorRefunds $refunds, Lock $lock)
    {
        parent::__construct($lock);
    }

    /** An empty form, one for a vendor (?vendor=), or one for an expense (?expense=), dated today or, when the expense is later, its own date. */
    public function create(Request $request): Response|RedirectResponse
    {
        $id = $request->query('expense');

        if (! is_string($id) || ! ctype_digit($id)) {
            $vendor = $request->query('vendor');

            return $this->page(ExpenseForm::refund(Clock::date(), null, is_string($vendor) && ctype_digit($vendor) ? $vendor : ''), new Problems);
        }

        $expense = Expense::query()->findOrFail((int) $id);

        // Only an expense that stands is refunded, and a refund needs a vendor.
        if ($expense->kind !== Expense::KIND_EXPENSE || DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id)->exists()) {
            return redirect()->route('expenses.show', $expense);
        }

        return $this->page(ExpenseForm::refund(Settling::startDate(Clock::date(), substr((string) $expense->expense_date, 0, 10)), $expense), new Problems);
    }

    protected function preview(array $fields): array
    {
        return $this->refunds->preview($fields);
    }

    protected function write(array $fields, string $key): Expense
    {
        return $this->refunds->record($fields, $key);
    }

    protected function page(ExpenseForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();

        return response()->view('expenses.form', [
            'words' => FormWords::for(Expense::KIND_VENDOR_REFUND),
            'form' => $form,
            'placed' => $form->placed(),
            'problems' => $problems,
            'chart' => $chart,
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'methods' => ExpenseChoices::methods(),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => null,
            'refundable' => ExpenseChoices::refundable($form->vendor, $form->more['refunds'], $form->date),
        ], $code);
    }
}
