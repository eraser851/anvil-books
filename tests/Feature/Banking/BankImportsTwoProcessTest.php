<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\ImportTicks;
use App\Models\BankImport;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people importing at once. That a line is here already is counted, and no
 * key of the database keeps two imports from counting the same, so the
 * ledger's lock is all that does.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter) that
 * waits for the first's open transaction and goes on when it commits: one file
 * on two forms comes in once; the same form answers with the first; two files
 * that overlap add the month once; the same import taken off twice answers
 * with the first removal; and a file given again behind a removal comes in
 * whole.
 *
 * On every engine, the same two imports one after the other end the same way.
 */
class BankImportsTwoProcessTest extends TestCase
{
    use ImportsBankFiles;
    use RunsOnEngines;
    use StartsASecondWriter;

    private const PARKING = ['2027-05-04', -750, 'NORTHGATE PARKING'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        // The columns are kept by a first file, so both writers read theirs at once.
        $this->importFile('1010', $this->csvFile([['2027-05-01', -100, 'FEE']]), 'kept');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * The second writer gives the file, and imports it once it has the ledger.
     *
     * @return array<string, mixed>
     */
    private function order(string $bytes, string $key = 'second'): array
    {
        return ['do' => 'import_file', 'account' => $this->accountId('1010'), 'bytes' => base64_encode($bytes), 'key' => md5($key)];
    }

    private function assertTheBooksHold(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_one_file_on_two_forms_comes_in_once(): void
    {
        $file = $this->csvFile([self::PARKING, self::PARKING, ['2027-05-05', 49500, 'DEPOSIT']]);

        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $first = $this->importFile('1010', $file, 'first')->import;
            $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($file)), 'the same file on another form');
            $this->assertSame([null, 0, 3], [$answer['id'], $answer['new'], $answer['already_here']]);
        } else {
            $first = $this->importFile('1010', $file, 'first')->import;
        }

        $again = $this->importFile('1010', $file, 'second');
        $this->assertSame([null, 3], [$again->import, $again->counts->alreadyHere]);
        $this->assertSame([2, 4], [$first?->id, BankLine::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_the_same_form_from_a_second_process_answers_with_the_first(): void
    {
        $this->requireMysqlFamily();
        $file = $this->csvFile([self::PARKING]);

        DB::beginTransaction();
        $first = $this->importFile('1010', $file, 'form')->import;
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($file, 'form')), 'the same form');

        $this->assertSame([$first?->id, false, 1], [$answer['id'], $answer['created'], $answer['new']]);
        $this->assertSame(2, BankImport::query()->count());
    }

    public function test_two_files_that_overlap_add_the_month_once(): void
    {
        $one = $this->csvFile([['2027-05-03', -200, 'FEE'], self::PARKING, self::PARKING]);
        $two = $this->csvFile([self::PARKING, self::PARKING, self::PARKING, ['2027-05-06', -300, 'FEE']]);

        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $first = $this->importFile('1010', $one, 'first')->import;
            $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($two)), 'a file that overlaps');
            $this->assertSame([$first?->id + 1, true, 2, 2], [$answer['id'], $answer['created'], $answer['new'], $answer['already_here']]);
        } else {
            $this->importFile('1010', $one, 'first');
            $this->assertSame([2, 2], [($result = $this->importFile('1010', $two, 'second'))->counts->new, $result->counts->alreadyHere]);
        }

        $this->assertSame([1, 2, 3], BankLine::query()->where('amount_minor', -750)->orderBy('ordinal')->pluck('ordinal')->all());
        $this->assertSame(6, BankLine::query()->count());
        $this->assertTheBooksHold();
    }

    public function test_an_import_taken_off_twice_and_its_file_given_again_behind_the_removal(): void
    {
        $this->requireMysqlFamily();
        $file = $this->csvFile([self::PARKING]);
        $import = $this->importFile('1010', $file, 'first')->import;

        DB::beginTransaction();
        $removal = app(BankImports::class)->takeOff($import, 'The wrong month');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'take_off_import', 'import' => $import->id, 'reason' => 'Another']), 'the same removal');
        $this->assertSame([$removal->id, false], [$answer['id'], $answer['created']]);
        $this->assertSame('The wrong month', BankImportRemoval::query()->sole()->reason);

        $again = $this->importFile('1010', $file, 'again')->import;
        DB::beginTransaction();
        app(BankImports::class)->takeOff($again, 'Once more');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($file, 'third')), 'the file behind a removal');
        $this->assertSame([$again?->id + 1, 1], [$answer['id'], $answer['new']]);
        $this->assertSame(3, BankLine::query()->where('bank_import_id', $answer['id'])->sole()->ordinal);
        $this->assertTheBooksHold();
    }

    public function test_a_typed_line_and_a_file_with_it(): void
    {
        $this->requireMysqlFamily();
        $line = ['date' => '2027-05-04', 'description' => 'NORTHGATE PARKING', 'check_number' => null, 'amount_minor' => -750];

        DB::beginTransaction();
        $this->assertNotNull(app(BankImports::class)->type($this->accountId('1010'), [$line], new ImportTicks, md5('typed'))->import);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($this->csvFile([self::PARKING]))), 'the file');
        $this->assertSame([null, 1], [$answer['id'], $answer['already_here']]);
    }
}
