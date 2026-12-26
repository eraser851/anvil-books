<?php

namespace Tests\Feature;

use App\Contacts\Contacts;
use App\History\Action;
use App\History\History;
use App\Invoicing\CarriedIn;
use App\Invoicing\InvoiceDrafts;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\MakesDeposits;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * Home's "To do" (App\Http\Books\ToDo; the order the owner approved on
 * December 26, 2026): one calm line when nothing waits; each line only while
 * its condition holds, with one link, whose name makes sense by itself, to the
 * place that deals with it; and what waits before the figures, and the figures
 * before the lists.
 */
class HomeToDoTest extends TestCase
{
    use FinishesStatements;
    use MakesDeposits;
    use RunsOnEngines;
    use SendsBankForms;

    private const NOTHING = 'Nothing needs doing now.';

    /** The small books on May 10, 2027, with the card they owe on paid and no backup key asked for. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $owed = -$this->booksOn('2010', '2027-05-10');
        $this->assertNotSame(0, $owed);
        $this->recordTransfer($this->transferForm(['amount_minor' => abs($owed)]), 'the card paid');
        Gate::define('manage-backups', static fn (): bool => false);
    }

    private function home(): string
    {
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'home');

        return $html;
    }

    /** @return list<array{0: string, 1: string, 2: string}> each line's words, its one link's name, and where that goes */
    private function toDo(?string $html = null): array
    {
        $xpath = new DOMXPath($this->loadHtml($html ?? $this->home()));
        $text = static fn (DOMElement $node): string => trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
        $lines = [];

        foreach ($xpath->query('//section[@aria-labelledby="home-todo"]//ul/li') as $li) {
            $links = $xpath->query('.//a', $li);
            $this->assertCount(1, $links, 'one link to a line');
            $lines[] = [$text($xpath->query('./span[@class="todo-text"]', $li)->item(0)), $text($links->item(0)), $links->item(0)->getAttribute('href')];
        }

        return $lines;
    }

    public function test_with_nothing_to_do_one_line_says_so_and_the_figures_follow(): void
    {
        $html = $this->home();
        $this->assertSame([], $this->toDo($html));
        $this->assertPageSays($html, self::NOTHING, 'Nothing overdue', 'Nothing owed on 2010 Credit card');
        $this->assertStringContainsString('<h2 class="visually-hidden" id="home-todo">To do</h2>', $html);
        $this->assertLessThan(strpos($html, 'home-figures'), strpos($html, self::NOTHING));
        $this->assertStringNotContainsString('id="home-overdue"', $html);
        $this->assertStringNotContainsString('id="home-bank"', $html);

        // While the owner is reminded about backups, it does not say that nothing at all is left.
        Gate::define('manage-backups', static fn (): bool => true);
        $this->assertPageSays($this->home(), 'Backups are not set up yet', 'Nothing else needs doing now.');
    }

    public function test_each_line_is_there_only_while_its_condition_holds(): void
    {
        $checked = static fn (bool $passed) => History::record(Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, ['passed' => $passed, 'entries' => 1, 'lines' => 2, 'debits' => 1, 'credits' => 1, 'faults' => []]);
        $checked(true);
        $this->assertSame([], $this->toDo());
        $checked(false);
        $this->assertSame([['The ledger check found a problem On May 10, 2027, when 1 entry was checked.', 'See the check of the ledger', route('about.show').'#ledger-check']], $this->toDo());
        $checked(true);
        $this->assertSame([], $this->toDo());

        // An invoice due today is not overdue; the day after, it is.
        $customer = app(Contacts::class)->create(['name' => 'Alder Street School', 'is_customer' => true]);
        $invoice = fn (string $number, string $due) => app(CarriedIn::class)->invoice(['contact_id' => $customer->id, 'old_number' => $number, 'issue_date' => '2026-12-31', 'due_date' => $due, 'amount_minor' => 12345]);
        $invoice('OLD-1', '2027-05-10');
        $this->assertSame([], $this->toDo());
        $this->travelTo('2027-05-11 12:00:00');
        $this->assertSame([['1 invoice overdue, $123.45', 'See it, overdue', route('sales', ['status' => 'overdue'])]], $this->toDo());
        $invoice('OLD-2', '2027-05-01');
        $this->assertSame([['2 invoices overdue, $246.90', 'See them, overdue', route('sales', ['status' => 'overdue'])]], $this->toDo());
        $this->travelTo('2027-05-10 12:00:00');
        $this->assertSame(['1 invoice overdue, $123.45'], array_column($this->toDo(), 0));
        $this->travelTo('2027-04-30 12:00:00');
        $this->assertSame([], array_values(array_filter(array_column($this->toDo(), 0), static fn (string $line): bool => str_contains($line, 'overdue'))));
    }

