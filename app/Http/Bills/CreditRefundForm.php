<?php

namespace App\Http\Bills;

use App\Bills\BillSettlements;
use App\Bills\VendorCreditRefunds;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\Contact;
use Illuminate\Http\Request;

/**
 * The form of a vendor's refund of a credit as typed (mockups/books-0.11,
 * BM301). Which credits it pays back is proposed by the service, the oldest
 * first (VendorCreditRefunds::proposeDraws()), when the question is asked; the
 * question shows them and sends them back, so what is recorded is what it
 * showed.
 */
final class CreditRefundForm
{
    /** @param array<string, int> $draws "credit-2" => cents, as the question showed */
    private function __construct(
        public readonly string $vendor,
        public readonly string $date,
        public readonly string $amount,
        public readonly string $account,
        public readonly string $method,
        public readonly string $reference,
        public readonly string $memo,
        public readonly string $key,
        public readonly array $draws = [],
    ) {}

    /** A new refund's form, of all the vendor holds. */
    public static function blank(string $date, string $account, ?Contact $vendor, int $held): self
    {
        return new self((string) $vendor?->id, $date, $held > 0 ? Settling::typed($held) : '', $account, 'bank_transfer', '', '', RequestKeys::make());
    }

    public static function fromRequest(Request $request, string $today): self
    {
        $text = static fn (string $name): string => Sent::text($request, $name);
        $given = $request->input('draw');
        $draws = [];

        foreach (is_array($given) ? $given : [] as $name => $cents) {
            if (is_string($cents) && preg_match('/\A(payment|credit)-\d{1,18}\z/', (string) $name) === 1 && preg_match('/\A\d{1,15}\z/', $cents) === 1) {
                $draws[(string) $name] = (int) $cents;
            }
        }

        return new self($text('vendor'), $text('date') === '' ? $today : $text('date'), $text('amount'), $text('account'), $text('method'), $text('reference'), $text('memo'), Sent::key($request), $draws);
    }

    public function contact(): ?Contact
    {
        $id = Sent::id($this->vendor);

        return $id === null ? null : Contact::query()->find($id);
    }

    /** The same form with the credits its amount is drawn from. What the vendor does not hold is on the last, for the service to refuse. */
    public function drawn(VendorCreditRefunds $refunds): self
    {
        $contact = $this->contact();
        $draws = [];

        if ($contact !== null && Dates::isDate($this->date)) {
            $proposed = $refunds->proposeDraws($contact->id, $this->date, max(0, (int) Settling::amount($this->amount, new Problems, '', '')));

            foreach ($proposed['rows'] as $row) {
                $name = BillSettlements::typeOf($row['source']).'-'.$row['source']->id;
                $draws[$name] = $row['amount_minor'];
            }

            $draws = array_filter($draws);

            if ($draws !== []) {
                $draws[array_key_last($draws)] += $proposed['not_covered'];
            }
        }

        return new self($this->vendor, $this->date, $this->amount, $this->account, $this->method, $this->reference, $this->memo, $this->key, $draws);
    }

    /**
     * The fields as App\Bills\VendorCreditRefunds takes them. An amount that can't be read is a problem on its field, and null.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => $this->vendor,
            'refund_date' => $this->date,
            'account_id' => $this->account,
            'amount_minor' => Settling::amount($this->amount, $problems, 'f-amount', 'the amount'),
            'method' => $this->method,
            'reference' => $this->reference,
            'memo' => $this->memo,
            'draws' => array_map(static function (string $name, int $cents): array {
                [$type, $id] = explode('-', $name);

                return ['from_type' => $type, 'from_id' => (int) $id, 'amount_minor' => $cents];
            }, array_keys($this->draws), $this->draws),
        ];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        $hidden = ['key' => $this->key, 'vendor' => $this->vendor, 'date' => $this->date, 'amount' => $this->amount, 'account' => $this->account, 'method' => $this->method, 'reference' => $this->reference, 'memo' => $this->memo];

        foreach ($this->draws as $name => $cents) {
            $hidden["draw[{$name}]"] = (string) $cents;
        }

        return $hidden;
    }
}
