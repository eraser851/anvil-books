<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillPaymentRuns;
use App\Bills\PayablesSettings;
use App\Bills\RunPayment;
use App\Http\Bills\RunForm;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillPayment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record bill payments": the bills of several vendors, one payment for each
 * vendor (mockups/books-0.11, BM285 to BM288 and BM317). The form ticks bills,
 * the question gives each payment its check number, and the run ends on a page
 * of its own that names every payment, and every vendor whose payment was
 * refused. Every rule is App\Bills\BillPaymentRuns'.
 *
 * The page a run ends on is kept in the session, with what was refused, so the
 * same answer sent again shows its first result and records nothing. Without
 * it (another day, another browser) the page is drawn from the payments the
 * run made, which are all that it left in the books.
 */
class BillPaymentRunsController extends Controller
{
    /** The session's name for the last run's result. */
    private const RESULT = 'bill_run';

    public function __construct(
        private readonly BillPaymentRuns $runs,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    public function create(): Response
    {
        $accounts = ExpenseChoices::moneyAccounts(ExpenseChoices::chart());

        return $this->page(RunForm::blank(Clock::date(), (string) ($accounts[0]['options'][0][0] ?? ''), RequestKeys::make()), new Problems);
    }

    /** The form or the question, sent: drawn again with its sums, the question, back to the bills as ticked, or recorded. */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = RunForm::fromRequest($request, Clock::date());

        if ($request->input('step') === 'confirm') {
            // The same answer again: what it did the first time.
            return $request->session()->get(self::RESULT.'.key') === $form->key
                ? redirect()->route('expenses.bills.payments.runs.show', $form->key)
                : $this->record($request, $form);
        }

        if ($request->input('step') === 'ask') {
            return $this->ask($form, true);
        }

        return $request->input('action') === 'record' ? $this->ask($form, false) : $this->page($form, new Problems);
    }

    /** What a run recorded, and what it did not. */
    public function show(Request $request, string $run): Response
    {
        $payments = $this->runs->recorded($run);
        $result = $request->session()->get(self::RESULT);
        $asked = is_array($result) && ($result['key'] ?? null) === $run ? $result['asked'] : null;
        abort_if($payments === [] && $asked === null, 404);
        $asked ??= array_map(static fn (BillPayment $payment): array => ['contact_id' => $payment->contact_id, 'reference' => null, 'refused' => [], 'bills' => [], 'amount' => 0] + ['vendor' => $payment->contact->name], $payments);
        $byVendor = array_column($payments, null, 'contact_id');
        $first = $payments[0] ?? null;
        $on = $first === null ? null : Dates::plain((string) $first->payment_date);

        return response()->view('expenses.bills.payments.run-done', [
            'rows' => array_map(static fn (array $of): array => $of + ['payment' => $byVendor[$of['contact_id']] ?? null], $asked),
            'payments' => $payments,
            'account' => $first?->account,
            'on' => $on,
            'holds' => $first === null ? null : (app(Balances::class)->asOf((string) $on)[$first->account_id] ?? null)?->minor() ?? 0,
        ]);
    }

    /**
     * "Record these 2 payments?", or the form with everything that is refused.
     *
     * @param  bool  $answer  whether it was asked before and is asked again, with what it showed
     */
    private function ask(RunForm $form, bool $answer): Response
    {
        $asked = $this->runs->preview($form->fields($answer));
        [$numbers, $others] = self::parted($asked);

        if ($others['refusals'] !== [] || array_filter(array_column($others['payments'], 'refusals')) !== []) {
            return $this->refused($form, $others);
        }

        $problems = new Problems;

        foreach ($numbers as $index => $refusal) {
            $problems->add("{$asked['payments'][$index]['contact']->name}: {$refusal->sentence}", "ck-{$index}", $refusal->sentence);
        }

        $chart = ExpenseChoices::chart();
        $payables = $chart->firstWhere('role', 'payables');

        return response()->view('expenses.bills.payments.run-question', [
            'form' => $form,
            'problems' => $problems,
            'payments' => $asked['payments'],
            'references' => array_map(static fn (array $of): string => $answer ? ($form->checks[$of['contact']->id] ?? '') : (string) $of['reference'], $asked['payments']),
            'account' => $chart[(int) $form->account],
            'payables' => $payables,
            'total' => $asked['total_minor'],
            'before' => (int) $asked['balance_before_minor'],
            'after' => (int) $asked['balance_after_minor'],
            'notices' => array_map(static fn (array $of): array => $of['notices'], $asked['payments']),
            'told' => self::told($asked['payments']),
            'lines' => [new LineInput((int) $form->account, -$asked['total_minor']), new LineInput((int) $payables?->id, $asked['total_minor'])],
            'posts' => array_merge(...array_map(static fn (array $of): array => [
                Settling::line((int) $form->account, $of['contact']->id, -$of['amount_minor']), Settling::line((int) $payables?->id, $of['contact']->id, $of['amount_minor']),
            ], $asked['payments'])),
        ], $problems->any() ? 422 : 200);
    }

