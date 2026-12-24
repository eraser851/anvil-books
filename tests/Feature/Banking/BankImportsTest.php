<?php

namespace Tests\Feature\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use App\Banking\BankImports;
use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\BankStarts;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Banking\IncomingLine;
use App\Banking\ReadStatement;
use App\History\Action;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use App\Models\HistoryEntry;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\TestCase;

/**
 * Bringing in the bank's lines (App\Banking\BankImports) on the small books of
 * RecordsExpenses, where the bank fixture's story is silent: what is asked and
 * what is kept, the groups at their edges, the ticks, what is refused, typed
 * lines, and an import taken off. Checking starts after April 30, 2027; today
 * is May 10.
 */
class BankImportsTest extends TestCase
{
    use ImportsBankFiles;
    use RunsOnEngines;

    private const RENT = ['2027-05-03', -85000, 'CHECK 1205', '1205'];

    private const PARKING = ['2027-05-04', -750, 'NORTHGATE PARKING'];

    private const DEPOSIT = ['2027-05-05', 49500, 'DEPOSIT'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
    }

    private function service(): BankImports
    {
        return app(BankImports::class);
    }

    /** @param list<string> $reasons @param Closure(): mixed $do */
    private function assertRefusedFor(array $reasons, Closure $do, ?string $says = null): Refused
    {
        $before = $this->digestOfTheBank();

        try {
            $do();
        } catch (Refused $refused) {
            $this->assertSame($reasons, $refused->reasons());
            $this->assertSame($before, $this->digestOfTheBank(), 'a refusal writes nothing');

            if ($says !== null) {
                $this->assertStringContainsString($says, $refused->getMessage());
            }

            return $refused;
        }

        $this->fail('Nothing was refused: '.implode(', ', $reasons));
    }

    public function test_a_csv_file_from_its_questions_to_its_rows(): void
    {
        $file = $this->csvFile([self::RENT, self::PARKING, self::PARKING, self::DEPOSIT]);
        $ledger = $this->digestOfTheBooks();
        $id = $this->service()->offer($this->accountId('1010'), "C:\\Downloads\\check\x07ing.csv", $file)->id;

        // No date is past the 12th, so their order is asked, and importing before the answer does nothing.
        $preview = $this->service()->preview($id);
        $this->assertSame([[ReadStatement::COLUMNS], []], [$preview->read->asks, $preview->lines]);
        $this->assertSame('Date', $preview->read->csv?->columns->date);
        $this->assertRefusedFor([Reasons::FILE_NEEDS_ANSWERS], fn () => $this->service()->import($id, new ImportChoices, new ImportTicks, md5('a')));

        $choices = new ImportChoices(columns: $this->columns());
        $preview = $this->service()->preview($id, $choices);
        $this->assertSame([[], ['new', 'new', 'new', 'new']], [$preview->read->asks, $this->groupsOf($preview)]);
        $this->assertSame([$ledger, 0, [$id]], [$this->digestOfTheBooks(), BankAccount::query()->count(), $this->filesWaiting()], 'looking writes nothing');

        $result = $this->service()->import($id, $choices, new ImportTicks, md5('a'));
        $import = $result->import;
        $this->assertInstanceOf(BankImport::class, $import);
        $this->assertSame(
            [1, 'csv', 'checking.csv', strlen($file), hash('sha256', $file), '2027-05-03', '2027-05-05', null, 4, 4, 1],
            [$import->id, $import->format, $import->file_name, $import->size_bytes, $import->sha256, $import->first_date, $import->last_date, $import->bank_balance_minor, $import->file_lines, $import->new_count, $import->imported_by],
        );
        $this->assertSame([[1, '1205', 1], [2, null, 1], [3, null, 2], [4, null, 1]], BankLine::query()->orderBy('id')->get()->map(fn (BankLine $line): array => [$line->id, $line->check_number, $line->ordinal])->all());
        $this->assertSame([], $this->filesWaiting(), 'the file goes once it is imported');

        $history = HistoryEntry::query()->whereIn('action', [Action::BANK_IMPORTED, Action::BANK_ACCOUNT_REMEMBERED])->orderBy('id')->get();
        $this->assertSame([Action::BANK_IMPORTED, Action::BANK_ACCOUNT_REMEMBERED], $history->pluck('action')->all());
        $this->assertSame([4, 'checking.csv'], [$history[0]->new_values['new_count'], $history[0]->new_values['file_name']]);

        // The same form again: the first import, though its file is gone.
        $before = $this->digestOfTheBank();
        $again = $this->service()->import($id, $choices, new ImportTicks, md5('a'));
        $this->assertSame([1, 4], [$again->import?->id, $again->counts->new]);
        $this->assertSame($before, $this->digestOfTheBank());

        // The answers are kept: a later file is read at once, and one with other headings is asked about again.
        $preview = $this->lookAtFile('1010', $this->csvFile([self::DEPOSIT, ['2027-05-06', -100, 'FEE']]), new ImportChoices);
        $this->assertSame([[], ['already_here', 'new']], [$preview->read->asks, $this->groupsOf($preview)]);
        $this->assertSame([ReadStatement::COLUMNS], $this->lookAtFile('1010', "Date,Words,Amount\n05/06/2027,FEE,-1.00\n", new ImportChoices)->read->asks);
        $this->assertSame([ReadStatement::COLUMNS], $this->lookAtFile('1010', "Date,Description,Amount\n05/06/2027,FEE,-1.00\n", new ImportChoices(columns: $this->columns()))->read->asks, 'answers for other headings are not used');
    }

