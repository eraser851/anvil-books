<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Http\Books\Choices;
use App\Http\Books\EntryForm;
use App\Http\Books\EntryWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use App\Opening\OpeningCsv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The opening balances, a tab of Accounts (mockups/books-0.6: opening-first,
 * opening-form, opening-unbalanced, opening-csv, opening-posted): what a start
 * date is, the form (with the totals, and, when the lines don't balance, the
 * choice to put the difference in opening balance equity, never made for the
 * person), a trial balance from a CSV file with its preview, and the posted
 * entry with how it is corrected. The rules are App\Opening's: one opening
 * entry; correcting it reverses it and enters it again while its date is open,
 * and once closed it is corrected with ordinary journal entries.
 *
 * The form has no draft of its own: the opening balances' service keeps none,
 * so "Save draft" is not offered.
 */
class OpeningController extends Controller
{
    /** The session key of the uploaded trial balance and its start date. */
    public const SESSION = 'books.opening_import';

    public function __construct(
        private readonly OpeningBalances $balances,
        private readonly EntryWords $words,
        private readonly FiscalYear $fiscalYear,
    ) {}

    public function index(): Response
    {
        $state = $this->balances->state();

        if ($state['entry'] === null) {
            return response()->view('books.opening.first', ['yearStart' => $this->yearStart()]);
        }

        /** @var LedgerEntry $entry */
        $entry = $state['entry']->load(['lines.account', 'lines.contact']);

        return response()->view('books.opening.posted', [
            'entry' => $entry,
            'state' => $state,
            'closedThrough' => $this->words->closedThrough(),
        ]);
    }

    public function form(): Response|RedirectResponse
    {
        $state = $this->balances->state();

        if ($state['entry'] !== null && ! $state['correctable']) {
            return redirect()->route('opening');
        }

        if ($state['entry'] !== null) {
            $entry = $state['entry']->load('lines');
            $rows = $entry->lines->map(static function ($line): array {
                $amount = $line->amount();

                return ['account' => (string) $line->account_id, 'debit' => $amount->isPositive() ? $amount->plain() : '', 'credit' => $amount->isNegative() ? $amount->plain() : '', 'contact' => $line->contact_id === null ? '' : (string) $line->contact_id, 'memo' => (string) $line->memo];
            })->all();
            $form = new EntryForm((string) $state['start_date'], 'Opening balances, corrected', $rows);
        } else {
            $form = new EntryForm($this->yearStart(), 'Opening balances', EntryForm::blank()->rows);
        }

        return $this->page($form, new Problems, 'fix', $state['entry'] !== null);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $state = $this->balances->state();
        $correcting = $state['entry'] !== null;

        if ($correcting && ! $state['correctable']) {
            return redirect()->route('opening');
        }

        $form = EntryForm::fromRequest($request);
        $choice = $request->input('difference') === 'obe' ? 'obe' : 'fix';

        if ($request->filled('remove')) {
            return $this->page($form->withoutRow((int) $request->input('remove')), new Problems, $choice, $correcting);
        }

        $action = (string) $request->input('action', 'post');

        if ($action === 'add' || $action === 'totals') {
            return $this->page($action === 'add' ? $form->withRow() : $form, new Problems, $choice, $correcting);
        }

        $form = $form->compacted();
        $problems = new Problems;
        $lines = $form->lines($problems);

        if ($form->date === '') {
            $problems->add('Enter the start date.', 'entry-date');
        }

        if ($lines === null || $problems->any()) {
            return $this->page($form, $problems, $choice, $correcting, 422);
        }

        $inputs = array_map(static fn (array $line): LineInput => new LineInput($line['account_id'] ?? 0, $line['amount_minor'], $line['contact_id'], $line['memo']), $lines);
        $seen = $request->input('difference_seen');
        $equity = $choice === 'obe' && is_numeric($seen) ? Money::ofMinor((int) $seen) : null;
        $memo = $form->memo === '' ? 'Opening balances' : $form->memo;

        try {
            $entry = $correcting
                ? $this->balances->correct($form->date, $inputs, $memo, $equity)
                : $this->balances->enter($form->date, $inputs, $memo, $equity);
        } catch (Refused $refused) {
            return $this->page($form, $this->refusals($refused, $form), $choice, $correcting, 422);
        }

        return redirect()->route('opening')->with('status', $correcting ? "The opening entry is corrected: {$entry->number}." : "The opening entry is posted: {$entry->number}.");
    }

