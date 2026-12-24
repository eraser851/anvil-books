<?php

namespace App\Http\Banking;

use App\Banking\ImportTicks;
use App\Banking\LineGroup;
use App\Banking\SortedLine;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use Illuminate\Http\Request;

/**
 * A bank line typed from a statement (mockups/books-0.9, "Type a bank line"):
 * the account, the date, which way the money went, the amount, the check
 * number and the bank's words, as text. The direction is a word to choose, so
 * nobody has to know the ledger's sign. Where the account holds a line alike,
 * the form also carries the answer to the question about it (App\Banking\
 * ImportTicks): that it is a second one, and how many the page saw.
 */
final class TypedLineForm
{
    public const IN = 'in';

    public const OUT = 'out';

    /** Where each of the service's reasons belongs; the others are sentences of their own. */
    private const FIELDS = [
        Reasons::ACCOUNT_NOT_MONEY => 'y-account',
        Reasons::NO_BANK_START => 'y-account',
        Reasons::DATE_INVALID => 'y-date',
        Reasons::BANK_LINE_IN_FUTURE => 'y-date',
        Reasons::BEFORE_BANK_START => 'y-date',
        Reasons::DATE_IN_RECONCILED_STATEMENT => 'y-date',
        Reasons::AMOUNT_INVALID => 'y-amount',
        Reasons::ZERO_AMOUNT => 'y-amount',
        Reasons::AMOUNT_TOO_LARGE => 'y-amount',
        Reasons::DESCRIPTION_REQUIRED => 'y-words',
        Reasons::NO_LINES => 'y-date',
    ];

    public function __construct(
        public readonly string $account,
        public readonly string $date,
        public readonly string $way,
        public readonly string $amount,
        public readonly string $check,
        public readonly string $words,
        public readonly string $key,
        public readonly string $held = '',
        public readonly bool $another = false,
    ) {}

    public static function blank(string $account): self
    {
        return new self($account, '', '', '', '', '', RequestKeys::make());
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$account, $date, $way, $amount, $check, $words, $key, $held] = array_map($text, ['account', 'date', 'way', 'amount', 'check', 'words', 'key', 'held']);

        return new self(
            $account, $date, in_array($way, [self::IN, self::OUT], true) ? $way : '', $amount, $check, $words,
            preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
            preg_match('/\A\d{1,6}\z/', $held) === 1 ? $held : '',
            $text('then') === 'another' || $text('action') === 'another',
        );
    }

    /**
     * The line as BankImports::type() takes it: one row. What can't be read is a problem on its field.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(Problems $problems): array
    {
        $amount = Settling::amount($this->amount, $problems, 'y-amount', 'the amount');

        if ($amount !== null && $amount < 0) {
            $problems->add('Type the amount without a minus: "Which way" says whether it went in or out.', 'y-amount');
        }

        if ($this->way === '') {
            $problems->add('Choose which way the money went.', 'y-way');
        }

        return [[
            'date' => $this->date, 'description' => $this->words, 'check_number' => $this->check,
            'amount_minor' => $amount === null ? null : ($this->way === self::OUT ? -$amount : $amount),
        ]];
    }

    /** The person's yes to the question about a line alike; none before it was asked. */
    public function ticks(): ImportTicks
    {
        return $this->held === '' ? new ImportTicks : new ImportTicks(ticked: [1], anyway: [1 => (int) $this->held]);
    }

    /** @param list<Refusal> $refusals */
    public static function refused(array $refusals, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $field = $refusal->reason === Reasons::TOO_LONG
                ? (str_starts_with($refusal->sentence, 'A check') ? 'y-check' : 'y-words')
                : self::FIELDS[$refusal->reason] ?? null;

            if ($field === null || $problems->field($field) === null) {
                $problems->add($refusal->sentence, $field);
            }
        }
    }

    /** Whether the line is one to ask about before it comes in: the account holds it, or one of the same date and amount. */
    public static function asks(SortedLine $line): bool
    {
        return in_array($line->group, [LineGroup::AlreadyHere, LineGroup::LooksAlike], true);
    }

    /** @return array<string, string> the form as hidden fields, for the question */
    public function hidden(int $held): array
    {
        return [
            'key' => $this->key, 'account' => $this->account, 'date' => $this->date, 'way' => $this->way, 'amount' => $this->amount,
            'check' => $this->check, 'words' => $this->words, 'held' => (string) $held, 'then' => $this->another ? 'another' : '',
        ];
    }
}
