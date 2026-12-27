<?php

namespace App\Http\Bills;

use App\Expenses\Vendors;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use App\Http\Sales\Settling;
use App\Models\Contact;
use App\Models\VendorBill;
use Illuminate\Http\Request;

/**
 * A vendor credit's form as typed (mockups/books-0.11, BM296 and BM297). Its
 * vendor, date, amount, memo, lines and request key are an expense's
 * (App\Http\Expenses\ExpenseForm), as a bill's are; its own are the vendor's
 * number and the bill it is for.
 */
final class CreditForm
{
    private function __construct(
        public readonly ExpenseForm $typed,
        public readonly string $number,
        public readonly string $bill,
    ) {}

    /** A new credit's form: its date, one empty line, and the vendor it was opened for. */
    public static function blank(string $date, string $vendor = ''): self
    {
        return new self(ExpenseForm::blank($date, $vendor), '', '');
    }

    /** One for a bill: its vendor and, when the bill has one line, that line's account. */
    public static function forBill(string $date, VendorBill $bill): self
    {
        $lines = $bill->lines()->get();
        $vendor = (string) $bill->contact_id;
        $blank = ExpenseForm::blank($date, $vendor);

        return $lines->count() !== 1 ? new self($blank, '', (string) $bill->id) : new self(new ExpenseForm(
            $date, '', $vendor, $vendor, '', '', '', '', '', [['account' => (string) $lines[0]->account_id, 'amount' => '', 'memo' => '']], null, $blank->key,
        ), '', (string) $bill->id);
    }

    /**
     * The form "Void and copy" gives (BillVoids::copyForm()): the voided credit as it was, each of its receipts kept.
     *
     * @param  array<string, mixed>  $form
     * @param  list<int>  $receipts
     */
    public static function fromCopy(array $form, array $receipts): self
    {
        $typed = ExpenseForm::fromCopy([
            'expense_date' => $form['credit_date'], 'account_id' => null, 'contact_id' => $form['contact_id'], 'method' => null, 'reference' => null,
            'amount_minor' => $form['total_minor'], 'memo' => $form['memo'], 'lines' => $form['lines'], 'copied_from_expense_id' => $form['copied_from_vendor_credit_id'],
        ], $receipts);

        return new self($typed, (string) $form['number'], (string) $form['vendor_bill_id']);
    }

    public static function fromRequest(Request $request): self
    {
        return new self(ExpenseForm::fromRequest($request), Sent::text($request, 'number'), Sent::text($request, 'bill'));
    }

    /** The same form with what the server fills: line 1's account from the vendor, today for a date left empty, and no bill once another vendor is chosen. */
    public function filled(Vendors $vendors, string $today): self
    {
        $id = Sent::id($this->bill);
        $another = $this->typed->vendor !== $this->typed->vendorShown && $id !== null && (string) VendorBill::query()->whereKey($id)->value('contact_id') !== $this->typed->vendor;
        $typed = $this->typed->withDefaultAccount($vendors, true);

        return new self($typed->date === '' ? $typed->withDate($today) : $typed, $this->number, $another ? '' : $this->bill);
    }

    public function with(ExpenseForm $typed): self
    {
        return new self($typed, $this->number, $this->bill);
    }

    public function vendor(): ?Contact
    {
        $id = Sent::id($this->typed->vendor);

        return $id === null ? null : Contact::query()->find($id);
    }

    /**
     * The fields as App\Bills\VendorCredits takes them. An amount that can't be read is a problem on its field, and null.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => $this->typed->vendor,
            'number' => $this->number,
            'credit_date' => $this->typed->date,
            'vendor_bill_id' => $this->bill,
            'total_minor' => Settling::amount($this->typed->amount, $problems, 'c-amount', 'the amount'),
            'memo' => $this->typed->memo,
            'lines' => $this->typed->lines($problems),
            'copied_from_vendor_credit_id' => $this->typed->copiedFrom,
            'keep_receipts' => $this->typed->copiedFrom === null ? [] : $this->typed->kept,
        ];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        return array_diff_key($this->typed->hidden(), ['account' => true, 'method' => true, 'reference' => true]) + ['number' => $this->number, 'bill' => $this->bill];
    }
}
