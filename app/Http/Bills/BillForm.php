<?php

namespace App\Http\Bills;

use App\Bills\BillForms;
use App\Expenses\Vendors;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\VendorBill;
use Illuminate\Http\Request;

/**
 * A new bill's form as typed (mockups/books-0.11, BM275 to BM278). Its vendor,
 * date, amount, memo, lines and request key are an expense's, so
 * App\Http\Expenses\ExpenseForm keeps them; its own are the vendor's number,
 * the due date and the tick "This is another bill".
 *
 * The due date comes from the vendor's terms (App\Expenses\Vendors), here and
 * never in the browser: the form comes back with the date it filled
 * ("due_filled"), so another vendor or bill date fills it again and a date the
 * person typed is never replaced.
 *
 * The tick holds the id of the bill that has the number, so it answers for that
 * bill alone: another number, or another vendor, that is used too is asked
 * about again.
 */
final class BillForm
{
    private function __construct(
        public readonly ExpenseForm $typed,
        public readonly string $number,
        public readonly string $due,
        public readonly string $dueFilled,
        public readonly string $another,
    ) {}

    /** A new bill's form: its date, one empty line, and the vendor it was opened for. */
    public static function blank(string $date, string $vendor = ''): self
    {
        return new self(ExpenseForm::blank($date, $vendor), '', '', '', '');
    }

    /** A bill's form around the fields it shares with an expense's: what a schedule fills in (App\Http\Recurring). */
    public static function of(ExpenseForm $typed): self
    {
        return new self($typed, '', '', '', '');
    }

    /**
     * The form "Void and copy" gives (BillVoids::copyForm()): the voided bill as it was, each of its receipts kept.
     *
     * @param  array<string, mixed>  $form
     * @param  list<int>  $receipts
     */
    public static function fromCopy(array $form, array $receipts): self
    {
        $typed = ExpenseForm::fromCopy([
            'expense_date' => $form['bill_date'], 'account_id' => null, 'contact_id' => $form['contact_id'], 'method' => null, 'reference' => null,
            'amount_minor' => $form['total_minor'], 'memo' => $form['memo'], 'lines' => $form['lines'], 'copied_from_expense_id' => $form['copied_from_vendor_bill_id'],
        ], $receipts);

        return new self($typed, (string) $form['number'], $form['due_date'], '', '');
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';

        return new self(ExpenseForm::fromRequest($request), $text('number'), $text('due'), $text('due_filled'), $text('another'));
    }

    /**
     * The same form with what the server fills: line 1's account from the vendor, the due date while none was typed over
     * it, and today for a bill date left empty, as App\Bills\Bills reads one.
     */
    public function filled(Vendors $vendors, string $today): self
    {
        $typed = $this->typed->withDefaultAccount($vendors, true);
        $typed = $typed->date === '' ? $typed->withDate($today) : $typed;

        if ($this->due !== '' && $this->due !== $this->dueFilled) {
            return new self($typed, $this->number, $this->due, $this->dueFilled, $this->another);
        }

        $vendor = $this->vendor();
        $due = $vendor === null || ! Dates::isDate($typed->date) ? '' : $vendors->dueDate($vendor, $typed->date);

        return new self($typed, $this->number, $due, $due, $this->another);
    }

    public function with(ExpenseForm $typed): self
    {
        return new self($typed, $this->number, $this->due, $this->dueFilled, $this->another);
    }

    public function vendor(): ?Contact
    {
        return ctype_digit($this->typed->vendor) ? Contact::query()->find((int) $this->typed->vendor) : null;
    }

    /** Whether the tick answers for this bill, the one that has the number. */
    public function isAnotherThan(?VendorBill $same): bool
    {
        return $same !== null && $this->another === (string) $same->id;
    }

    /**
     * The fields as App\Bills\Bills takes them. An amount that can't be read is a problem on its field, and null.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => $this->typed->vendor,
            'number' => $this->number,
            'another_bill' => $this->isAnotherThan(BillForms::sameNumber($this->vendor(), $this->number === '' ? null : $this->number)),
            'bill_date' => $this->typed->date,
            'due_date' => $this->due,
            'total_minor' => Settling::amount($this->typed->amount, $problems, 'b-amount', 'the amount'),
            'memo' => $this->typed->memo,
            'lines' => $this->typed->lines($problems),
            'copied_from_vendor_bill_id' => $this->typed->copiedFrom,
            'keep_receipts' => $this->typed->copiedFrom === null ? [] : $this->typed->kept,
        ];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        return array_diff_key($this->typed->hidden(), ['account' => true, 'method' => true, 'reference' => true])
            + ['number' => $this->number, 'due' => $this->due, 'due_filled' => $this->dueFilled, 'another' => $this->another];
    }
}
