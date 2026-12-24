<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRules;
use App\Contacts\Contacts;
use App\Ledger\ChartOfAccounts;
use App\Models\BankRule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\TestCase;

/** Bank rules as settings (App\Banking\BankRules): made, changed, moved and removed, each with a history line, or refused with nothing changed. */
class BankRulesTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    private function rules(): BankRules
    {
        return app(BankRules::class);
    }

    public function test_a_rule_is_made_last_and_a_form_sent_twice_makes_one(): void
    {
        $first = $this->makeRule(['text' => "  Quarry \t  Parking "]);
        $second = $this->makeRule(['account_id' => '', 'text' => 'KEYLINE', 'amount_minor' => '4200', 'contact_id' => (string) $this->vendor()->id, 'to_account_id' => (string) $this->accountId('5010'), 'memo' => '  ']);
        $this->assertSame([[1, 'Quarry Parking', $this->accountId('1010'), null], [2, 'KEYLINE', null, 4200]], $this->rules()->inOrder()->map(static fn (BankRule $rule): array => [$rule->sort_order, $rule->text, $rule->account_id, $rule->amount_minor])->all());
        $this->assertNull($second->memo);
        $this->assertSame([
            ['bank_rule.made', $first->id, null, BankRules::describe($first) + ['sort_order' => 1]],
            ['bank_rule.made', $second->id, null, BankRules::describe($second) + ['sort_order' => 2]],
        ], $this->historyOfRules());

        // Case and runs of spaces make no other rule, since they fit the same lines.
        $before = $this->digestOfTheBank();
        $this->assertSame($first->id, $this->makeRule(['text' => 'quarry parking'])->id);
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertNotSame($first->id, $this->makeRule(['text' => 'quarry parking', 'how' => 'exactly'])->id);
        $this->assertStringContainsString('PASS: 3 bank rules checked;', $this->assertTheBooksHold());
    }

    /** @return array<string, array{array<string, mixed>, list<string>, string}> the fields, an account or a contact by its name in words; the reasons; what it says */
    public static function wrong(): array
    {
        return [
            'no words' => [['text' => ' '], ['bank_rule_needs_words'], 'Give the words the rule looks for'],
            'words that are no text' => [['text' => ['x']], ['bank_rule_needs_words'], ''],
            'words too long' => [['text' => str_repeat('é', 256)], ['too_long'], 'The words are at most 255 characters.'],
            'no way of fitting' => [['how' => 'ends_with'], ['bank_rule_choice'], 'Say how the words fit'],
            'no way of the money' => [['direction' => 'up'], ['bank_rule_choice'], 'Say which way the money goes'],
            'nothing to suggest' => [['kind' => ''], ['bank_rule_choice'], 'Choose what the rule suggests'],
            'a kind a rule cannot fill in' => [['kind' => 'deposit', 'direction' => 'in'], ['bank_rule_choice'], 'an expense, a vendor\'s refund or a transfer.'],
            'an amount of nothing' => [['amount_minor' => 0], ['amount_not_above_zero'], 'above $0.00, with no minus'],
            'an amount below zero' => [['amount_minor' => -750], ['amount_not_above_zero'], ''],
            'an amount that is no number' => [['amount_minor' => '7.50'], ['amount_not_above_zero'], ''],
            'an amount too large' => [['amount_minor' => 99999999999999 + 1], ['amount_too_large'], ''],
            'an account of the bank\'s that is none' => [['account_id' => '6030'], ['account_not_money'], 'A rule is for a bank or card account'],
            'an account there is not' => [['account_id' => 99999], ['account_not_money'], ''],
            'an expense of money in' => [['direction' => 'in'], ['bank_rule_wrong_way'], 'An expense is money out.'],
            'an expense either way' => [['direction' => 'either'], ['bank_rule_wrong_way'], ''],
            'an expense on nothing' => [['to_account_id' => null], ['unknown_account'], 'Choose the account it goes to.'],
            'an expense on an account there is not' => [['to_account_id' => 99999], ['unknown_account'], ''],
            'an expense on a bank account' => [['to_account_id' => '1020'], ['account_not_allowed_on_expense'], 'Use Transfer'],
            'an expense on receivables' => [['to_account_id' => '1200'], ['account_not_allowed_on_expense'], ''],
            'a bill with no vendor' => [['to_account_id' => '2100'], ['payables_needs_vendor'], ''],
            'a vendor there is not' => [['contact_id' => 99999], ['unknown_contact'], 'The vendor chosen is not among the contacts.'],
            'a refund of money out' => [['kind' => 'vendor_refund', 'contact_id' => 'vendor'], ['bank_rule_wrong_way'], 'A vendor\'s refund is money in.'],
            'a refund from nobody' => [['kind' => 'vendor_refund', 'direction' => 'in'], ['vendor_required'], 'Choose the vendor the refund comes from.'],
            'a transfer to nowhere' => [['kind' => 'transfer', 'to_account_id' => null], ['unknown_account'], 'Choose the other account of the transfer.'],
            'a transfer to an expense account' => [['kind' => 'transfer'], ['account_not_money'], 'for the other side of the transfer'],
            'a transfer to itself' => [['kind' => 'transfer', 'to_account_id' => '1010'], ['transfer_same_account'], ''],
            'a transfer with a vendor' => [['kind' => 'transfer', 'to_account_id' => '1020', 'contact_id' => 'vendor'], ['bank_rule_transfer_vendor'], ''],
            'a memo too long' => [['memo' => str_repeat('x', 501)], ['too_long'], 'The memo is at most 500 characters.'],
            'several at once' => [['text' => '', 'how' => '', 'amount_minor' => 0], ['bank_rule_choice', 'bank_rule_needs_words', 'amount_not_above_zero'], ''],
        ];
    }

    /** @param array<string, mixed> $fields @param list<string> $reasons */
    #[DataProvider('wrong')]
    public function test_a_rule_that_cannot_be_is_refused_new_or_changed(array $fields, array $reasons, string $says): void
    {
        foreach (['account_id', 'to_account_id'] as $field) {
            if (is_string($fields[$field] ?? null)) {
                $fields[$field] = $this->accountId($fields[$field]);
            }
        }

        if (($fields['contact_id'] ?? null) === 'vendor') {
            $fields['contact_id'] = $this->vendor()->id;
        }

        $rule = $this->makeRule(['text' => 'ANOTHER']);
        $this->assertChangesNothing($reasons, fn () => $this->makeRule($fields), $says);
        $this->assertChangesNothing($reasons, fn () => $this->rules()->change($rule, $fields), $says);
    }

    public function test_what_was_retired_is_not_named_by_a_new_rule(): void
    {
        $contact = $this->customerOnly();
        $rule = $this->makeRule(['contact_id' => $contact->id]);
        app(Contacts::class)->retire($contact);
        app(ChartOfAccounts::class)->retire($this->accountId('6030'));
        $this->assertChangesNothing(['vendor_retired', 'retired_account'], fn () => $this->makeRule(['text' => 'NEW', 'contact_id' => $contact->id]), 'Tamarack Lodge is retired');
        $this->assertChangesNothing(['vendor_retired', 'retired_account'], fn () => $this->rules()->change($rule, ['memo' => 'Changed']));

        // A refund is taken from a vendor that was retired, as the refund itself is; and what a rule says already is no fault.
        $this->assertNotNull($this->makeRule(['kind' => 'vendor_refund', 'direction' => 'in', 'contact_id' => $contact->id, 'to_account_id' => $this->accountId('5010')])->id);
        $this->assertTheBooksHold();
        $this->rules()->remove($rule);
    }

    public function test_a_change_writes_what_changed_and_nothing_else(): void
    {
        $rule = $this->makeRule();
        $other = $this->makeRule(['text' => 'OTHER']);
        $changed = $this->rules()->change($rule, ['text' => 'QUARRY  GARAGE', 'memo' => '', 'direction' => 'out']);
        $this->assertSame(['QUARRY GARAGE', null, 1], [$changed->text, $changed->memo, $changed->sort_order]);
        $this->assertSame(['bank_rule.changed', $rule->id, ['text' => 'QUARRY PARKING', 'memo' => 'Parking'], ['text' => 'QUARRY GARAGE', 'memo' => null]], $this->historyOfRules()[2]);

        $before = $this->digestOfTheBank();
        $this->rules()->change($rule, ['text' => 'QUARRY GARAGE']);
        $this->rules()->change($rule, []);
        $this->assertSame($before, $this->digestOfTheBank(), 'nothing changed, nothing written');

        $this->assertChangesNothing(['bank_rule_twice'], fn () => $this->rules()->change($other, ['text' => 'quarry garage', 'memo' => null]), 'Rule 1 says the same already.');
        // Its case alone is a change like any other.
        $this->assertSame('Quarry Garage', $this->rules()->change($rule, ['text' => 'Quarry Garage'])->text);
    }

    public function test_a_rule_removed_stays_as_a_row_and_is_not_changed(): void
    {
        [$first, $second] = [$this->makeRule(), $this->makeRule(['text' => 'OTHER'])];
        $says = BankRules::describe($first);
        $this->assertTrue($this->rules()->remove($first)->isRetired());
        $this->assertSame(['bank_rule.removed', $first->id, $says, null], $this->historyOfRules()[2]);
        $this->assertSame([$second->id], $this->rules()->inOrder()->modelKeys());

        $before = $this->digestOfTheBank();
        $this->rules()->remove($first->id);
        $this->assertSame($before, $this->digestOfTheBank(), 'removed once');
        $this->assertChangesNothing(['bank_rule_removed'], fn () => $this->rules()->change($first, ['text' => 'AGAIN']), 'Make it again if you need it.');

        // Made again it is another rule, after the ones there are.
        $again = $this->makeRule();
        $this->assertNotSame($first->id, $again->id);
        $this->assertSame([$second->id, $again->id], $this->rules()->inOrder()->modelKeys());
        $this->assertTheBooksHold();
    }

    public function test_the_order_is_changed_whole_and_only_as_it_was_seen(): void
    {
        [$a, $b, $c] = array_map(fn (string $text): int => $this->makeRule(['text' => $text])->id, ['A', 'B', 'C']);
        $order = fn (): array => $this->rules()->inOrder()->modelKeys();
        $this->rules()->reorder([$c, $a, $b], [(string) $a, (string) $b, (string) $c]);
        $this->assertSame([$c, $a, $b], $order());
        $this->assertSame(['bank_rule.reordered', null, ['rules' => [$a, $b, $c]], ['rules' => [$c, $a, $b]]], $this->historyOfRules()[3]);

        // The same form again is done already; one from before the move is refused, and so is a list of other rules.
        $before = $this->digestOfTheBank();
        $this->rules()->reorder([$c, $a, $b], [$a, $b, $c]);
        $this->assertSame($before, $this->digestOfTheBank());
        $refused = fn (array $wanted, array $seen) => $this->assertChangesNothing(['bank_rules_changed'], fn () => $this->rules()->reorder($wanted, $seen), 'The rules changed since you opened the page');
        $refused([$b, $a, $c], [$a, $b, $c]);
        $refused([$b, $a], [$c, $a, $b]);
        $refused([$b, $a, $a], [$c, $a, $b]);
        $refused([$b, $a, $c, 99], [$c, $a, $b]);
        $refused(['x', $a, $c], [$c, $a, $b]);
        $refused([], [$c, $a, $b]);

        // One made or removed since is a change too.
        $this->rules()->remove($a);
        $refused([$a, $c, $b], [$c, $a, $b]);
        $this->rules()->reorder([$b, $c], [$c, $b]);
        $this->assertSame([$b, $c], $order());
        $d = $this->makeRule(['text' => 'D'])->id;
        $refused([$c, $b], [$b, $c]);
        $this->assertSame([$b, $c, $d], $order());
        $this->assertTheBooksHold();
    }

    public function test_each_write_joins_the_callers_transaction(): void
    {
        $rule = $this->makeRule();
        $other = $this->makeRule(['text' => 'OTHER']);
        $before = $this->digestOfTheBank();

        foreach ([fn () => $this->makeRule(['text' => 'NEW']), fn () => $this->rules()->change($rule, ['text' => 'NEW']), fn () => $this->rules()->remove($rule), fn () => $this->rules()->reorder([$other->id, $rule->id], [$rule->id, $other->id])] as $write) {
            try {
                DB::transaction(static function () use ($write): void {
                    $write();

                    throw new RuntimeException('The caller changed its mind.');
                });
                $this->fail('The caller\'s own error comes out.');
            } catch (RuntimeException $error) {
                $this->assertSame('The caller changed its mind.', $error->getMessage());
            }

            $this->assertSame($before, $this->digestOfTheBank());
        }
    }
}
