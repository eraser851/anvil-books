<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchRemoval;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people matching at once. No key of the database keeps a line out of a
 * second standing match, so the ledger's lock is all that does.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter) that
 * waits for the first's open transaction and goes on when it commits.
 *
 * On every engine, the same two forms one after the other end the same way.
 */
class BankMatchesTwoProcessTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;
    use StartsASecondWriter;

    /** @var list<BankLine> */
    private array $bank;

    /** @var list<LedgerLine> */
    private array $money;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        $this->bank = $this->bankLines([['2027-05-04', -750], ['2027-05-05', -750]]);
        $this->money = [$this->moneyLine('2027-05-04', -750), $this->moneyLine('2027-05-05', -750)];
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function order(array $form, string $key = 'second'): array
    {
        return ['do' => 'match_bank_lines', 'fields' => $form, 'key' => md5($key)];
    }

    private function assertTheBooksHold(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    /** One wins and the other is refused, whichever side they meet on. */
    private function assertTheSecondIsRefused(int $bank, int $money, string $reason): void
    {
        $first = $this->matchForm([$this->bank[0]], [$this->money[0]]);
        $second = $this->matchForm([$this->bank[$bank]], [$this->money[$money]]);

        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $match = $this->makeMatch($first, 'first');
            $this->assertTheSecondWriterWasRefused([$reason], $this->answerAfterCommitting($this->order($second)), 'the same line');
        } else {
            $match = $this->makeMatch($first, 'first');
        }

        $this->assertChangesNothing([$reason], fn () => $this->makeMatch($second, 'second'));
        $this->assertSame($match->id, BankMatch::query()->sole()->id);
        $this->assertSame(2, $match->lines()->count());
        $this->assertTheBooksHold();
    }

    public function test_two_people_matching_one_bank_line(): void
    {
        $this->assertTheSecondIsRefused(0, 1, 'bank_line_matched');
    }

    public function test_two_people_matching_one_line_in_the_books(): void
    {
        $this->assertTheSecondIsRefused(1, 0, 'money_line_matched');
    }

    public function test_the_same_form_from_a_second_process_answers_with_the_first(): void
    {
        $this->requireMysqlFamily();
        $form = $this->matchForm([$this->bank[0]], [$this->money[0]]);

        DB::beginTransaction();
        $first = $this->makeMatch($form, 'form');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($form, 'form')), 'the same form');
        $this->assertSame([$first->id, false, 1], [$answer['id'], $answer['created'], BankMatch::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_two_different_matches_both_go_through(): void
    {
        $this->requireMysqlFamily();
        $second = $this->order($this->matchForm([$this->bank[1]], [$this->money[1]]));
        $form = $this->matchForm([$this->bank[0]], [$this->money[0]]);

        DB::beginTransaction();
        $first = $this->makeMatch($form, 'first');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($second), 'another line');
        // Both ids are chosen under the ledger's lock, so the second's follow the first's.
        $this->assertSame([$first->id + 1, true, 4], [$answer['id'], $answer['created'], DB::table('bank_match_lines')->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_match_taken_off_twice_and_a_form_opened_before_it(): void
    {
        $this->requireMysqlFamily();
        $form = $this->matchForm([$this->bank[0]], [$this->money[0]]);
        $match = $this->makeMatch($form, 'first');

        DB::beginTransaction();
        $removal = app(BankMatches::class)->takeOff($match, 'The wrong check');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'take_off_match', 'match' => $match->id, 'reason' => 'Another']), 'the same removal');
        $this->assertSame([$removal->id, false, 'The wrong check'], [$answer['id'], $answer['created'], BankMatchRemoval::query()->sole()->reason]);

        $again = $this->makeMatch($this->matchForm([$this->bank[0]], [$this->money[0]]), 'again');
        $opened = $this->matchForm([$this->bank[0]], [$this->money[0]]);
        DB::beginTransaction();
        app(BankMatches::class)->takeOff($again);
        $this->assertTheSecondWriterWasRefused(['line_changed'], $this->answerAfterCommitting($this->order($opened)), 'a form opened before the match was taken off');
        $this->assertSame(2, BankMatch::query()->count());
        $this->assertTheBooksHold();
    }
}
