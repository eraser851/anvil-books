<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use App\Banking\RecordAs;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\LedgerLine;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\FinishesStatements;
use Tests\Support\MakesBankRules;
use Tests\Support\SendsBankForms;
use Tests\TestCase;

/**
 * Matching through its pages (MatchesController; mockups/books-0.9: match,
 * match-two-possible, match-confirm, match-by-hand, match-cent-off,
 * match-take-off). What may be matched is BankMatchesTest's.
 */
class BankMatchPagesTest extends TestCase
{
    use FinishesStatements;
    use MakesBankRules;
    use RunsOnEngines;
    use SendsBankForms;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
        $this->account = $this->accountId('1010');
    }

    private function toMatch(): string
    {
        $page = (string) $this->get(route('bank.account', $this->account))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'to match');

        return $page;
    }

    public function test_one_suggestion_is_confirmed_once_and_nothing_is_posted(): void
    {
        [$line] = $this->bankLines([['2027-05-04', -4200, 'CHECK 1206', '1206']]);
        $this->moneyLine('2027-05-03', -4200);
        $page = $this->toMatch();
        $this->assertPageSays($page, 'Suggested match', 'CHECK 1206', 'Same amount, 1 day apart.', '1 bank line to match');
        $this->assertStringNotContainsString('Confirm these', $page, 'one is not several');
        $form = $this->formFields($page, route('bank.match.store', $this->account)) + ['action' => 'match'];
        $entries = \DB::table('ledger_entries')->count();
        $this->post(route('bank.match.store', $this->account), $form)->assertRedirect(route('bank.account', $this->account));
        $match = BankMatch::query()->sole();
        $this->get(route('bank.account', $this->account))->assertOk()->assertSee('Matched.')->assertSee('Nothing to match')->assertSee(route('bank.matches.show', $match));
        $this->followRedirects($this->post(route('bank.match.store', $this->account), $form))->assertOk()->assertSee('This form was sent already.');
        $this->assertSame([1, $entries], [BankMatch::query()->count(), \DB::table('ledger_entries')->count()]);

        // Confirmed on a page opened before the match was made and taken off, it is refused, and what was chosen is kept.
        app(BankMatches::class)->takeOff($match);
        $old = (string) $this->post(route('bank.match.store', $this->account), ['key' => md5('an old page')] + $form)->assertStatus(422)->getContent();
        $this->assertStrictMarkup($old, 'an old page');
        $this->assertPageSays($old, 'These weren\'t matched.');
        $this->assertSame(["{$line->id}:1"], $this->formFields($old)['bank'], 'the line is drawn as it is now');
        $this->assertSame(1, BankMatch::query()->count());
    }

    public function test_two_alike_are_shown_each_and_as_one_group(): void
    {
        $this->bankLines([['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-04', -750, 'QUARRY PARKING'], ['2027-05-04', -999, 'NOTHING LIKE IT']]);
        $this->moneyLine('2027-05-04', -750);
        $this->moneyLine('2027-05-04', -750);
        $page = $this->toMatch();
        $this->assertPageSays($page, 'More than one possible', 'Possible, 1 of 2', 'Possible, 2 of 2', 'QUARRY PARKING is here twice', 'Match both lines to both');
        $this->assertSame(4, substr_count($page, '<p class="m-why">Same amount'), 'a reason is beside the answer it is for, and under no other line');
        preg_match('~<form(?:(?!</form>).)*Match both lines to both.*?</form>~s', $page, $group);
        $fields = $this->formFields("<html><body><main>{$group[0]}</main></body></html>");
        $this->assertCount(2, $fields['bank']);
        $this->assertCount(2, $fields['books']);
        $this->post(route('bank.match.store', $this->account), $fields + ['action' => 'match'])->assertRedirect();
        $this->assertSame(4, BankMatch::query()->sole()->lines()->count());
    }

    public function test_several_are_confirmed_after_one_question_and_what_was_unticked_stays(): void
    {
        $this->bankLines([['2027-05-04', -4200, 'FIRST'], ['2027-05-04', -5100, 'SECOND'], ['2027-05-04', -6300, 'THIRD']]);
        $books = [$this->moneyLine('2027-05-04', -4200), $this->moneyLine('2027-05-04', -5100), $this->moneyLine('2027-05-04', -6300)];
        $this->assertStringContainsString('Confirm these 3', $this->toMatch());
        $address = route('bank.confirm', $this->account);
        $before = $this->digestOfTheBank();
        $page = (string) $this->get($address)->assertOk()->assertSee('Confirm these 3 matches?')->getContent();
        $this->assertStrictMarkup($page, 'confirm several');
        $this->post($address, [])->assertStatus(422)->assertSee('Tick the matches to confirm, or go back.');
        $this->assertSame($before, $this->digestOfTheBank());

        $form = $this->formFields($page, $address);
        unset($form['pair'][2]['on']);
        // The second is matched on another page meanwhile.
        $second = $this->makeMatch($this->matchForm([BankLine::query()->where('description', 'SECOND')->sole()], [$books[1]]));
        $this->followRedirects($this->post($address, $form))->assertOk()->assertSee('1 of the 2 matches is made. 1 was not.')->assertSee('Not matched: the bank&#039;s line of May 4, 2027, SECOND, −51.00.', false)->assertSee('THIRD');
        $this->assertSame(2, BankMatch::query()->count());
        app(BankMatches::class)->takeOff($second);
        $again = $this->formFields((string) $this->get($address)->assertOk()->assertSee('Confirm these 2 matches?')->getContent(), $address);
        $this->followRedirects($this->post($address, $again))->assertOk()->assertSee('Two matches are made.')->assertSee('Nothing to match');
        $this->followRedirects($this->post($address, $again))->assertOk()->assertSee('This form was sent already.');
        $this->get($address)->assertRedirect(route('bank.account', $this->account));
        $this->assertSame(4, BankMatch::query()->count());
    }

    public function test_by_hand_the_server_works_out_the_sums_and_refuses_a_cent(): void
    {
        [$fee, $pay] = $this->bankLines([['2027-05-04', -4365, 'SERVICE FEE'], ['2027-05-04', -96885, 'PAYROLL']]);
        $line = $this->moneyLine('2027-05-03', -101249);
        $far = $this->moneyLine('2027-05-09', -1);
        $address = route('bank.match.store', $this->account);
        $page = (string) $this->get(route('bank.match', [$this->account, 'line' => $pay->id]))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'by hand');
        $this->assertPageSays($page, '1 bank line and none in the books', 'Is it not in the books yet?');
        $form = $this->formFields($page, $address);
        $this->assertSame(["{$pay->id}:0"], $form['bank']);
        $before = $this->digestOfTheBank();

        $form = ['bank' => ["{$fee->id}:0", "{$pay->id}:0"], 'books' => ["l{$line->id}"]] + $form;
        $this->assertPageSays((string) $this->post($address, $form + ['action' => 'sums'])->assertOk()->getContent(), '−1,012.50', '−1,012.49', '2 bank lines and 1 in the books; the sides are $0.01 apart.');
        $refused = (string) $this->post($address, $form + ['action' => 'match'])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($refused, 'a cent off');
        $this->assertPageSays($refused, 'These weren\'t matched.');
        $this->assertSame($before, $this->digestOfTheBank());
        $further = $this->formFields((string) $this->post($address, $form + ['action' => 'further'])->assertOk()->getContent(), $address);
        $this->assertSame([$form['bank'], $form['books'], true], [$further['bank'], $further['books'], $further['from'] < $form['from']], 'what was chosen stays chosen');

        $form['books'][] = "l{$far->id}";
        $this->assertPageSays((string) $this->post($address, $form + ['action' => 'sums'])->assertOk()->getContent(), 'the sides are equal.');
        $this->post($address, $form + ['action' => 'match'])->assertRedirect(route('bank.account', $this->account));
        $this->assertSame(4, BankMatch::query()->sole()->lines()->count());
    }

    public function test_lines_in_the_books_alone_need_a_reason(): void
    {
        $lines = [$this->moneyLine('2027-05-03', -4200), $this->moneyLine('2027-05-04', 4200)];
        $address = route('bank.match.store', $this->account);
        $form = ['books' => array_map(static fn ($line): string => "l{$line->id}", $lines), 'key' => md5('two in the books')];
        $refused = (string) $this->post($address, $form + ['action' => 'match'])->assertStatus(422)->getContent();
        $this->assertSame(1, substr_count($refused, 'id="h-reason-error"'));
        $this->assertSame(0, BankMatch::query()->count());
        $this->followRedirects($this->post($address, $form + ['reason' => 'Entered twice', 'action' => 'match']))->assertOk()->assertSee('These lines in the books are matched to each other.');
        $this->assertSame('Entered twice', BankMatch::query()->sole()->reason);
        $this->get(route('bank.matches.show', 1))->assertOk()->assertSee('Entered twice');
    }

    public function test_a_match_is_taken_off_after_a_question_and_what_is_reconciled_stays(): void
    {
        [$line, $other] = $this->bankLines([['2027-05-04', -4200, 'CHECK 1206'], ['2027-05-04', -750, 'QUARRY PARKING']]);
        $match = $this->makeMatch($this->matchForm([$line], [$this->moneyLine('2027-05-03', -4200)]));
        $recorded = $this->recordFrom($other, RecordAs::Expense);
        $this->get(route('bank.account.matched', $this->account))->assertOk()->assertSee(route('bank.matches.show', $match));
        $this->assertStrictMarkup((string) $this->get(route('bank.matches.show', $match))->assertOk()->assertSee('CHECK 1206')->getContent(), 'a match');
        $this->assertStrictMarkup((string) $this->get(route('bank.matches.take-off', $match))->assertOk()->assertSee('goes back to To match')->assertDontSee('u-reason')->getContent(), 'take off');
        $this->followRedirects($this->post(route('bank.matches.take-off.store', $match)))->assertOk()->assertSee('The match is taken off.')->assertSee('CHECK 1206');
        $this->followRedirects($this->post(route('bank.matches.take-off.store', $match)))->assertOk()->assertSee('This match was taken off already.');
        $this->get(route('bank.matches.take-off', $match))->assertRedirect(route('bank.matches.show', $match));
        $this->get(route('bank.matches.show', $match))->assertOk()->assertSee('Taken off');

        // One made with what it recorded asks why.
        $before = $this->digestOfTheBank();
        $asked = (string) $this->post(route('bank.matches.take-off.store', $recorded), ['reason' => ' '])->assertStatus(422)->getContent();
        $this->assertSame(1, substr_count($asked, 'id="u-reason-error"'));
        $this->assertSame($before, $this->digestOfTheBank());

        $this->makeMatch($this->matchForm([$line], [LedgerLine::query()->where('amount_minor', -4200)->sole()]));
        $this->finishStatement('1010', '2027-05-05');
        $before = $this->digestOfTheBank();
        $this->get(route('bank.matches.take-off', $recorded))->assertOk()->assertSee('This match cannot be taken off now.')->assertDontSee('<button type="submit" class="button primary">Take', false);
        $this->post(route('bank.matches.take-off.store', $recorded), ['reason' => 'Wrong'])->assertStatus(422)->assertSee('May 5, 2027');
        $this->get(route('bank.matches.show', $recorded))->assertOk()->assertSee('It can\'t be taken off now.', false);
        $this->assertSame($before, $this->digestOfTheBank());
    }

    public function test_a_line_of_a_card_and_an_account_with_no_start(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'the card');
        $this->bankLines([['2027-05-04', -4200, 'CARD PURCHASE']], '2010');
        $this->moneyLine('2027-05-04', -4200, '2010');
        $this->get(route('bank.account', $this->accountId('2010')))->assertOk()->assertSee('CARD PURCHASE')->assertSee('charge')->assertSee('Confirm');

        foreach (['bank.match', 'bank.confirm', 'bank.record-each'] as $route) {
            $this->get(route($route, $this->accountId('1020')))->assertRedirect(route('bank'));
            $this->post(route("{$route}.store", $this->accountId('1020')), ['action' => 'match'])->assertRedirect(route('bank'));
        }
    }
}