    public function importForm(): Response|RedirectResponse
    {
        if ($this->balances->state()['entry'] !== null) {
            return redirect()->route('opening');
        }

        return response()->view('books.opening.import', ['read' => null, 'date' => $this->yearStart(), 'problems' => new Problems, 'sample' => null]);
    }

    public function preview(Request $request, OpeningCsv $csv): Response|RedirectResponse
    {
        if ($this->balances->state()['entry'] !== null) {
            return redirect()->route('opening');
        }

        $date = trim((string) $request->input('date', ''));
        $file = $request->file('file');
        $problems = new Problems;

        if ($file === null || ! $file->isValid()) {
            $problems->add('Choose a CSV file to upload.', 'ob-file');
        } elseif ($file->getSize() > ChartImportController::MOST_BYTES) {
            $problems->add('The file is larger than a trial balance can be (512 KB).', 'ob-file');
        }

        if (! Dates::isDate($date)) {
            $problems->add('Enter the start date.', 'ob-start');
        }

        if ($problems->any()) {
            return response()->view('books.opening.import', ['read' => null, 'date' => $date, 'problems' => $problems, 'sample' => null], 422);
        }

        $bytes = (string) file_get_contents($file->getRealPath());

        try {
            $read = $csv->preview($bytes);
        } catch (Refused $refused) {
            return response()->view('books.opening.import', ['read' => null, 'date' => $date, 'problems' => $problems->add($refused->getMessage(), 'ob-file'), 'sample' => null], 422);
        }

        $request->session()->put(self::SESSION, ['bytes' => base64_encode($bytes), 'date' => $date]);

        return response()->view('books.opening.import', ['read' => $read, 'date' => $date, 'problems' => $problems, 'sample' => $bytes], $read['preview']->isReady() ? 200 : 422);
    }

    public function confirm(Request $request, OpeningCsv $csv): Response|RedirectResponse
    {
        $kept = $request->session()->get(self::SESSION);

        if (! is_array($kept) || ! is_string($kept['bytes'] ?? null)) {
            return redirect()->route('opening.import');
        }

        $bytes = (string) base64_decode($kept['bytes'], true);
        $seen = $request->input('difference_seen');
        $equity = $request->input('difference') === 'obe' && is_numeric($seen) ? Money::ofMinor((int) $seen) : null;

        try {
            $entry = $csv->enter($bytes, (string) $kept['date'], 'Opening balances', $equity);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                $problems->add($refusal->sentence, null, null, null, null, $refusal->reason === Reasons::UNBALANCED ? 'obe-choice' : null);
            }

            return response()->view('books.opening.import', ['read' => $csv->preview($bytes), 'date' => (string) $kept['date'], 'problems' => $problems, 'sample' => $bytes], 422);
        }

        $request->session()->forget(self::SESSION);

        return redirect()->route('opening')->with('status', "The opening entry is posted: {$entry->number}.");
    }

    private function page(EntryForm $form, Problems $problems, string $choice, bool $correcting, int $code = 200): Response
    {
        $inputs = [];

        foreach ($form->rows as $row) {
            $probe = new Problems;
            $one = (new EntryForm('', '', [$row]))->lines($probe);

            if ($one !== null && ctype_digit($row['account'])) {
                $inputs[] = new LineInput((int) $row['account'], $one[0]['amount_minor']);
            }
        }

        return response()->view('books.opening.form', [
            'form' => $form,
            'problems' => $problems,
            'accounts' => Choices::accounts($form->accountIds()),
            'contacts' => Choices::contacts($form->contactIds()),
            'totals' => $this->balances->totals($inputs),
            'choice' => $choice,
            'correcting' => $correcting,
        ], $code);
    }

    /** What posting the opening entry refused, in the mockups' words. */
    private function refusals(Refused $refused, EntryForm $form): Problems
    {
        $problems = new Problems;
        $others = [];

        foreach ($refused->refusals() as $refusal) {
            if (in_array($refusal->reason, [Reasons::UNBALANCED, Reasons::DIFFERENCE_CHANGED, Reasons::NO_OPENING_BALANCE_EQUITY], true)) {
                $problems->add($refusal->sentence, null, null, null, null, 'obe-choice');
            } else {
                $others[] = $refusal;
            }
        }

        if ($others !== []) {
            $this->words->entry(new Refused($others), $form, $problems, 'opening entry');
        }

        return $problems;
    }

    /** The start of the fiscal year today is in: the usual start date. */
    private function yearStart(): string
    {
        return $this->fiscalYear->start($this->fiscalYear->of(Clock::date()));
    }
}
