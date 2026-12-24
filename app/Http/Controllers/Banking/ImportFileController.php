<?php

namespace App\Http\Controllers\Banking;

use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\Csv\CsvReading;
use App\Banking\AccountsAtTheBank;
use App\Banking\BankImports;
use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\ImportChoices;
use App\Banking\ImportPreview;
use App\Banking\ReadStatement;
use App\Http\Banking\BankPages;
use App\Http\Banking\ImportCheck;
use App\Http\Banking\ImportForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ReceiptUploads;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A statement file, from choosing it to what came in (the bank import plan's
 * sections B to D; mockups/books-0.9, "A statement file"). The file is read
 * when it is chosen, then waits, encrypted, in the data folder
 * (App\Banking\WaitingFiles) while its pages ask what it needs: which account
 * in it, how the dates are written, which column is which, how purchases are
 * written, whether it is this account; and last the check page. The answers
 * travel in the forms (App\Http\Banking\ImportForm). Importing, cancelling, a
 * refusal of the file, or a day's wait removes it.
 *
 * Every rule is App\Banking\BankImports'. Reading again on every step costs
 * little beside what it saves: no page is ever drawn from an answer that is
 * not the file's.
 */
class ImportFileController extends Controller
{
    public const NOTHING_KEPT = 'Nothing was brought in and nothing of the file is kept.';

    public function __construct(
        private readonly BankImports $imports,
        private readonly BankStartReading $starts,
        private readonly BankLineReading $reading,
    ) {}

    public function choose(Request $request): Response
    {
        $account = $request->query('account');

        return $this->choosing(is_string($account) ? $account : '', new Problems);
    }

    /** The file, chosen: read, and kept to wait only when it can be. */
    public function offer(Request $request): Response|RedirectResponse
    {
        $problems = new Problems;
        $account = is_string($request->input('account')) && ctype_digit($request->input('account')) ? $request->input('account') : '';
        [$files, $failed] = ReceiptUploads::read($request, 'file');

        if ($account === '') {
            $problems->add('Choose the account the file is for.', 'i-account');
        }

        foreach ($failed as $sentence) {
            $problems->add($sentence, 'i-file');
        }

        if ($files === [] && $failed === []) {
            $problems->add('Choose a statement file.', 'i-file');
        }

        if ($problems->any()) {
            return $this->choosing($account, $problems, 422);
        }

        $file = $files[0];

        try {
            $waiting = $this->imports->offer((int) $account, $file['name'], $file['bytes']);
        } catch (Refused $refused) {
            return $this->notRead(BankImports::tidyName($file['name']), $account, $refused->refusals());
        }

        return redirect()->route('bank.import.step', $waiting->id);
    }

    /** Where the file stands, with nothing answered yet but what is kept for the account. */
    public function step(string $file): Response
    {
        return $this->next($file, ImportForm::blank(), '', 404);
    }

    /** A step's answers, sent. */
    public function answer(Request $request, string $file): Response|RedirectResponse
    {
        $form = ImportForm::fromRequest($request);
        $action = is_string($request->input('action')) ? $request->input('action') : '';

        return match ($action) {
            'cancel', 'back', 'leave' => $this->putAway($file, $action),
            'import' => $this->import($file, $form),
            'signs' => $this->next($file, $form->askingSigns(), ''),
            default => $this->next($file, $form, $action),
        };
    }

