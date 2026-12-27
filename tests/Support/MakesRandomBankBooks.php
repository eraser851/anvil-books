<?php

namespace Tests\Support;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankStarts;
use App\Banking\BankSuggestions;
use App\Banking\Deposits;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Banking\LineGroup;
use App\Banking\ReadStatement;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Banking\SortedLine;
use App\Banking\StatementReading;
use App\Expenses\ExpenseVoids;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicingSettings;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A seeded, deterministic generator of books with bank files (the bank import
 * plan's order step 14), on top of MakesRandomExpenses: its invoicing books,
 * cards, vendors and steps, then undeposited funds, a bank start for each bank
 * account and mostly for a card, and random steps through the services only:
 *
 *  - a bank of its own ($bankTruth): what the books posted shows there some
 *    days later, or never; charges, money in and payments sent back come out
 *    of nowhere; now and then two real lines are alike to the last letter;
 *  - statements of it, as OFX and as CSV, of whatever days, with a card's
 *    signs turned or not, brought in once or again, and imports taken off;
 *  - matches made by hand, one to one, in groups, and of lines in the books
 *    alone, suggestions confirmed, and matches taken off;
 *  - all seven kinds recorded from bank lines, by hand and by rules;
 *  - deposits and their voids, returned payments, statements finished and
 *    undone, bank starts taken off and given again;
 *  - and what must be refused, which writes nothing.
 *
 * As the traits below it do, it works out what each step must do before it
 * asks the service: from the rows themselves (bankRows()) and its own bank.
 * ChecksBankBooks then holds the whole of the bank's rows to their rules.
 *
 * The same seed gives the same steps on every engine and every run.
 */
trait MakesRandomBankBooks
{
    use ChecksBankBooks;
    use ImportsBankFiles;
    use MakesRandomExpenses {
        voidRefusalsWorkedHere as private voidRefusalsWithNoBank;
    }
    use WatchesWrites;

    /** What the bank writes of money that is not in the books yet; the rules look for these words. */
    private const BANK_WORDS = ['QUARRY PARKING', 'CARD FEE', 'TOLL ROAD', 'STREAMLINE INTERNET', 'COUNTER CREDIT'];

    /**
     * What happened at the bank, by account, then by a number of its own.
     *
     * @var array<int, array<int, array{date: string, amount: int, words: string, id: string, line: int|null, old: array{0: int, 1: int}|null, payment: int|null}>>
     */
    private array $bankTruth = [];

    /** @var array<int, int> each bank line brought in from a file => the number in of what it is */
    private array $bankLineIs = [];

    /** @var array<string, true> the lines, old items and payments the bank was told of already */
    private array $bankKnows = [];

    private int $bankCount = 0;

    /** Set up the books for a seed. */
    protected function startRandomBankBooks(int $seed): void
    {
        $this->bankTruth = $this->bankLineIs = $this->bankKnows = $this->bankReports = $this->bankKept = [];
        $this->bankCount = 0;
        $this->bankFundsSeen = null;
        $this->startRandomExpenses($seed);
        $this->genAccounts['undeposited_funds'] = app(ChartOfAccounts::class)->create(['code' => '1050', 'name' => 'Undeposited funds', 'type' => 'asset', 'subtype' => 'other_current_asset', 'role' => 'undeposited_funds'])->id;

        foreach ([...$this->genBanks, ...array_filter($this->expCards, fn (): bool => $this->chanceOf(80))] as $account) {
            $this->bankGiveStart($account);
        }
    }

    /** One random step; returns what it did. No transaction in it may insert a row and be rolled back (R30). */
    protected function randomBankStep(): string
    {
        $did = '';
        $older = $this->chanceOf(26);
        $back = $this->insertsRolledBackIn(function () use (&$did, $older): void {
            // The steps of the traits below move the clock and keep the tally themselves.
            if ($older) {
                $did = $this->randomExpensesStep();

                return;
            }

            $this->moveTheClock();
            $steps = ['happens' => 9, 'waitingPayment' => 7, 'import' => 13, 'takeOffImport' => 3, 'confirm' => 5, 'explain' => 18, 'group' => 4, 'alone' => 4, 'takeOffMatch' => 5,
                'rule' => 3, 'byRules' => 5, 'deposit' => 7, 'voidDeposit' => 4, 'finish' => 9, 'undo' => 3, 'start' => 2, 'refused' => 17];
            $pick = $this->genRandom->getInt(1, array_sum($steps));

            foreach ($steps as $step => $weight) {
                $pick -= $weight;

                if ($pick <= 0) {
                    $did = $this->{'bank'.ucfirst($step)}();
                    $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
                    $this->genLog[] = "{$this->genToday}: {$did}";
                    $this->genLog = array_slice($this->genLog, -14);

                    return;
                }
            }
        });

        // One insert is known and is not the bank's: the credit note sequence is a lock, whose one row is made the
        // first time it is held, and Books 0.7 holds it before it asks. Refused then, that row is rolled back. No
        // document, entry or history row is in it. Only the older steps are excused, and only for that row.
        if ($older) {
            $back = array_values(array_filter($back, static fn (string $sql): bool => preg_match('/^insert into .sequences./', $sql) !== 1));
        }

        $this->assertSame([], $back, $this->invoicingContext("{$did}: no row was inserted and then rolled back"));

        return $did;
    }

    protected function invoicingContext(string $what): string
    {
        return sprintf("%s\n(seed %d; replay it with ANVIL_BANK_SEEDS=%d; the last steps:\n  %s)", $what, $this->genSeed, $this->genSeed, implode("\n  ", $this->genLog));
    }

    // ---- What the traits below ask ------------------------------------------------------------------------

    /** @return list<int> */
    private function accountsPaymentsGoInto(): array
    {
        return [...$this->genBanks, $this->genAccounts['undeposited_funds'], $this->genAccounts['undeposited_funds']];
    }

    /** What deposits and returns move. */
    private function moneyMovedByOtherDocuments(): array
    {
        $moves = [];

        foreach ($this->depositRows() as $deposit) {
            $moves[] = [$deposit['account'], $deposit['date'], $deposit['amount']];

            if ($deposit['void'] !== null) {
                $moves[] = [$deposit['account'], $deposit['void'], -$deposit['amount']];
            }
        }

        foreach ($this->returnRows() as $return) {
            $moves[] = [$return['account'], $return['date'], -$return['amount']];
        }

        return $moves;
    }

    private function isFreeOfTheBank(array $document): bool
    {
        return $this->bankHolds($this->bankRows(), $document['entry']) === [];
    }

    /** The bank's reasons on top of a void's own: an entry matched, reconciled or settled, and a payment in a deposit. */
    private function voidRefusalsWorkedHere(array $books, string $type, int $id, string $date, string $reason): array
    {
        if (isset($books['voids'][$type][$id])) {
            $first = DB::table('voids')->where('document_type', $type)->where('document_id', $id)->value('reason');

            return $books['voids'][$type][$id]['date'] === $date && $reason === $first ? [] : [Reasons::ALREADY_VOID];
        }

        $reasons = $this->voidRefusalsWithNoBank($books, $type, $id, $date, $reason);
        $table = ['customer_payment' => 'payments', 'customer_refund' => 'refunds'][$type] ?? null;

        if ($table !== null && $books[$table][$id]['entry'] > 0) {
            array_push($reasons, ...$this->bankHolds($this->bankRows(), $books[$table][$id]['entry']));
        }

        return $type === 'customer_payment' ? [...$reasons, ...$this->depositsHold($id, $date)] : $reasons;
    }

    /** @return list<string> why a payment is not voided on a date, because of the deposits it was in */
    private function depositsHold(int $payment, string $date): array
    {
        $reasons = [];

        foreach ($this->depositRows() as $deposit) {
            if (in_array($payment, $deposit['payments'], true)) {
                $reasons[] = match (true) {
                    $deposit['void'] === null => Reasons::PAYMENT_IN_DEPOSIT,
                    $date < $deposit['void'] => Reasons::VOID_BEFORE_DEPOSIT_VOID,
                    default => '',
                };
            }
        }

        return array_values(array_unique(array_filter($reasons)));
    }

    // ---- Bank starts --------------------------------------------------------------------------------------

    private function bankGiveStart(int $account): string
    {
        $first = (string) app(Lock::class)->booksStart();
        $date = Dates::addDays($first, $this->genRandom->getInt(0, self::daysFrom($first, $this->genToday)));
        $there = array_filter($this->bankRows()['money'], static fn (array $line): bool => $line['account'] === $account && $line['date'] <= $date);
        $ticked = array_values(array_filter(array_slice(array_keys($there), -4), fn (): bool => $this->chanceOf(50)));
        $old = $this->chanceOf(35) ? [['date' => Dates::addDays($first, -$this->genRandom->getInt(0, 40)), 'number' => (string) $this->genRandom->getInt(100, 999), 'amount_minor' => -$this->genRandom->getInt(100, 9000)]] : [];
        $outstanding = array_sum(array_map(static fn (int $line): int => $there[$line]['amount'], $ticked)) + array_sum(array_column($old, 'amount_minor'));
        $bank = array_sum(array_column($there, 'amount')) - $outstanding;
        $form = ['account_id' => $account, 'start_date' => $date, 'bank_minor' => $bank, 'outstanding' => $ticked, 'old_items' => $old];
        $key = $this->nextKey();
        $start = $this->changingOnly(['bank_starts', 'bank_start_items'], fn () => $this->expectWritten(static fn () => app(BankStarts::class)->give($form, $key), 'a bank start'));
        $this->assertSame([$account, $date, $bank, count($ticked) + count($old)], [$start->account_id, Dates::plain((string) $start->start_date), $start->bank_minor, $start->items()->count()], $this->invoicingContext('the start is given as asked'));
        $this->sentAgain(static fn (): int => app(BankStarts::class)->give(['bank_minor' => 1] + $form, $key)->id, $start->id, 'a bank start');

        return 'bank start given';
    }

    /** Give a start to an account that has none; or take one off, which goes only while no match and no statement stands on it. */
    private function bankStart(): string
    {
        $b = $this->bankRows();
        $without = array_values(array_diff([...$this->genBanks, ...$this->expCards], array_keys($b['starts'])));

        if ($without !== []) {
            return $this->bankGiveStart($this->oneOfThese($without));
        }

        $account = $this->oneOfThese(array_keys($b['starts']));
        $start = $b['starts'][$account]['id'];
        $reasons = [
            ...(array_filter($b['matches'], static fn (array $match): bool => $match['account'] === $account && ! $match['off']) === [] ? [] : [Reasons::BANK_START_HAS_MATCH]),
            ...(($b['statements'][$account] ?? []) === [] ? [] : [Reasons::BANK_START_RECONCILED]),
        ];
        $off = static fn () => app(BankStarts::class)->takeOff($start, 'Another day');

        if ($reasons !== []) {
            $this->mustBeRefused($off, $reasons, 'taking off a bank start in use');

            return 'refused start taken off';
        }

        $this->changingOnly(['bank_start_removals'], fn () => $this->expectWritten($off, 'taking off a bank start'));

        return 'bank start taken off';
    }

    // ---- The bank, and its files ----------------------------------------------------------------------------

    /** Days pass at the bank: what the books posted shows, or not yet; and the bank does things of its own. */
    private function bankHappens(): string
    {
        $b = $this->bankRows();

        foreach ($b['starts'] as $account => $start) {
            if ($start['date'] >= $this->genToday) {
                continue;
            }

            // Mostly after the last finished statement; now and then inside it, where nothing may come in any more.
            $ends = array_column($b['statements'][$account] ?? [], 'end');
            $after = Dates::addDays($ends === [] || $this->chanceOf(10) ? $start['date'] : max($ends), 1);
            $day = fn (string $from): string => min($this->genToday, max($from, $after, Dates::addDays($this->genToday, -$this->genRandom->getInt(0, 4))));

            foreach ($b['money'] as $id => $line) {
                $entry = $b['entries'][$line['entry']];

                // What was entered by mistake and voided never reached the bank, and neither did its void.
                if ($line['account'] === $account && ! isset($this->bankKnows["line {$id}"]) && $line['date'] <= $this->genToday && $entry['reverses'] === null
                    && $entry['reversed_by'] === null && $this->lineAtStart($b, $id) !== 'settled' && $this->chanceOf(80)) {
                    $this->bankKnows["line {$id}"] = true;
                    $this->atTheBank($account, $day($line['date']), $line['amount'], $line['amount'] < 0 ? 'CHECK '.(1000 + $id) : 'DEPOSIT', line: $id);
                }
            }

            foreach ($start['items'] as $item => $of) {
                if ($of['line'] === null && ! isset($this->bankKnows["item {$item}"]) && $this->chanceOf(50)) {
                    $this->bankKnows["item {$item}"] = true;
                    $this->atTheBank($account, $day($after), $of['amount'], 'OLD CHECK', old: [$start['id'], $item]);
                }
            }

            for ($n = $this->genRandom->getInt(0, 3); $n > 0; $n--) {
                $amount = $this->genRandom->getInt(100, 40000) * ($this->chanceOf(60) ? -1 : 1);
                $words = $this->oneOfThese(self::BANK_WORDS).($this->chanceOf(50) ? '' : ' '.$this->genRandom->getInt(1, 9));
                $date = $day($after);

                // Now and then two real lines are alike to the last letter.
                for ($twice = $this->chanceOf(12) ? 2 : 1; $twice > 0; $twice--) {
                    $this->atTheBank($account, $date, $amount, $words);
                }
            }

            if (! in_array($account, $this->genBanks, true)) {
                continue;
            }

            // Money given back to a customer, of an amount some customer has.
            $books = $this->invoicingBooks();
            $credits = array_filter(array_map(fn (int $contact): int => $this->drawableCreditFrom($books, $contact, $this->firstOpenDate()), $this->genCustomers), static fn (int $credit): bool => $credit > 0);

            if ($credits !== [] && $this->chanceOf(35)) {
                $this->atTheBank($account, $day($after), -$this->oneOfThese($credits), 'CHECK TO A CUSTOMER');
            }

            $in = $this->paymentsInTheBank($account);

            if ($in !== [] && $this->chanceOf(60)) {
                $payment = $this->oneOfThese(array_keys($in));
                $this->bankKnows["payment {$payment}"] = true;
                $this->atTheBank($account, $day($in[$payment]['since']), -$in[$payment]['amount'], 'RETURNED CHECK', payment: $payment);
            }
        }

        return 'days at the bank';
    }

    /** @param array{0: int, 1: int}|null $old */
    private function atTheBank(int $account, string $date, int $amount, string $words, ?int $line = null, ?array $old = null, ?int $payment = null): void
    {
        $n = ++$this->bankCount;
        $this->bankTruth[$account][$n] = ['date' => $date, 'amount' => $amount, 'words' => $words, 'id' => sprintf('T%06d', $n), 'line' => $line, 'old' => $old, 'payment' => $payment];
    }

    /** @return array<int, array{amount: int, since: string}> the payments not void that went to this account, by themselves or in a deposit that stands, and were not sent back yet */
    private function paymentsInTheBank(int $account): array
    {
        $void = array_flip(DB::table('voids')->where('document_type', 'customer_payment')->pluck('document_id')->all());
        $paid = [];

        foreach (DB::table('customer_payments')->orderBy('id')->get(['id', 'account_id', 'amount_minor', 'payment_date']) as $row) {
            $payment = (int) $row->id;
            $in = $this->depositOf($payment);

            if (! isset($void[$payment]) && ! isset($this->bankKnows["payment {$payment}"]) && (int) ($in['account'] ?? $row->account_id) === $account) {
                $paid[$payment] = ['amount' => (int) $row->amount_minor, 'since' => $in['date'] ?? Dates::plain((string) $row->payment_date)];
            }
        }

        return $paid;
    }

    /** @return array<string, mixed>|null the deposit that stands and holds a payment */
    private function depositOf(int $payment): ?array
    {
        return array_values(array_filter($this->depositRows(), static fn (array $deposit): bool => $deposit['void'] === null && in_array($payment, $deposit['payments'], true)))[0] ?? null;
    }

    /** A statement of some days of an account, brought in; now and then the same file again at once. */
    private function bankImport(): string
    {
        if ($this->chanceOf(60)) {
            $this->bankHappens();
        }

        $account = $this->oneOfThese(array_filter(array_keys($this->bankRows()['starts']), fn (int $id): bool => ($this->bankTruth[$id] ?? []) !== []));

        if ($account === null) {
            return $this->bankHappens();
        }

        $all = $this->bankTruth[$account];
        $from = $this->chanceOf(35) ? '0000-00-00' : $this->oneOfThese(array_column($all, 'date'));
        $lines = array_filter($all, static fn (array $line): bool => $line['date'] >= $from);
        uksort($lines, static fn (int $a, int $z): int => [$all[$a]['date'], $a] <=> [$all[$z]['date'], $z]);
        $ofx = $this->chanceOf(60);
        [$new, $ticks] = $this->bringIn($account, $lines, $ofx, true);

        if ($this->chanceOf(35)) {
            [$again] = $this->bringIn($account, $lines, $ofx, false);
            $this->assertSame(count($ticks->unticked), $again, $this->invoicingContext('the same file again brings in nothing but what was left out before'));

            return 'imported, and the same file again';
        }

        return $new === 0 ? 'imported nothing' : 'imported '.($ofx ? 'OFX' : 'CSV');
    }

    /**
     * Give the file, check each line's group against the one worked out here, tick what a person would, and bring it in.
     *
     * @param  array<int, array<string, mixed>>  $truth  in the file's order
     * @param  bool  $leaveOut  whether a new line may be left out
     * @return array{0: int, 1: ImportTicks} how many lines came in
     */
    private function bringIn(int $account, array $truth, bool $ofx, bool $leaveOut): array
    {
        $service = app(BankImports::class);
        $card = in_array($account, $this->expCards, true);
        $turned = $card && ! $ofx && $this->chanceOf(50);
        $numbers = array_keys($truth);
        $bytes = $ofx
            ? $this->ofxFile($this->ofxStatement(array_map(static fn (array $line): array => [$line['date'], $line['amount'], $line['words'], $line['id']], array_values($truth)), ['card' => $card, 'number' => $this->numberOf($account), 'balance' => array_sum(array_column($truth, 'amount')), 'balance_date' => end($truth)['date']]))
            : $this->csvFile(array_map(static fn (array $line): array => [$line['date'], $turned ? -$line['amount'] : $line['amount'], $line['words']], array_values($truth)));
        $choices = $ofx ? new ImportChoices : new ImportChoices(columns: $this->columns(), signsTurned: $card ? $turned : null);
        $groups = $this->groupsWorkedHere($account, $truth, $ofx);

        // A person ticks a look-alike that is not here yet, and now and then leaves a new line out.
        $here = $this->standingAtTheBank($account);
        $ticked = $unticked = $in = [];

        foreach ($groups as $index => $group) {
            if ($group === LineGroup::LooksAlike->value && ! isset($here[$numbers[$index]])) {
                $ticked[] = $index + 1;
                $in[] = $numbers[$index];
            } elseif ($group === LineGroup::New->value) {
                if ($leaveOut && $this->chanceOf(4)) {
                    $unticked[] = $index + 1;
                } else {
                    $in[] = $numbers[$index];
                }
            }
        }

        $ticks = new ImportTicks(unticked: $unticked, ticked: $ticked);
        $key = $this->nextKey();
        $waiting = '';

        $result = $this->changingOnly(['bank_imports', 'bank_lines', 'bank_accounts'], function () use ($service, $account, $bytes, $choices, $groups, $ticks, $key, &$waiting): mixed {
            $waiting = $this->expectWritten(static fn () => $service->offer($account, 'statement.txt', $bytes), 'giving a statement file')->id;

            if (in_array(ReadStatement::CONFIRM, $service->preview($waiting, $choices)->read->asks, true)) {
                $service->confirmAccount($waiting, $choices);
            }

            $preview = $service->preview($waiting, $choices);
            $this->assertSame([[], $groups], [$preview->read->asks, array_map(static fn (SortedLine $line): string => $line->group->value, $preview->lines)], $this->invoicingContext('each line of the file is in the group worked out here'));

            return $this->expectWritten(static fn () => $service->import($waiting, $choices, $ticks, $key), 'bringing in a statement file');
        });

        $this->assertSame([count($in), count($groups)], [$result->counts->new, $result->counts->lines()], $this->invoicingContext('the six counts add up to the file'));
        $this->assertSame($in === [], $result->import === null, $this->invoicingContext('an import is written only when a line comes in (R5)'));
        $this->assertSame([], $this->filesWaiting(), $this->invoicingContext('the file waits no longer'));

        if ($result->import !== null) {
            $rows = DB::table('bank_lines')->where('bank_import_id', $result->import->id)->orderBy('id')->get(['id', 'line_date', 'amount_minor', 'description']);
            $this->assertSame(array_map(static fn (int $n): array => [$truth[$n]['date'], $truth[$n]['amount'], $truth[$n]['words']], $in), $rows->map(static fn (object $row): array => [Dates::plain((string) $row->line_date), (int) $row->amount_minor, $row->description])->all(), $this->invoicingContext('the lines come in as the bank has them'));

            foreach ($rows as $index => $row) {
                $this->bankLineIs[(int) $row->id] = $in[$index];
            }

            $this->sentAgain(static fn (): ?int => $service->import($waiting, $choices, $ticks, $key)->import?->id, $result->import->id, 'an import');
        }

        return [count($in), $ticks];
    }

    /** The number the bank's own files have for an account. */
    private function numberOf(int $account): string
    {
        return sprintf('5500%06d', $account);
    }

    /** @return array<int, true> what happened at the bank and is here, by a line whose import stands */
    private function standingAtTheBank(int $account): array
    {
        $here = [];

        foreach ($this->bankRows()['lines'] as $id => $line) {
            if ($line['account'] === $account && ! $line['off']) {
                $here[$this->bankLineIs[$id]] = true;
            }
        }

        return $here;
    }

    /**
     * Which group each line of a file is in (the plan's section D, R4 and R26), worked from the rows.
     *
     * @param  array<int, array<string, mixed>>  $truth
     * @return list<string>
     */
    private function groupsWorkedHere(int $account, array $truth, bool $ofx): array
    {
        $b = $this->bankRows();
        $start = $b['starts'][$account]['date'];
        $ends = array_column($b['statements'][$account] ?? [], 'end');
        $name = static fn (?string $id, array $line): string => $id === null ? "{$line['date']}|{$line['amount']}|{$line['words']}" : "#{$id}|{$line['date']}|{$line['amount']}";
        $inFile = array_count_values(array_map(static fn (array $line): string => $name($ofx ? $line['id'] : null, $line), $truth));
        $held = $others = [];

        foreach ($b['lines'] as $line) {
            if ($line['account'] === $account && ! $line['off']) {
                $is = $name($line['id'], $line);
                $held[$is] = ($held[$is] ?? 0) + 1;

                // The first of those alike are the file's own.
                if ($held[$is] > ($inFile[$is] ?? 0)) {
                    $others["{$line['date']}|{$line['amount']}"][] = $line;
                }
            }
        }

        $seen = [];
        $groups = [];

        foreach ($truth as $line) {
            $is = $name($ofx ? $line['id'] : null, $line);
            $seen[$is] = ($seen[$is] ?? 0) + 1;
            $like = array_filter($others["{$line['date']}|{$line['amount']}"] ?? [], static fn (array $here): bool => ($here['id'] !== null) !== $ofx || $here['words'] !== $line['words']);
            $groups[] = (match (true) {
                $seen[$is] <= ($held[$is] ?? 0) => LineGroup::AlreadyHere,
                $line['date'] <= $start => LineGroup::BeforeStart,
                $ends !== [] && $line['date'] <= max($ends) => LineGroup::Reconciled,
                $like !== [] => LineGroup::LooksAlike,
                default => LineGroup::New,
            })->value;
        }

        return $groups;
    }

    private function bankTakeOffImport(): string
    {
        $b = $this->bankRows();
        $import = $this->oneOfThese(array_keys(array_filter($b['imports'], static fn (array $import): bool => ! $import['off'])));

        if ($import === null) {
            return $this->bankImport();
        }

        $lines = array_filter($b['lines'], static fn (array $line): bool => $line['import'] === $import);
        $counting = array_filter($lines, static fn (array $line): bool => $line['counts']);
        $reasons = match (true) {
            $counting !== [] && $this->statementTo($b, $b['imports'][$import]['account'], min(array_column($counting, 'date'))) !== null => [Reasons::IMPORT_RECONCILED],
            array_intersect_key($lines, $b['held']['bank']) !== [] => [Reasons::IMPORT_HAS_A_MATCH],
            default => [],
        };
        $off = static fn () => app(BankImports::class)->takeOff($import, 'The wrong file');

        if ($reasons !== []) {
            $this->mustBeRefused($off, $reasons, 'taking off an import in use');

            return 'refused import taken off';
        }

        $this->changingOnly(['bank_import_removals'], fn () => $this->expectWritten($off, 'taking off an import'));

        return 'import taken off';
    }

    // ---- Matches ----------------------------------------------------------------------------------------------

    /** Say yes to everything that has one answer only. */
    private function bankConfirm(): string
    {
        $account = $this->oneOfThese(array_keys($this->bankRows()['starts']));

        if ($account === null) {
            return $this->bankStart();
        }

        $forms = array_map(fn (array $fields): array => ['fields' => $fields, 'request_key' => $this->nextKey()], app(BankSuggestions::class)->read($account)->toConfirm());

        if ($forms === []) {
            return 'nothing to confirm';
        }

        $made = $this->changingOnly(['bank_matches', 'bank_match_lines'], static fn (): array => app(BankMatches::class)->confirm($forms));

        foreach ($made as $answer) {
            $this->assertNull($answer->refused?->getMessage(), $this->invoicingContext('what is proposed as the only answer can be matched'));
        }

        return 'suggestions confirmed';
    }

    /** Say what one of the bank's lines is, the oldest first as a rule. */
    private function bankExplain(): string
    {
        $open = $this->openAtTheBank($this->bankRows());

        return $open === [] ? $this->bankImport() : $this->explain($this->chanceOf(60) ? $open[0] : $this->oneOfThese($open));
    }

    private function explain(int $id): string
    {
        $b = $this->bankRows();
        $account = $b['lines'][$id]['account'];
        $side = $this->inTheBooks($b, $id);

        if ($side !== null) {
            $this->matchNow($account, [$id], [$side]);

            return 'matched';
        }

        $payment = $this->bankTruth[$account][$this->bankLineIs[$id]]['payment'];
        $returned = $payment === null ? null : $this->takeBack($id, $payment);

        return $returned ?? $this->recordFromTheLine($id);
    }

    /** @return list<int> the bank lines that count and that no standing match holds, by date */
    private function openAtTheBank(array $b, ?int $account = null): array
    {
        $open = array_keys(array_filter($b['lines'], static fn (array $line, int $id): bool => $line['counts'] && ! isset($b['held']['bank'][$id]) && ($account === null || $line['account'] === $account), ARRAY_FILTER_USE_BOTH));
        usort($open, static fn (int $a, int $z): int => [$b['lines'][$a]['date'], $a] <=> [$b['lines'][$z]['date'], $z]);

        return $open;
    }

    /** @return array{0: 'ledger'|'item', 1: int}|null what a bank line is in the books, when that is there and in no match */
    private function inTheBooks(array $b, int $bankLine): ?array
    {
        $account = $b['lines'][$bankLine]['account'];
        $is = $this->bankTruth[$account][$this->bankLineIs[$bankLine]];

        if ($is['old'] !== null) {
            return $is['old'][0] === $b['starts'][$account]['id'] && ! isset($b['held']['item'][$is['old'][1]]) ? ['item', $is['old'][1]] : null;
        }

        return $is['line'] === null ? null : $this->openSide($b, $is['line']);
    }

    /** @return array{0: 'ledger'|'item', 1: int}|null a line in the books as a match names it, when it can be matched */
    private function openSide(array $b, int $line): ?array
    {
        $side = match ($this->lineAtStart($b, $line)) {
            'open' => ['ledger', $line],
            'item' => ['item', $this->itemOf($b['starts'][$b['money'][$line]['account']], $line)],
            default => null,
        };

        return $side === null || isset($b['held'][$side[0]][$side[1]]) ? null : $side;
    }

    /**
     * @param  list<int>  $bank
     * @param  list<array{0: 'ledger'|'item', 1: int}>  $books
     */
    private function matchNow(int $account, array $bank, array $books, ?string $reason = null): void
    {
        $form = $this->matchFields($account, $bank, $books) + ['reason' => $reason];
        $key = $this->nextKey();
        $match = $this->changingOnly(['bank_matches', 'bank_match_lines'], fn () => $this->expectWritten(static fn () => app(BankMatches::class)->make($form, $key), 'a match'));
        $this->sentAgain(static fn (): int => app(BankMatches::class)->make(['bank_lines' => []] + $form, $key)->id, $match->id, 'a match');
    }

    /**
     * @param  list<int>  $bank
     * @param  list<array{0: 'ledger'|'item', 1: int}>  $books
     * @return array<string, mixed>
     */
    private function matchFields(int $account, array $bank, array $books): array
    {
        $of = static fn (string $kind): array => array_values(array_map(static fn (array $side): int => $side[1], array_filter($books, static fn (array $side): bool => $side[0] === $kind)));

        return ['account_id' => $account, 'bank_lines' => array_map(fn (int $id): array => ['id' => $id, 'attempt' => $this->attemptOf($id)], $bank), 'ledger_lines' => $of('ledger'), 'start_items' => $of('item')];
    }

    /** Several of the bank's lines and what they are in the books, as one match. */
    private function bankGroup(): string
    {
        $b = $this->bankRows();
        $groups = [];

        foreach ($this->openAtTheBank($b) as $id) {
            if (($side = $this->inTheBooks($b, $id)) !== null) {
                $groups[$b['lines'][$id]['account']][$id] = $side;
            }
        }

        $account = $this->oneOfThese(array_keys(array_filter($groups, static fn (array $group): bool => count($group) > 1)));

        if ($account === null) {
            return $this->bankExplain();
        }

        $some = array_slice($groups[$account], 0, $this->genRandom->getInt(2, 4), true);
        $this->matchNow($account, array_keys($some), array_values($some));

        return 'matched as a group';
    }

    /** What was entered and voided again, matched to itself: the bank never had either. */
    private function bankAlone(): string
    {
        $b = $this->bankRows();
        $pairs = [];

        foreach ($b['money'] as $id => $line) {
            $void = $b['entries'][$line['entry']]['reversed_by'];

            if ($void !== null && isset($b['starts'][$line['account']])) {
                $turned = array_key_first(array_filter($b['money'], static fn (array $other): bool => $other['entry'] === $void && $other['account'] === $line['account'] && $other['amount'] === -$line['amount']));
                $sides = [$this->openSide($b, $id), $this->openSide($b, (int) $turned)];

                if (! in_array(null, $sides, true)) {
                    $pairs[] = [$line['account'], $sides];
                }
            }
        }

        if ($pairs === []) {
            return $this->bankExplain();
        }

        [$account, $sides] = $this->oneOfThese($pairs);
        $this->matchNow($account, [], $sides, 'Entered and voided');

        return 'matched in the books alone';
    }

    private function bankTakeOffMatch(): string
    {
        $b = $this->bankRows();
        $match = $this->oneOfThese(array_keys(array_filter($b['matches'], static fn (array $match): bool => ! $match['off'])));

        if ($match === null) {
            return $this->bankExplain();
        }

        $off = static fn () => app(BankMatches::class)->takeOff($match, 'A wrong line');

        if ($this->statementOver($b, $match) !== null) {
            $this->mustBeRefused($off, [Reasons::MATCH_RECONCILED], 'taking off a match on a finished statement');

            return 'refused match taken off';
        }

        $removal = $this->changingOnly(['bank_match_removals'], fn () => $this->expectWritten($off, 'taking off a match'));
        $this->sentAgain(static fn (): int => app(BankMatches::class)->takeOff($match, 'For another reason')->id, $removal->id, 'a match taken off');

        return 'match taken off';
    }

    // ---- Recorded from the bank's lines -------------------------------------------------------------------------

    private function recordFromTheLine(int $id): string
    {
        $line = $this->bankRows()['lines'][$id];
        $through = app(Lock::class)->closedThrough();
        $first = $through === null ? (string) app(Lock::class)->booksStart() : Dates::addDays($through, 1);
        $date = match (true) {
            $line['date'] < $first => $first,
            $this->chanceOf(20) => max($first, Dates::addDays($line['date'], -$this->genRandom->getInt(1, 4))),
            default => $line['date'],
        };
        $forms = array_filter(array_map(fn (RecordAs $kind): ?array => $kind->fits($line['amount']) ? $this->fieldsToRecord($kind, $line, $date) : null, array_column(RecordAs::cases(), null, 'value')));

        // Mostly a kind recorded least so far, so that none is crowded out.
        $times = array_map(fn (string $kind): int => $this->genTally["recorded {$kind}"] ?? 0, array_combine(array_keys($forms), array_keys($forms)));
        $kind = RecordAs::from($this->oneOfThese($this->chanceOf(70) ? array_keys($times, min($times), true) : array_keys($forms)));
        $form = $forms[$kind->value];
        $attempt = $this->attemptOf($id);

        // The bank's date, amount and account may be left for the service to fill in.
        $banks = [$kind->dateField(), 'amount_minor', match (true) {
            $kind !== RecordAs::Transfer => 'account_id',
            $line['amount'] < 0 => 'from_account_id',
            default => 'to_account_id',
        }];
        $sent = $date !== $line['date'] || $this->chanceOf(50) ? $form : array_diff_key($form, array_flip($banks));
        $match = $this->expectWritten(static fn () => app(BankRecordings::class)->record($id, $kind, $sent, $attempt), "recording {$kind->value} from bank line {$id}");
        $this->assertRecorded($match, $id, $kind, $form, $attempt);
        $this->sentAgain(static fn (): int => app(BankRecordings::class)->record($id, $kind, $sent, $attempt)->id, $match->id, "recording {$kind->value} from a bank line");

        return "recorded {$kind->value}";
    }

    /**
     * What a person would say a bank line is, as one of the kinds, when the books have what that needs.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>|null
     */
    private function fieldsToRecord(RecordAs $kind, array $line, string $date): ?array
    {
        // The random books of the bank hold no bills: these are BillsAtTheBankTest's.
        if ($kind === RecordAs::BillPayment || $kind === RecordAs::VendorCreditRefund) {
            return null;
        }

        $cents = abs($line['amount']);
        $bank = ['amount_minor' => $cents, 'account_id' => $line['account'], $kind->dateField() => $date, 'reference' => null, 'memo' => 'From the bank'];
        $byACustomer = in_array($line['account'], $this->genBanks, true) && $date >= (string) app(InvoicingSettings::class)->startDate();

        switch ($kind) {
            case RecordAs::Expense:
                return ['contact_id' => $this->chanceOf(30) ? null : $this->oneOfThese($this->expVendors), 'method' => 'other', 'lines' => $this->splitOf($cents)] + $bank;
            case RecordAs::VendorRefund:
                return ['contact_id' => $this->oneOfThese($this->expVendors), 'method' => 'other', 'refunds_expense_id' => null, 'lines' => $this->splitOf($cents)] + $bank;
            case RecordAs::Transfer:
                $other = $this->oneOfThese(array_diff([...$this->genBanks, ...$this->expCards], [$line['account']]));
                $both = $line['amount'] < 0 ? [$line['account'], $other] : [$other, $line['account']];

                return ['transfer_date' => $date, 'from_account_id' => $both[0], 'to_account_id' => $both[1], 'amount_minor' => $cents, 'reference' => null, 'memo' => 'From the bank'];
            case RecordAs::SalesTaxPayment:
                $over = min($cents, max(0, $this->taxHeldOn($date)));

                return ['contact_id' => $this->expVendors[0], 'method' => 'bank_transfer', 'tax_from' => Dates::addDays($date, -90), 'tax_to' => Dates::addDays($date, -1), 'tax_paid_over_minor' => $over, 'lines' => $over === $cents ? [] : $this->splitOf($cents - $over)] + $bank;
            case RecordAs::CustomerPayment:
                if (! $byACustomer) {
                    return null;
                }

                $contact = $this->oneOfThese($this->genCustomers);
                $left = $cents;
                $applications = [];

                foreach ($this->openInvoicesOn($this->invoicingBooks(), $contact, $date) as $invoice => $open) {
                    if ($left > 0) {
                        $applications[] = ['invoice_id' => $invoice, 'amount_minor' => min($left, $open)];
                        $left -= min($left, $open);
                    }
                }

                return ['contact_id' => $contact, 'method' => 'other', 'applications' => $applications, 'keep_credit' => true] + $bank;
            case RecordAs::CustomerRefund:
                $books = $this->invoicingBooks();
                $contact = ! $byACustomer ? null : $this->oneOfThese(array_filter($this->genCustomers, fn (int $id): bool => $this->drawableCreditFrom($books, $id, $date) >= $cents));

                return $contact === null ? null : ['contact_id' => $contact, 'method' => 'other'] + $bank;
            case RecordAs::Deposit:
                $payments = array_slice(array_filter($this->paymentsWaiting($date), fn (): bool => $this->chanceOf(60)), 0, 3, true);
                $rest = $cents - array_sum($payments);

                return ['payments' => array_keys($payments), 'lines' => $rest === 0 ? [] : [['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => $rest, 'memo' => $rest < 0 ? 'Fee' : null]]]
                    + ['deposit_date' => $date, 'account_id' => $line['account'], 'memo' => 'From the bank', 'amount_minor' => $cents];
        }
    }

    /** @return list<array{account_id: int, amount_minor: int, memo: string|null}> one or two lines that add up to an amount */
    private function splitOf(int $total): array
    {
        $first = $total > 1 && $this->chanceOf(35) ? $this->genRandom->getInt(1, $total - 1) : $total;
        $lines = [['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => $first, 'memo' => null]];

        return $first === $total ? $lines : [...$lines, ['account_id' => $this->oneOfThese($this->expLineAccounts), 'amount_minor' => $total - $first, 'memo' => 'The rest']];
    }

    /**
     * What was recorded from a bank line: the document as the form says, matched to the line, and put where the traits
     * below keep theirs.
     *
     * @param  array<string, mixed>  $form
     */
    private function assertRecorded(BankMatch $match, int $line, RecordAs $kind, array $form, int $attempt, ?int $rule = null): void
    {
        $id = (int) $match->document_id;
        $b = $this->bankRows();
        $of = $b['matches'][$match->id];
        $this->assertSame([[$line], 'recorded', $b['lines'][$line]['amount'], $rule], [$of['bank'], $match->made, array_sum(array_map(static fn (int $money): int => $b['money'][$money]['amount'], $of['ledger'])), $match->rule_id], $this->invoicingContext('what was recorded is matched to its line'));
        $key = BankRecordings::requestKey($line, $kind->value, $attempt);

        switch ($match->document_type) {
            case Expense::DOCUMENT_TYPE:
            case Transfer::DOCUMENT_TYPE:
                $row = $match->document_type === Transfer::DOCUMENT_TYPE ? Transfer::query()->findOrFail($id) : Expense::query()->findOrFail($id);
                $row->wasRecentlyCreated = true;
                $this->nowRecorded($kind->value, $form, $row, $key);
                break;
            case DocumentVoids::CUSTOMER_PAYMENT:
                $this->genPaymentForms[] = ['key' => $key, 'contact' => $form['contact_id'], 'amount' => $form['amount_minor'], 'date' => $form['payment_date'], 'method' => $form['method'], 'account' => $form['account_id']];
                break;
            case DocumentVoids::CUSTOMER_REFUND:
                $refund = CustomerRefund::query()->findOrFail($id);
                $this->assertSame([$form['contact_id'], $form['amount_minor'], $form['refund_date']], [$refund->contact_id, $refund->amount_minor, Dates::plain((string) $refund->refund_date)], $this->invoicingContext('the refund is as asked'));
                break;
            default:
                $deposit = $this->depositRows()[$id];
                $this->assertSame([Deposit::DOCUMENT_TYPE, $form['payments'], $form['amount_minor'], $form['deposit_date']], [$match->document_type, $deposit['payments'], $deposit['amount'], $deposit['date']], $this->invoicingContext('the deposit is as asked'));
        }
    }

    /** The bank sent a payment back: through its own door, or, when it may not be voided that day, refused for exactly that. */
    private function takeBack(int $id, int $payment): ?string
    {
        $line = $this->bankRows()['lines'][$id];
        $row = CustomerPayment::query()->findOrFail($payment);
        $in = $this->depositOf($payment);

        // Voided by hand meanwhile, or its deposit was: then the line is something else.
        if (DB::table('voids')->where('document_type', 'customer_payment')->where('document_id', $payment)->exists() || ($in['account'] ?? $row->account_id) !== $line['account'] || ($in !== null && $line['date'] < $in['date'])) {
            return null;
        }

        $reasons = array_values(array_unique([
            ...$this->voidRefusalsWithNoBank($this->invoicingBooks(), 'customer_payment', $payment, $line['date'], ReturnedPayments::REASON),
            ...array_diff($this->depositsHold($payment, $line['date']), [Reasons::PAYMENT_IN_DEPOSIT]),
        ]));
        $attempt = $this->attemptOf($id);
        $record = static fn (): BankMatch => app(ReturnedPayments::class)->record($id, $payment, $attempt);

        if ($reasons !== []) {
            $this->mustBeRefused($record, $reasons, "payment {$payment} sent back");
            $this->genTally['refused return'] = ($this->genTally['refused return'] ?? 0) + 1;

            return null;
        }

        $funds = fn (): int => $this->ledgerBalances('2099-12-31')[$this->genAccounts['undeposited_funds']] ?? 0;
        $before = $funds();
        $match = $this->expectWritten($record, "payment {$payment} sent back");
        $this->assertSame([[$id], 'returned', $in === null ? 'void' : 'deposit'], [$this->bankRows()['matches'][$match->id]['bank'], $match->made, $match->document_type], $this->invoicingContext('the return is matched to its line'));
        $this->assertSame($before, $funds(), $this->invoicingContext('a return leaves undeposited funds as they were'));
        $this->sentAgain(static fn (): int => $record()->id, $match->id, 'a returned payment');

        return $in === null ? 'returned, straight in' : 'returned, out of a deposit';
    }

    private function bankRule(): string
    {
        $rules = app(BankRules::class);
        $there = $rules->inOrder();

        if ($there->count() > 3) {
            $rule = $this->oneOfThese($there->modelKeys());
            $this->changingOnly(['bank_rules'], static fn () => $rules->remove($rule));

            return 'rule removed';
        }

        $kind = $this->oneOfThese(BankRules::KINDS);
        $transfer = $kind === RecordAs::Transfer->value;
        $form = [
            'account_id' => $transfer ? $this->genBanks[0] : null, 'how' => $this->oneOfThese(['contains', 'starts_with']), 'text' => $this->oneOfThese(self::BANK_WORDS),
            'direction' => ['expense' => 'out', 'vendor_refund' => 'in', 'transfer' => 'either'][$kind], 'amount_minor' => null, 'kind' => $kind,
            'contact_id' => $transfer ? null : $this->oneOfThese($this->expVendors),
            'to_account_id' => $this->oneOfThese($transfer ? array_diff([...$this->genBanks, ...$this->expCards], [$this->genBanks[0]]) : $this->expLineAccounts),
            'memo' => $this->chanceOf(50) ? 'By a rule' : null,
        ];
        $this->changingOnly(['bank_rules'], fn () => $this->expectWritten(static fn () => $rules->make($form), 'a rule'));

        return 'rule made';
    }

    /** "Record these 4": everything the rules offer to record together goes through. */
    private function bankByRules(): string
    {
        $account = $this->oneOfThese(array_keys($this->bankRows()['starts']));
        $forms = $account === null ? [] : app(BankRuleSuggestions::class)->read(app(BankSuggestions::class)->read($account))->toRecord();

        if ($forms === []) {
            return $this->bankRule();
        }

        foreach (app(BankRecordings::class)->recordEach($forms) as $index => $answer) {
            $form = $forms[$index];
            $this->assertNull($answer->refused?->getMessage(), $this->invoicingContext('what the rules offer to record together can be recorded'));
            $this->assertRecorded($answer->match, $form['bank_line'], RecordAs::from($form['kind']), $form['fields'], $form['attempt'], $form['rule']);
        }

        return 'recorded by rules';
    }

    // ---- Deposits ----------------------------------------------------------------------------------------------

    private function bankWaitingPayment(): string
    {
        return $this->genPayment();
    }

    /** @return array<int, int> the payments a deposit dated so may hold, with their amounts */
    private function paymentsWaiting(string $date): array
    {
        $void = array_flip(DB::table('voids')->where('document_type', 'customer_payment')->pluck('document_id')->all());
        $waiting = [];

        foreach (DB::table('customer_payments')->where('account_id', $this->genAccounts['undeposited_funds'])->orderBy('id')->get(['id', 'payment_date', 'amount_minor']) as $row) {
            if (! isset($void[$row->id]) && Dates::plain((string) $row->payment_date) <= $date && $this->depositsHold((int) $row->id, $date) === []) {
                $waiting[(int) $row->id] = (int) $row->amount_minor;
            }
        }

        return $waiting;
    }

    private function bankDeposit(): string
    {
        $date = $this->documentDate();
        $payments = array_filter($this->paymentsWaiting($date), fn (): bool => $this->chanceOf(60));

        if ($payments === []) {
            return $this->genPayment();
        }

        $fee = $this->chanceOf(20) && array_sum($payments) > 500 ? [['account_id' => $this->genAccounts['expense'], 'amount_minor' => -$this->genRandom->getInt(1, 400), 'memo' => 'Fee']] : [];
        $form = ['deposit_date' => $date, 'account_id' => $this->oneOfThese($this->genBanks), 'payments' => array_keys($payments), 'lines' => $fee, 'memo' => null];
        $key = $this->nextKey();
        $deposit = $this->expectWritten(static fn () => app(Deposits::class)->record($form, $key), 'a deposit');
        $row = $this->depositRows()[$deposit->id];
        $this->assertSame([$date, $form['account_id'], array_keys($payments), array_sum($payments) + array_sum(array_column($fee, 'amount_minor'))], [$row['date'], $row['account'], $row['payments'], $row['amount']], $this->invoicingContext('the deposit is as asked'));
        $this->sentAgain(static fn (): int => app(Deposits::class)->record(['payments' => []] + $form, $key)->id, $deposit->id, 'a deposit');

        return 'deposited';
    }

    private function bankVoidDeposit(): string
    {
        $standing = array_filter($this->depositRows(), static fn (array $deposit): bool => $deposit['void'] === null);
        $id = $this->oneOfThese(array_keys($standing));

        if ($id === null) {
            return $this->bankDeposit();
        }

        $row = $standing[$id];
        $date = max($this->documentDate(), $row['date']);
        $returned = array_intersect(array_column($this->returnRows(), 'payment'), $row['payments']) !== [];
        $reasons = [...($returned ? [Reasons::DEPOSIT_HAS_RETURN] : []), ...$this->bankHolds($this->bankRows(), $row['entry'])];
        $key = $this->nextKey();
        $void = static fn () => app(Deposits::class)->void($id, $date, 'Entered by mistake', $key);

        if ($reasons !== []) {
            $this->mustBeRefused($void, $reasons, "voiding deposit {$id}");

            return 'refused deposit void';
        }

        $made = $this->expectWritten($void, "voiding deposit {$id}");
        $this->sentAgain(static fn (): int => $void()->id, $made->id, 'a deposit\'s void');

        return 'deposit voided';
    }

    // ---- Statements ----------------------------------------------------------------------------------------------

    /** Explain what is left up to a day, mostly, and finish the statement to it. */
    private function bankFinish(): string
    {
        $b = $this->bankRows();
        $can = [];

        foreach ($b['starts'] as $account => $start) {
            $from = max([$start['date'], ...array_column($b['statements'][$account] ?? [], 'end')]);

            if ($from < $this->genToday) {
                $can[$account] = Dates::addDays($from, 1);
            }
        }

        if ($can === []) {
            return $this->bankHappens();
        }

        $account = $this->oneOfThese(array_keys($can));
        $end = Dates::addDays($can[$account], $this->genRandom->getInt(0, self::daysFrom($can[$account], $this->genToday)));

        if ($this->chanceOf(85)) {
            foreach ($this->openAtTheBank($b, $account) as $line) {
                if ($b['lines'][$line]['date'] <= $end) {
                    $did = $this->explain($line);
                    $this->genTally[$did] = ($this->genTally[$did] ?? 0) + 1;
                    $this->genLog[] = "{$this->genToday}: {$did}, for the statement to {$end}";
                }
            }
        }

        $b = $this->bankRows();
        $left = array_filter($this->openAtTheBank($b, $account), static fn (int $line): bool => $b['lines'][$line]['date'] <= $end);
        $off = $this->chanceOf(15) ? $this->oneOfThese([1, -100]) : 0;
        $form = ['account_id' => $account, 'end_date' => $end, 'closing_minor' => $this->bankBalanceOn($b, $account, $end) + $off];
        $key = $this->nextKey();
        $finish = static fn () => app(Reconciliations::class)->finish($form, $key);
        $reasons = [...($left === [] ? [] : [Reasons::BANK_LINE_UNMATCHED]), ...($off === 0 ? [] : [Reasons::CLOSING_BALANCE_DIFFERS])];

        if ($reasons !== []) {
            $this->mustBeRefused($finish, $reasons, "finishing a statement to {$end}");

            return 'refused statement';
        }

        $statement = $this->changingOnly(['reconciliations'], fn () => $this->expectWritten($finish, "finishing a statement to {$end}"));
        $this->bankReports[$statement->id] = (string) app(StatementReading::class)->report($statement)?->csv();
        $this->sentAgain(static fn (): int => app(Reconciliations::class)->finish(['closing_minor' => 0] + $form, $key)->id, $statement->id, 'a statement');

        return 'statement finished';
    }

    private function bankUndo(): string
    {
        $statements = $this->bankRows()['statements'];
        $account = $this->oneOfThese(array_keys($statements));

        if ($account === null) {
            return $this->bankFinish();
        }

        $of = $statements[$account];
        $statement = $this->oneOfThese($of);
        $undo = static fn () => app(Reconciliations::class)->undo($statement['id'], 'A wrong match');

        if ($statement !== $of[array_key_last($of)]) {
            $this->mustBeRefused($undo, [Reasons::NOT_THE_LATEST_STATEMENT], 'undoing a statement that is not the latest');

            return 'refused undo';
        }

        $made = $this->changingOnly(['reconciliation_undos'], fn () => $this->expectWritten($undo, 'undoing a statement'));
        unset($this->bankReports[$statement['id']]);
        $this->sentAgain(static fn (): int => $undo()->id, $made->id, 'an undo');

        return 'statement undone';
    }

    // ---- What must be refused --------------------------------------------------------------------------------------

    /** One attempt that must be refused, the one tried least so far of those the books have something for. */
    private function bankRefused(): string
    {
        $attempts = $this->bankAttemptsToRefuse();
        $tried = array_map(fn (string $name): int => $this->expRefusals["bank: {$name}"] ?? 0, array_combine(array_keys($attempts), array_keys($attempts)));
        $name = $this->oneOfThese(array_keys($tried, min($tried), true));
        [$reasons, $attempt] = $attempts[$name];
        $this->genLog[] = "{$this->genToday}: trying {$name}";
        $this->mustBeRefused($attempt, $reasons, $name);
        $this->expRefusals["bank: {$name}"] = $tried[$name] + 1;

        return "refused {$name}";
    }

    /** @return array<string, array{0: list<string>, 1: Closure}> what is tried => why it must be refused, and the attempt */
    private function bankAttemptsToRefuse(): array
    {
        $b = $this->bankRows();
        $key = $this->nextKey();
        $first = $this->firstOpenDate();
        $deposit = fn (array $payments, string $date): Closure => fn () => app(Deposits::class)->record(['deposit_date' => $date, 'account_id' => $this->genBanks[0], 'payments' => $payments, 'lines' => [], 'memo' => null], $key);
        $attempts = ['a deposit of nothing' => [[Reasons::DEPOSIT_EMPTY], $deposit([], max($first, $this->genToday))]];
        $match = fn (int $account, array $bank, array $books): Closure => fn () => app(BankMatches::class)->make($this->matchFields($account, $bank, $books), $key);

        if (($line = $this->oneOfThese($this->openAtTheBank($b))) !== null) {
            ['account' => $account, 'amount' => $amount, 'date' => $date] = $b['lines'][$line];
            $kind = $amount < 0 ? RecordAs::Expense : RecordAs::VendorRefund;
            $through = app(Lock::class)->closedThrough();
            $closed = $through !== null && $date <= $through;
            $form = (array) $this->fieldsToRecord($kind, $b['lines'][$line], $closed ? Dates::addDays($through, 1) : $date);
            $attempt = $this->attemptOf($line);
            $record = static fn (array $changes, ?RecordAs $as = null, int $later = 0): Closure => static fn () => app(BankRecordings::class)->record($line, $as ?? $kind, $changes + $form, $attempt + $later);
            $attempts += [
                'a bank line alone' => [[Reasons::SIDES_NOT_EQUAL], $match($account, [$line], [])],
                'another amount than the bank\'s' => [[Reasons::RECORDED_AMOUNT_DIFFERS], $record(['amount_minor' => abs($amount) + 1])],
                'another account than the bank\'s' => [[Reasons::RECORDED_ACCOUNT_DIFFERS], $record(['account_id' => $this->genAccounts['undeposited_funds']])],
                'a kind that goes the other way' => [[Reasons::RECORDED_WRONG_WAY], $record([], $amount < 0 ? RecordAs::Deposit : RecordAs::CustomerRefund)],
                'a form older than the line' => [[Reasons::LINE_CHANGED], $record([], later: 1)],
                $closed ? 'recorded in closed books' : 'recorded after the bank' => [[$closed ? Reasons::DATE_IN_CLOSED_BOOKS : Reasons::RECORDED_AFTER_THE_BANK], $record(['expense_date' => $closed ? $date : Dates::addDays($date, 1)])],
            ];

            $money = fn (Closure $which): ?int => $this->oneOfThese(array_keys(array_filter($b['money'], $which, ARRAY_FILTER_USE_BOTH)));

            foreach ([
                'settled at the start' => [Reasons::MONEY_LINE_SETTLED, $money(fn (array $of, int $id): bool => $of['account'] === $account && $this->lineAtStart($b, $id) === 'settled')],
                'an item of the start' => [Reasons::START_ITEM_BY_ITS_LINE, $money(fn (array $of, int $id): bool => $of['account'] === $account && $this->lineAtStart($b, $id) === 'item')],
                'of another account' => [Reasons::ANOTHER_ACCOUNT, $money(static fn (array $of): bool => $of['account'] !== $account)],
                'matched already' => [Reasons::MONEY_LINE_MATCHED, $money(static fn (array $of, int $id): bool => $of['account'] === $account && isset($b['held']['ledger'][$id]))],
            ] as $what => [$reason, $id]) {
                $attempts += $id === null ? [] : ["a line in the books {$what}" => [[$reason], $match($account, [$line], [['ledger', $id]])]];
            }
        }

        if (($held = $this->oneOfThese(array_keys($b['held']['bank']))) !== null) {
            $attempts['a bank line matched already'] = [[Reasons::BANK_LINE_MATCHED], $match($b['lines'][$held]['account'], [$held], [])];
        }

        // Every document the bank holds, by why: matched, on a finished statement, or settled at the bank start.
        $voids = [];

        foreach (array_filter($this->standing(), fn (array $d): bool => $this->refundsOf($d) === [] && $this->lastRefundVoidOf($d) === null) as $d) {
            $service = app(ExpenseVoids::class);
            $voids[] = [$d['entry'], $d['date'], static fn (string $on) => $d['type'] === Transfer::DOCUMENT_TYPE ? $service->voidTransfer($d['id'], $on, 'Entered by mistake', $key) : $service->voidExpense($d['id'], $on, 'Entered by mistake', $key)];
        }

        foreach (DB::table('customer_refunds')->whereNotIn('id', DB::table('voids')->where('document_type', 'customer_refund')->select('document_id'))->orderBy('id')->get(['id', 'entry_id', 'refund_date']) as $row) {
            $voids[] = [(int) $row->entry_id, Dates::plain((string) $row->refund_date), static fn (string $on) => app(DocumentVoids::class)->voidRefund((int) $row->id, $on, 'Entered by mistake', $key)];
        }

        foreach ($voids as [$entry, $date, $void]) {
            $reasons = $this->bankHolds($b, $entry);

            foreach ($reasons as $reason) {
                $attempts["a void of what is {$reason}"] ??= [$reasons, static fn () => $void(max($first, $date))];
            }
        }

        if (($account = $this->oneOfThese(array_keys($b['starts']))) !== null) {
            $card = in_array($account, $this->expCards, true);
            $start = $b['starts'][$account]['date'];
            $last = max([$start, ...array_column($b['statements'][$account] ?? [], 'end')]);
            $finish = static fn (string $end): Closure => static fn () => app(Reconciliations::class)->finish(['account_id' => $account, 'end_date' => $end, 'closing_minor' => 0], $key);
            $give = static fn (string $bytes): Closure => static fn () => app(BankImports::class)->offer($account, 'statement.csv', $bytes);
            $file = fn (bool $card): string => $this->ofxFile($this->ofxStatement([[$this->genToday, -100, 'ONE', 'A']], ['card' => $card, 'number' => $this->numberOf($account)]));
            $attempts += [
                'a second bank start' => [[Reasons::BANK_START_STANDS], static fn () => app(BankStarts::class)->give(['account_id' => $account, 'start_date' => $start, 'bank_minor' => 0, 'outstanding' => [], 'old_items' => []], $key)],
                'a statement that is no later' => [[Reasons::END_DATE_NOT_LATER], $finish($last)],
                'a statement that has not ended' => [[Reasons::STATEMENT_NOT_ENDED], $finish(Dates::addDays($this->genToday, 1))],
                'an empty file' => [[Reasons::FILE_EMPTY], $give('')],
                'a web page' => [[Reasons::FILE_IS_A_WEB_PAGE], $give('<!DOCTYPE html><html><body>Sign in</body></html>')],
                'a file cut short' => [[Reasons::FILE_CUT_SHORT], $give(substr($file($card), 0, -40))],
                'a file of another kind of account' => [[Reasons::FILE_OF_ANOTHER_KIND], $give($file(! $card))],
                'a line typed for tomorrow' => [[Reasons::BANK_LINE_IN_FUTURE], fn () => app(BankImports::class)->type($account, [['date' => Dates::addDays($this->genToday, 1), 'description' => 'LATER', 'amount_minor' => 100]], new ImportTicks, $key)],
            ];
        }

        $in = $this->oneOfThese(array_filter($this->depositRows(), static fn (array $row): bool => $row['void'] === null && $row['payments'] !== []));

        if ($in !== null) {
            $attempts['a payment in a second deposit'] = [[Reasons::PAYMENT_IN_DEPOSIT], $deposit([$in['payments'][0]], max($first, $in['date']))];
        }

        if (($return = $this->oneOfThese(array_keys($this->returnRows()))) !== null) {
            $attempts['the void of a return'] = [[Reasons::RETURN_NOT_VOIDED], fn () => app(Deposits::class)->void($return, max($first, $this->genToday), 'Entered by mistake', $key)];
        }

        return $attempts;
    }

    // ---- Expectations ------------------------------------------------------------------------------------------------

    /** Refused for these reasons at least, with nothing written and no file left waiting. @param list<string> $reasons */
    private function mustBeRefused(Closure $attempt, array $reasons, string $what): void
    {
        $this->expectRefusedWithNothingWritten($attempt, $reasons, $what, $this->invoicingSnapshot());
        $this->assertSame([], $this->filesWaiting(), $this->invoicingContext("{$what} leaves no file waiting"));
    }

    /**
     * Do it, and see that only these tables, and the history, changed: a bank line, a match and a statement post nothing.
     *
     * @template T
     *
     * @param  list<string>  $tables
     * @param  Closure(): T  $do
     * @return T
     */
    private function changingOnly(array $tables, Closure $do): mixed
    {
        $before = array_diff_key($this->invoicingSnapshot(), array_flip([...$tables, 'activity_history']));
        $made = $do();
        $this->assertNothingAtAllWritten($before, $this->invoicingContext('nothing changes but '.implode(' and ', $tables)));

        return $made;
    }

    /** Now and then the same form is sent again: the first answers, and nothing is written. */
    private function sentAgain(Closure $again, ?int $first, string $what): void
    {
        if ($this->chanceOf(20)) {
            $before = $this->invoicingSnapshot();
            $this->assertSame($first, $again(), $this->invoicingContext("{$what} sent again gives the first"));
            $this->assertNothingAtAllWritten($before, $this->invoicingContext("{$what} sent again writes nothing"));
        }
    }

    /** How many matches of a bank line were taken off, which every form that acts on it carries (R11). */
    private function attemptOf(int $bankLine): int
    {
        return DB::table('bank_match_lines')->where('bank_line_id', $bankLine)->whereIn('bank_match_id', DB::table('bank_match_removals')->select('bank_match_id'))->count();
    }

    private static function daysFrom(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    }
}
