<?php

namespace Tests\Feature\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use App\Banking\BankImports;
use App\Banking\ImportChoices;
use App\Banking\ImportCounts;
use App\Banking\ImportPreview;
use App\Banking\ImportTicks;
use App\Banking\ReadStatement;
use App\Banking\SortedLine;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\Support\ReplaysLarkspurBank;
use Tests\TestCase;

/**
 * The bank fixture's imports (tests/Support/LarkspurBank) through the service,
 * on the three earlier fixtures replayed: every file, typed line and removal
 * of its story in order, each side reading and each attempt about an import at
 * its place in it, all as expected.json says. Its matches and statements are
 * written as rows, only as far as an import asks about them; the matches are
 * made in BankMatchesFixtureTest.
 */
class BankImportsFixtureTest extends TestCase
{
    use ImportsBankFiles;
    use ReplaysLarkspurBank;
    use RunsOnEngines;

    /** @var array<string, int> import event key => bank_imports id */
    private array $imports = [];

    /** @var array<string, array{0: string, 1: ImportChoices}> import event key => the form it was sent with */
    private array $forms = [];

    /** @var list<string> the attempts and side readings that were tried */
    private array $tried = [];

    public function test_the_story_with_every_file_and_every_attempt_about_an_import(): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurExpenses();
        $entries = LedgerEntry::query()->count();

        foreach ($this->bank['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            match ($event['type']) {
                'bank_start' => $this->startFromTheFixture($event),
                'import' => $this->import($event),
                'typed_lines' => $this->imports[$event['key']] = (int) app(BankImports::class)->type($this->accountId($event['account']), $this->typed($event['lines']), new ImportTicks, md5($event['key']))->import?->id,
                'import_removal' => $this->takeOff($event),
                'match' => $this->match($event),
                'match_removal' => DB::table('bank_match_removals')->insert(['bank_match_id' => DB::table('bank_matches')->max('id'), 'removed_at' => now(), 'removed_by' => 1]),
                'reconcile' => $this->statementRow($event),
                default => null,
            };

            foreach ($this->bank['side_readings'] as $reading) {
                if ($reading['after'] === $event['key']) {
                    $this->travelTo("{$reading['read_on']} 12:00:00");
                    $this->sideReading($reading);
                    $this->tried[] = $reading['key'];
                }
            }

            foreach ($this->bank['not_posted'] as $attempt) {
                if ($attempt['after'] === $event['key']) {
                    $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                    $this->attempt($attempt);
                }
            }
        }

        $this->assertTheRowsAreTheFixtures();
        $this->assertSame($entries, LedgerEntry::query()->count(), 'no import posts');
        $this->assertSame([], $this->filesWaiting(), 'no file is left waiting');
        $this->assertCount(9 + 16, $this->tried, implode(', ', $this->tried));

        // The matches here are rows with their bank lines only, which the check would name; BankMatchesFixtureTest has the real ones.
        foreach (DB::table('bank_matches')->whereNotIn('id', DB::table('bank_match_removals')->select('bank_match_id'))->pluck('id') as $id) {
            DB::table('bank_match_removals')->insert(['bank_match_id' => $id, 'removed_at' => now(), 'removed_by' => 1]);
        }