    public function test_the_six_groups_in_their_order(): void
    {
        $this->importFile('1010', $this->csvFile([self::RENT, ['2027-05-02', -100, 'FEE']]));
        $this->finishStatement('1010', '2027-05-03');
        $this->undoStatement($this->finishStatement('1010', '2027-05-06'));

        $file = $this->csvFile([
            ['2027-04-29', -100, 'EARLY'], ['2027-04-30', -100, 'ON THE DAY'], // before the start
            self::RENT, // already here comes before reconciled
            ['2027-05-02', -100, 'OTHER WORDS'], ['2027-05-03', -5, 'LATE'], // reconciled comes before looks alike
            self::PARKING, self::DEPOSIT,
        ]);
        $ticks = new ImportTicks([7]);
        $preview = $this->lookAtFile('1010', $file, null, $ticks);
        $this->assertSame(['before_the_start', 'before_the_start', 'already_here', 'in_a_reconciled_statement', 'in_a_reconciled_statement', 'new', 'new'], $this->groupsOf($preview));

        $import = $this->importFile('1010', $file, 'second', null, $ticks)->import;
        $this->assertSame(['new' => 1, 'already_here' => 1, 'looks_alike' => 0, 'before_the_start' => 2, 'in_a_reconciled_statement' => 2, 'left_out_by_the_person' => 1], $this->countsOf($import));
        $this->assertSame([7, '2027-04-29', '2027-05-05'], [$import->file_lines, $import->first_date, $import->last_date]);
        $this->assertSame(['NORTHGATE PARKING'], $import->lines()->pluck('description')->all());

        // The unticked one is still new the next time.
        $this->assertSame('new', $this->groupsOf($this->lookAtFile('1010', $file))[6]);
    }

