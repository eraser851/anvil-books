<?php

namespace Tests\Feature\Expenses;

use App\Models\Expense;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Vendor refunds on the pages (the expenses plan's section G; mockups/books-0.8,
 * BM150, BM164 and BM165): recorded from an expense's page or on its own, its
 * refusals on their fields, its question, its page and its void.
 */
class RefundPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses, ReplaysLarkspurExpenses {
        ReplaysLarkspurExpenses::accountId insteadof RecordsExpenses;
    }
    use RunsOnEngines;
    use SendsExpenseForms;

    public function test_the_sheets_read_as_approved_at_their_own_moment(): void
    {
        $attempt = array_column(self::expensesFixture()['not_posted'], null, 'key')['refund-over-expense']['vendor_refund'];
        $refund = array_column(self::expensesFixture()['events'], null, 'key')['ref-keyline-parts'];
        $seen = [];
        $this->replayLarkspurExpenses(function (string $key) use ($attempt, $refund, &$seen): void {
            if ($key === 'exp-ashgrove') {
                // BM164, refund-form, opened from Expense 4 and filled.
                $this->travelTo('2027-05-24 12:00:00');
                $html = (string) $this->get(route('expenses.refunds.create', ['expense' => 4]))->assertOk()->getContent();
                $this->assertStrictMarkup($html, 'the refund form');
                $this->assertPageSays($html, 'Record a refund', 'Money a vendor pays back into a bank or card account. Its lines say what it lowers, usually the account the expense went to.', 'The books are closed through April 30, 2027. Refunds dated after it can be recorded.', 'Paid into',
                    'Expense 4, May 10: 418.60', 'Keyline Parts Supply\'s expenses, not void. A refund linked to one can be at most its amount less refunds already linked.', 'What it lowers', 'Worked out by Anvil Books when you choose Update totals or Record the refund, never by the browser.');
                $opened = $this->formFields($html);
                $this->assertSame(['2027-05-24', (string) $this->accountId('2010'), 'card', '4', ''], [$opened['date'], $opened['account'], $opened['method'], $opened['refunds'], $opened['amount']]);
                $form = $this->typedRefund($refund, 'looked at');
                $this->assertPageSays((string) $this->post(route('expenses.refunds.store'), $form + ['action' => 'totals'])->assertOk()->getContent(), 'Refund 69.60', 'Left to place 0.00', 'Lines add up to $69.60: nothing left to place.');

                // BM165, refund-over.
                $before = $this->rowsWritten();
                $over = $this->typedRefund($attempt, 'over');
                $this->assertRefused($this->askToRecord($over, 'expenses.refunds.store'), ['x-amount' => 'Expense 4 is $418.60. A refund of it can be at most $418.60; $500.00 is $81.40 more.'], ['The refund wasn\'t recorded.', 'More than Expense 4 can take back, $418.60.'], $over, 'a refund over its expense');

                // Its question.
                $question = (string) $this->askToRecord($form, 'expenses.refunds.store')->assertOk()->getContent();
                $this->assertStrictMarkup($question, 'the refund\'s question');
                $this->assertPageSays($question, 'Record this refund?', 'Paid into 2010 Credit card', 'Vendor Keyline Parts Supply', 'Amount $69.60', 'It posts to the books on May 24, 2027: 2010 Credit card owed down by $69.60, 5010 Parts used down by the same, Keyline Parts Supply named on every line.',
                    'It is linked to Expense 4, which can\'t be voided while this refund stands.', 'It takes the next refund number when it is recorded.', 'It is recorded once and never edited: a mistake is corrected by voiding it.');
                $this->assertSame([['2010 Credit card', 'Keyline Parts Supply', '69.60', ''], ['5010 Parts used', 'Keyline Parts Supply', '', '69.60']], $this->tableRows($question, 'The lines it posts'));
                $this->assertSame($before, $this->rowsWritten());
                $seen[] = $key;
            }

            if ($key === 'ref-keyline-parts') {
                // BM150, refund; and what is left of the expense, whatever the date of the next refund.
                $page = (string) $this->get(route('expenses.show', 7))->assertOk()->getContent();
                $this->assertPageSays($page, 'Vendor refund', 'Paid into 2010 Credit card', 'Refunds Expense 4', 'Refunded 69.60', 'the refund keeps its number.');
                $this->assertStringNotContainsString('Refunding, correcting', $page);
                $again = ['date' => '2027-05-12', 'amount' => '349.01', 'lines' => [1 => ['account' => (string) $this->accountId('1500'), 'amount' => '349.01', 'memo' => '']], 'key' => md5('again')] + $this->typedRefund($refund, 'again');
                $this->assertRefused($this->askToRecord($again, 'expenses.refunds.store'), ['x-amount' => 'Expense 4 is $418.60, and $69.60 of it is refunded already. A refund of it can be at most $349.00; $349.01 is $0.01 more.'], ['More than Expense 4 can take back, $349.00.', 'Expense 4, May 10: 418.60, 349.00 left'], $again, 'a second refund, dated before the first');
                $seen[] = $key;
            }
        });
        $this->assertSame(['exp-ashgrove', 'ref-keyline-parts'], $seen);
    }

    /** @param array<string, mixed> $changes @return array<string, mixed> $10.00 back on the card for parts */
    private function back(array $changes = []): array
    {
        return $changes + $this->typedExpense(['date' => '2027-05-10', 'vendor' => 'Keyline Parts Supply', 'paid_into' => '2010', 'method' => 'card', 'reference' => null, 'memo' => null, 'amount' => 1000, 'lines' => [['account' => '5010', 'amount' => 1000, 'memo' => null]]], 'back') + ['refunds' => ''];
    }

    public function test_a_refund_is_recorded_once_linked_or_not_and_lists_the_vendors_own_expenses(): void
    {
        $this->startExpenseBooks();
        $paid = $this->recordExpense($this->expenseForm(), 'paid');
        $void = $this->recordExpense($this->expenseForm(['amount_minor' => 200]), 'void');
        $this->voidOf($void);
        $other = $this->recordExpense($this->expenseForm(['contact_id' => $this->customerOnly()->id, 'amount_minor' => 300]), 'another vendor\'s');
        $choices = fn (string $html): array => array_map(static fn (\DOMNode $option): string => trim((string) $option->textContent), iterator_to_array((new \DOMXPath($this->loadHtml($html)))->query('//select[@id="x-refunds"]/option')));

        // From the Expenses page nothing is chosen; choosing the vendor and Update totals lists its expenses.
        $this->assertStringContainsString(route('expenses.refunds.create'), (string) $this->get(route('expenses'))->getContent());
        $this->assertSame(['None: a refund on its own'], $choices((string) $this->get(route('expenses.refunds.create'))->assertOk()->getContent()));
        $this->assertSame(['None: a refund on its own', 'Expense 1, May 10: 50.00'], $choices((string) $this->post(route('expenses.refunds.store'), $this->back() + ['action' => 'totals'])->assertOk()->getContent()));
        $this->assertSame(['None: a refund on its own', 'Expense 1, May 10, 2027: 50.00'], $choices((string) $this->post(route('expenses.refunds.store'), $this->back(['date' => '2028-01-02']) + ['action' => 'totals'])->assertOk()->getContent()));

        // One line's account is filled in; nothing is opened for a document that can't be refunded.
        $opened = $this->formFields((string) $this->get(route('expenses.refunds.create', ['expense' => $paid->id]))->getContent());
        $this->assertSame([(string) $this->accountId('5010'), (string) $paid->contact_id, '1'], [$opened['lines'][1]['account'], $opened['vendor'], $opened['refunds']]);
        $this->get(route('expenses.refunds.create', ['expense' => $void->id]))->assertRedirect(route('expenses.show', $void));

        foreach (['1', ''] as $time => $refunds) {
            $form = $this->back(['refunds' => $refunds, 'key' => md5("refund {$time}")]);
            $sent = $this->recordThroughThePages($form, 'expenses.refunds.store');
            $refund = Expense::query()->where('kind', Expense::KIND_VENDOR_REFUND)->latest('id')->firstOrFail();
            $sent->assertRedirect(route('expenses.show', $refund));
            $this->assertSame([1000, $refunds === '' ? null : 1], [$refund->amount_minor, $refund->refunds_expense_id]);
            $this->assertSame([['2010', 1000, $paid->contact_id, null], ['5010', -1000, $paid->contact_id, null]], $this->postedLines($refund->entry_id));
            $this->assertPageSays((string) $this->get((string) $sent->headers->get('Location'))->getContent(), "Refund {$refund->id} was recorded, as {$this->entryOf($refund)->number}.");
            $before = $this->rowsWritten();
            $this->assertPageSays((string) $this->get((string) $this->recordThroughThePages($form, 'expenses.refunds.store')->headers->get('Location'))->getContent(), 'This form was sent already.');
            $this->assertSame($before, $this->rowsWritten());
        }

        $this->assertStringNotContainsString(route('expenses.refunds.create', ['expense' => $void->id]), (string) $this->get(route('expenses.show', $void))->getContent());
        $this->assertStringContainsString(route('expenses.refunds.create', ['expense' => $other->id]), (string) $this->get(route('expenses.show', $other))->getContent());
    }

    public function test_a_refund_is_refused_with_each_reason_on_its_field(): void
    {
        $this->startExpenseBooks();
        $paid = $this->recordExpense($this->expenseForm(), 'paid');
        $others = $this->recordExpense($this->expenseForm(['contact_id' => $this->customerOnly()->id, 'amount_minor' => 3000]), 'another vendor\'s');
        $before = $this->rowsWritten();
        $cases = [
            [['vendor' => ''], ['x-vendor' => 'Choose the vendor the refund came from.'], []],
            [['refunds' => '1', 'date' => '2027-05-09'], ['x-date' => 'Expense 1 is dated May 10, 2027, so a refund of it can\'t be dated May 9, 2027. Date it on or after that.'], []],
            [['refunds' => (string) $others->id], ['x-refunds' => "{$others->label()} is not one of Keyline Parts Supply's expenses."], []],
            [['date' => '2026-12-31'], ['x-date' => 'The books are closed through December 31, 2026, so a refund can\'t be dated December 31, 2026. Date it on a day after December 31, 2026, or reopen December first.'], ['Date the refund after it.']],
            [['account' => ''], ['x-money' => 'Choose the bank or card account it was paid into.'], []],
            [['amount' => ''], ['x-amount' => 'Enter the amount of the refund.'], []],
            [['amount' => '10.01'], ['l1-amount' => 'The lines add up to $10.00, $0.01 less than the refund of $10.01. Change a line, or the amount, so they agree.'], ['The lines are $0.01 short of the refund.']],
        ];

        foreach ($cases as [$change, $links, $says]) {
            $form = $this->back($change + ['vendor_shown' => $change['vendor'] ?? (string) $paid->contact_id]);
            $response = $this->askToRecord($form, 'expenses.refunds.store')->assertStatus(422);
            $summary = [];

            foreach ((new \DOMXPath($this->loadHtml((string) $response->getContent())))->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
                $summary[substr((string) $link->attributes?->getNamedItem('href')?->nodeValue, 1)] = trim((string) $link->textContent);
            }

            $this->assertSame(array_keys($links), array_values(array_intersect(array_keys($summary), array_keys($links))), json_encode($summary));
            $this->assertSame(array_values($links)[0], $summary[array_key_first($links)]);
            $this->assertPageSays((string) $response->getContent(), 'The refund wasn\'t recorded.', ...$says);
            $this->assertEquals($change, array_intersect_key($this->formFields((string) $response->getContent()), $change), 'what was typed is kept');
        }

        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_a_refund_is_voided_and_the_expense_is_free_again(): void
    {
        $this->startExpenseBooks();
        $paid = $this->recordExpense($this->expenseForm(), 'paid');
        $this->recordThroughThePages($this->back(['refunds' => '1']), 'expenses.refunds.store')->assertRedirect(route('expenses.show', 2));
        $form = ['key' => md5('void 2'), 'date' => '2027-05-12', 'reason' => 'It never came.'];
        $this->travelTo('2027-05-12 12:00:00');
        $this->assertPageSays((string) $this->get(route('expenses.void', 2))->getContent(), 'A void cancels a recorded refund', 'Paid into 2010 Credit card');
        $question = (string) $this->post(route('expenses.void.store', 2), $form)->assertOk()->getContent();
        $this->assertPageSays($question, 'Void Refund 2?', '2010 Credit card owed rises by $10.00 and 5010 Parts used rises by the same in May.');
        $this->post(route('expenses.void.store', 2), $this->formFields($question) + ['step' => 'confirm'])->assertRedirect(route('expenses.show', 2));
        $html = (string) $this->get(route('expenses.show', $paid))->getContent();
        $this->assertPageSays($html, 'Refund 2', 'Void May 12, 2027', 'A refund linked to it can still be up to 50.00');
        $this->assertStringContainsString(route('expenses.void', $paid), $html);
        // The expense is not voided on a day the refund still stood.
        $early = ['key' => md5('void 1'), 'date' => '2027-05-11', 'reason' => 'Entered twice'];
        $this->assertStringContainsString('href="#v-date"', (string) $this->post(route('expenses.void.store', 1), $early)->assertStatus(422)->getContent());
    }
}
