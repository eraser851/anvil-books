<?php

namespace App\Http\Expenses;

use App\Expenses\CardAccounts;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;

/**
 * A transfer's form as typed (mockups/books-0.8, BM167 to BM169): the date,
 * the two accounts, the amount, the reference and the memo, as text.
 *
 * "Pay this card" is the same form for one card, with one more field: the date
 * whose balance is paid, such as the statement's closing date. The amount is
 * filled from it here (withBalance()), never in the browser: when that date is
 * another than the one shown, and either the totals were asked for or the
 * amount is still the one filled in. An amount the person typed is otherwise
 * never replaced.
 */
final class TransferForm
{
    public function __construct(
        public readonly string $date,
        public readonly string $from,
        public readonly string $to,
        public readonly string $amount,
        public readonly string $reference,
        public readonly string $memo,
        public readonly string $key,
        public readonly string $card = '',
        public readonly string $balanceOn = '',
        public readonly string $balanceShown = '',
        public readonly string $filled = '',
    ) {}

    public static function blank(string $date): self
    {
        return new self($date, '', '', '', '', '', RequestKeys::make());
    }

    /**
     * "Pay this card": CardAccounts::payForm(), for the balance owed on its date.
     *
     * @param  array{transfer_date: string, to_account_id: int, amount_minor: int|null}  $form
     */
    public static function payCard(array $form): self
    {
        $amount = $form['amount_minor'] === null ? '' : Settling::typed($form['amount_minor']);
        [$date, $card] = [$form['transfer_date'], (string) $form['to_account_id']];

        return new self($date, '', $card, $amount, '', '', RequestKeys::make(), $card, $date, $date, $amount);
    }

    /** The same "Pay this card", for the balance owed on another date; the transfer keeps its own. */
    public function paying(CardAccounts $cards, string $on): self
    {
        return (new self($this->date, $this->from, $this->to, $this->amount, $this->reference, $this->memo, $this->key, $this->card, $on, $this->balanceShown, $this->filled))->withBalance($cards, true);
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $from, $to, $amount, $reference, $memo, $card, $on, $shown, $filled] = array_map($text, ['date', 'from', 'to', 'amount', 'reference', 'memo', 'card', 'balance_on', 'balance_shown', 'filled']);
        $key = $text('key');

        // Money that goes to another account no longer pays the card, so its balance has nothing to do with it.
        return new self($date, $from, $to, $amount, $reference, $memo, preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(), ...($card === $to ? [$card, $on, $shown, $filled] : []));
    }

    /** The card this form pays, or null. */
    public function paidCard(): ?LedgerAccount
    {
        return ctype_digit($this->card) ? LedgerAccount::query()->where('subtype', CardAccounts::SUBTYPE)->find((int) $this->card) : null;
    }

    /**
     * The same form with the amount filled from the balance on the date chosen (see the class).
     *
     * @param  bool  $asked  whether the totals were asked for
     */
    public function withBalance(CardAccounts $cards, bool $asked): self
    {
        $card = $this->paidCard();

        if ($card === null || $this->balanceOn === $this->balanceShown || ! Dates::isDate($this->balanceOn)) {
            return $this;
        }

        $due = $cards->payForm($card, $this->balanceOn)['amount_minor'];
        $filled = $due === null ? '' : Settling::typed($due);
        $amount = $asked || $this->amount === $this->filled ? $filled : $this->amount;

        return new self($this->date, $this->from, $this->to, $amount, $this->reference, $this->memo, $this->key, $this->card, $this->balanceOn, $this->balanceOn, $filled);
    }

    /**
     * The fields as Transfers::record() takes them. What can't be read is a problem on its field.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        if ($this->card !== '' && ! Dates::isDate($this->balanceOn)) {
            $problems->add('Enter the date whose balance is paid as a whole date, such as 2027-04-30.', 't-on');
        }

        return [
            'transfer_date' => $this->date,
            'from_account_id' => $this->from,
            'to_account_id' => $this->to,
            'amount_minor' => Settling::amount($this->amount, $problems, 't-amount', 'the amount'),
            'reference' => $this->reference,
            'memo' => $this->memo,
        ];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        $fields = ['key' => $this->key, 'date' => $this->date, 'from' => $this->from, 'to' => $this->to, 'amount' => $this->amount, 'reference' => $this->reference, 'memo' => $this->memo];

        return $this->card === '' ? $fields : $fields + ['card' => $this->card, 'balance_on' => $this->balanceOn, 'balance_shown' => $this->balanceShown, 'filled' => $this->filled];
    }
}