    public function test_the_banks_lines_the_card_and_what_was_not_paid_in(): void
    {
        $checking = $this->accountId('1010');
        $this->giveStart($this->startForm());
        $this->assertSame([], $this->toDo(), 'a start with no line to match asks for nothing');
        $this->bankLines([['2027-05-03', -4200, 'CHECK 1201'], ['2027-05-04', -4300, 'CHECK 1202']]);
        $match = 'Match the bank lines';
        $this->assertSame([['2 bank lines to match 1010 Checking', $match, route('bank.account', $checking)]], $this->toDo());
        $this->get(route('bank.account', $checking))->assertOk();

        // In two accounts: how many in each, and the page that lists them both.
        $this->giveStart($this->startForm([], '2010'), 'card');
        $this->bankLines([['2027-05-04', -900, 'CHARGE']], '2010');
        $bank = ['3 bank lines to match 1010 Checking: 2, 2010 Credit card: 1', $match, route('bank')];
        $this->assertSame([$bank], $this->toDo());

        // A payment that has waited more than fourteen days.
        $this->payment(33000, '2027-04-26');
        $this->assertSame([$bank], $this->toDo(), 'fourteen days is not yet long');
        $this->payment(1000, '2027-04-25');
        $waits = ['$10.00 has not been paid in 1 payment is in Undeposited funds for 15 days, since April 25, 2027.', 'See it, not paid in yet', route('bank.undeposited')];
        $this->assertSame([$bank, $waits], $this->toDo());

        // The card owed, and a second one, each by its name.
        $this->recordExpense($this->expenseForm(['amount_minor' => 5000]), 'on the card');
        $card = $this->accountId('2010');
        $owed = ['2010 Credit card owed $50.00', 'Pay this card, 2010 Credit card', route('expenses.transfers.create', ['card' => $card])];
        $this->assertSame([$bank, $waits, $owed], $this->toDo());
        $second = app(ChartOfAccounts::class)->create(['code' => '2020', 'name' => 'Store card', 'type' => 'liability', 'subtype' => 'credit_card']);
        $this->assertSame([$bank, $waits, $owed], $this->toDo(), 'nothing is owed on the second');
        $this->moneyLine('2027-05-09', -700, '2020');
        $this->assertSame([$bank, $waits, $owed, ['2020 Store card owed $7.00', 'Pay this card, 2020 Store card', route('expenses.transfers.create', ['card' => $second->id])]], $this->toDo());

        // Whoever may read the books and do none of this is led to where each can be read.
        foreach (['reconcile-bank', 'record-expenses', 'post-entries'] as $gate) {
            Gate::define($gate, static fn (): bool => false);
        }

        $this->assertSame(['See the bank lines', 'See it, not paid in yet', 'See this card, 2010 Credit card', 'See this card, 2020 Store card'], array_column($this->toDo(), 1));
        $this->assertSame(route('accounts.card', $card), $this->toDo()[2][2]);
    }

    public function test_drafts_wait_until_they_are_issued_posted_or_discarded(): void
    {
        $draft = app(InvoiceDrafts::class)->create();
        $this->assertSame([['1 invoice draft not issued', 'See it, the invoice draft', route('sales', ['status' => 'draft'])]], $this->toDo());
        $this->assertPageSays((string) $this->get(route('sales', ['status' => 'draft']))->assertOk()->getContent(), '1 invoice Invoices, newest first');
        $entries = [app(JournalDrafts::class)->create('2027-05-10', 'Paper', []), app(JournalDrafts::class)->create('2027-05-10', 'More paper', [])];
        $this->assertSame([['1 invoice draft not issued', 'See it, the invoice draft', route('sales', ['status' => 'draft'])], ['2 journal drafts not posted', 'See them, the journal drafts', route('journal.drafts')]], $this->toDo());
        $this->assertPageSays((string) $this->get(route('journal.drafts'))->assertOk()->getContent(), '2 drafts');

        // The drafts page is for whoever may post.
        Gate::define('post-entries', static fn (): bool => false);
        $this->assertCount(1, $this->toDo());
        Gate::define('post-entries', static fn (): bool => true);
        array_map(app(JournalDrafts::class)->discard(...), $entries);
        app(InvoiceDrafts::class)->discard($draft);
        $this->assertSame([], $this->toDo());
        $this->assertPageSays($this->home(), self::NOTHING);
    }

    public function test_the_page_goes_from_what_waits_to_the_figures_to_the_lists(): void
    {
        $this->giveStart($this->startForm());
        app(CarriedIn::class)->invoice(['contact_id' => (int) DB::table('contacts')->where('name', 'Westbrook Community Choir')->value('id'), 'old_number' => 'OLD-1', 'issue_date' => '2026-12-31', 'due_date' => '2027-05-01', 'amount_minor' => 12345]);
        $html = $this->home();
        $order = array_map(static fn (string $mark): int|false => strpos($html, $mark), ['id="home-todo"', 'home-figures', 'Closed through', 'id="home-bank"', 'id="home-overdue"', 'id="latest"']);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertStringNotContainsString('Entries dated', $html);
        $this->assertStringNotContainsString('<h3', $html);
        // The figures lead to two different places.
        $this->assertStringContainsString('href="'.route('sales.receivables').'">Who owes you</a>', $html);
        $this->assertStringContainsString('href="'.route('expenses.vendors').'">What each vendor is owed</a>', $html);
    }
}
