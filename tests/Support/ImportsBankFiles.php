<?php

namespace Tests\Support;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\DateFormat;
use App\Banking\BankImports;
use App\Banking\ImportChoices;
use App\Banking\ImportPreview;
use App\Banking\ImportResult;
use App\Banking\ImportTicks;
use App\Banking\LineGroup;
use App\Banking\ReadStatement;
use App\Banking\SortedLine;
use App\Models\BankImport;
use App\Models\BankLine;
use Illuminate\Support\Facades\DB;

/**
 * Short ways to make a statement file, to take it through the steps of an
 * import (App\Banking\BankImports), and to write rows of the matches and
 * statements the import asks about. Real matches: MatchesBankLines.
 */
trait ImportsBankFiles
{
    use GivesBankStarts;

    /** The CSV files' answers here: dates month first, one amount column. */
    protected function columns(array $headings = ['Date', 'Description', 'Check No.', 'Amount']): CsvAnswers
    {
        return new CsvAnswers($headings, true, 'Date', DateFormat::MonthDayYear, 'Description', 'Amount', null, null, '.', checkNumber: in_array('Check No.', $headings, true) ? 'Check No.' : null);
    }

    /**
     * A CSV statement, month first.
     *
     * @param  list<array{0: string, 1: int, 2: string, 3?: string}>  $lines  date (YYYY-MM-DD), cents, words, check number
     */
    protected function csvFile(array $lines): string
    {
        $text = "Date,Description,Check No.,Amount\n";

        foreach ($lines as $line) {
            [$year, $month, $day] = explode('-', $line[0]);
            $text .= sprintf("%s/%s/%s,\"%s\",%s,%s\n", $month, $day, $year, $line[2], $line[3] ?? '', self::decimal($line[1]));
        }

        return $text;
    }

    /**
     * One account's statement as OFX carries it.
     *
     * @param  list<array{0: string, 1: int, 2: string, 3: string, 4?: string}>  $lines  date, cents, words, the bank's id, more tags
     * @param  array{number?: string, card?: bool, currency?: string, balance?: int, balance_date?: string, type?: string}  $of
     */
    protected function ofxStatement(array $lines, array $of = []): string
    {
        $card = $of['card'] ?? false;
        $number = $of['number'] ?? ($card ? '9900110022332216' : '5500124410');
        $from = $card ? "<CCACCTFROM><ACCTID>{$number}</ACCTID></CCACCTFROM>" : "<BANKACCTFROM><BANKID>990000017</BANKID><ACCTID>{$number}</ACCTID><ACCTTYPE>".($of['type'] ?? 'CHECKING').'</ACCTTYPE></BANKACCTFROM>';
        $rows = '';

        foreach ($lines as $line) {
            $rows .= sprintf('<STMTTRN><TRNTYPE>%s</TRNTYPE><DTPOSTED>%s</DTPOSTED><TRNAMT>%s</TRNAMT><FITID>%s</FITID>%s<NAME>%s</NAME></STMTTRN>', $line[1] < 0 ? 'DEBIT' : 'CREDIT', str_replace('-', '', $line[0]), self::decimal($line[1]), $line[3], $line[4] ?? '', $line[2])."\n";
        }

        $balance = isset($of['balance']) ? sprintf('<LEDGERBAL><BALAMT>%s</BALAMT><DTASOF>%s</DTASOF></LEDGERBAL>', self::decimal($of['balance']), str_replace('-', '', $of['balance_date'] ?? '2027-05-10')) : '';
        $inside = '<CURDEF>'.($of['currency'] ?? 'USD')."</CURDEF>{$from}<BANKTRANLIST>{$rows}</BANKTRANLIST>{$balance}";
        $status = '<TRNUID>1</TRNUID><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS>';

        return $card
            ? "<CREDITCARDMSGSRSV1><CCSTMTTRNRS>{$status}<CCSTMTRS>{$inside}</CCSTMTRS></CCSTMTTRNRS></CREDITCARDMSGSRSV1>"
            : "<BANKMSGSRSV1><STMTTRNRS>{$status}<STMTRS>{$inside}</STMTRS></STMTTRNRS></BANKMSGSRSV1>";
    }