        // So are the statements, latest first.
        foreach (DB::table('reconciliations')->orderByDesc('id')->pluck('id') as $id) {
            DB::table('reconciliation_undos')->insert(['reconciliation_id' => $id, 'reason' => 'A row only', 'undone_at' => now(), 'undone_by' => 1]);
        }

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 6 bank imports checked, with 21 bank lines; the counts add up to each file\'s lines, and no line is here twice.', $output);
    }

    /** @param array<string, mixed> $event */
    private function import(array $event): void
    {
        $preview = $this->read($event, false);
        $id = (string) $preview->file?->id;
        $ticks = new ImportTicks($event['unticked']);
        $result = app(BankImports::class)->import($id, $this->choices($event), $ticks, md5($event['key']));

        $this->assertEquals($preview->counts, $result->counts, 'the import does what the page said');
        $this->imports[$event['key']] = (int) $result->import?->id;
        $this->forms[$event['key']] = [$id, $this->choices($event)];
    }

    /** @param array<string, mixed> $event */
    private function takeOff(array $event): void
    {
        $service = app(BankImports::class);
        $removal = $service->takeOff($this->imports[$event['import']], $event['reason']);
        $before = $this->digestOfTheBank();
        $this->assertSame($removal->id, $service->takeOff($this->imports[$event['import']], 'Another reason')->id, 'twice answers with the first (R11)');
        $this->assertSame($before, $this->digestOfTheBank());
    }

    /** The statement's row, with its account and end date and no figures: with no matches of its own here, none could be finished. @param  array<string, mixed>  $event */
    private function statementRow(array $event): void
    {
        DB::table('reconciliations')->insert([
            'account_id' => $this->accountId($event['account']), 'end_date' => $event['end_date'], 'closing_minor' => 0, 'book_minor' => 0, 'outstanding_minor' => 0, 'straddling_minor' => 0,
            'bank_line_count' => 0, 'outstanding_count' => 0, 'straddling_count' => 0, 'last_entry_id' => (int) DB::table('ledger_entries')->max('id'), 'last_match_id' => 0,
            'request_key' => md5($event['key']), 'finished_at' => now(), 'finished_by' => 1,
        ]);
    }

    /** The match's row, with its bank lines only: what taking an import off asks. @param  array<string, mixed>  $event */
    private function match(array $event): void
    {
        $match = DB::table('bank_matches')->insertGetId(['account_id' => $this->accountId($event['account'] ?? '1010'), 'made' => 'matched', 'request_key' => md5($event['key']), 'matched_at' => now(), 'matched_by' => 1]);

        foreach ($event['bank_lines'] ?? [] as $line) {
            $id = array_values(array_filter($this->expected['bank_lines'], static fn (array $row): bool => [$row['import'], $row['line']] === [$line['import'], $line['line']]))[0]['id'];
            $row = BankLine::query()->findOrFail($id);
            DB::table('bank_match_lines')->insert(['bank_match_id' => $match, 'bank_line_id' => $row->id, 'amount_minor' => $row->amount_minor]);
        }
    }

    /**
     * Give a file as the fixture says, checking what is asked on the way.
     *
     * @param  array<string, mixed>  $form
     * @param  bool|null  $accountAsked  null not to check
     */
    private function read(array $form, ?bool $accountAsked = null, ?bool $signsAsked = null): ImportPreview
    {
        $service = app(BankImports::class);
        $id = $service->offer($this->accountId($form['account']), $form['file'] ?? 'made.csv', $this->bytes($form['file']))->id;
        $asks = $service->preview($id, new ImportChoices(columns: $this->answers($form)))->read->asks;

        if ($accountAsked !== null) {
            $this->assertSame($accountAsked, in_array(ReadStatement::CONFIRM, $asks, true), "{$form['key']}: the account");
        }

        if ($signsAsked !== null) {
            $this->assertSame($signsAsked, in_array(ReadStatement::SIGNS, $asks, true), "{$form['key']}: the signs");
        }

        if (($form['account_confirmed'] ?? null) === true) {
            $service->confirmAccount($id, $this->choices($form));
        }

        return $service->preview($id, $this->choices($form), new ImportTicks($form['unticked'] ?? []));
    }

    /** @param array<string, mixed> $reading */
    private function sideReading(array $reading): void
    {
        $expected = $this->expected['side_readings'][$reading['key']];
        $before = DB::table('bank_imports')->count();
        $service = app(BankImports::class);
        $preview = $this->read($reading, $expected['account_asked'], $expected['signs_asked']);

        $this->assertSame($expected['counts'], self::words($preview->counts), $reading['key']);
        $this->assertSame($expected['lines'], count($preview->lines));
        $this->assertSame($expected['each_line'], array_map(static fn (SortedLine $line): array => [
            'line' => $line->line->number, 'date' => $line->line->date, 'amount' => $line->line->amountMinor,
            'group' => in_array($line->line->number, $reading['unticked'], true) ? 'left_out_by_the_person' : $line->group->value,
            'like_bank_lines' => $line->like, 'flag' => $line->flag,
        ], $preview->lines), $reading['key']);

        // On a copy, put aside after: what comes in is what the page said, and what comes in is here the next time.
        DB::beginTransaction();
        $id = (string) $preview->file?->id;
        $result = $service->import($id, $this->choices($reading), new ImportTicks($reading['unticked']), md5($reading['key']));
        $this->assertSame($expected['counts'], self::words($result->counts));
        $this->assertSame($expected['counts']['new'] === 0, $result->import === null, 'nothing new writes no row (R5)');

        if (($later = $expected['brought_in_later']) !== null) {
            $this->assertSame($later['brought_in_first'], $result->import?->lines()->count());
            $second = $service->import($this->offered($reading), $this->choices($reading), new ImportTicks, md5('second'));
            $this->assertSame([$later['counts'], $later['brought_in_then']], [self::words($second->counts), $second->import?->lines()->count()]);
            $third = $service->import($this->offered($reading), $this->choices($reading), new ImportTicks, md5('third'));
            $this->assertSame([$later['given_once_more'], null], [self::words($third->counts), $third->import]);
        }

        DB::rollBack();
        $this->assertSame($before, DB::table('bank_imports')->count());
        $this->putAwayWhatWaits();
    }

    /** @param array<string, mixed> $attempt */
    private function attempt(array $attempt): void
    {
        $service = app(BankImports::class);
        $removals = array_column(array_filter($this->bank['events'], static fn (array $event): bool => $event['type'] === 'import_removal'), 'import', 'key');
        $ofAnImport = $attempt['action'] === 'repeat' ? isset($this->forms[$attempt['of']]) || isset($removals[$attempt['of']]) : in_array($attempt['action'], ['import', 'import_removal', 'typed_lines'], true);

        if (! $ofAnImport) {
            return;
        }

        $this->tried[] = $attempt['key'];
        $before = $this->digestOfTheBank();
        $refused = null;
        $counts = null;

        try {
            switch ($attempt['action']) {
                case 'repeat':
                    if (isset($removals[$attempt['of']])) {
                        $service->takeOff($this->imports[$removals[$attempt['of']]], null);
                        break;
                    }

                    [$id, $choices] = $this->forms[$attempt['of']];
                    $this->assertSame($this->imports[$attempt['of']], $service->import($id, $choices, new ImportTicks, md5($attempt['of']))->import?->id);
                    break;
                case 'import_removal':
                    $service->takeOff($this->imports[$attempt['import_removal']['import']], $attempt['import_removal']['reason']);
                    break;
                case 'typed_lines':
                    $service->type($this->accountId($attempt['typed_lines']['account']), $this->typed($attempt['typed_lines']['lines']), new ImportTicks, md5($attempt['key']));
                    break;
                default:
                    $form = $attempt['import'] + ['key' => $attempt['key']];
                    $this->read($form);
                    $result = $service->import($this->filesWaiting()[0], $this->choices($form), new ImportTicks, md5($attempt['key']));
                    $this->assertNull($result->import);
                    $counts = self::words($result->counts);
            }
        } catch (Refused $refusal) {
            $refused = $refusal;
        }

        $expected = array_column($this->expected['not_posted'], null, 'key')[$attempt['key']];
        $this->assertSame($attempt['refused_because'], $refused?->reasons() ?? [], $attempt['key']);
        $this->assertSame($expected['counts'], $counts, $attempt['key']);

        if ($expected['file_line'] !== null) {
            $this->assertStringContainsString("Line {$expected['file_line']} of the file has an amount that can't be read: \"12.345\".", (string) $refused?->getMessage());
        }

        $this->assertSame($before, $this->digestOfTheBank(), "{$attempt['key']} changes nothing");
        $this->assertSame([], $this->filesWaiting(), "{$attempt['key']} leaves no file waiting");
    }

    private function assertTheRowsAreTheFixtures(): void
    {
        $this->assertSame($this->expected['imports'], BankImport::query()->with(['account', 'removal'])->orderBy('id')->get()->map(fn (BankImport $import): array => [
            'id' => $import->id, 'key' => array_search($import->id, $this->imports, true), 'account' => $import->account->code, 'format' => $import->format,
            'file' => $import->file_name, 'size' => $import->size_bytes, 'sha256' => $import->sha256, 'first_date' => $import->first_date, 'last_date' => $import->last_date,
            'bank_balance' => $import->bank_balance_minor, 'bank_balance_date' => $import->bank_balance_date, 'lines' => $import->file_lines, 'counts' => $this->countsOf($import),
            'done_on' => $import->imported_at->format('Y-m-d'),
            'taken_off' => $import->removal === null ? null : array_column($this->expected['imports'], 'taken_off', 'id')[$import->id],
        ])->all());

        $columns = ['id' => 0, 'import' => 0, 'account' => 0, 'date' => 0, 'amount' => 0, 'description' => 0, 'memo' => 0, 'check_number' => 0, 'fitid' => 0, 'identity' => 0, 'ordinal' => 0, 'flag' => 0, 'counts' => 0];
        $this->assertSame(
            array_map(static fn (array $line): array => array_intersect_key($line, $columns), $this->expected['bank_lines']),
            BankLine::query()->with(['account', 'import.removal'])->orderBy('id')->get()->map(fn (BankLine $line): array => [
                'id' => $line->id, 'import' => array_search($line->bank_import_id, $this->imports, true), 'account' => $line->account->code, 'date' => $line->line_date, 'amount' => $line->amount_minor,
                'description' => $line->description, 'memo' => $line->memo, 'check_number' => $line->check_number, 'fitid' => $line->fitid, 'identity' => $line->identity,
                'ordinal' => $line->ordinal, 'flag' => $line->flag, 'counts' => $line->import->removal === null,
            ])->all(),
        );

        // What is kept of each account. The fixture's key is a plain digest; Books' is keyed (R24), so only its being there is compared.
        foreach ($this->expected['bank_accounts'] as $kept) {
            $row = BankAccount::query()->where('account_id', $this->accountId(substr($kept['account'], 0, 4)))->first();
            $this->assertSame([$kept['last_four'], $kept['file_key'] !== null], [$row?->last_four, $row?->file_key !== null], $kept['account']);
            $this->assertNotSame($kept['file_key'] ?? '', $row?->file_key);
            $this->assertEquals($kept['csv_answers'] === null ? null : $this->answersOf($kept['csv_answers'], $row?->csv_answers['headings'] ?? []), $row?->csv_answers === null ? null : CsvAnswers::fromArray($row->csv_answers), $kept['account']);
        }
    }

    /** A stored file, or the one over 5 MB, which is made here. */
    private function bytes(?string $file): string
    {
        $folder = base_path('tests/Support/LarkspurBank/files/');

        if ($file !== null) {
            return (string) file_get_contents($folder.$file);
        }

        $text = (string) file_get_contents($folder.'checking-aug-a.csv');
        $last = "08/12/2027,NORTHGATE PARKING,,-7.50,4071.21\n";

        return substr($text.str_repeat($last, intdiv(5242881, strlen($last)) + 1), 0, 5242881);
    }

    /** @param array<string, mixed> $form */
    private function offered(array $form): string
    {
        return app(BankImports::class)->offer($this->accountId($form['account']), $form['file'], $this->bytes($form['file']))->id;
    }

    private function putAwayWhatWaits(): void
    {
        foreach ($this->filesWaiting() as $id) {
            app(BankImports::class)->cancel($id);
        }
    }

    /** @return array<string, int> the six counts by the fixture's names */
    private static function words(ImportCounts $counts): array
    {
        return [
            'new' => $counts->new, 'already_here' => $counts->alreadyHere, 'looks_alike' => $counts->looksAlike,
            'before_the_start' => $counts->beforeStart, 'in_a_reconciled_statement' => $counts->reconciled, 'left_out_by_the_person' => $counts->leftOut,
        ];
    }
}
