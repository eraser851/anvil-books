<?php

namespace Tests\Feature\Expenses;

use App\Expenses\Transfers;
use App\History\Action;
use App\Ledger\ChartOfAccounts;
use App\Models\HistoryEntry;
use App\Models\Transfer;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Recording a transfer (App\Expenses\Transfers): what it writes and posts, the
 * two accounts it may name, its refusals, and the same form sent twice. Its
 * void is ExpenseVoidsTest's.
 */
class TransfersTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    public function test_paying_the_card_takes_checking_down_and_what_the_card_owes_down(): void
    {
        $before = $this->rowsWritten();
        $transfer = $this->recordTransfer($this->transferForm(['amount_minor' => 23929, 'reference' => ' Online 88 ', 'memo' => 'Card balance of April 30']), 'card');

        $stored = Transfer::query()->findOrFail($transfer->id);
        $this->assertSame(
            ['2027-05-10', $this->accountId('1010'), $this->accountId('2010'), 23929, 'Online 88', 'Card balance of April 30', md5('card'), '2027-05-10 12:00:00', auth()->id()],
            [substr((string) $stored->transfer_date, 0, 10), $stored->from_account_id, $stored->to_account_id, $stored->amount_minor, $stored->reference, $stored->memo, $stored->request_key, $stored->recorded_at->format('Y-m-d H:i:s'), $stored->recorded_by],
        );

        $entry = $this->entryOf($stored);
        $this->assertSame(
            ['transfer', '2027-05-10', 'transfer', $stored->id, 'made', "Transfer {$stored->id}, 1010 Checking to 2010 Credit card, Online 88"],
            [$entry->kind, substr((string) $entry->entry_date, 0, 10), $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo],
        );
        $this->assertSame([['1010', -23929, null, null], ['2010', 23929, null, null]], $this->postedLines($entry->id), 'no contact, and the from account first');

        $history = HistoryEntry::query()->where('action', Action::TRANSFER_RECORDED)->sole();
        $this->assertSame([Action::SUBJECT_TRANSFER, $stored->id, $entry->number, 23929], [$history->subject_type, $history->subject_id, $history->new_values['entry'], $history->new_values['amount_minor']]);
        $this->assertSame(2, HistoryEntry::query()->where('batch', $history->batch)->count(), 'the entry\'s line shares the batch');

        $after = $this->rowsWritten();
        $this->assertSame([1, 1, 2, 0], [$after['transfers'] - $before['transfers'], $after['ledger_entries'] - $before['ledger_entries'], $after['ledger_lines'] - $before['ledger_lines'], $after['expenses'] - $before['expenses']]);
    }

    public function test_it_goes_between_any_two_bank_or_card_accounts_and_is_dated_today_when_left_out(): void
    {
        foreach ([['1020', '1010'], ['1010', '1020'], ['2010', '1010']] as [$from, $to]) {
            $transfer = $this->recordTransfer(['transfer_date' => null] + $this->transferForm(['from_account_id' => $this->accountId($from), 'to_account_id' => $this->accountId($to)]), "{$from} {$to}");
            $this->assertSame('2027-05-10', substr((string) $transfer->fresh()?->transfer_date, 0, 10));
            $this->assertSame([[$from, -10000, null, null], [$to, 10000, null, null]], $this->postedLines($transfer->entry_id));
        }
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $cards = $this->accountId('2010');
        $retired = app(ChartOfAccounts::class)->create(['code' => '1030', 'name' => 'Old savings', 'type' => 'asset', 'subtype' => 'bank'])->id;
        app(ChartOfAccounts::class)->retire($retired);
        $cases = [
            'the same account' => [['to_account_id' => $this->accountId('1010')], ['transfer_same_account'], 'From and To are both 1010 Checking.'],
            'from an expense account' => [['from_account_id' => $this->accountId('6040')], ['account_not_money'], 'to move the money from'],
            'to an expense account' => [['to_account_id' => $this->accountId('6040')], ['account_not_money'], 'to move the money to'],
            'from and to the same expense account' => [['from_account_id' => $this->accountId('6040'), 'to_account_id' => $this->accountId('6040')], ['account_not_money', 'account_not_money', 'transfer_same_account'], ''],
            'to a retired account' => [['to_account_id' => $retired], ['account_not_money'], 'not retired'],
            'to no such account' => [['to_account_id' => 999999], ['account_not_money'], ''],
            'no accounts' => [['from_account_id' => null, 'to_account_id' => 'the card'], ['account_not_money', 'account_not_money'], ''],
            'nothing' => [['amount_minor' => 0], ['amount_not_above_zero'], ''],
            'below zero' => [['amount_minor' => -1], ['amount_not_above_zero'], ''],
            'too much' => [['amount_minor' => 100_000_000_000_000], ['amount_too_large'], ''],
            'closed books' => [['transfer_date' => '2026-12-31'], ['date_in_closed_books'], 'so a transfer can\'t be dated December 31, 2026'],
            'before the books' => [['transfer_date' => '2025-12-31'], ['date_in_closed_books', 'before_books_start'], ''],
            'not a date' => [['transfer_date' => 'soon'], ['date_invalid'], ''],
            'a long reference and memo' => [['reference' => str_repeat('x', 101), 'memo' => str_repeat('x', 501)], ['too_long', 'too_long'], ''],
        ];

        foreach ($cases as $what => [$fields, $reasons, $words]) {
            $form = $this->transferForm($fields);
            $refused = $this->assertRefusedFor($reasons, fn () => $this->recordTransfer($form, $what), $what);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence, $what);
        }

        $this->assertSame($cards, $this->accountId('2010'));
    }

    public function test_the_same_form_sent_twice_moves_the_money_once(): void
    {
        $form = $this->transferForm();
        $first = $this->recordTransfer($form, 'form');
        $before = $this->rowsWritten();

        foreach ([$form, ['amount_minor' => 1] + $form] as $sent) {
            $again = $this->recordTransfer($sent, 'form');
            $this->assertSame([$first->id, 10000, false], [$again->id, $again->amount_minor, $again->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->expectException(InvalidArgumentException::class);
        app(Transfers::class)->record($form, 'not a key');
    }
}
