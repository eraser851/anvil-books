<?php

namespace App\Http\Bills;

use App\Bills\BillPayments;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\VendorBill;
use Illuminate\Http\Request;

/**
 * A payment's form as typed (mockups/books-0.11, BM289 and BM290).
 *
 * The server fills two things, and never over what a person typed. The amounts
 * on the bills are filled the oldest due first (BillPayments::proposeFill()),
 * again when the date or the amount changes while none was typed over, and
 * always for another vendor, whose bills are others. The check number is the
 * next one (BillPayments::preview()), again when the account or the method
 * changes. So the form comes back with what it showed ("shown_...") and what
 * it filled ("filled[...]").
 *
 * The tick "Keep the rest" holds for the amount it was shown with: when the
 * amounts leave another rest, it is asked again.
 */
final class PaymentForm
{
    private const SHOWN = ['vendor', 'date', 'amount', 'account', 'method', 'reference', 'left'];

    /**
     * @param  array<int, string>  $rows  bill id => the amount typed for it
     * @param  array<int, string>  $filled  the rows the server filled last
     * @param  array<string, string>  $shown  SHOWN: what the fields held when the form was last drawn
     * @param  string  $first  the bill it was opened for, filled before the others
     */
    private function __construct(
        public readonly string $vendor,
        public readonly string $date,
        public readonly string $amount,
        public readonly string $account,
        public readonly string $method,
        public readonly string $reference,
        public readonly string $memo,
        public readonly array $rows,
        public readonly array $filled,
        public readonly bool $keep,
        public readonly array $shown,
        public readonly string $first,
        public readonly ?int $copiedFrom,
        public readonly string $key,
    ) {}

    /** A new payment's form, for a vendor, or for one bill and what is owed on it. */
    public static function blank(string $date, string $account, string $vendor = '', ?VendorBill $bill = null, int $owed = 0): self
    {
        return new self(
            $bill === null ? $vendor : (string) $bill->contact_id, $date, $owed > 0 ? Settling::typed($owed) : '', $account, 'check', '', '', [], [], false,
            array_fill_keys(self::SHOWN, ''), $bill === null ? '' : (string) $bill->id, null, RequestKeys::make(),
        );
    }

    /**
     * The form "Void and copy" gives (BillVoids::copyForm()): the voided payment as it was.
     *
     * @param  array<string, mixed>  $form
     */
    public static function fromCopy(array $form): self
    {
        $rows = [];

        foreach ($form['applications'] as $of) {
            $rows[$of['vendor_bill_id']] = Settling::typed($of['amount_minor']);
        }

        $typed = [
            'vendor' => (string) $form['contact_id'], 'date' => $form['payment_date'], 'amount' => Settling::typed($form['amount_minor']),
            'account' => (string) $form['account_id'], 'method' => (string) $form['method'],
        ];

        return new self(
            ...$typed, reference: (string) $form['reference'], memo: (string) $form['memo'], rows: $rows, filled: [], keep: (bool) $form['keep_credit'],
            shown: $typed + ['reference' => '', 'left' => (string) ($form['amount_minor'] - array_sum(array_column($form['applications'], 'amount_minor')))],
            first: '', copiedFrom: $form['copied_from_bill_payment_id'], key: RequestKeys::make(),
        );
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $name): string => Sent::text($request, $name);

