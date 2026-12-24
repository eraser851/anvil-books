<?php

namespace App\Banking;

use Anvil\Core\Clock;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\History\Action;
use App\History\History;
use App\Invoicing\SettlementForms;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankRule;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bank rules (the bank import plan's section F): what to suggest for a bank
 * line with certain words. A rule suggests and never records; what it says of
 * a line is in BankRuleSuggestions, and a person records it (BankRecordings).
 *
 * A rule is a setting. It can be made, changed, moved and removed, each with a
 * history line, and nothing recorded changes with it. A rule removed is marked
 * so and its row stays, since a match keeps the rule that suggested it; it
 * says nothing more and is not brought back (make it again).
 *
 * Fields: ['account_id' => ?int (the bank or card account it is for; none for
 * all), 'how' => one of BankRule::HOW, 'text' => string, 'direction' => one of
 * BankRule::DIRECTIONS, 'amount_minor' => ?int (above zero, whichever way the
 * money goes; none for any), 'kind' => one of KINDS, 'contact_id' => ?int,
 * 'to_account_id' => int (the document's line; for a transfer the other of the
 * two accounts), 'memo' => ?string (none: the bank's own words)]; for a
 * change, only the fields that change.
 *
 * THE ORDER is the person's: the first rule that fits a line speaks. A new
 * rule is last. The whole order is given at once, with the order the page
 * showed: under the lock it is compared with the order now, and a form from
 * before another change is refused, so nobody undoes a move they never saw.
 *
 * THE LOCKS, as of everything that records: the contact a form names, then the
 * ledger, and nothing read before them. The contact comes first because a
 * rule's row holds it by a foreign key: writing it asks for the contact's row,
 * which an expense being recorded holds while it waits for the ledger. Every
 * write of a rule holds the ledger, so the rules are read plainly under it.
 * Each method joins the caller's transaction when one is open; that caller
 * reads nothing before.
 */
final class BankRules
{
    /** What a rule can suggest: the kinds whose form a vendor, an account and a memo fill whole. */
    public const KINDS = [RecordAs::Expense->value, RecordAs::VendorRefund->value, RecordAs::Transfer->value];

    public const TEXT_LIMIT = 255;

    public const MEMO_LIMIT = ExpenseForms::MEMO_LIMIT;

    public function __construct(private readonly Numbering $numbering) {}

    /**
     * The rules in use, in the person's order.
     *
     * @return Collection<int, BankRule>
     */
    public function inOrder(): Collection
    {
        return BankRule::query()->whereNull('retired_at')->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Make a rule, last in the order; or return the one in use that says the
     * same already, so a form sent twice makes one.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function make(array $fields): BankRule
    {
        return DB::transaction(function () use ($fields): BankRule {
            $values = $this->normalised($fields, null);
            $this->hold($values['contact_id']);
            $this->refuse($values);
            $rules = $this->inOrder();
            $same = self::sameAs($values, $rules);

            if ($same !== null) {
                return $same;
            }

            $rule = BankRule::query()->create($values + ['sort_order' => (int) $rules->max('sort_order') + 1, 'retired_at' => null]);
            History::record(Action::BANK_RULE_MADE, Action::SUBJECT_BANK_RULE, $rule->id, null, self::describe($rule) + ['sort_order' => $rule->sort_order]);

            return $rule;
        });
    }

    /**
     * Change what a rule says. Nothing changed, nothing written.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(BankRule|int $rule, array $fields): BankRule
    {
        return DB::transaction(function () use ($rule, $fields): BankRule {
            $this->hold(ExpenseForms::id($fields['contact_id'] ?? null));
            $rule = $this->find($rule);

            if ($rule->isRetired()) {
                throw Refused::because(Reasons::BANK_RULE_REMOVED);
            }

            $values = $this->normalised($fields, $rule);
            $before = self::describe($rule);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $rule;
            }

            $this->refuse($values);
            $rules = $this->inOrder();
            $same = self::sameAs($values, $rules->except([$rule->id]));

            if ($same !== null) {
                throw Refused::because(Reasons::BANK_RULE_TWICE, sprintf('Rule %d says the same already. Change something else, or remove one of the two.', (int) $rules->search(static fn (BankRule $of): bool => $of->id === $same->id) + 1));
            }

            $rule->fill($changed)->save();
            History::record(Action::BANK_RULE_CHANGED, Action::SUBJECT_BANK_RULE, $rule->id, array_intersect_key($before, $changed), array_intersect_key(self::describe($rule), $changed));

            return $rule;
        });
    }

    /** Remove a rule: it says nothing more, and what it suggested and was recorded stays. One removed already is left as it is. */
    public function remove(BankRule|int $rule): BankRule
    {
        return DB::transaction(function () use ($rule): BankRule {
            $this->hold(null);
            $rule = $this->find($rule);

            if ($rule->isRetired()) {
                return $rule;
            }

            $rule->fill(['retired_at' => Clock::utc()])->save();
            History::record(Action::BANK_RULE_REMOVED, Action::SUBJECT_BANK_RULE, $rule->id, self::describe($rule), null);

            return $rule;
        });
    }

    /**
     * Put the rules in another order. An order they are in already is left as
     * it is, so a form sent twice moves once.
     *
     * @param  list<mixed>  $wanted  every rule in use, by id, first to last
     * @param  list<mixed>  $seen  the same as the page showed them
     *
     * @throws Refused nothing was written: a rule was made, moved or removed since, or the list is not of these rules
     */
    public function reorder(array $wanted, array $seen): void
    {
        [$wanted, $seen] = array_map(static fn (array $ids): array => array_map(static fn (mixed $id): int => SettlementForms::integer($id) ?? 0, array_values($ids)), [$wanted, $seen]);

        DB::transaction(function () use ($wanted, $seen): void {
            $this->hold(null);
            $rules = $this->inOrder();
            $now = $rules->modelKeys();

            if ($wanted === $now) {
                return;
            }

            $sorted = $wanted;
            sort($sorted);

            if ($seen !== $now || $sorted !== $rules->sortBy('id')->values()->modelKeys()) {
                throw Refused::because(Reasons::BANK_RULES_CHANGED);
            }

            foreach ($wanted as $index => $id) {
                // Only the rows whose place changes are written.
                $rules->firstWhere('id', $id)?->fill(['sort_order' => $index + 1])->save();
            }

            History::record(Action::BANK_RULES_REORDERED, Action::SUBJECT_BANK_RULE, null, ['rules' => $now], ['rules' => $wanted]);
        });
    }

    /** @return array<string, mixed> what a rule says, without its place */
    public static function describe(BankRule $rule): array
    {
        return $rule->only(['account_id', 'how', 'text', 'direction', 'amount_minor', 'kind', 'contact_id', 'to_account_id', 'memo']);
    }

    /** Whether a rule in use says the same as these fields, as make() would read them. @param array<string, mixed> $fields */
    public function has(array $fields): bool
    {
        return self::sameAs($this->normalised($fields, null), $this->inOrder()) !== null;
    }

    /**
     * What is wrong with a rule in itself, whatever became of the account and
     * the vendor it names (BankCheck asks this of every row).
     *
     * @param  array<string, mixed>  $values  as describe() gives them
     * @return list<Refusal>
     */
    public static function shape(array $values): array
    {
        $refusals = [];
        $kind = in_array($values['kind'], self::KINDS, true) ? RecordAs::from($values['kind']) : null;

        if (! in_array($values['how'], BankRule::HOW, true)) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_CHOICE, 'Say how the words fit: the description contains them, starts with them, or is exactly them.');
        }

        if ($values['text'] === '') {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_NEEDS_WORDS);
        } elseif (mb_strlen((string) $values['text']) > self::TEXT_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The words are at most '.self::TEXT_LIMIT.' characters.');
        }

        if (! in_array($values['direction'], BankRule::DIRECTIONS, true)) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_CHOICE, 'Say which way the money goes: in, out or either.');
        }

        if ($values['amount_minor'] !== null && $values['amount_minor'] <= 0) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO, 'The exact amount is above $0.00, with no minus: which way the money goes is said beside it. Leave it empty for any amount.');
        } elseif ($values['amount_minor'] > ExpenseForms::AMOUNT_LIMIT) {
            $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE);
        }

        if ($kind === null) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_CHOICE, 'Choose what the rule suggests: an expense, a vendor\'s refund or a transfer.');
        } elseif ($kind === RecordAs::Expense && in_array($values['direction'], ['in', 'either'], true)) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_WRONG_WAY, 'An expense is money out. Choose money out, or suggest something else.');
        } elseif ($kind === RecordAs::VendorRefund && in_array($values['direction'], ['out', 'either'], true)) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_WRONG_WAY, 'A vendor\'s refund is money in. Choose money in, or suggest something else.');
        }

        if ($kind === RecordAs::Transfer && $values['contact_id'] !== null) {
            $refusals[] = Refusal::of(Reasons::BANK_RULE_TRANSFER_VENDOR);
        }

        if ($kind === RecordAs::VendorRefund && $values['contact_id'] === null) {
            $refusals[] = Refusal::of(Reasons::VENDOR_REQUIRED, 'Choose the vendor the refund comes from.');
        }

        if ($values['to_account_id'] === null) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, $kind === RecordAs::Transfer ? 'Choose the other account of the transfer.' : 'Choose the account it goes to.');
        } elseif ($kind === RecordAs::Transfer && $values['to_account_id'] === $values['account_id']) {
            $refusals[] = Refusal::of(Reasons::TRANSFER_SAME_ACCOUNT, 'The transfer would be to the account the bank\'s line is on. Choose another of your accounts.');
        }

        if ($values['memo'] !== null && mb_strlen((string) $values['memo']) > self::MEMO_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The memo is at most '.self::MEMO_LIMIT.' characters.');
        }

        return $refusals;
    }

    /**
     * What is wrong with the account and the vendor a rule names as they are
     * now, by the rules of the kind it suggests. A rule is saved only when
     * nothing is; one of them may be retired later, and then what the rule
     * suggests can't be recorded until the rule is changed.
     *
     * @param  array<string, mixed>  $values  as describe() gives them, with nothing wrong in shape()
     * @return list<Refusal>
     */
    public static function named(array $values, ?LedgerAccount $to, ?Contact $contact): array
    {
        $refusals = [];

        if ($values['contact_id'] !== null && $contact === null) {
            $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, 'The vendor chosen is not among the contacts.');
        } elseif ($values['kind'] === RecordAs::Expense->value && $contact?->retired_at !== null) {
            $refusals[] = Refusal::of(Reasons::VENDOR_RETIRED, "{$contact->name} is retired, so it takes no new expense. Restore it first, or choose another vendor.");
        }

        if ($values['kind'] === RecordAs::Transfer->value) {
            return ExpenseAccounts::isMoney($to) ? $refusals : [...$refusals, Refusal::of(Reasons::ACCOUNT_NOT_MONEY, 'Choose a bank or card account for the other side of the transfer, one that is in the chart and not retired.')];
        }

        if ($to?->role === 'payables' && $values['contact_id'] === null) {
            $refusals[] = Refusal::of(Reasons::PAYABLES_NEEDS_VENDOR);
        }

        return [...$refusals, ...ExpenseAccounts::refusals($to)];
    }

    /** The contact's row, when one is named, then the ledger; nothing is read before them. */
    private function hold(?int $contactId): void
    {
        if ($contactId !== null) {
            Contact::query()->whereKey($contactId)->lockForUpdate()->first(['id']);
        }

        $this->numbering->holdLedger();
    }

    private function find(BankRule|int $rule): BankRule
    {
        return BankRule::query()->findOrFail($rule instanceof BankRule ? $rule->id : $rule);
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws Refused
     */
    private function refuse(array $values): void
    {
        $refusals = self::shape($values);

        if ($values['account_id'] !== null && ! ExpenseAccounts::isMoney(LedgerAccount::query()->find($values['account_id']))) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_MONEY, 'A rule is for a bank or card account that is in the chart and not retired, or for all of them.');
        }

        // An account or a vendor that is not named is said once, by shape().
        if ($values['to_account_id'] !== null && in_array($values['kind'], self::KINDS, true)) {
            array_push($refusals, ...self::named($values, LedgerAccount::query()->find($values['to_account_id']), $values['contact_id'] === null ? null : Contact::query()->find($values['contact_id'])));
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  Collection<int, BankRule>  $rules
     */
    private static function sameAs(array $values, Collection $rules): ?BankRule
    {
        $words = static fn (array $of): array => ['text' => IncomingLine::words((string) $of['text'])] + $of;
        $wanted = $words($values);

        return $rules->first(static fn (BankRule $rule): bool => $words(self::describe($rule)) === $wanted);
    }

    /**
     * The form's fields as a row keeps them, in the order describe() gives; one left out is the rule's own.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function normalised(array $fields, ?BankRule $existing): array
    {
        $read = [
            'account_id' => ExpenseForms::id(...),
            'how' => self::word(...),
            // Runs of spaces are one, as they show on a page and as they are compared.
            'text' => static fn (mixed $value): string => trim((string) preg_replace('/\s+/u', ' ', self::word($value))),
            'direction' => self::word(...),
            'amount_minor' => ExpenseForms::id(...),
            'kind' => self::word(...),
            'contact_id' => ExpenseForms::id(...),
            'to_account_id' => ExpenseForms::id(...),
            'memo' => static fn (mixed $value): ?string => SettlementForms::text(is_string($value) ? $value : null),
        ];
        $values = [];

        foreach ($read as $field => $as) {
            $values[$field] = $existing !== null && ! array_key_exists($field, $fields) ? $existing->getAttribute($field) : $as($fields[$field] ?? null);
        }

        return $values;
    }

    private static function word(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
