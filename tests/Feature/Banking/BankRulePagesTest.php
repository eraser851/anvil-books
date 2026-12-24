<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRules;
use App\Banking\RecordAs;
use App\Ledger\ChartOfAccounts;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\Expense;
use App\Models\LedgerAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * The bank rules through their pages (RulesController, RuledLinesController;
 * mockups/books-0.9: rules, rule-edit, rule-remember, rule-record). What a rule
 * may say is BankRulesTest's; what one suggests, BankRuleSuggestionsTest's.
 */
class BankRulePagesTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /** @param  array<string, string>  $change @return array<string, string> the form as it is typed */
    private function typedRule(array $change = []): array
    {
        return $change + ['account' => (string) $this->accountId('1010'), 'way' => 'out', 'how' => 'contains', 'text' => 'QUARRY PARKING', 'amount' => '', 'kind' => 'expense', 'vendor' => '', 'to' => (string) $this->accountId('6030'), 'memo' => 'Parking', 'action' => 'save'];
    }

    public function test_a_rule_is_made_once_changed_and_removed_after_a_question(): void
    {
        $this->assertStrictMarkup((string) $this->get(route('bank.rules'))->assertOk()->assertSee('There are no rules')->getContent(), 'no rules');
        $this->assertStrictMarkup((string) $this->get(route('bank.rules.create'))->assertOk()->getContent(), 'a new rule');
        $this->followRedirects($this->post(route('bank.rules.store'), $this->typedRule()))->assertOk()->assertSee('Rule 1 is saved.');
        $page = (string) $this->followRedirects($this->post(route('bank.rules.store'), $this->typedRule()))->assertOk()->assertSee('Rule 1 says this already.')->getContent();
        $rule = BankRule::query()->sole();
        $this->assertSame($this->ruleForm(), BankRules::describe($rule));
        $this->assertStrictMarkup($page, 'one rule');
        $this->assertPageSays($page, '1. QUARRY PARKING', 'The description contains it', '1010 Checking, money out', 'Expense, 6030', 'No vendor, memo "Parking"', 'Only one');

        $edit = route('bank.rules.edit', $rule);
        $form = $this->formFields((string) $this->get($edit)->assertOk()->assertSee('Edit rule 1')->getContent(), $edit);
        $this->assertEquals(array_diff_key($this->typedRule(), ['action' => true]), $form, 'the form is the rule');
        $this->followRedirects($this->post($edit, $form + ['action' => 'save']))->assertOk()->assertSee('Rule 1 is as it was.');
        $this->followRedirects($this->post($edit, ['amount' => '7.50', 'memo' => ''] + $form + ['action' => 'save']))->assertOk()->assertSee('Rule 1 is changed.')->assertSee('and the amount is 7.50');
        $this->assertSame([750, null], [$rule->fresh()->amount_minor, $rule->fresh()->memo]);

        $question = (string) $this->post($edit, $form + ['action' => 'remove'])->assertOk()->assertSee('Remove rule 1?')->getContent();
        $this->assertStrictMarkup($question, 'remove a rule');
        $this->assertNull($rule->fresh()->retired_at, 'asking removes nothing');
        $this->post($edit, $this->formFields($question) + ['step' => 'edit'])->assertRedirect($edit);
        $this->followRedirects($this->post($edit, $this->formFields($question) + ['step' => 'confirm']))->assertOk()->assertSee('Rule 1 is removed.')->assertSee('There are no rules');

        foreach ([fn () => $this->get($edit), fn () => $this->post($edit, $form), fn () => $this->post($edit, ['action' => 'remove', 'step' => 'confirm'])] as $late) {
            $this->followRedirects($late())->assertOk()->assertSee('That rule was removed already.');
        }

        $this->assertSame(['bank_rule.made', 'bank_rule.changed', 'bank_rule.removed'], array_column($this->historyOfRules(), 0));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function refusedRules(): array
    {
        return [
            'no words' => [['text' => ' '], 'r-text'], 'long words' => [['text' => str_repeat('A', 256)], 'r-text'], 'no such fit' => [['how' => 'like'], 'r-how'],
            'no such way' => [['way' => ''], 'r-dir'], 'an expense coming in' => [['way' => 'in'], 'r-dir'], 'an amount of words' => [['amount' => 'lots'], 'r-amt'], 'a minus' => [['amount' => '-7.50'], 'r-amt'],
            'nothing it suggests' => [['kind' => 'loan'], 'r-kind'], 'a refund from nobody' => [['kind' => 'vendor_refund', 'way' => 'in'], 'r-vendor'], 'no such vendor' => [['vendor' => '9999'], 'r-vendor'],
            'no account' => [['to' => ''], 'r-to'], 'a transfer to an expense' => [['kind' => 'transfer', 'to' => '6030'], 'r-to'], 'a transfer to itself' => [['kind' => 'transfer', 'to' => '1010'], 'r-to'],
            'an expense on the bank' => [['to' => '1020'], 'r-to'], 'for an account that is not money' => [['account' => '6030'], 'r-acc'], 'a long memo' => [['memo' => str_repeat('A', 501)], 'r-memo'],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('refusedRules')]
    public function test_a_refusal_is_on_its_field_and_keeps_what_was_typed(array $change, string $field): void
    {
        foreach (['to', 'account'] as $name) {
            if (strlen($change[$name] ?? '') === 4) {
                $change[$name] = (string) $this->accountId($change[$name]);
            }
        }

        $rule = $this->makeRule(['text' => 'ANOTHER']);
        $before = $this->digestOfTheBank();

        foreach ([route('bank.rules.store'), route('bank.rules.update', $rule)] as $address) {
            $page = (string) $this->post($address, $this->typedRule($change))->assertStatus(422)->assertSee('The rule wasn\'t saved.')->getContent();
            $this->assertStrictMarkup($page, $field);
            $this->assertSame(1, substr_count($page, "id=\"{$field}-error\""), $field);
            $this->assertSame($change['memo'] ?? 'Parking', $this->formFields($page, $address)['memo']);
        }

        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_the_order_is_moved_once_and_an_old_page_moves_nothing(): void
    {
        $ids = [$this->makeRule()->id, $this->makeRule(['text' => 'B'])->id, $this->makeRule(['text' => 'C'])->id];
        $form = $this->formFields((string) $this->get(route('bank.rules'))->assertOk()->getContent(), route('bank.rules.reorder'));
        $this->assertSame(array_map(strval(...), $ids), $form['seen']);
        $now = static fn (): array => app(BankRules::class)->inOrder()->modelKeys();

        foreach ([1, 2] as $time) {
            $this->followRedirects($this->post(route('bank.rules.reorder'), $form + ['up' => '2']))->assertOk()->assertSee('The rules are read in this order.');
            $this->assertSame([$ids[0], $ids[2], $ids[1]], $now(), "time {$time}");
        }

        $this->post(route('bank.rules.reorder'), $form + ['down' => '0'])->assertStatus(422)->assertSee('The order wasn\'t changed.');
        $this->post(route('bank.rules.reorder'), ['seen' => array_map(strval(...), $now()), 'down' => '0'])->assertRedirect();
        $this->assertSame([$ids[2], $ids[0], $ids[1]], $now());
        $this->post(route('bank.rules.reorder'), ['seen' => 'x', 'up' => ['1']])->assertStatus(422);
        $this->assertSame([$ids[2], $ids[0], $ids[1]], $now());
    }

    public function test_what_was_recorded_by_hand_is_remembered_as_a_rule_that_then_suggests(): void
    {
        [$first, $next] = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -900, 'QUARRY PARKING']]);
        $match = $this->recordFrom($first, RecordAs::Expense, ['memo' => 'Van parked', 'lines' => [['account_id' => $this->accountId('6030'), 'amount_minor' => 750]]] + $this->fieldsOf(RecordAs::Expense, -750));
        $page = (string) $this->get(route('bank.rules.create', ['match' => $match->id]))->assertOk()->assertSee('Remember this')->assertSee('May 4, 2027')->getContent();
        $this->assertStrictMarkup($page, 'remember');
        $this->assertSame(0, BankRule::query()->count(), 'a page saves nothing');
        $this->post(route('bank.rules.store'), $this->formFields($page) + ['action' => 'save'])->assertRedirect(route('bank.rules'));
        $this->followRedirects($this->get(route('bank.rules.create', ['match' => $match->id])))->assertOk()->assertSee('There is no rule to remember from that line');

        $account = $this->accountId('1010');
        $list = (string) $this->get(route('bank.account', $account))->assertOk()->getContent();
        $this->assertStrictMarkup($list, 'a rule suggests');
        $this->assertPageSays($list, 'A rule suggests an expense', 'Rule 1 suggests', 'memo "Van parked"');
        $address = route('bank.record.store', [$next, 'expense']);
        // "Change it first" opens the form filled in, and "Record it" sends the same.
        $change = $this->formFields((string) $this->get(route('bank.record', [$next, 'expense', 'rule' => 1]))->assertOk()->getContent(), $address);
        $sent = $this->formFields($list, $address);
        $this->assertEquals(['1', 'Van parked', '9.00'], [$change['rule'], $change['memo'], $change['lines'][1]['amount']]);
        $this->assertEquals($sent, $change);
        $question = (string) $this->post($address, $sent + ['action' => 'record'])->assertOk()->getContent();
        $this->followRedirects($this->post($address, $this->formFields($question) + ['step' => 'confirm']))->assertOk()->assertSee('is recorded and matched.')->assertDontSee('Remember this?');
        $this->assertSame(1, BankMatch::query()->orderByDesc('id')->firstOrFail()->rule_id);
    }

    public function test_what_the_rules_suggest_is_recorded_together_what_is_ticked(): void
    {
        $lines = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -1500, 'QUARRY PARKING'], ['2027-05-06', -1200, 'QUARRY PARKING']]);
        $this->makeRule();
        $account = $this->accountId('1010');
        $address = route('bank.record-each', $account);
        $this->assertStringContainsString('Record these 4', (string) $this->get(route('bank.account', $account))->assertOk()->getContent());
        $before = $this->digestOfTheBank();
        $page = (string) $this->get($address)->assertOk()->assertSee('Record these 4 expenses?')->getContent();
        $this->assertStrictMarkup($page, 'record several');
        $this->assertPageSays($page, 'Four entries, their lines together', '−42.00', 'No vendor');
        $this->assertSame([['7.50', ''], ['7.50', ''], ['15.00', ''], ['12.00', ''], ['', '42.00']], array_map(static fn (array $row): array => array_slice($row, -2), $this->tableRows($page, 'The lines it posts')));
        $this->post($address, [])->assertStatus(422)->assertSee('Tick what to record, or go back.');
        $this->assertSame($before, $this->digestOfTheBank());

        $form = $this->formFields($page, $address);
        unset($form['row'][3]['on']);
        // One is recorded by hand on another page meanwhile, with this form open.
        $this->recordFrom($lines[2], RecordAs::Transfer);
        $done = (string) $this->followRedirects($this->post($address, $form))->assertOk()->assertSee('2 of the 3 expenses are recorded. 1 was not.')->getContent();
        $this->assertPageSays($done, 'Expense 1 and Expense 2, posted as', 'Not recorded: the bank\'s line of May 5, 2027, QUARRY PARKING, −15.00.', 'Nothing was recorded for it.');
        $this->assertSame([2, 3], [Expense::query()->count(), BankMatch::query()->count()]);
        $this->followRedirects($this->post($address, array_replace($form, ['row' => array_slice($form['row'], 0, 2)])))->assertOk()->assertSee('This form was sent already.');
        $this->assertSame(2, Expense::query()->count());
        $this->assertSame([1, 1], BankMatch::query()->where('document_type', 'expense')->pluck('rule_id')->all());
        $this->followRedirects($this->post($address, $this->formFields((string) $this->get($address)->assertOk()->assertSee('Record this expense?')->getContent(), $address)))->assertOk()->assertSee('One expense is recorded and matched.');
        $this->get($address)->assertRedirect(route('bank.account', $account));
        $this->assertTheBooksHold();
    }

    /** The known gap of the plan's step 12: the question is where an expense recorded by hand since the list was shown is caught. */
    public function test_the_question_says_when_something_recorded_since_agrees_with_a_line(): void
    {
        $lines = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -1500, 'QUARRY PARKING'], ['2027-05-06', -1200, 'QUARRY PARKING']]);
        $this->makeRule();
        $account = $this->accountId('1010');
        preg_match('~href="([^"]*/record\?seen=3)"~', (string) $this->get(route('bank.account', $account))->getContent(), $link);
        $this->recordExpense($this->expenseForm(['account_id' => $account, 'expense_date' => '2027-05-05', 'amount_minor' => 1500]), 'by hand');
        $page = (string) $this->get($link[1])->assertOk()->assertSee('Record these 2 expenses?')->getContent();
        $this->assertStrictMarkup($page, 'fewer than the list');
        $this->assertPageSays($page, 'One of those the list offered is not here.', 'something recorded since agrees with it');
        // On its own form the same is said.
        $form = $this->formFields((string) $this->get(route('bank.record', [$lines[1], 'expense']))->getContent());
        $form['lines'][1]['account'] = (string) $this->accountId('6030');
        $this->post(route('bank.record.store', [$lines[1], 'expense']), $form + ['action' => 'record'])->assertOk()->assertSee('Is it in the books already?')->assertSee('Expense 1 agrees with this line.');
    }

    public function test_a_rule_whose_account_is_retired_since_suggests_and_is_not_recorded(): void
    {
        [$line] = $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING']]);
        $this->makeRule();
        app(ChartOfAccounts::class)->retire(LedgerAccount::query()->findOrFail($this->accountId('6030')));
        $account = $this->accountId('1010');
        $page = (string) $this->get(route('bank.account', $account))->assertOk()->assertSee('It can\'t be recorded so:', false)->assertDontSee('Record it')->assertSee('Change it first')->getContent();
        $this->assertStrictMarkup($page, 'a rule that can\'t');
        $this->get(route('bank.record', [$line, 'expense', 'rule' => 1]))->assertOk()->assertSee('As sent, not offered');
        $this->get(route('bank.record-each', $account))->assertRedirect(route('bank.account', $account));
        $this->get(route('bank.rules.edit', 1))->assertOk()->assertSee('As it is, not offered');
    }

    public function test_several_kinds_together_and_forms_that_are_not_theirs(): void
    {
        $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-05', -20000, 'TO SAVINGS']]);
        $this->makeRule();
        $this->makeRule(['text' => 'TO SAVINGS', 'kind' => 'transfer', 'to_account_id' => $this->accountId('1020'), 'memo' => null, 'account_id' => null]);
        $address = route('bank.record-each', $this->accountId('1010'));
        $page = (string) $this->get($address)->assertOk()->assertSee('Record these 2 lines?')->getContent();
        $this->assertStrictMarkup($page, 'several kinds');
        $form = $this->formFields($page, $address);
        $this->followRedirects($this->post($address, ['row' => [['on' => '1', 'form' => 'line=1&kind=deposit'], ['on' => '1', 'form' => ['x']], ['on' => '1', 'form' => 'line=1&kind=expense&lines=x&attempt=y'], 'x']]))->assertOk()->assertSee('None of these was recorded.');
        $this->assertSame(0, BankMatch::query()->count());
        $this->followRedirects($this->post($address, $form))->assertOk()->assertSee('2 lines are recorded and matched.')->assertSee('Transfer 1');
    }
}
