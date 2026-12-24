<?php

namespace App\Http\Banking;

use App\Banking\BankWords;
use App\Banking\RecordAs;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BankRule;
use Illuminate\Http\Request;

/** The form of a bank rule (mockups/books-0.9: rule-edit, rule-remember). What a rule may say is App\Banking\BankRules'. */
final readonly class RuleForm
{
    /** What a rule can suggest: value => words. */
    public const KINDS = [RecordAs::Expense->value => 'An expense', RecordAs::VendorRefund->value => 'A vendor\'s refund', RecordAs::Transfer->value => 'A transfer'];

    private function __construct(
        public string $account,
        public string $way,
        public string $how,
        public string $text,
        public string $amount,
        public string $kind,
        public string $vendor,
        public string $to,
        public string $memo,
    ) {}

    public static function blank(): self
    {
        return new self('', 'out', 'contains', '', '', RecordAs::Expense->value, '', '', '');
    }

    public static function of(BankRule $rule): self
    {
        return self::ofFields($rule->only(['account_id', 'how', 'text', 'direction', 'amount_minor', 'kind', 'contact_id', 'to_account_id', 'memo']));
    }

    /**
     * What App\Banking\RuleToRemember fills in. A long number in the bank's words is that one line's own, and is not shown
     * in full (BankWords): the words before it are what the next line will have too.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function remembered(array $fields): self
    {
        $shown = BankWords::shown((string) $fields['text']);

        return self::ofFields(($shown === $fields['text'] ? [] : ['text' => trim(strstr($shown, "\u{2026}", true) ?: '')]) + $fields);
    }

    /** @param  array<string, mixed>  $fields  as BankRules::make() takes them */
    private static function ofFields(array $fields): self
    {
        return new self(
            (string) $fields['account_id'], (string) $fields['direction'], (string) $fields['how'], (string) $fields['text'],
            $fields['amount_minor'] === null ? '' : Settling::typed((int) $fields['amount_minor']),
            (string) $fields['kind'], (string) $fields['contact_id'], (string) $fields['to_account_id'], (string) $fields['memo'],
        );
    }

    public static function fromRequest(Request $request): self
    {
        return new self(...array_map(static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '', ['account', 'way', 'how', 'text', 'amount', 'kind', 'vendor', 'to', 'memo']));
    }

    /** @return array<string, mixed> as BankRules::make() takes them */
    public function fields(Problems $problems): array
    {
        $id = static fn (string $typed): ?int => $typed === '' ? null : (preg_match('/\A\d{1,18}\z/', $typed) === 1 ? (int) $typed : 0);

        return [
            'account_id' => $id($this->account), 'how' => $this->how, 'text' => $this->text, 'direction' => $this->way,
            'amount_minor' => Settling::amount($this->amount, $problems, 'r-amt', 'the exact amount'),
            'kind' => $this->kind, 'contact_id' => $id($this->vendor), 'to_account_id' => $id($this->to), 'memo' => $this->memo === '' ? null : $this->memo,
        ];
    }

    /**
     * What is refused, each on its field.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function refused(array $refusals, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $says = static fn (string $words): bool => str_contains($refusal->sentence, $words);

            $problems->add($refusal->sentence, match ($refusal->reason) {
                Reasons::BANK_RULE_CHOICE => $says('words fit') ? 'r-how' : ($says('which way') ? 'r-dir' : 'r-kind'),
                Reasons::BANK_RULE_NEEDS_WORDS => 'r-text',
                Reasons::TOO_LONG => $says('The memo') ? 'r-memo' : 'r-text',
                Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_TOO_LARGE => 'r-amt',
                Reasons::BANK_RULE_WRONG_WAY => 'r-dir',
                Reasons::BANK_RULE_TRANSFER_VENDOR, Reasons::VENDOR_REQUIRED, Reasons::UNKNOWN_CONTACT, Reasons::VENDOR_RETIRED, Reasons::PAYABLES_NEEDS_VENDOR => 'r-vendor',
                Reasons::ACCOUNT_NOT_MONEY => $says('A rule is for') ? 'r-acc' : 'r-to',
                Reasons::BANK_RULE_TWICE, Reasons::BANK_RULE_REMOVED, Reasons::BANK_RULES_CHANGED => null,
                // Every other one is about the account it goes to (App\Ledger\ExpenseAccounts).
                default => 'r-to',
            });
        }
    }
}