    protected function ofxFile(string ...$statements): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?>'."\n".'<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>'."\n"
            .'<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS><DTSERVER>20270510120000</DTSERVER><LANGUAGE>ENG</LANGUAGE></SONRS></SIGNONMSGSRSV1>'
            .implode('', $statements).'</OFX>';
    }

    /** Give the file, say yes to the account it names when that is asked, and bring it in. */
    protected function importFile(string $code, string $bytes, ?string $key = null, ?ImportChoices $choices = null, ImportTicks $ticks = new ImportTicks, string $name = 'statement.csv'): ImportResult
    {
        [$waiting, $choices] = $this->giveFile($code, $bytes, $choices, $name);

        return app(BankImports::class)->import($waiting, $choices, $ticks, md5($key ?? 'import '.random_int(0, PHP_INT_MAX)));
    }

    /** What the file would do, and then it is put away. */
    protected function lookAtFile(string $code, string $bytes, ?ImportChoices $choices = null, ImportTicks $ticks = new ImportTicks): ImportPreview
    {
        [$waiting, $choices] = $this->giveFile($code, $bytes, $choices);
        $preview = app(BankImports::class)->preview($waiting, $choices, $ticks);
        app(BankImports::class)->cancel($waiting);

        return $preview;
    }

    /** @return array{0: string, 1: ImportChoices} */
    private function giveFile(string $code, string $bytes, ?ImportChoices $choices, string $name = 'statement.csv'): array
    {
        $service = app(BankImports::class);
        $waiting = $service->offer($this->accountId($code), $name, $bytes)->id;
        $choices ??= new ImportChoices(columns: str_starts_with($bytes, 'Date,Description,Check No.,Amount'."\n") ? $this->columns() : null);

        if (in_array(ReadStatement::CONFIRM, $service->preview($waiting, $choices)->read->asks, true)) {
            $service->confirmAccount($waiting, $choices);
        }

        return [$waiting, $choices];
    }

    /** @return list<string> each line's group, in the file's order */
    protected function groupsOf(ImportPreview $preview): array
    {
        return array_map(static fn (SortedLine $line): string => $line->group->value, $preview->lines);
    }

    /** Rows of a match that holds one bank line and nothing else, or of one taken off again: all that an import asks about. */
    protected function matchRow(BankLine $line, bool $takenOff = false): int
    {
        $match = DB::table('bank_matches')->insertGetId([
            'account_id' => $line->account_id, 'made' => 'matched', 'request_key' => bin2hex(random_bytes(16)), 'matched_at' => now(), 'matched_by' => 1,
        ]);
        DB::table('bank_match_lines')->insert(['bank_match_id' => $match, 'bank_line_id' => $line->id, 'amount_minor' => $line->amount_minor]);

        if ($takenOff) {
            DB::table('bank_match_removals')->insert(['bank_match_id' => $match, 'removed_at' => now(), 'removed_by' => 1]);
        }

        return $match;
    }

    /** A finished statement, as step 12's service will write it, or undone again. */
    protected function statementRow(string $code, string $end, bool $undone = false, int $lastMatch = 0): int
    {
        $statement = DB::table('reconciliations')->insertGetId([
            'account_id' => $this->accountId($code), 'end_date' => $end, 'closing_minor' => 0, 'book_minor' => 0, 'outstanding_minor' => 0, 'straddling_minor' => 0,
            'bank_line_count' => 0, 'outstanding_count' => 0, 'straddling_count' => 0, 'last_entry_id' => (int) DB::table('ledger_entries')->max('id'), 'last_match_id' => $lastMatch,
            'request_key' => bin2hex(random_bytes(16)), 'finished_at' => now(), 'finished_by' => 1,
        ]);

        if ($undone) {
            DB::table('reconciliation_undos')->insert(['reconciliation_id' => $statement, 'undone_at' => now(), 'undone_by' => 1, 'reason' => 'Not yet']);
        }

        return $statement;
    }

    /** One digest of every row an import, a match, a void, or anything recorded from a bank line may write, and of the ledger. */
    protected function digestOfTheBank(): string
    {
        $rows = [$this->digestOfTheBooks()];

        foreach (['bank_accounts', 'bank_rules', 'bank_imports', 'bank_import_removals', 'bank_lines', 'bank_matches', 'bank_match_lines', 'bank_match_removals', 'deposits', 'deposit_lines', 'voids', 'customer_payments', 'applications', 'invoices', 'customer_refunds', 'refund_draws', 'expenses', 'expense_lines', 'transfers', 'receipts', 'contacts'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return hash('sha256', (string) json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> the files that wait, whoever gave them */
    protected function filesWaiting(): array
    {
        return array_values(array_diff(@scandir($this->dataDirectory().'/bank-import') ?: [], ['.', '..']));
    }

    /** @return array<string, int> */
    protected function countsOf(BankImport $import): array
    {
        return [
            LineGroup::New->value => $import->new_count, LineGroup::AlreadyHere->value => $import->already_here_count, LineGroup::LooksAlike->value => $import->looks_alike_count,
            LineGroup::BeforeStart->value => $import->before_start_count, LineGroup::Reconciled->value => $import->reconciled_count, 'left_out_by_the_person' => $import->left_out_count,
        ];
    }

    private static function decimal(int $minor): string
    {
        return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    }
}