    private function record(Request $request, RunForm $form): Response|RedirectResponse
    {
        $fields = $form->fields(true);
        $asked = $this->runs->preview($fields);

        // A number changed on the question may be too long, or have something odd about it that was not said yet: asked again.
        if ($asked['refusals'] === [] && (self::parted($asked)[0] !== [] || (self::allStand($asked) && self::told($asked['payments']) !== $form->told))) {
            return $this->ask($form, true);
        }

        try {
            $done = $this->runs->record($fields, $form->key);
        } catch (Refused $refused) {
            return $this->refused($form, ['refusals' => $refused->refusals(), 'payments' => []]);
        }

        $request->session()->put(self::RESULT, ['key' => $form->key, 'asked' => array_map(fn (RunPayment $of): array => $this->asked($of, $asked['payments'], $form), $done)]);

        return redirect()->route('expenses.bills.payments.runs.show', $form->key);
    }

    /**
     * What was asked for of a vendor and, when it was refused, why: what the result's page needs beside the payment.
     *
     * @param  list<array<string, mixed>>  $payments  BillPaymentRuns::preview()'s
     * @return array{contact_id: int, vendor: string, bills: list<int>, amount: int, reference: string, refused: list<string>}
     */
    private function asked(RunPayment $of, array $payments, RunForm $form): array
    {
        $asked = array_values(array_filter($payments, static fn (array $payment): bool => $payment['contact']->id === $of->contactId))[0];

        return [
            'contact_id' => $of->contactId, 'vendor' => $of->vendor, 'bills' => array_map(static fn (array $row): int => $row['bill']->id, $asked['bills']), 'amount' => $asked['amount_minor'],
            'reference' => $form->checks[$of->contactId] ?? '', 'refused' => array_values(array_unique(array_map(static fn (Refusal $refusal): string => $refusal->sentence, $of->refused?->refusals() ?? []))),
        ];
    }

    /** @param array{refusals: list<Refusal>, payments: list<array<string, mixed>>} $asked */
    private function refused(RunForm $form, array $asked): Response
    {
        $problems = new Problems;
        $open = Dates::isDate($form->date) ? $this->runs->openBills($form->date) : [];
        SettlementWords::runRefused($asked, $form, array_map(static fn (array $row): int => $row['bill']->id, $open), $problems, $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }

    /**
     * The numbers refused, by the payment's place; and the same run without them.
     *
     * @param  array{refusals: list<Refusal>, payments: list<array<string, mixed>>}  $asked
     * @return array{0: array<int, Refusal>, 1: array{refusals: list<Refusal>, payments: list<array<string, mixed>>}}
     */
    private static function parted(array $asked): array
    {
        $isNumber = static fn (Refusal $refusal): bool => $refusal->reason === Reasons::TOO_LONG;
        $numbers = [];

        foreach ($asked['payments'] as $index => $payment) {
            $of = array_values(array_filter($payment['refusals'], $isNumber));
            $asked['payments'][$index]['refusals'] = array_values(array_filter($payment['refusals'], static fn (Refusal $refusal): bool => ! $isNumber($refusal)));

            if ($of !== []) {
                $numbers[$index] = $of[0];
            }
        }

        return [$numbers, ['refusals' => $asked['refusals'], 'payments' => $asked['payments']]];
    }

    /** @param array{payments: list<array<string, mixed>>} $asked whether no payment of the run is refused */
    private static function allStand(array $asked): bool
    {
        return array_filter(array_column($asked['payments'], 'refusals')) === [];
    }

    /** A mark of what is pointed out about the payments, empty when nothing is. @param list<array<string, mixed>> $payments */
    private static function told(array $payments): string
    {
        $notices = array_column($payments, 'notices');

        return array_filter($notices) === [] ? '' : hash('sha256', (string) json_encode($notices));
    }

    private function page(RunForm $form, Problems $problems, int $code = 200): Response
    {
        $asked = $this->runs->preview($form->fields(false));
        $open = Dates::isDate($form->date) ? $this->runs->openBills($form->date) : [];
        $ticked = array_values(array_filter($open, static fn (array $row): bool => in_array($row['bill']->id, $form->ticked, true)));
        $total = array_sum(array_column($ticked, 'owed'));

        return response()->view('expenses.bills.payments.run', [
            'form' => $form,
            'problems' => $problems,
            'open' => $open,
            'ticked' => count($ticked),
            'vendors' => count(array_unique(array_map(static fn (array $row): int => $row['contact']->id, $ticked))),
            'total' => $total,
            'account' => $asked['balance_before_minor'] === null ? null : ExpenseChoices::chart()->get((int) $form->account),
            'before' => $asked['balance_before_minor'],
            'accounts' => ExpenseChoices::moneyAccounts(ExpenseChoices::chart()),
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
