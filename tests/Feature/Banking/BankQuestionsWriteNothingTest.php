<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRecordings;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\LedgerLine;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\Support\SendsBankForms;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\WatchesWrites;
use Tests\TestCase;

/**
 * Ruling R30: a question writes nothing and locks nothing, not even something
 * that is rolled back; and recording from a bank line asks the same first, so a
 * refusal uses up no id on MySQL and MariaDB. Read from what is sent to the
 * database, since on SQLite the rows left behind would show nothing.
 */
class BankQuestionsWriteNothingTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;
    use SendsBankForms;
    use ShowsLocksInQueries;
    use WatchesWrites;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    /**
     * What a question or a form says it would do, as the lines it would post.
     *
     * @param  list<LineInput>  $lines
     * @return list<array{int, int, int|null, string|null}>
     */
    private static function would(array $lines): array
    {
        return array_map(static fn (LineInput $line): array => [(int) $line->account, $line->amountMinor, $line->contactId, $line->memo], $lines);
    }

    /** @return list<array{int, int, int|null, string|null}> */
    private static function posted(int $entryId): array
    {
        return array_values(LedgerLine::query()->where('entry_id', $entryId)->orderBy('line_no')->get()
            ->map(static fn (LedgerLine $line): array => [$line->account_id, $line->amount_minor, $line->contact_id, $line->memo])->all());
    }

    /**
     * Refused by the question and by the form in the same words, with nothing sent to the database but reads.
     *
     * @param  list<string>  $reasons
     * @param  Closure(): (array{refusals: list<Refusal>}|null)  $ask
     * @param  Closure(): mixed  $record
     */
    private function assertRefusedUnwritten(array $reasons, Closure $ask, Closure $record, string $what): void
    {
        $asked = null;
        $said = null;
        $this->assertSame([], $this->writesOf(static function () use ($ask, &$asked): void {
            $asked = $ask();
        }), "{$what}: the question");
        $this->assertSame([], $this->writesOf(static function () use ($record, &$said): void {
            try {
                $record();
            } catch (Refused $refused) {
                $said = $refused->refusals();
            }
        }), "{$what}: the form");
        $this->assertSame($reasons, array_column($asked['refusals'] ?? [], 'reason'), $what);
        $this->assertEquals($asked['refusals'] ?? [], $said, "{$what}: the same words");
    }

    #[DataProvider('kinds')]
    public function test_the_question_of_each_kind_says_what_is_posted_and_writes_nothing(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount, 'NORTHGATE PARKING']]);
        $fields = $this->fieldsOf($kind, $amount);
        $service = app(BankRecordings::class);
        $asked = null;
        $this->assertSame([], $this->writesOf(static function () use ($service, $line, $kind, $fields, &$asked): void {
            $asked = $service->preview($line, $kind, $fields, 0);
        }));
        $this->assertSame([], $asked['refusals'] ?? null);
        $match = $this->recordFrom($line, $kind, $fields);
        $this->assertSame(self::posted($this->documentOf($match)->entry_id), self::would($asked['lines'] ?? []), 'the lines are the entry\'s, in its order');
        $this->assertNull($service->preview($line, $kind, $fields, 0), 'recorded already');
    }

    #[DataProvider('kinds')]
    public function test_the_question_page_of_each_kind_sends_no_write(RecordAs $kind, int $amount): void
    {
        [$line] = $this->bankLines([['2027-05-06', $amount, 'NORTHGATE PARKING']]);
        $fields = $this->fieldsOf($kind, $amount);
        $address = route('bank.record', [$line, $kind->value]);
        $typed = match ($kind) {
            RecordAs::Expense, RecordAs::VendorRefund => ['vendor' => (string) $fields['contact_id'], 'vendor_shown' => (string) $fields['contact_id'], 'lines' => [1 => ['account' => (string) $this->accountId('5010'), 'amount' => self::typedCents(abs($amount)), 'memo' => '']]],
            RecordAs::Transfer => ['other' => (string) $this->accountId('1020')],
            RecordAs::SalesTaxPayment => ['vendor' => (string) $fields['contact_id'], 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31'],
            RecordAs::CustomerPayment, RecordAs::CustomerRefund => ['customer' => (string) $fields['contact_id']],
            RecordAs::Deposit => ['payments' => [(string) $fields['payments'][0]]],
        };
        $sent = $this->writesOf(function () use ($address, $typed): void {
            $form = $typed + $this->formFields((string) $this->get($address)->assertOk()->getContent(), $address);
            $form = $this->formFields((string) $this->post($address, $form + ['action' => 'totals'])->assertOk()->getContent(), $address);
            $this->post($address, $form + ['action' => 'record'])->assertOk()->assertSee('and match it?');
            // Refused, by the question and by its answer.
            $this->post($address, ['attempt' => '7'] + $form + ['action' => 'record'])->assertStatus(422);
            $this->post($address, ['attempt' => '7'] + $form + ['step' => 'confirm'])->assertStatus(422);
        });
        $this->assertSame([], $sent);
    }

    /** The one row asked for with a lock is the lock date's, as every question asks for it (App\Ledger\Lock): outside a transaction it is let go at once. */
    #[DataProvider('kinds')]
    public function test_no_question_asks_for_a_lock(RecordAs $kind, int $amount): void
    {
        [$line, $back] = $this->bankLines([['2027-05-06', $amount], ['2027-05-07', -10000]]);
        $fields = $this->fieldsOf($kind, $amount);
        $rule = $this->makeRule()->id;
        $payment = $this->payment();
        $this->deposit($this->depositForm([$payment]));
        $this->showLocksInQueries();
        $asked = [];
        $locks = self::LOCKS;
        DB::listen(static function (QueryExecuted $query) use (&$asked, $locks): void {
            if (preg_match($locks, $sql = strtolower($query->sql)) === 1 && preg_match('/ from [`"](\w+)[`"]/', $sql, $from) === 1) {
                $asked[$from[1]] = true;
            }
        });
        $this->assertSame([], app(BankRecordings::class)->preview($line, $kind, $fields, 0, $rule)['refusals'] ?? null);
        $this->assertSame([], app(ReturnedPayments::class)->preview($back, $payment, 0)['refusals'] ?? null);
        $this->assertSame(['lock_changes'], array_keys($asked));
    }

    /** Each sort of refusal: the bank's form, the line, its amount, its date, its rule, and the kind's own. */
    #[DataProvider('kinds')]
    public function test_a_refused_recording_sends_no_write(RecordAs $kind, int $amount): void
    {
        [$line, $other, $undone] = $this->bankLines([['2027-05-06', $amount, 'NORTHGATE PARKING'], ['2027-05-06', $amount + ($amount <=> 0), 'NORTHGATE PARKING'], ['2027-05-07', $amount, 'NORTHGATE PARKING']]);
        $fields = $this->fieldsOf($kind, $amount);
        $service = app(BankRecordings::class);
        $refused = fn (array $reasons, array $more, string $what, ?BankLine $from = null, int $attempt = 0, ?int $rule = null) => $this->assertRefusedUnwritten(
            $reasons,
            static fn () => $service->preview($from ?? $line, $kind, $more + $fields, $attempt, $rule),
            static fn () => $service->record($from ?? $line, $kind, $more + $fields, $attempt, $rule),
            $what,
        );
        $date = $kind->dateField();
        $refused(['recorded_amount_differs'], ['amount_minor' => 1], 'another amount typed');
        $refused(['line_changed'], [], 'a line changed', attempt: 1);
        $refused(['recorded_after_the_bank'], [$date => '2027-05-07'], 'a date after the bank\'s');
        $refused(['unknown_bank_rule'], [], 'a rule that is not there', rule: 99);
        $refused(['too_long'], ['memo' => str_repeat('x', 501)], 'the kind\'s own');
        $refused(['date_invalid'], [$date => 'soon'], 'no date');
        // All that is wrong is said together.
        $refused(['too_long', 'recorded_after_the_bank', 'line_changed'], ['memo' => str_repeat('x', 501), $date => '2027-05-07'], 'three at once', attempt: 1);

        if (in_array($kind, [RecordAs::Deposit, RecordAs::SalesTaxPayment], true)) {
            // These two work out their own total.
            $refused(['recorded_amount_differs'], [], 'another total', $other);
        }

        if (in_array($kind, [RecordAs::Expense, RecordAs::VendorRefund], true)) {
            $rule = $this->makeRule(['kind' => $kind->value, 'direction' => $amount < 0 ? 'out' : 'in', 'contact_id' => $this->vendor()->id])->id;
            $this->takeOff($service->record($undone, $kind, $fields, 0, $rule));
            $refused(['bank_rule_undone'], [], 'a rule undone on the line', $undone, 1, $rule);
        }

        $this->makeMatch($this->matchForm([$line], [$this->moneyLine('2027-05-06', $amount)]));
        $refused(['bank_line_matched'], [], 'a line matched');
    }

    public function test_the_question_of_a_returned_payment_says_what_is_posted_and_writes_nothing(): void
    {
        [$straight, $waited] = [$this->payment(4200, code: '1010'), $this->payment()];
        $this->deposit($this->depositForm([$waited]));
        [$one, $two] = $this->bankLines([['2027-05-07', -4200, 'RETURNED CHECK'], ['2027-05-07', -10000, 'RETURNED CHECK']]);
        $service = app(ReturnedPayments::class);

        foreach ([[$one, $straight], [$two, $waited]] as [$line, $payment]) {
            /** @var BankLine $line */
            /** @var CustomerPayment $payment */
            $asked = null;
            $address = route('bank.returned', $line);
            $this->assertSame([], $this->writesOf(function () use ($service, $line, $payment, $address, &$asked): void {
                $asked = $service->preview($line, $payment, 0);
                $this->get($address)->assertOk();
                $this->post($address, ['attempt' => '0', 'payment' => (string) $payment->id])->assertOk()->assertSee("Record that the bank returned Payment {$payment->id}?");
            }));
            $this->assertFalse(ReturnedPayments::isReturning($payment->id), 'the pass ends with the question');
            $this->assertSame([], $asked['refusals'] ?? null);
            $service->record($line, $payment, 0);
            $void = (int) DB::table('voids')->where('document_type', 'customer_payment')->where('document_id', $payment->id)->value('reversal_entry_id');
            $return = DB::table('deposits')->where('returned_payment_id', $payment->id)->value('entry_id');
            $this->assertSame([self::posted($void), $return === null ? [] : self::posted((int) $return)], [self::would($asked['void'] ?? []), self::would($asked['return'] ?? [])]);
            $this->assertNull($service->preview($line, $payment, 0), 'recorded already');
        }
    }

    public function test_a_refused_return_sends_no_write(): void
    {
        [$payment, $waiting, $voided] = [$this->payment(), $this->payment(), $this->payment()];
        $deposit = $this->deposit($this->depositForm([$payment]));
        [$back, $less, $early, $later] = $this->bankLines([['2027-05-07', -10000], ['2027-05-07', -9999], ['2027-05-04', -10000], ['2027-05-08', -10000]]);
        $this->voidPayment($voided);
        $service = app(ReturnedPayments::class);
        $refused = fn (array $reasons, BankLine $line, CustomerPayment $of, int $attempt = 0) => $this->assertRefusedUnwritten(
            $reasons, static fn () => $service->preview($line, $of, $attempt), static fn () => $service->record($line, $of, $attempt), implode(' ', $reasons),
        );
        $refused(['return_amount_differs'], $less, $payment);
        $refused(['return_not_deposited'], $back, $waiting);
        $refused(['return_before_deposit'], $early, $payment);
        $refused(['already_void'], $back, $voided);
        $refused(['line_changed'], $back, $payment, 1);
        $refused(['return_not_deposited', 'line_changed'], $back, $waiting, 1);

        // The return is an entry of its own, with the posting's own rules: this one names an account retired since.
        DB::table('ledger_accounts')->where('code', '1050')->update(['retired_at' => '2027-05-06 12:00:00']);
        $refused(['retired_account'], $back, $payment);
        DB::table('ledger_accounts')->where('code', '1050')->update(['retired_at' => null]);

        // Closed since: the void and the return have one date, and it is said once.
        $this->travelTo('2027-06-02 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $refused(['date_in_closed_books'], $back, $payment);
        app(Lock::class)->reopen('2027-04-30', 'A payment came back');

        $made = $service->record($back, $payment, 0);
        $refused(['already_void'], $later, $payment);
        $this->takeOff($made, 'The wrong line');
        $refused(['already_void'], $back, $payment, 1);
        $this->assertNotNull($deposit->id);
    }

    /** The same form at the same moment: the first asking finds the line matched, and it is by the twin's own match. */
    public function test_a_form_whose_twin_was_just_recorded_is_answered_with_its_match(): void
    {
        [$line, $back] = $this->bankLines([['2027-05-06', -4200], ['2027-05-07', -10000]]);
        $fields = $this->fieldsOf(RecordAs::Expense, -4200);
        $payment = $this->payment(code: '1010');

        foreach ([fn (): BankMatch => $this->recordFrom($line, RecordAs::Expense, $fields), static fn (): BankMatch => app(ReturnedPayments::class)->record($back, $payment, 0)] as $record) {
            $twin = null;
            $started = false;
            DB::listen(static function (QueryExecuted $query) use ($record, &$twin, &$started): void {
                // The first asking has read that this form made no match yet, and goes on to the bank's side.
                if (! $started && str_contains($query->sql, 'bank_starts')) {
                    $started = true;
                    $twin = $record();
                }
            });

            try {
                $match = $record();
            } finally {
                DB::getEventDispatcher()->forget(QueryExecuted::class);
            }

            $this->assertNotNull($twin);
            $this->assertSame([true, $twin->id, false], [$twin->wasRecentlyCreated, $match->id, $match->wasRecentlyCreated]);
        }

        $this->assertSame(2, BankMatch::query()->count());
        $this->assertTheBooksHold();
    }

    /** The questions before matching several, taking a match off, and recording what the rules suggest. */
    public function test_the_other_questions_send_no_write(): void
    {
        $account = $this->accountId('1010');
        [$one, , $parking] = $this->bankLines([['2027-05-04', -4200, 'CHECK 1'], ['2027-05-05', -1500, 'CHECK 2'], ['2027-05-06', -700, 'NORTHGATE PARKING']]);
        $match = $this->makeMatch($this->matchForm([$one], [$this->moneyLine('2027-05-04', -4200)]));
        $this->moneyLine('2027-05-05', -1500);
        $this->makeRule(['text' => 'NORTHGATE PARKING']);
        $this->assertSame([], $this->writesOf(function () use ($account, $match, $parking): void {
            $this->get(route('bank.account', $account))->assertOk();
            $this->get(route('bank.match', [$account, 'line' => $parking->id]))->assertOk();
            $this->get(route('bank.confirm', $account))->assertOk();
            $this->get(route('bank.matches.take-off', $match))->assertOk();
            $this->get(route('bank.record-each', $account))->assertOk();
        }));
    }
}
