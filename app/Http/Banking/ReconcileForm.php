<?php

namespace App\Http\Banking;

use App\Banking\BankBalance;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;

/**
 * A statement to agree, as typed (mockups/books-0.9: reconcile-form,
 * reconcile-form-card): the day it ends on and its closing balance as the
 * statement prints it, a card's as what is owed. They are the address of the
 * working page, so that it can be left, kept and opened again: a statement not
 * finished is kept nowhere else.
 */
final class ReconcileForm
{
    private const FIELDS = [
        Reasons::DATE_INVALID => 'q-end', Reasons::END_DATE_NOT_LATER => 'q-end', Reasons::STATEMENT_NOT_ENDED => 'q-end',
        Reasons::AMOUNT_INVALID => 'q-close', Reasons::AMOUNT_TOO_LARGE => 'q-close',
    ];

    /** What the working page itself says of a statement that can be read: neither is a problem of the form. */
    private const NOT_READY = [Reasons::BANK_LINE_UNMATCHED, Reasons::CLOSING_BALANCE_DIFFERS];

    private function __construct(
        public readonly LedgerAccount $account,
        public readonly string $end,
        public readonly string $closing,
        public readonly bool $owesMe,
        public readonly string $key,
    ) {}

    public static function read(Request $request, LedgerAccount $account): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        $key = $text('key');

        return new self($account, $text('end'), $text('closing'), BankPages::isCard($account) && $text('owes_me') === '1', preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make());
    }

    /** Whether a statement was named at all; without one the form is drawn empty. */
    public function isEmpty(): bool
    {
        return $this->end === '' && $this->closing === '';
    }

    /** @return array<string, mixed> the fields as Reconciliations takes them */
    public function fields(Problems $problems): array
    {
        $closing = Settling::amount($this->closing, $problems, 'q-close', 'the closing balance');

        return [
            'account_id' => $this->account->id, 'end_date' => $this->end,
            'closing_minor' => $closing === null ? null : BankBalance::stored($closing, BankPages::isCard($this->account) && ! $this->owesMe),
        ];
    }

    /**
     * The refusals that are about the form, each on its field; one about a field that has a problem already is left out.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function refused(array $refusals, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $field = self::FIELDS[$refusal->reason] ?? null;

            if (! in_array($refusal->reason, self::NOT_READY, true) && ($field === null || $problems->field($field) === null)) {
                $problems->add($refusal->sentence, $field);
            }
        }
    }

    /** @return array<string, string> the statement as an address or a form names it */
    public function named(): array
    {
        return ['end' => $this->end, 'closing' => $this->closing] + ($this->owesMe ? ['owes_me' => '1'] : []);
    }
}