        return new self(
            $text('vendor'), $text('date'), $text('amount'), $text('account'), $text('method'), $text('reference'), $text('memo'),
            Sent::byId($request, 'apply'), Sent::byId($request, 'filled'), $text('keep') === '1',
            array_combine(self::SHOWN, array_map(static fn (string $name): string => $text("shown_{$name}"), self::SHOWN)),
            $text('first'), Sent::id($text('copied_from')), Sent::key($request),
        );
    }

    /** The same form with what the server fills (see the class), and today for a date left empty, as App\Bills\BillPayments reads one. */
    public function filled(BillPayments $payments, string $today): self
    {
        $form = $this->date === '' ? $this->with(['date' => $today]) : $this;
        $vendor = $form->contact();
        $now = ['vendor' => $form->vendor, 'date' => $form->date, 'amount' => $form->amount];
        $another = $form->vendor !== $form->shown['vendor'];

        if ($another) {
            $form = $form->with(['rows' => [], 'filled' => []]);
        }

        if ($vendor !== null && Dates::isDate($form->date) && $now !== array_intersect_key($form->shown, $now) && ($another || array_filter($form->rows) == array_filter($form->filled))) {
            $rows = [];

            foreach ($payments->proposeFill($vendor->id, $form->date, max(0, (int) $form->minor()), Sent::id($form->first))['rows'] as $row) {
                $rows[$row['bill']->id] = $row['amount_minor'] === 0 ? '' : Settling::typed($row['amount_minor']);
            }

            $form = $form->with(['rows' => $rows, 'filled' => $rows, 'keep' => false]);
        }

        // With a date that can't be read nothing was filled for it, so it stays unshown.
        $shown = (Dates::isDate($form->date) ? $now : ['vendor' => $form->vendor]) + $form->shown;

        if ([$form->account, $form->method] !== [$form->shown['account'], $form->shown['method']]) {
            if ($form->reference === '' || $form->reference === $form->shown['reference']) {
                $next = (string) $form->nextCheck($payments);
                $form = $form->with(['reference' => $next]);
                $shown['reference'] = $next;
            }

            $shown = ['account' => $form->account, 'method' => $form->method] + $shown;
        }

        return $form->with(['shown' => $shown]);
    }

    /** The number after the check dated latest from the account, or null: another method, or no check to go by. */
    public function nextCheck(BillPayments $payments): ?string
    {
        return $payments->preview(['account_id' => $this->account, 'method' => $this->method])['suggested_check'];
    }

    public function contact(): ?Contact
    {
        $id = Sent::id($this->vendor);

        return $id === null ? null : Contact::query()->find($id);
    }

    /** The amount in cents, or null when there is none that can be read. */
    public function minor(): ?int
    {
        return Settling::amount($this->amount, new Problems, '', '');
    }

    /** What the rows come to, those that can't be read left out. */
    public function applied(): int
    {
        return array_sum(array_map(static fn (string $typed): int => (int) Settling::amount($typed, new Problems, '', ''), $this->rows));
    }

    /** What the bills leave of the amount, or null with no amount. */
    public function left(): ?int
    {
        $minor = $this->minor();

        return $minor === null ? null : $minor - $this->applied();
    }

    /** Whether the rest is ticked to be kept, and is the rest the tick was shown with. */
    public function keeps(): bool
    {
        return $this->keep && $this->shown['left'] === (string) $this->left();
    }

    /** The rows of these bills only: the ones the form lists. With no date to list them on, all of them stay as typed. @param list<int> $billIds */
    public function only(array $billIds): self
    {
        return ! Dates::isDate($this->date) ? $this : $this->with(['rows' => array_intersect_key($this->rows, array_flip($billIds)), 'keep' => $this->keeps()]);
    }

    /** @return list<int> the bills given an amount, in the order they are sent to the service */
    public function billIds(): array
    {
        return array_keys(array_filter($this->rows, static fn (string $typed): bool => $typed !== '' && Settling::amount($typed, new Problems, '', '') !== 0));
    }

    /**
     * The fields as App\Bills\BillPayments takes them. An amount that can't be read is a problem on its field, and null.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => $this->vendor,
            'payment_date' => $this->date,
            'account_id' => $this->account,
            'amount_minor' => Settling::amount($this->amount, $problems, 'p-amount', 'the amount'),
            'method' => $this->method,
            'reference' => $this->reference,
            'memo' => $this->memo,
            'applications' => array_map(fn (int $id): array => ['vendor_bill_id' => $id, 'amount_minor' => Settling::amount($this->rows[$id], $problems, "a-{$id}", "the amount for Bill {$id}")], $this->billIds()),
            'keep_credit' => $this->keeps(),
            'copied_from_bill_payment_id' => $this->copiedFrom,
        ];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        $hidden = [
            'key' => $this->key, 'vendor' => $this->vendor, 'date' => $this->date, 'amount' => $this->amount, 'account' => $this->account, 'method' => $this->method,
            'reference' => $this->reference, 'memo' => $this->memo, 'keep' => $this->keeps() ? '1' : '0',
        ];

        return $hidden + $this->hiddenBeside() + Sent::hidden('apply', $this->rows);
    }

    /** @return array<string, string> what the drawn form carries beside its fields */
    public function hiddenBeside(): array
    {
        $hidden = ['first' => $this->first] + ($this->copiedFrom === null ? [] : ['copied_from' => (string) $this->copiedFrom]);

        foreach (['left' => (string) $this->left()] + $this->shown as $name => $value) {
            $hidden["shown_{$name}"] = $value;
        }

        return $hidden + Sent::hidden('filled', $this->filled);
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...$changes + get_object_vars($this));
    }
}
