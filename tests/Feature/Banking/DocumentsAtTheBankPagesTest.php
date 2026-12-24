<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Http\Expenses\DocumentPages;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\RecordsFromBankLines;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * A document's page names its bank line, and its void page says in its own
 * words why the bank keeps it, with a link to the match (mockups/books-0.9:
 * expense-bank-line, void-refused-matched, void-refused-reconciled,
 * payment-void-refused). The rule is EntriesAtTheBankTest's.
 */
class DocumentsAtTheBankPagesTest extends TestCase
{
    use FinishesStatements;
    use RecordsFromBankLines;
    use RunsOnEngines;
    use SendsBankForms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
    }

    /** @return array{string, string} a document's page and its void's */
    private static function pages(Expense|Transfer|CustomerPayment|CustomerRefund $document): array
    {
        return match (true) {
            $document instanceof CustomerPayment => [route('sales.payment', $document), route('sales.payment.void', $document)],
            $document instanceof CustomerRefund => [route('sales.refund', $document), route('sales.refund.void', $document)],
            default => [DocumentPages::address($document), route($document instanceof Transfer ? 'expenses.transfers.void' : 'expenses.void', $document)],
        };
    }

    /** @return array<string, array{RecordAs, int}> */
    public static function documents(): array
    {
        return array_filter(self::kinds(), static fn (array $kind): bool => $kind[0] !== RecordAs::Deposit);
    }

    #[DataProvider('documents')]
    public function test_a_document_names_its_bank_line_and_its_void_says_why_not(RecordAs $kind, int $amount): void
    {
        $this->giveStart($this->startForm());
        [$line] = $this->bankLines([['2027-05-04', $amount, 'NORTHGATE']]);
        $match = $this->recordFrom($line, $kind);
        $document = $this->documentOf($match);
        $this->assertNotInstanceOf(Deposit::class, $document);
        [$page, $void] = self::pages($document);
        $link = '<a href="'.route('bank.matches.show', $match).'">';

        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $page);
        $this->assertPageSays($html, 'On the bank\'s statement', 'Matched', 'Void is not available: This is matched to the bank\'s line of May 4, 2027. Take the match off first.');
        $this->assertStringContainsString("{$link}May 4, 2027</a>", $html);
        $this->assertStringContainsString("Void is not available: {$link}This is matched to the bank&#039;s line of May 4, 2027</a>. Take", $html);

        $before = $this->digestOfTheBank();
        $form = ['reason' => 'Entered twice'] + $this->formFields((string) $this->get($void)->assertOk()->getContent(), $void);

        foreach ([[], ['step' => 'confirm']] as $step) {
            $refused = (string) $this->post($void, $form + $step)->assertStatus(422)->getContent();
            $this->assertStrictMarkup($refused, 'refused');
            $this->assertPageSays($refused, 'This is matched to the bank\'s line of May 4, 2027. Take the match off first.');
            $this->assertStringContainsString("<p>{$link}This is matched to the bank&#039;s line of May 4, 2027</a>. Take the match off first.</p>", $refused);
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->finishStatement('1010', '2027-05-05');
        $this->assertPageSays((string) $this->get($page)->assertOk()->getContent(), 'Reconciled', 'May 4, 2027, reconciled through May 5, 2027');
        $this->assertStringContainsString("{$link}This is on the statement reconciled through May 5, 2027</a>. It cannot be voided.", (string) $this->post($void, $form)->assertStatus(422)->getContent());
    }

    public function test_a_transfer_names_both_accounts_and_an_unmatched_document_says_so(): void
    {
        $transfer = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-04']), 'pay the card');
        $page = route('expenses.transfers.show', $transfer);
        $this->get($page)->assertOk()->assertDontSee('statement');
        $this->giveStart($this->startForm());
        $this->get($page)->assertOk()->assertSee('Not matched yet')->assertDontSee('On the card');
        $this->giveStart($this->startForm([], '2010'), 'the card');
        [$line] = $this->bankLines([['2027-05-05', -10000]]);
        $match = $this->makeMatch($this->matchForm([$line], [$this->lineOn($transfer->entry_id)]));
        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertPageSays($html, 'On the bank\'s statement 1010 Checking, May 5, 2027', 'On the card\'s statement 2010 Credit card, Not matched yet');
        $this->takeOff($match, null);
        $this->voidOf($transfer);
        $this->get($page)->assertOk()->assertDontSee('Not matched yet');
    }

    public function test_a_payment_in_a_deposit_says_so_and_where_the_deposit_is_at_the_bank(): void
    {
        $this->giveStart($this->startForm());
        [$line] = $this->bankLines([['2027-05-05', 10000, 'BRANCH DEPOSIT']]);
        $payment = $this->payment();
        $deposit = $this->deposit($this->depositForm([$payment]));
        $match = $this->makeMatch($this->matchForm([$line], [$this->lineOn($deposit->entry_id)]));
        $html = (string) $this->get(route('sales.payment', $payment))->assertOk()->getContent();
        $this->assertPageSays($html, 'Paid in with', "Deposit {$deposit->id}, on the bank's statement: May 5, 2027", "Payment {$payment->id} is in deposit {$deposit->id}, which stands. Void the deposit first");
        $this->assertStringContainsString(route('bank.matches.show', $match), $html);

        // After the deposit's void, a date before it is refused on the date.
        $this->takeOff($match, null);
        $this->voidDeposit($deposit);
        $void = route('sales.payment.void', $payment);
        $refused = (string) $this->post($void, ['key' => md5('early'), 'date' => '2027-05-06', 'reason' => 'Entered twice'])->assertStatus(422)->getContent();
        $this->assertSame(1, substr_count($refused, 'id="v-date-error"'));
        $this->assertPageSays($refused, "A deposit that held payment {$payment->id} was voided on May 10, 2027. Date the void on or after that.");
    }

    public function test_an_entry_settled_at_the_start_and_the_opening_entry_are_not_reversed(): void
    {
        $entry = LedgerEntry::query()->findOrFail($this->moneyLine('2027-04-20', -4200)->entry_id);
        $expense = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'expense_date' => '2027-04-21']), 'before the start');
        $start = $this->giveStart($this->startForm());
        $says = 'This was already at the bank when the bank start of April 30, 2027 was given';
        $link = '<a href="'.route('bank.starts.show', $start)."\">{$says}</a>. It cannot be ";
        $before = $this->digestOfTheBank();
        $this->get(route('expenses.show', $expense))->assertOk()->assertSee('Before the bank start of April 30, 2027')->assertSee("{$link}voided while that start stands.", false);
        $this->post(route('expenses.void.store', $expense), ['key' => md5('v'), 'date' => '2027-05-10', 'reason' => 'Wrong'])->assertStatus(422)->assertSee("{$link}voided while that start stands.", false);
        $this->get(route('journal.entry', $entry))->assertOk()->assertSee('Before the bank start of April 30, 2027');
        $this->post(route('journal.reverse', $entry), ['date' => '2027-05-10', 'memo' => 'Wrong'])->assertStatus(422)->assertSee("{$link}reversed while that start stands.", false);
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_a_journal_entry_names_its_bank_line_and_its_reversal_is_refused_with_the_match(): void
    {
        $this->giveStart($this->startForm());
        [$line] = $this->bankLines([['2027-05-05', -4200]]);
        $money = $this->moneyLine('2027-05-04', -4200);
        $match = $this->makeMatch($this->matchForm([$line], [$money]));
        $link = '<a href="'.route('bank.matches.show', $match).'">';
        $this->get(route('journal.entry', $money->entry_id))->assertOk()->assertSee("{$link}May 5, 2027</a>", false);
        $this->post(route('journal.reverse', $money->entry_id), ['date' => '2027-05-10', 'memo' => 'Wrong'])->assertStatus(422)->assertSee("{$link}This is matched to the bank&#039;s line of May 5, 2027</a>. Take the match off first.", false);
        $this->assertSame(1, BankMatch::query()->count());
    }
}
