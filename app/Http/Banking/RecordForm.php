<?php

namespace App\Http\Banking;

use App\Banking\BankWords;
use App\Banking\RecordAs;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BankLine;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;

/**
 * "Record as": the form of one kind, filled in from a bank line and as it is
 * typed (mockups/books-0.9, record-*). The amount and the account are the
 * bank's line's: they are drawn, not typed, and never read from what is sent.
 * Every form carries the line's attempt (R11) and the rule that filled it in,
 * if one did; its request key is made from those by BankRecordings.
 *
 * One subclass for each way of typing it. What a form may hold is judged by
 * BankRecordings and the kind's own service, whose refusals each subclass puts
 * on its fields.
 */
abstract class RecordForm
{
    final public function __construct(
        public readonly BankLine $line,
        public readonly LedgerAccount $account,
        public readonly RecordAs $kind,
        public readonly int $attempt,
        public readonly ?int $rule,
    ) {}

    /**
     * The form as BankRecordings::startingForm(), or a rule, fills it in.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function start(BankLine $line, LedgerAccount $account, RecordAs $kind, int $attempt, ?int $rule, array $fields): self
    {
        // The bank's words as the pages show them: a long number is its last four in a memo too.
        $fields['memo'] = BankWords::shown((string) ($fields['memo'] ?? ''));
        $form = self::of($line, $account, $kind, $attempt, $rule);
        $form->fill($fields);

        return $form;
    }

    /** @param  array<array-key, mixed>  $input  as sent */
    public static function read(BankLine $line, LedgerAccount $account, RecordAs $kind, array $input): self
    {
        $number = static fn (string $name): ?int => is_string($input[$name] ?? null) && preg_match('/\A\d{1,18}\z/', $input[$name]) === 1 ? (int) $input[$name] : null;
        // An attempt that can't be read is no line's, so what it is sent with is refused as changed.
        $form = self::of($line, $account, $kind, $number('attempt') ?? -1, $number('rule'));
        $form->typed(new Request($input));

        return $form;
    }

    private static function of(BankLine $line, LedgerAccount $account, RecordAs $kind, int $attempt, ?int $rule): self
    {
        return match ($kind) {
            RecordAs::Expense, RecordAs::VendorRefund, RecordAs::SalesTaxPayment => new ExpenseRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::Transfer => new TransferRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::CustomerPayment => new PaymentRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::CustomerRefund => new RefundRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::Deposit => new DepositRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::BillPayment => new BillPaymentRecord($line, $account, $kind, $attempt, $rule),
            RecordAs::VendorCreditRefund => new VendorCreditRefundRecord($line, $account, $kind, $attempt, $rule),
        };
    }

    /** @param  array<string, mixed>  $fields  as the kind's service takes them */
    abstract protected function fill(array $fields): void;

    abstract protected function typed(Request $request): void;

    /** The same form after one of its buttons that records nothing: "Update totals", "Add a line", a line's "Remove". */
    public function pressed(Request $request, Problems $problems): void {}

    /** @return array<string, mixed> as BankRecordings::record() takes them; an amount that can't be read is a problem on its field */
    abstract public function fields(Problems $problems): array;

    /**
     * What is refused, each on its field.
     *
     * @param  list<Refusal>  $refusals
     */
    abstract public function refused(array $refusals, Problems $problems, ?string $closedThrough): void;

    /** @return array<string, string> everything typed, for the question */
    abstract public function hidden(): array;

    /** @return array<string, mixed> what the kind's part of the page needs beside the form (bank.record.*) */
    abstract public function data(): array;

    /** @return list<array{0: string, 1: string, 2: string|null}> the question's facts, but the date, the account and the amount */
    abstract public function facts(): array;

    abstract public function date(): string;

    /**
     * What the kind has to say of itself in the question, beside what it posts.
     *
     * @param  list<LineInput>  $lines  the lines the entry would hold
     * @return list<string>
     */
    public function about(array $lines): array
    {
        return [];
    }

    /** The id of the date's field. */
    public function dateField(): string
    {
        return 'x-date';
    }

    /** The line's amount without its sign, in cents. */
    public function amount(): int
    {
        return abs($this->line->amount_minor);
    }

    /** "7.50", as an amount is typed */
    public function amountTyped(): string
    {
        return Settling::typed($this->amount());
    }

    /** @return array<string, string> what every form carries: the attempt, and the rule that filled it in */
    protected function carried(): array
    {
        return ['attempt' => (string) $this->attempt] + ($this->rule === null ? [] : ['rule' => (string) $this->rule]);
    }

    /**
     * The refusals that are about the bank's line and not the kind: one about the date on its field, the others in a
     * sentence of their own. The rest are given back.
     *
     * @param  list<Refusal>  $refusals
     * @return list<Refusal>
     */
    protected function aboutTheLine(array $refusals, Problems $problems): array
    {
        $rest = [];

        foreach ($refusals as $refusal) {
            match (true) {
                $refusal->reason === Reasons::RECORDED_AFTER_THE_BANK => $problems->add($refusal->sentence, $this->dateField()),
                in_array($refusal->reason, [Reasons::RECORDED_WRONG_WAY, Reasons::RECORDED_AMOUNT_DIFFERS, Reasons::RECORDED_ACCOUNT_DIFFERS, Reasons::UNKNOWN_BANK_RULE, Reasons::BANK_RULE_UNDONE, Reasons::BANK_LINE_MATCHED, Reasons::BANK_LINE_NOT_COUNTED], true) => $problems->add($refusal->sentence),
                $refusal->reason === Reasons::LINE_CHANGED => $problems->add('This line has changed since you opened the form: a match of it was taken off after that. Nothing was recorded. Read the form again, then record it.'),
                default => $rest[] = $refusal,
            };
        }

        return $rest;
    }

    protected static function text(Request $request, string $name): string
    {
        return is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
    }

    /** @return array{0: string, 1: string|null, 2: null}|null a fact, unless there is nothing to say */
    protected static function fact(string $term, string $words): ?array
    {
        return $words === '' ? null : [$term, $words, null];
    }

    /** The bank's date is in closed books, so what is recorded is dated after them. */
    public function inClosedBooks(?string $closedThrough): bool
    {
        return $closedThrough !== null && Dates::plain($this->line->line_date) <= $closedThrough;
    }
}