    public function test_look_alikes_are_shown_side_by_side_and_come_in_only_when_ticked(): void
    {
        $this->importFile('1010', $this->csvFile([self::RENT, self::DEPOSIT]));
        $file = $this->ofxFile($this->ofxStatement([['2027-05-03', -85000, 'CHECK 1205', 'A1'], ['2027-05-03', -85000, 'CHECK 1207', 'A2'], ['2027-05-06', -100, 'FEE', 'A3']]));

        $preview = $this->lookAtFile('1010', $file);
        $this->assertSame(['looks_alike', 'looks_alike', 'new'], $this->groupsOf($preview));
        $this->assertSame([[1], [1], []], array_column($preview->lines, 'like'), 'each is judged alone');

        $import = $this->importFile('1010', $file, 'ofx', null, new ImportTicks(ticked: [2]))->import;
        $this->assertSame([2, 1, 0], [$import->new_count, $import->looks_alike_count, $import->left_out_count]);
        $this->assertSame(['CHECK 1207', 'FEE'], $import->lines()->orderBy('id')->pluck('description')->all());
        $this->assertSame(['looks_alike', 'already_here', 'already_here'], $this->groupsOf($this->lookAtFile('1010', $file)));

        // The bank's own id in capitals or not is one id.
        $this->assertSame(['already_here'], $this->groupsOf($this->lookAtFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'Other words', 'a3']])))));
    }

    public function test_a_line_the_file_has_itself_is_no_likeness_of_another(): void
    {
        $day = '2027-05-03';

        // (a) CSV: A is here, the file has A and B, of one day and amount: B is new. Whichever comes first in the file.
        $a = [$day, -500, 'SHOP A'];
        $b = [$day, -500, 'SHOP B'];
        $this->importFile('1010', $this->csvFile([$a]));
        $this->assertSame(['already_here', 'new'], $this->groupsOf($this->lookAtFile('1010', $this->csvFile([$a, $b]))));
        $this->assertSame(['new', 'already_here'], $this->groupsOf($this->lookAtFile('1010', $this->csvFile([$b, $a]))));

        // (d) The file has only A with its words changed: alike, as before; and every such line is, since they are not counted.
        $preview = $this->lookAtFile('1010', $this->csvFile([[$day, -500, 'SHOP A 0503'], $b]));
        $this->assertSame([['looks_alike', 'looks_alike'], [[1], [1]]], [$this->groupsOf($preview), array_column($preview->lines, 'like')]);

        // (c) From the other kind of file nothing is claimed: both are alike.
        $ofx = $this->ofxFile($this->ofxStatement([[$day, -500, 'SHOP A', 'X1'], [$day, -500, 'SHOP B', 'X2']]));
        $this->assertSame(['looks_alike', 'looks_alike'], $this->groupsOf($this->lookAtFile('1010', $ofx)));

        // (b) OFX: A is here by its id, and the file has it and B.
        $first = [$day, -900, 'CASH', 'Y1'];
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([$first])));
        $file = $this->ofxFile($this->ofxStatement([$first, [$day, -900, 'CASH MACHINE', 'Y2'], [$day, -900, 'CASH', 'Y3']]));
        $this->assertSame(['already_here', 'new', 'new'], $this->groupsOf($this->lookAtFile('1010', $file)));

        // Two of A here and one in the file: the second is not the file's, so it is B's one partner.
        $twice = $this->csvFile([[$day, -700, 'SHOP A'], [$day, -700, 'SHOP A']]);
        $lines = $this->importFile('1010', $twice)->import?->lines()->orderBy('id')->pluck('id')->all();
        $preview = $this->lookAtFile('1010', $this->csvFile([[$day, -700, 'SHOP A'], [$day, -700, 'SHOP B']]));
        $this->assertSame([['already_here', 'looks_alike'], [[], [$lines[1] ?? null]]], [$this->groupsOf($preview), array_column($preview->lines, 'like')]);
    }

    public function test_import_anyway_adds_one_more_and_not_two(): void
    {
        $this->importFile('1010', $this->csvFile([self::RENT, self::PARKING]));
        $file = $this->csvFile([self::PARKING]);
        $this->assertSame(1, $this->lookAtFile('1010', $file)->lines[0]->held);
        $anyway = new ImportTicks(anyway: [1 => 1]);

        $import = $this->importFile('1010', $file, 'one more', null, $anyway)->import;
        $this->assertSame([1, 2], [$import->new_count, $import->lines()->sole()->ordinal]);

        // A page opened before that one was sent would add a third.
        $this->assertRefusedFor([Reasons::IMPORT_CHANGED], fn () => $this->importFile('1010', $file, 'stale', null, $anyway));

        // And no tick opens a finished statement, or the days before the start.
        $this->finishStatement('1010', '2027-05-04');
        $this->assertRefusedFor([Reasons::DATE_IN_RECONCILED_STATEMENT], fn () => $this->importFile('1010', $file, 'shut', null, new ImportTicks(anyway: [1 => 2])));
        $this->assertSame([0, 0], [$this->importFile('1010', $this->csvFile([['2027-05-04', -1, 'NEW']]), null, null, new ImportTicks(ticked: [1], anyway: [1 => 0]))->counts->new, $this->importFile('1010', $this->csvFile([['2027-04-30', -1, 'OLD']]), null, null, new ImportTicks(ticked: [1], anyway: [1 => 0]))->counts->new]);
    }

    public function test_a_tick_whose_line_came_in_meanwhile_is_passed_over(): void
    {
        $file = $this->csvFile([self::PARKING, self::DEPOSIT]);
        $id = $this->service()->offer($this->accountId('1010'), 'a.csv', $file)->id;
        $this->importFile('1010', $this->csvFile([self::PARKING]));

        $result = $this->service()->import($id, new ImportChoices(columns: $this->columns()), new ImportTicks([], [1]), md5('late'));
        $this->assertSame([1, 1], [$result->counts->new, $result->counts->alreadyHere], 'sorted again as the account is now');
    }

    public function test_the_account_is_asked_once_and_its_number_is_never_kept(): void
    {
        $file = $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'FEE', 'A1']], ['balance' => 12345, 'balance_date' => '2027-05-08']));
        $id = $this->service()->offer($this->accountId('1010'), 'a.ofx', $file)->id;
        $preview = $this->service()->preview($id);
        $this->assertSame([[ReadStatement::CONFIRM], '4410', null], [$preview->read->asks, $preview->read->fileAccount?->lastFour, $preview->read->keptLastFour]);
        $this->assertRefusedFor([Reasons::FILE_NEEDS_ANSWERS], fn () => $this->service()->import($id, new ImportChoices, new ImportTicks, md5('a')));

        $this->service()->confirmAccount($id);
        $this->service()->confirmAccount($id);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::BANK_ACCOUNT_REMEMBERED)->count(), 'the same answer twice changes nothing');
        $import = $this->service()->import($id, new ImportChoices, new ImportTicks, md5('a'))->import;
        $this->assertSame([12345, '2027-05-08', 'ofx'], [$import?->bank_balance_minor, $import?->bank_balance_date, $import?->format]);
        $this->assertSame([], $this->lookAtFile('1010', $file, new ImportChoices)->read->asks);

        $kept = BankAccount::query()->sole();
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $kept->file_key);
        $this->assertSame('4410', $kept->last_four);

        foreach (['5500124410', '990000017|5500124410', '990000017||5500124410|CHECKING'] as $plain) {
            $this->assertNotSame(hash('sha256', $plain), $kept->file_key);
        }

        $history = (string) json_encode(HistoryEntry::query()->get()->toArray());
        $this->assertStringNotContainsString('5500124410', $history);
        $this->assertStringNotContainsString((string) $kept->file_key, $history);

        // Another number for the same account is asked about, with the one it takes the place of; for another account it is refused.
        $replaced = $this->ofxFile($this->ofxStatement([['2027-05-07', -100, 'FEE', 'B1']], ['number' => '5500129988']));
        $id = $this->service()->offer($this->accountId('1010'), 'b.ofx', $replaced)->id;
        $read = $this->service()->preview($id)->read;
        $this->assertSame([[ReadStatement::CONFIRM], '9988', '4410'], [$read->asks, $read->fileAccount?->lastFour, $read->keptLastFour]);
        $this->giveStart($this->startForm([], '1020'), 'savings');
        $this->assertRefusedFor([Reasons::FILE_OF_ANOTHER_ACCOUNT], fn () => $this->service()->offer($this->accountId('1020'), 'a.ofx', $file), 'This file is for the account ending 4410, which is 1010 Checking in your books.');
        $this->service()->confirmAccount($id);
        $this->assertSame('9988', $kept->refresh()->last_four);
        $change = HistoryEntry::query()->where('action', Action::BANK_ACCOUNT_REMEMBERED)->orderByDesc('id')->firstOrFail();
        $this->assertSame([['last_four' => '4410'], ['last_four' => '9988']], [$change->old_values, $change->new_values]);

        // Another computer's application key knows none of them again, and asks.
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->assertSame([ReadStatement::CONFIRM], $this->lookOnly('1010', $replaced)->asks);
    }

    public function test_a_wrong_yes_is_taken_back(): void
    {
        $this->giveStart($this->startForm([], '1020'), 'savings');
        $file = $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'FEE', 'A1']]));
        $before = $this->digestOfTheBank();
        $this->service()->forgetFileAccount($this->accountId('1010'));
        $this->assertSame($before, $this->digestOfTheBank(), 'harmless when nothing is kept');

        // Checking has its columns kept, and by mistake the number of savings.
        $this->importFile('1010', $this->csvFile([self::PARKING]));
        $this->lookAtFile('1010', $file);
        $answers = BankAccount::query()->sole()->csv_answers;
        $key = (string) BankAccount::query()->sole()->file_key;
        $this->assertRefusedFor([Reasons::FILE_OF_ANOTHER_ACCOUNT], fn () => $this->lookOnly('1020', $file));

        $this->service()->forgetFileAccount($this->accountId('1010'));
        $kept = BankAccount::query()->sole();
        $this->assertSame([null, null, $answers], [$kept->file_key, $kept->last_four, $kept->csv_answers]);
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::BANK_ACCOUNT_NUMBER_FORGOTTEN, $this->accountId('1010'), ['last_four' => '4410'], ['last_four' => null]], [$line->action, $line->subject_id, $line->old_values, $line->new_values]);
        $this->assertStringNotContainsString($key, (string) json_encode($line->toArray()));

        $before = $this->digestOfTheBank();
        $this->service()->forgetFileAccount($this->accountId('1010'));
        $this->assertSame($before, $this->digestOfTheBank(), 'twice is once');

        $this->assertSame([ReadStatement::CONFIRM], $this->lookOnly('1010', $file)->asks);
        $this->assertSame(1, $this->importFile('1020', $file)->counts->new, 'the number is free for the account it is of');
        $this->assertRefusedFor([Reasons::FILE_OF_ANOTHER_ACCOUNT], fn () => $this->lookOnly('1010', $file));
    }

    public function test_a_file_named_by_the_accounts_number_keeps_the_last_four_only(): void
    {
        $ofx = $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'FEE', 'A1']]));
        $short = $this->ofxFile($this->ofxStatement([['2027-05-06', -200, 'FEE', 'A2']], ['number' => 'AB-12345']));
        $csv = $this->csvFile([['2027-05-06', -300, 'FEE']]);

        foreach ([
            ['stmt_5500124410.qfx', $ofx, "stmt_\u{2026}4410.qfx"], ['stmt 5500-124-410 may.qfx', $ofx, "stmt \u{2026}4410 may.qfx"], ['ab12345.ofx', $short, "\u{2026}2345.ofx"],
            ['5500124410.csv', $csv, "\u{2026}4410.csv"], ['9900-1100-2233-2216 may.csv', $csv, "\u{2026}2216 may.csv"],
            ['checking-20270501-20270531.csv', $csv, 'checking-20270501-20270531.csv'],
        ] as [$name, $file, $kept]) {
            $waiting = $this->service()->offer($this->accountId('1010'), $name, $file);
            $this->assertSame($kept, $waiting->name);
            $this->service()->cancel($waiting->id);
        }

        $import = $this->importFile('1010', $ofx, name: 'stmt_5500124410.qfx')->import;
        $this->assertSame("stmt_\u{2026}4410.qfx", $import?->file_name);
        $this->assertStringNotContainsString('5500124410', (string) json_encode([HistoryEntry::query()->get()->toArray(), BankImport::query()->get()->toArray(), BankAccount::query()->get()->toArray()]));
    }

    private function lookOnly(string $code, string $file, ImportChoices $choices = new ImportChoices): ReadStatement
    {
        $id = $this->service()->offer($this->accountId($code), 'a', $file)->id;
        $read = $this->service()->preview($id, $choices)->read;
        $this->service()->cancel($id);

        return $read;
    }

    public function test_a_file_with_several_accounts_asks_which(): void
    {
        $file = $this->ofxFile(
            $this->ofxStatement([['2027-05-06', -100, 'FEE', 'A1'], ['2027-05-07', -200, 'FEE', 'A2']]),
            $this->ofxStatement([['2027-05-08', 15, 'INTEREST', 'S1']], ['number' => '5500124451', 'type' => 'SAVINGS']),
            $this->ofxStatement([['2027-05-02', -900, 'SHOP', 'C1']], ['card' => true]),
        );
        $read = $this->lookOnly('1010', $file);
        $this->assertSame([ReadStatement::ACCOUNT], $read->asks);
        $this->assertSame([
            [1, 'bank', 'CHECKING', '4410', 2, '2027-05-06', '2027-05-07', true],
            [2, 'bank', 'SAVINGS', '4451', 1, '2027-05-08', '2027-05-08', true],
            [3, 'card', null, '2216', 1, '2027-05-02', '2027-05-02', false],
        ], array_map(array_values(...), $read->accounts));

        $this->assertSame([ReadStatement::ACCOUNT], $this->lookOnly('1010', $file, new ImportChoices(account: 9))->asks);
        $this->assertSame('4451', $this->lookOnly('1010', $file, new ImportChoices(account: 2))->fileAccount?->lastFour);
        $this->assertRefusedFor([Reasons::FILE_OF_ANOTHER_KIND], fn () => $this->lookOnly('1010', $file, new ImportChoices(account: 3)));

        $import = $this->importFile('1010', $file, 'two', new ImportChoices(account: 1))->import;
        $this->assertSame([2, 2], [$import?->file_lines, $import?->new_count]);

        // One account's month in two parts is one account, with the later balance.
        $parts = $this->ofxFile($this->ofxStatement([['2027-05-08', -100, 'FEE', 'A8']], ['balance' => 2, 'balance_date' => '2027-05-09']), $this->ofxStatement([['2027-05-07', -200, 'FEE', 'A2']], ['balance' => 1, 'balance_date' => '2027-05-07']));
        $preview = $this->lookAtFile('1010', $parts);
        $this->assertSame([['new', 'already_here'], 2, '2027-05-09'], [$this->groupsOf($preview), $preview->read->balanceMinor, $preview->read->balanceDate]);
    }

    public function test_a_cards_signs_are_asked_and_kept_with_its_columns(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'card');
        $file = $this->csvFile([['2027-05-02', 12000, 'PELLBROOK HOSTING'], ['2027-05-03', -2000, 'REFUND']]);
        $columns = $this->columns();
        $read = $this->lookOnly('2010', $file, new ImportChoices(columns: $columns));
        $this->assertSame([[ReadStatement::SIGNS], 12000], [$read->asks, $read->firstLines[0]->amountMinor]);

        $import = $this->importFile('2010', $file, 'card', new ImportChoices(columns: $columns, signsTurned: true))->import;
        $this->assertSame([-12000, 2000], $import?->lines()->orderBy('id')->pluck('amount_minor')->all());
        $this->assertSame('plus', BankAccount::query()->sole()->sign_answer);

        // Kept: neither is asked again, and the kept answer can be changed.
        $preview = $this->lookAtFile('2010', $file, new ImportChoices);
        $this->assertSame([[], true, ['already_here', 'already_here']], [$preview->read->asks, $preview->read->turned, $this->groupsOf($preview)]);
        $this->assertSame([12000, -2000], array_map(static fn (IncomingLine $line): int => $line->amountMinor, $this->lookOnly('2010', $file, new ImportChoices(signsTurned: false))->lines));

        // Other columns are another download, whose signs may go the other way.
        $other = "Date,Description,Amount\n05/06/2027,SHOP,1.00\n";
        $columns = $this->columns(['Date', 'Description', 'Amount']);
        $this->assertSame([ReadStatement::SIGNS], $this->lookOnly('2010', $other, new ImportChoices(columns: $columns))->asks);
        $this->importFile('2010', $other, 'other', new ImportChoices(columns: $columns, signsTurned: false));
        $this->assertSame('minus', BankAccount::query()->sole()->sign_answer);

        // A bank account's file is not asked about.
        $this->assertSame([], $this->lookOnly('1010', $file, new ImportChoices(columns: $this->columns()))->asks);
    }

    public function test_an_ofx_file_that_looks_reversed_is_asked_about_each_time(): void
    {
        $this->giveStart($this->startForm([], '2010'), 'card');
        $file = str_replace('<TRNTYPE>CREDIT', '<TRNTYPE>DEBIT', $this->ofxFile($this->ofxStatement([['2027-05-02', 12000, 'SHOP', 'C1']], ['card' => true, 'balance' => 12000])));
        $this->assertSame([ReadStatement::SIGNS, ReadStatement::CONFIRM], $this->lookOnly('2010', $file)->asks);

        $import = $this->importFile('2010', $file, 'card', new ImportChoices(signsTurned: true))->import;
        $this->assertSame([-12000, -12000], [$import?->bank_balance_minor, $import?->lines()->sole()->amount_minor], 'the balance is turned with its lines');
        $this->assertNull(BankAccount::query()->sole()->sign_answer);
        $this->assertSame([ReadStatement::SIGNS], $this->lookOnly('2010', $file)->asks);
        $this->assertSame([], $this->lookOnly('2010', $file, new ImportChoices(signsTurned: false))->asks);
    }

    public function test_a_file_in_another_encoding_reads_the_same(): void
    {
        $file = $this->csvFile([['2027-05-06', -100, "CAF\u{c9} FERNHILL"]]);
        $import = $this->importFile('1010', "\xFF\xFE".mb_convert_encoding($file, 'UTF-16LE', 'UTF-8'), 'utf-16', new ImportChoices(columns: $this->columns()))->import;
        $this->assertSame("CAF\u{c9} FERNHILL", $import?->lines()->sole()->description);
        $this->assertSame(['already_here'], $this->groupsOf($this->lookAtFile('1010', $file)));
    }

    /** @return array<string, array{Closure(self): string, string}> */
    public static function filesThatAreRefused(): array
    {
        $line = [['2027-05-06', -100, 'FEE', 'A1']];

        return [
            'nothing in it' => [static fn (self $t): string => '', Reasons::FILE_EMPTY],
            'only headings' => [static fn (self $t): string => "Date,Description,Amount\n", Reasons::FILE_NO_LINES],
            'plain words' => [static fn (self $t): string => "Dear customer,\nyour statement is ready.\n", Reasons::FILE_NOT_A_STATEMENT],
            'an OFX file cut short' => [static fn (self $t): string => substr($t->ofxFile($t->ofxStatement($line)), 0, -6), Reasons::FILE_CUT_SHORT],
            'a card\'s for a bank account' => [static fn (self $t): string => $t->ofxFile($t->ofxStatement($line, ['card' => true])), Reasons::FILE_OF_ANOTHER_KIND],
            'another currency' => [static fn (self $t): string => $t->ofxFile($t->ofxStatement($line, ['currency' => 'CAD'])), Reasons::FILE_OTHER_CURRENCY],
            'one line in another currency' => [static fn (self $t): string => $t->ofxFile($t->ofxStatement([['2027-05-06', -100, 'FEE', 'A1', '<CURRENCY><CURRATE>1.3</CURRATE><CURSYM>CAD</CURSYM></CURRENCY>']])), Reasons::FILE_OTHER_CURRENCY],
            'a line that takes one back' => [static fn (self $t): string => $t->ofxFile($t->ofxStatement([['2027-05-06', -100, 'FEE', 'A1', '<CORRECTFITID>A0</CORRECTFITID><CORRECTACTION>DELETE</CORRECTACTION>']])), Reasons::FILE_CORRECTS_LINES],
        ];
    }

    /** @param Closure(self): string $make */
    #[DataProvider('filesThatAreRefused')]
    public function test_a_refused_file_is_never_put_to_wait(Closure $make, string $reason): void
    {
        $file = $make($this);
        $refused = $this->assertRefusedFor([$reason], fn () => $this->service()->offer($this->accountId('1010'), 'x', $file));
        $this->assertNotSame('', $refused->getMessage());
        $this->assertSame([], $this->filesWaiting());
    }

    public function test_a_file_found_wrong_only_once_its_columns_are_known_stops_waiting(): void
    {
        $id = $this->service()->offer($this->accountId('1010'), 'x.csv', "Date,Description,Check No.,Amount\n05/06/2027,FEE,,-1.00\n05/07/2027,FEE,,12.345\n")->id;
        $this->assertRefusedFor([Reasons::AMOUNT_NOT_READ], fn () => $this->service()->preview($id, new ImportChoices(columns: $this->columns())), 'Line 3 of the file');
        $this->assertSame([], $this->filesWaiting());
        $this->assertRefusedFor([Reasons::FILE_NOT_WAITING], fn () => $this->service()->preview($id));
        $this->assertRefusedFor([Reasons::FILE_NOT_WAITING], fn () => $this->service()->confirmAccount($id));
        $this->assertRefusedFor([Reasons::FILE_NOT_WAITING], fn () => $this->service()->import($id, new ImportChoices, new ImportTicks, md5('x')));
    }

    public function test_an_account_that_takes_no_file(): void
    {
        $file = $this->csvFile([self::PARKING]);
        $this->assertRefusedFor([Reasons::NO_BANK_START], fn () => $this->service()->offer($this->accountId('1020'), 'x', $file), 'has no bank start yet');
        $this->assertRefusedFor([Reasons::ACCOUNT_NOT_MONEY], fn () => $this->service()->offer($this->accountId('5010'), 'x', $file));
        $this->assertRefusedFor([Reasons::ACCOUNT_NOT_MONEY], fn () => $this->service()->offer(999999, 'x', $file));
        $this->assertRefusedFor([Reasons::NO_BANK_START], fn () => $this->service()->previewTyped($this->accountId('1020'), []));
        $this->assertRefusedFor([Reasons::NO_BANK_START], fn () => $this->service()->type($this->accountId('1020'), [], new ImportTicks, md5('x')));

        // A start taken off while the file waits.
        $id = $this->service()->offer($this->accountId('1010'), 'x', $file)->id;
        app(BankStarts::class)->takeOff(app(BankStartReading::class)->standing($this->accountId('1010')));
        $this->assertRefusedFor([Reasons::NO_BANK_START], fn () => $this->service()->import($id, new ImportChoices(columns: $this->columns()), new ImportTicks, md5('x')));
    }

    public function test_lines_of_zero_are_left_out_and_said(): void
    {
        $file = $this->csvFile([['2027-05-01', 0, 'STATEMENT'], self::PARKING]);
        $preview = $this->lookAtFile('1010', $file);
        $this->assertSame([1, 1, 2], [$preview->read->zeroLines, $preview->counts->lines(), $preview->lines[0]->line->number]);
        $import = $this->importFile('1010', $file)->import;
        $this->assertSame([1, '2027-05-04'], [$import?->file_lines, $import?->first_date], 'the counts and the dates are of the lines that move money');

        $before = BankImport::query()->count();
        $this->assertNull($this->importFile('1010', $this->csvFile([['2027-05-01', 0, 'STATEMENT']]))->import);
        $this->assertSame($before, BankImport::query()->count());
    }

    public function test_long_texts_are_cut_and_long_ids_stay_apart(): void
    {
        $id = str_repeat('F', 300);
        $import = $this->importFile('1010', $this->ofxFile($this->ofxStatement([
            ['2027-05-06', -100, str_repeat('w', 3000), $id.'1', '<CHECKNUM>'.str_repeat('9', 150).'</CHECKNUM>'], ['2027-05-06', -100, 'FEE', $id.'2'],
        ])))->import;
        $lines = $import?->lines()->orderBy('id')->get();
        $this->assertSame([255, 255, 100], [mb_strlen((string) $lines[0]->fitid), mb_strlen((string) $lines[1]->fitid), mb_strlen((string) $lines[0]->check_number)]);
        $this->assertLessThanOrEqual(IncomingLine::TEXT_LIMIT, mb_strlen($lines[0]->description));
        $this->assertNotSame($lines[0]->fitid, $lines[1]->fitid);
        $this->assertSame([null, null], $lines->pluck('flag')->all());
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_an_id_on_another_line_is_flagged_and_comes_in(): void
    {
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-06', -100, 'FEE', 'Same']])));
        $file = $this->ofxFile($this->ofxStatement([['2027-05-07', -300, 'FEE', 'SAME'], ['2027-05-06', -100, 'FEE', 'SAME']]));
        $preview = $this->lookAtFile('1010', $file);
        $this->assertSame([['new', 'already_here'], ['id_used_before', null]], [$this->groupsOf($preview), array_column($preview->lines, 'flag')]);
        $this->assertSame('id_used_before', $this->importFile('1010', $file)->import?->lines()->sole()->flag);
    }

    public function test_typed_lines(): void
    {
        $type = fn (array $lines, string $key = 'typed', ImportTicks $ticks = new ImportTicks) => $this->service()->type($this->accountId('1010'), $lines, $ticks, md5($key));
        $line = ['date' => '2027-05-04', 'description' => ' northgate  parking ', 'check_number' => '', 'amount_minor' => '-750'];
        $empty = ['date' => '', 'description' => null, 'check_number' => ' ', 'amount_minor' => ''];

        $import = $type([$empty, $line])->import;
        $this->assertSame(['typed', null, null, null, 1, null], [$import?->format, $import?->file_name, $import?->size_bytes, $import?->sha256, $import?->file_lines, $import?->bank_balance_minor]);
        $this->assertSame([$import?->id, true], [$type([$line])->import?->id, BankImport::query()->count() === 1], 'the same form twice');

        // Typed and from a CSV file are one kind: the same line is here, one with the bank's id looks alike.
        $this->assertSame(['already_here'], $this->groupsOf($this->lookAtFile('1010', $this->csvFile([self::PARKING]))));
        $this->assertSame(['looks_alike'], $this->groupsOf($this->lookAtFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-04', -750, 'NORTHGATE PARKING', 'P1']])))));
        $preview = $this->service()->previewTyped($this->accountId('1010'), [['description' => 'Parking'] + $line]);
        $this->assertSame(['looks_alike'], $this->groupsOf($preview));
        $this->assertSame(['already_here', 'new'], $this->groupsOf($this->service()->previewTyped($this->accountId('1010'), [$line, ['description' => 'Parking'] + $line])), 'the form has the line here itself');
        $this->assertNull($type([$line], 'again')->import, 'here already, so nothing comes in');
        $this->assertSame(2, $type([$line], 'anyway', new ImportTicks(anyway: [1 => 1]))->import?->lines()->sole()->ordinal);

        $this->finishStatement('1010', '2027-05-02');
        $this->assertRefusedFor([Reasons::NO_LINES], fn () => $type([$empty], 'x'));
        $this->assertRefusedFor([Reasons::TOO_MANY_LINES], fn () => $type(array_fill(0, 101, $line), 'x'));
        $refused = $this->assertRefusedFor([
            Reasons::DATE_INVALID, Reasons::BANK_LINE_IN_FUTURE, Reasons::BEFORE_BANK_START, Reasons::DATE_IN_RECONCILED_STATEMENT,
            Reasons::AMOUNT_INVALID, Reasons::ZERO_AMOUNT, Reasons::AMOUNT_TOO_LARGE, Reasons::DESCRIPTION_REQUIRED, Reasons::TOO_LONG, Reasons::TOO_LONG,
        ], fn () => $type([
            ['date' => '2027-02-30'] + $line, ['date' => '2027-05-11'] + $line, ['date' => '2027-04-30'] + $line, ['date' => '2027-05-02'] + $line,
            ['amount_minor' => '7.50'] + $line, ['amount_minor' => 0] + $line, ['amount_minor' => 99999999999999 + 1] + $line,
            ['description' => ' '] + $line, ['description' => str_repeat('w', 201)] + $line, ['check_number' => str_repeat('9', 101)] + $line,
        ], 'x'));
        $this->assertStringContainsString('is reconciled through May 2, 2027', $refused->getMessage());
    }

    public function test_an_import_taken_off_stops_counting_and_its_file_comes_in_again(): void
    {
        $file = $this->csvFile([self::RENT, self::PARKING, self::PARKING]);
        $import = $this->importFile('1010', $file, 'first')->import;
        $this->assertRefusedFor([Reasons::REASON_REQUIRED], fn () => $this->service()->takeOff($import, '  '));
        $this->assertRefusedFor([Reasons::TOO_LONG], fn () => $this->service()->takeOff($import, str_repeat('x', 201)));

        $line = $import?->lines()->firstOrFail();
        $this->matchRow($line, takenOff: true);
        $removal = $this->service()->takeOff($import, 'The wrong month');
        $this->assertSame(['The wrong month', 1], [$removal->reason, $removal->removed_by]);
        $before = $this->digestOfTheBank();
        $this->assertSame($removal->id, $this->service()->takeOff((int) $import?->id, null)->id);
        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertSame([3, 1], [BankLine::query()->count(), BankImportRemoval::query()->count()], 'its rows stay');
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::BANK_IMPORT_TAKEN_OFF)->count());

        // All new again, with ordinals after the ones used.
        $again = $this->importFile('1010', $file, 'again')->import;
        $this->assertSame([2, 3, 4], $again?->lines()->orderBy('id')->pluck('ordinal')->all());

        // The first form, sent once more, still answers with its import, off or not.
        $this->assertSame($import?->id, $this->service()->import('gone', new ImportChoices, new ImportTicks, md5('first'))->import?->id);

        $this->explained($again->lines()->firstOrFail());
        $this->assertRefusedFor([Reasons::IMPORT_HAS_A_MATCH], fn () => $this->service()->takeOff($again, 'x'), '1 of the import\'s 3 lines are matched. Take that match off first, then the import.');
        $this->finishStatement('1010', '2027-05-03');
        $this->assertRefusedFor([Reasons::IMPORT_RECONCILED], fn () => $this->service()->takeOff($again, 'x'), 'reconciled through May 3, 2027');
    }

    public function test_lines_left_behind_by_a_later_start_still_say_already_here(): void
    {
        $file = $this->csvFile([self::RENT, self::PARKING, self::DEPOSIT]);
        $import = $this->importFile('1010', $file)->import;
        app(BankStarts::class)->takeOff(app(BankStartReading::class)->standing($this->accountId('1010')));
        $start = $this->giveStart($this->startForm(['start_date' => '2027-05-04']), 'later');

        // They stand, and do not count (R27).
        $reading = app(BankLineReading::class);
        $this->assertSame(['CHECK 1205', 'NORTHGATE PARKING'], $reading->leftBehind($start)->orderBy('id')->pluck('description')->all());
        $this->assertSame(['DEPOSIT'], $reading->counting($start)->pluck('description')->all());
        $this->assertSame(3, $reading->standing($start->account_id)->count());

        $again = $this->importFile('1010', $file, 'after');
        $this->assertSame([null, 3], [$again->import, $again->counts->alreadyHere]);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertRefusedFor([Reasons::BEFORE_BANK_START], fn () => $this->importFile('1010', $file, 'x', null, new ImportTicks(anyway: [1 => 1])));

        // The import can still be taken off; its lines before the start are then only before the start.
        $this->service()->takeOff($import, 'From before the start');
        $this->assertSame([0, 0], [$reading->counting($start)->count(), $reading->leftBehind($start)->count()]);
        $this->assertSame(['before_the_start', 'before_the_start', 'new'], $this->groupsOf($this->lookAtFile('1010', $file)));
    }

    public function test_every_reason_has_its_own_plain_sentence(): void
    {
        $sentences = [];

        foreach ([Reasons::FILE_IS_A_PDF, Reasons::FILE_NEEDS_ANSWERS, Reasons::FILE_NOT_WAITING, Reasons::IMPORT_CHANGED, Reasons::NO_BANK_START, Reasons::FILE_CORRECTS_LINES, Reasons::IMPORT_RECONCILED] as $reason) {
            $sentences[] = Refused::because($reason)->getMessage();
        }

        $this->assertCount(7, array_unique($sentences));
    }

    public function test_the_kept_columns_are_a_set_that_can_be_read_back(): void
    {
        $this->importFile('1010', $this->csvFile([self::PARKING]));
        $this->assertEquals($this->columns(), CsvAnswers::fromArray((array) BankAccount::query()->sole()->csv_answers));
    }
}
