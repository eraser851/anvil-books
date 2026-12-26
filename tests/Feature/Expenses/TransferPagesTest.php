<?php

namespace Tests\Feature\Expenses;

use App\Expenses\CardAccounts;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Transfers, "Pay this card" and a card's page (the expenses plan's section E;
 * mockups/books-0.8, BM166 to BM169, BM171 and BM172): each sheet's figures at
 * its own moment, the balance a card's form fills in, a transfer's page, its
 * receipts and its void.
 */
class TransferPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses, ReplaysLarkspurExpenses {
        ReplaysLarkspurExpenses::accountId insteadof RecordsExpenses;
    }
    use RunsOnEngines;
    use SendsExpenseForms;

    public function test_the_sheets_read_as_approved_at_their_own_moment(): void
    {
        $attempt = array_column(self::expensesFixture()['not_posted'], null, 'key')['transfer-to-itself']['transfer'];
        $savings = array_column(self::expensesFixture()['events'], null, 'key')['tr-savings'];
        $card = null;
        $seen = [];
        $moments = [
            'rcpt-pellbrook-may' => function () use (&$card): void {
                $this->travelTo('2027-05-14 12:00:00');
                $card = $this->accountId('2010');
                // BM171, card-account, before it is paid.
                $html = (string) $this->get(route('accounts.card', $card))->assertOk()->getContent();
                $this->assertStrictMarkup($html, 'the card');
                $this->assertPageSays($html, 'A card account: a charge on it raises what the card is owed; paying it is a transfer from a bank account.', 'Owed on May 14, 2027 $840.29From every entry dated on or before it', 'Owed at the last month end $239.29On Apr 30, 2027', 'Pays the card from a bank account: a transfer, not an expense.', 'May 1, 2027 to May 14, 2027');
                $this->assertStringNotContainsString('Last paid', $html);
                $this->assertSame([
                    ['Owed on April 30, 2027', '239.29'],
                    ['May 7, 2027', 'J-0143', 'Expense 3, Corliss Fuel and Auto, card', '62.40', '', '301.69'],
                    ['May 10, 2027', 'J-0144', 'Expense 4, Keyline Parts Supply, card', '418.60', '', '720.29'],
                    ['May 12, 2027', 'J-0145', 'Expense 5, Pellbrook Hosting, card', '120.00', '', '840.29'],
                ], $this->tableRows($html, 'lines, with what the card is owed after each'));

                // BM169, transfer-pay-card: today's balance first, then the statement's.
                $html = (string) $this->get(route('expenses.transfers.create', ['card' => $card]))->assertOk()->getContent();
                $this->assertStrictMarkup($html, 'pay this card');
                $this->assertPageSays($html, '2010 Credit card', 'Pay this card', 'Pay the balance owed on', 'Usually the statement\'s closing date. Update totals fills the amount from it.', 'Owed on May 14, 2027, filled in as the amount $840.29', 'Filled in as 840.29, the balance on May 14, 2027.');
                $form = $this->formFields($html);
                $this->assertSame(['2027-05-14', '', (string) $card, '840.29', '2027-05-14'], [$form['date'], $form['from'], $form['to'], $form['amount'], $form['balance_on']]);
                $html = (string) $this->post(route('expenses.transfers.store'), ['balance_on' => '2027-04-30'] + $form + ['action' => 'totals'])->assertOk()->getContent();
                $this->assertPageSays($html, 'Owed on April 30, 2027, filled in as the amount $239.29');
                $this->assertSame(['239.29', '2027-05-14'], [$this->formFields($html)['amount'], $this->formFields($html)['date']]);
            },
            'tr-savings' => function () use ($attempt, $savings): void {
                // BM167, transfer-form, and BM168, transfer-same.
                $html = (string) $this->get(route('expenses.transfers.create'))->assertOk()->getContent();
                $this->assertStrictMarkup($html, 'the transfer form');
                $this->assertPageSays($html, 'Money moved between two of your own bank or card accounts. It is not an expense: it names no vendor and has no lines.', 'The books are closed through May 31, 2027. Transfers dated after it can be recorded.');
                $before = $this->rowsWritten();
                $form = $this->typedTransfer($attempt, 'to itself');
                $this->assertRefused($this->askToRecord($form, 'expenses.transfers.store'), ['t-to' => 'From and To are both 1010 Checking. A transfer moves money between two different accounts: choose another in To.'], ['The transfer wasn\'t recorded.', 'The same account as From.'], $form, 'a transfer to itself');
                $question = (string) $this->askToRecord($this->typedTransfer($savings, 'looked at'), 'expenses.transfers.store')->assertOk()->getContent();
                $this->assertStrictMarkup($question, 'the question');
                $this->assertPageSays($question, 'Record this transfer?', 'From 1020 Savings', 'To 1010 Checking', 'It posts to the books on June 15, 2027: 1020 Savings down by $1,500.00, 1010 Checking up by the same.', 'It is not an expense: profit does not change, and it is not counted as money out.');
                $this->assertSame([['1020 Savings', '', '', '1,500.00'], ['1010 Checking', '', '1,500.00', '']], $this->tableRows($question, 'The lines it posts'));
                $this->assertSame($before, $this->rowsWritten());
            },
            'tr-card-jun' => function () use (&$card): void {
                $this->travelTo('2027-07-31 12:00:00');
                // BM166, transfers.
                $html = (string) $this->get(route('expenses.transfers'))->assertOk()->getContent();
                $this->assertStrictMarkup($html, 'transfers');
                $this->assertPageSays($html, 'Money moved between your own bank and card accounts, newest first, on July 31, 2027. A transfer is not an expense and names no vendor.', '4 transfers', 'Pay the card');
                $this->assertSame([
                    ['Jul 26, 2027', 'Transfer 4', '1010 Checking', '2010 Credit card', 'Card balance of June 30', '175.35'],
                    ['Jun 20, 2027', 'Transfer 3', '1010 Checking', '2010 Credit card', 'Card balance of May 31', '579.40'],
                    ['Jun 15, 2027', 'Transfer 2', '1020 Savings', '1010 Checking', 'From savings', '1,500.00'],
                    ['May 14, 2027', 'Transfer 1', '1010 Checking', '2010 Credit card', 'Card balance of April 30', '239.29'],
                ], $this->tableRows($html, 'Transfers, newest first'));
                $june = (string) $this->get(route('expenses.transfers', ['from' => '2027-06-01', 'to' => '2027-06-30']))->assertOk()->getContent();
                $this->assertPageSays($june, 'June 1, 2027 to June 30, 2027', '2 transfers');

                // BM172, card-account-july.
                $html = (string) $this->get(route('accounts.card', ['account' => $card, 'from' => '2027-05-01']))->assertOk()->getContent();
                $this->assertPageSays($html, 'Owed on Jul 31, 2027 $125.00', 'Owed at the last month end $175.35On Jun 30, 2027', 'Last paid July 26, 2027Transfer 4, $175.35');
                $rows = $this->tableRows($html, 'lines, with what the card is owed after each');
                $this->assertCount(14, $rows);
                $this->assertSame(['Jul 2, 2027', 'J-0166', 'Void of Expense 8: Personal fuel, not the business\'s.', '', '48.00', '127.35'], $rows[10]);
                $this->assertSame('125.00', end($rows)[5]);

                // The page of the transfer, reached from its entry.
                $page = (string) $this->get(route('expenses.transfers.show', 4))->assertOk()->getContent();
                $this->assertStrictMarkup($page, 'a transfer');
                $this->assertPageSays($page, 'Transfer 4', 'Date July 26, 2027', 'From 1010 Checking', 'To 2010 Credit card', 'Amount $175.35', 'Memo Card balance of June 30', 'Posted as J-0173', 'Recorded July 26, 2027 by Owner', 'the transfer keeps its number.', 'No receipt yet.');
                $entry = $this->entryOf(Transfer::query()->findOrFail(4));
                $this->assertStringContainsString('href="'.route('expenses.transfers.show', 4).'"', (string) $this->get(route('journal.entry', $entry))->assertOk()->getContent());
            },
        ];
        $this->replayLarkspurExpenses(function (string $key) use ($moments, &$seen): void {
            if (isset($moments[$key])) {
                $moments[$key]();
                $seen[] = $key;
            }
        });
        $this->assertSame(array_keys($moments), $seen);
    }

    public function test_the_card_balance_fills_the_amount_only_when_it_was_not_typed_over(): void
    {
        $this->startExpenseBooks();
        $card = (string) $this->accountId('2010');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05']), 'charged');
        $cards = app(CardAccounts::class);
        $on = static fn (string $date): string => self::typedCents($cards->owed(LedgerAccount::query()->findOrFail((int) $card), $date)->minor());
        $this->assertNotSame($on('2027-05-10'), $on('2027-04-30'));
        $form = $this->formFields((string) $this->get(route('expenses.transfers.create', ['card' => $card]))->getContent());
        $this->assertSame($on('2027-05-10'), $form['amount']);
        $send = fn (array $changes, string $action): array => $this->formFields((string) $this->post(route('expenses.transfers.store'), $changes + ['action' => $action] + $form)->assertStatus($action === 'record' ? 422 : 200)->getContent());

        $this->assertSame($on('2027-04-30'), $send(['balance_on' => '2027-04-30'], 'totals')['amount']);
        $this->assertSame($on('2027-04-30'), $send(['balance_on' => '2027-04-30', 'amount' => '12.00'], 'totals')['amount'], 'Update totals after another date fills it');
        $this->assertSame('12.00', $send(['amount' => '12.00'], 'totals')['amount'], 'the same date leaves what was typed');
        // Record with a new date and an untouched amount means that date's balance; a typed one stays as typed.
        $this->assertSame($on('2027-04-30'), $send(['balance_on' => '2027-04-30'], 'record')['amount']);
        $this->assertSame('12.00', $send(['balance_on' => '2027-04-30', 'amount' => '12.00'], 'record')['amount']);
        // Another account in To is an ordinary transfer.
        $other = $send(['to' => (string) $this->accountId('1010')], 'totals');
        $this->assertArrayNotHasKey('card', $other);
        // A date that can't be read is said.
        $this->assertPageSays((string) $this->post(route('expenses.transfers.store'), ['balance_on' => 'soon', 'from' => (string) $this->accountId('1010'), 'action' => 'record'] + $form)->assertStatus(422)->getContent(), 'Enter the date whose balance is paid as a whole date, such as 2027-04-30.');

        // Paid whole, nothing is owed, and no amount is filled in.
        $this->recordThroughThePages(['from' => (string) $this->accountId('1010')] + $form, 'expenses.transfers.store')->assertRedirect(route('expenses.transfers.show', 1));
        $html = (string) $this->get(route('expenses.transfers.create', ['card' => $card]))->getContent();
        $this->assertPageSays($html, 'Nothing was owed on May 10, 2027, so no amount is filled in.');
        $this->assertSame('', $this->formFields($html)['amount']);
        $this->get(route('expenses.transfers.create', ['card' => $this->accountId('1010')]))->assertNotFound();
    }

    public function test_a_transfer_is_recorded_once_refused_plainly_and_voided_with_its_receipts_kept(): void
    {
        $this->startExpenseBooks();
        $form = $this->typedTransfer(['date' => '2027-05-10', 'from' => '1010', 'to' => '2010', 'amount' => 10000, 'reference' => 'T-9', 'memo' => 'Card'], 'a transfer');
        $before = $this->rowsWritten();
        $html = (string) $this->askToRecord(['date' => '2026-12-31', 'reference' => str_repeat('r', 101), 'memo' => str_repeat('m', 501)], 'expenses.transfers.store')->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'so a transfer can\'t be dated December 31, 2026.', 'Choose the bank or card account the money leaves.', 'Choose the bank or card account the money goes to.', 'Enter the amount to move.', 'Date the transfer after it.');

        foreach (['t-date', 't-from', 't-to', 't-amount', 't-ref', 't-memo'] as $field) {
            $this->assertStringContainsString("href=\"#{$field}\"", $html);
        }

        $this->assertSame($before, $this->rowsWritten());

        foreach ([1, 2] as $time) {
            $sent = $this->recordThroughThePages($form, 'expenses.transfers.store')->assertRedirect(route('expenses.transfers.show', 1));
            $this->assertPageSays((string) $this->get((string) $sent->headers->get('Location'))->getContent(), $time === 1 ? 'Transfer 1 was recorded, as' : 'This form was sent already.');
            $this->assertSame(1, Transfer::query()->count());
        }

        $this->assertSame([['1010', -10000, null, null], ['2010', 10000, null, null]], $this->postedLines(Transfer::query()->sole()->entry_id));
        $this->post(route('expenses.transfers.receipts.store', 1), ['key' => md5('slip'), 'file' => self::upload(['name' => 'slip.pdf', 'bytes' => $this->receiptPdf('slip')])])->assertRedirect(route('expenses.transfers.show', 1));
        $this->assertPageSays((string) $this->get(route('expenses.transfers'))->getContent(), '1 receipt', 'T-9');

        $void = ['key' => md5('void'), 'date' => '2027-05-10', 'reason' => 'Entered twice'];
        $this->assertPageSays((string) $this->get(route('expenses.transfers.void', 1))->assertOk()->getContent(), 'A void cancels a recorded transfer', 'From 1010 Checking', 'To 2010 Credit card', 'On or after the transfer\'s date');
        $this->assertRefused($this->post(route('expenses.transfers.void.store', 1), ['reason' => ''] + $void), ['v-reason' => 'Give the reason for the void.'], ['Transfer 1 wasn\'t voided.'], ['date' => '2027-05-10'], 'a void with no reason');
        $question = (string) $this->post(route('expenses.transfers.void.store', 1), $void)->assertOk()->getContent();
        $this->assertStrictMarkup($question, 'the void\'s question');
        $this->assertPageSays($question, 'Void Transfer 1?', '1010 Checking rises by $100.00 and 2010 Credit card owed rises by the same.');
        $this->assertStringNotContainsString('Void and copy', $question);
        $this->post(route('expenses.transfers.void.store', 1), $this->formFields($question) + ['step' => 'confirm'])->assertRedirect(route('expenses.transfers.show', 1));
        $page = (string) $this->get(route('expenses.transfers.show', 1))->getContent();
        $this->assertPageSays($page, 'Voided on May 10, 2027 by', 'Entered twice. Transfer 1 keeps its number; it moves nothing.', 'slip.pdf');
        $this->get(route('expenses.transfers.void', 1))->assertRedirect(route('expenses.transfers.show', 1));
        $this->assertPageSays((string) $this->get(route('expenses.transfers'))->getContent(), 'No transfer is recorded.');
        $this->assertPageSays((string) $this->get(route('expenses.transfers', ['void' => 1]))->getContent(), '1 transfer, 1 void', 'Void May 10, 2027');
        $this->assertPageSays((string) $this->get(route('expenses.transfers', ['from' => 'soon']))->assertStatus(422)->getContent(), 'The list can\'t be shown for those dates.');
    }

    public function test_when_a_card_was_last_paid_leaves_out_a_void_and_a_later_payment(): void
    {
        $this->startExpenseBooks();
        $card = LedgerAccount::query()->findOrFail($this->accountId('2010'));
        $cards = app(CardAccounts::class);
        $this->assertNull($cards->lastPaid($card, '2027-05-10'));
        $first = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-08']), 'first');
        $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-03']), 'recorded after it, dated before');
        $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-09', 'from_account_id' => $card->id, 'to_account_id' => $this->accountId('1010')]), 'the other way');
        $void = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-09']), 'void');
        $this->voidOf($void);
        // An expense of the first one's number, void: not a void of the transfer.
        $this->voidOf($this->recordExpense($this->expenseForm(), 'an expense'));
        $this->assertSame([$first->id, null], [$cards->lastPaid($card, '2027-05-10')?->id, $cards->lastPaid($card, '2027-05-02')?->id]);
        $this->get(route('accounts.card', $this->accountId('1010')))->assertNotFound();
        $this->assertStringContainsString(route('accounts.card', $card), (string) $this->get(route('accounts.edit', $card))->getContent());
        $this->assertStringContainsString(route('accounts.card', $card), (string) $this->get(route('accounts'))->getContent());
        $this->assertStringNotContainsString('/card"', (string) $this->get(route('accounts.edit', $this->accountId('1010')))->getContent());
        $this->assertSame((string) $card->id, $this->formFields((string) $this->get(route('expenses.create', ['money' => $card->id]))->getContent())['account']);
        $this->assertPageSays((string) $this->get(route('accounts.card', ['account' => $card->id, 'from' => '2027-05-10', 'to' => '2027-05-01']))->assertStatus(422)->getContent(), 'The lines can\'t be shown for those dates.');
    }
}