    /**
     * The next page the file needs. Its first reading, by what is kept for the account, says which columns there are to
     * choose from; the second is by the person's answers.
     */
    private function next(string $file, ImportForm $form, string $action, int $gone = 422, ?Problems $problems = null): Response
    {
        $problems ??= new Problems;

        try {
            $preview = $this->imports->preview($file, new ImportChoices($form->which));
            $csv = $preview->read->csv;
            $answers = null;

            if ($csv !== null) {
                if ($form->columns === null && $form->order === '' && in_array(CsvReading::DATE_ORDER, $csv->asks, true)) {
                    return $this->dates($preview, $form, $csv, $action === 'dates');
                }

                $wrong = new Problems;
                $answers = $form->answers($csv, $wrong);
                $read = $answers === null ? null : $this->imports->preview($file, $form->choices($answers));

                if (! $form->checked || $answers === null) {
                    return $this->columns($read ?? $preview, $form, $csv, $read, $form->columns === null ? $problems : $wrong);
                }

                $preview = $read ?? $preview;
            } else {
                $preview = $this->imports->preview($file, $form->choices(null));
            }

            if ($action === 'confirm' && in_array(ReadStatement::CONFIRM, $preview->read->asks, true)) {
                $this->imports->confirmAccount($file, $form->choices($answers));
                $preview = $this->imports->preview($file, $form->choices($answers));
            }
        } catch (Refused $refused) {
            return $this->refused($file, $refused->refusals(), $gone);
        }

        return match ($preview->read->asks[0] ?? null) {
            ReadStatement::ACCOUNT => $this->page('account', $preview, $form, ['accounts' => $preview->read->accounts], $action === 'account' ? (new Problems)->add('Choose one of the file\'s accounts.', 'w-account', anchor: 'w-first') : $problems),
            ReadStatement::SIGNS => $this->page('signs', $preview, $form, ['lines' => $preview->read->firstLines], $action === 'purchases' ? (new Problems)->add('Choose how a purchase is written.', 'g-signs', anchor: 'g-plus') : $problems),
            ReadStatement::CONFIRM => $this->page('confirm', $preview, $form, [], $problems),
            default => $this->check($preview, $form, $problems),
        };
    }

    private function import(string $file, ImportForm $form): Response|RedirectResponse
    {
        $gone = false;
        $answers = null;

        try {
            $preview = $this->imports->preview($file, new ImportChoices($form->which));
            $answers = $preview->read->csv === null ? null : $form->answers($preview->read->csv, new Problems);

            if ($preview->read->csv !== null && ($answers === null || ! $form->checked)) {
                return $this->next($file, $form, '');
            }
        } catch (Refused $refused) {
            // The same form may have been sent twice: then its first import is the answer, below.
            $gone = true;
        }

        if (! $gone && ! $form->whole) {
            return $this->next($file, $form, '', problems: (new Problems)->add('This page\'s form did not arrive whole, so nothing was brought in: the server takes fewer fields than it holds (PHP\'s max_input_vars). Raise that limit, or bring in a shorter span of days.'));
        }

        try {
            $result = $this->imports->import($file, $form->choices($answers), $form->ticks(), $form->key);
        } catch (Refused $refused) {
            $reasons = array_column($refused->refusals(), 'reason');

            // A tick that no longer holds: the file still waits, and its page is drawn anew as things are now.
            if (array_diff($reasons, [Reasons::IMPORT_CHANGED, Reasons::DATE_IN_RECONCILED_STATEMENT, Reasons::BEFORE_BANK_START, Reasons::FILE_NEEDS_ANSWERS]) === []) {
                $problems = new Problems;

                foreach (array_unique(array_map(static fn (Refusal $refusal): string => $refusal->sentence, $refused->refusals())) as $sentence) {
                    $problems->add($sentence);
                }

                return $this->next($file, $form, '', problems: $problems);
            }

            return $this->refused($file, $refused->refusals(), 422);
        }

        if ($result->import === null) {
            return redirect()->route('bank.imports')->with('bank_news', 'No line was ticked, so nothing was brought in, and the file is not kept.');
        }

        return redirect()->route('bank.imports.show', $result->import)->with('bank_import', $result->import->wasRecentlyCreated ? 'done' : 'again');
    }

    private function putAway(string $file, string $action): RedirectResponse
    {
        $account = null;

        try {
            $account = $this->imports->preview($file)->file?->accountId;
        } catch (Refused) {
            // Gone already, or not to be read any more: nothing is left to put away.
        }

        $this->imports->cancel($file);

        return match (true) {
            $action === 'leave' => redirect()->route('bank.imports')->with('bank_news', 'Every line was left out. Nothing was brought in, and the file is not kept.'),
            $action === 'back' && $account !== null => redirect()->route('bank.account', $account),
            default => redirect()->route('bank.import', $account === null ? [] : ['account' => $account])->with('bank_news', 'The file was put away. Nothing was brought in.'),
        };
    }

