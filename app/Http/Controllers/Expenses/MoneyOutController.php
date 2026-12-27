<?php

namespace App\Http\Controllers\Expenses;

use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\ReceiptUploads;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Expense;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the three forms for money out share: an expense, a vendor refund and a
 * sales tax payment. The form comes back with a line added or taken away or its
 * totals worked out; "Record" asks one question, drawn from what the service
 * says it would post; yes records it, once for each form. Whatever is refused
 * comes back as typed, each reason on its field.
 */
abstract class MoneyOutController extends Controller
{
    /** One of App\Models\Expense's kinds. */
    protected const KIND = Expense::KIND_EXPENSE;

    /** Whether the question takes receipts with it. */
    protected const TAKES_RECEIPTS = false;

    public function __construct(protected readonly Lock $lock) {}

    /**
     * @param  array<string, mixed>  $fields
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, notices?: list<string>}
     */
    abstract protected function preview(array $fields): array;

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused
     */
    abstract protected function write(array $fields, string $key): Expense;

    abstract protected function page(ExpenseForm $form, Problems $problems, int $code = 200): Response;

    /** The form as sent, with what the server fills in it. */
    protected function sent(Request $request): ExpenseForm
    {
        return ExpenseForm::fromRequest($request, static::KIND);
    }

    /**
     * The form, sent: a line added or taken away, its totals worked out, the question before it is recorded, back from
     * the question, or recorded.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = $this->sent($request);
        $action = $request->input('action');
        $problems = new Problems;

        if (is_string($request->input('remove')) && ctype_digit($request->input('remove'))) {
            return $this->page($form->withoutRow((int) $request->input('remove')), $problems);
        }

        if ($action === 'add') {
            if ($form->takesARow()) {
                return $this->page($form->withRow(), $problems);
            }

            $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));

            return $this->page($form, $problems, 422);
        }

        if ($request->input('step') === 'confirm') {
            return $this->record($request, $form);
        }

        return $action === 'record' ? $this->ask($form) : $this->page($form, $problems);
    }

    /**
     * The question before it is recorded, or the form with everything that is refused.
     *
     * @param  Problems|null  $receipts  why the files chosen with the question were not kept, when it is asked again
     */
    private function ask(ExpenseForm $form, ?Problems $receipts = null): Response
    {
        $problems = new Problems;
        $preview = $this->preview($form->fields($problems));

        if ($problems->any() || $preview['refusals'] !== []) {
            return $this->refused($form, $preview['refusals'], $problems);
        }

        return ExpenseQuestion::ask($form, $preview['lines'], $preview['notices'] ?? [], route((string) request()->route()?->getName()), static::TAKES_RECEIPTS, $receipts);
    }

    private function record(Request $request, ExpenseForm $form): Response|RedirectResponse
    {
        $problems = new Problems;
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->ask($form);
        }

        if (static::TAKES_RECEIPTS) {
            [$fields['receipts'], $failed] = ReceiptUploads::read($request, 'receipts');

            if ($failed !== []) {
                foreach ($failed as $sentence) {
                    $problems->add($sentence, ExpenseQuestion::FILES);
                }

                return $this->ask($form, $problems);
            }
        }

        try {
            $document = $this->write($fields, $form->key);
        } catch (Refused $refused) {
            $ofAFile = static fn (Refusal $refusal): bool => isset(ExpenseWords::RECEIPT[$refusal->reason]);
            $files = array_values(array_filter($refused->refusals(), $ofAFile));

            // Only the files are wrong: the question is asked again, with everything else as it was.
            if (count($files) === count($refused->refusals())) {
                ExpenseWords::receiptsRefused($files, $problems, ExpenseQuestion::FILES);

                return $this->ask($form, $problems);
            }

            return $this->refused($form, $refused->refusals(), $problems);
        }

        $entry = LedgerEntry::query()->find($document->entry_id, ['id', 'number']);

        return redirect()->route('expenses.show', $document)->with('news', [
            'done' => "{$document->label()} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $document->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(ExpenseForm $form, array $refusals, Problems $problems): Response
    {
        ExpenseWords::refused($refusals, $form, $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }
}