    private function dates(ImportPreview $preview, ImportForm $form, CsvReading $csv, bool $unanswered): Response
    {
        $column = array_search($csv->columns->date, $csv->columns->headings, true);
        $written = (string) (current($csv->firstRows)[$column] ?? '');
        $orders = [];

        foreach ($csv->dateFormats as $format) {
            $data = ['date_format' => $format->value] + $csv->columns->toArray();
            $answers = CsvAnswers::fromArray($data);
            $span = $answers->isComplete()
                ? (new ImportCheck($this->imports->preview((string) $preview->file?->id, new ImportChoices(columns: $answers, signsTurned: false)), $this->account($preview)))->span()
                : null;
            $orders[] = ['value' => $format->value, 'words' => ImportForm::FORMATS[$format->value], 'date' => $format->read($written), 'span' => $span];
        }

        return $this->page('dates', $preview, $form, ['written' => $written, 'orders' => $orders, 'csv' => $csv],
            $unanswered ? (new Problems)->add('Choose how the dates are written.', 'd-order', anchor: 'd-first') : new Problems);
    }

    /** The columns page: with what the lines are read by, as far as they can be. */
    private function columns(ImportPreview $preview, ImportForm $form, CsvReading $csv, ?ImportPreview $read, Problems $problems): Response
    {
        return $this->page('columns', $preview, $form, [
            'csv' => $csv,
            'chosen' => $form->shownColumns($csv),
            'lines' => $read === null ? [] : $read->read->firstLines,
            'signsKnown' => ! $preview->read->signsInDoubt,
        ], $problems);
    }

    private function check(ImportPreview $preview, ImportForm $form, Problems $problems): Response
    {
        $account = $this->account($preview);
        $start = $this->starts->standing($account->id);

        return $this->page('check', $preview, $form, [
            'check' => new ImportCheck($preview, $account),
            'startDate' => $start === null ? '' : Dates::plain($start->start_date),
            'reconciledThrough' => $this->reading->reconciledThrough($account->id),
        ], $problems);
    }

    /** @param array<string, mixed> $data */
    private function page(string $view, ImportPreview $preview, ImportForm $form, array $data, Problems $problems): Response
    {
        return response()->view("bank.import.{$view}", [
            'account' => $this->account($preview), 'file' => $preview->file, 'read' => $preview->read, 'form' => $form, 'problems' => $problems, ...$data,
        ], $problems->any() ? 422 : 200);
    }

    private function account(ImportPreview $preview): LedgerAccount
    {
        return LedgerAccount::query()->findOrFail($preview->file?->accountId);
    }

    /** @param list<Refusal> $refusals of a file that waited: it does no longer */
    private function refused(string $file, array $refusals, int $gone): Response
    {
        if (in_array(Reasons::FILE_NOT_WAITING, array_column($refusals, 'reason'), true)) {
            return $this->choosing('', (new Problems)->add($refusals[0]->sentence, 'i-file'), $gone, 'Choose the file again.');
        }

        $this->imports->cancel($file);

        return $this->notRead('The file', '', $refusals);
    }

    /** @param list<Refusal> $refusals */
    private function notRead(string $name, string $account, array $refusals): Response
    {
        $problems = new Problems;

        foreach ($refusals as $refusal) {
            $problems->add($refusal->sentence, in_array($refusal->reason, [Reasons::ACCOUNT_NOT_MONEY, Reasons::NO_BANK_START], true) ? 'i-account' : 'i-file');
        }

        return $this->choosing($account, $problems->add(self::NOTHING_KEPT), 422, "{$name} wasn't read.");
    }

    private function choosing(string $account, Problems $problems, int $code = 200, string $title = 'The file wasn\'t read.'): Response
    {
        return response()->view('bank.import.choose', [
            'accounts' => array_values(array_map(static fn (array $row): LedgerAccount => $row['account'], array_filter(app(AccountsAtTheBank::class)->all(), static fn (array $row): bool => $row['start'] !== null))),
            'chosen' => $account, 'problems' => $problems, 'title' => $title, 'limits' => BankPages::limits(),
        ], $code);
    }
}
