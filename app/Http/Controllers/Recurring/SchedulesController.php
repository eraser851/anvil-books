<?php

namespace App\Http\Controllers\Recurring;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Bills\BillAccounts;
use App\Expenses\Vendors;
use App\History\Action;
use App\History\History;
use App\Http\Books\Choices;
use App\Http\Books\EntryForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Recurring\DuePage;
use App\Http\Recurring\PastRows;
use App\Http\Recurring\Repeats;
use App\Http\Recurring\ScheduleForm;
use App\Http\Recurring\ScheduleWords;
use App\Http\Sales\InvoiceForm;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Schedule;
use App\Recurring\OpenDates;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleForms;
use App\Recurring\Schedules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The schedules (mockups/books-0.12): the list, a schedule's page, a new one of
 * each kind, also filled from a document ("Repeat this"), its change and its
 * retiring. A schedule is a setting: saving one records nothing in the books,
 * so its form has no question, as an item's and an account's have none; retiring
 * one is final and asks. What is refused, and why, is App\Recurring\Schedules'.
 */
class SchedulesController extends Controller
{
    /** How many dates the form names. */
    private const AHEAD = 4;

    /** How many of its next dates a schedule's page names. */
    private const NEXT = 2;

    public function __construct(
        private readonly Schedules $schedules,
        private readonly ScheduleForms $forms,
        private readonly OpenDates $open,
        private readonly Vendors $vendors,
        private readonly SalesTaxRates $rates,
    ) {}

    public function index(Request $request): Response
    {
        if (! Schedule::query()->exists()) {
            return response()->view('recurring.empty', ['tab' => 'recurring.schedules']);
        }

        $today = Clock::date();
        $kind = is_string($request->query('kind')) && isset(ScheduleWords::KINDS[$request->query('kind')]) ? $request->query('kind') : '';
        $retired = $request->query('retired') === '1';
        $schedules = Schedule::query()->with(['contact', 'lines'])->orderBy('name')->orderBy('id')
            ->when($kind !== '', static fn ($query) => $query->where('kind', $kind))
            ->when(! $retired, static fn ($query) => $query->whereNull('retired_at'))
            ->get();

        return response()->view('recurring.schedules.index', [
            'kind' => $kind,
            'retired' => $retired,
            'rows' => $schedules->map(fn (Schedule $schedule): array => [
                'schedule' => $schedule,
                'next' => $schedule->isRetired() ? null : (OpenDates::after(ScheduleDates::of($schedule), $today, 1)[0] ?? null),
                'amount' => $this->forms->amount($schedule),
            ])->all(),
            'due' => DuePage::count(),
        ]);
    }

    /** The four empty forms: what "New schedule" opens. */
    public function kinds(): Response
    {
        return response()->view('recurring.schedules.new');
    }

    public function show(Schedule $schedule, PastRows $past): Response
    {
        $schedule->load(['lines.account', 'contact', 'account']);
        $history = History::of(Action::SUBJECT_SCHEDULE, $schedule->id)->whereIn('action', [Action::SCHEDULE_CREATED, Action::SCHEDULE_CHANGED, Action::SCHEDULE_RETIRED])->values();

        return response()->view('recurring.schedules.show', [
            'schedule' => $schedule,
            'amount' => $this->forms->amount($schedule),
            'dueNow' => $this->open->due($schedule),
            'next' => $schedule->isRetired() ? [] : OpenDates::after(ScheduleDates::of($schedule), Clock::date(), self::NEXT),
            'past' => $past->of($schedule),
            'history' => $history,
            'names' => DocumentPages::names([$schedule->created_by, ...$history->pluck('user_id')->all()]),
            'chart' => ExpenseChoices::chart(),
            'contacts' => Contact::query()->get()->keyBy('id'),
        ]);
    }

    /** An empty form of the kind, or one filled from a document (?from=, "Repeat this"). */
    public function create(Request $request, string $kind): Response
    {
        $from = is_string($request->query('from')) && ctype_digit($request->query('from')) ? Repeats::of($kind, (int) $request->query('from'), Clock::date()) : null;
        abort_if($request->query('from') !== null && $from === null, 404);

        return $this->page($from['form'] ?? ScheduleForm::blank($kind, Clock::date()), null, new Problems);
    }

    public function store(Request $request, string $kind): Response|RedirectResponse
    {
        return $this->sent($request, $kind, null);
    }

    public function edit(Schedule $schedule): Response|RedirectResponse
    {
        return $schedule->isRetired() ? $this->isRetired($schedule) : $this->page(ScheduleForm::of($schedule->load('lines')), $schedule, new Problems);
    }

    public function update(Request $request, Schedule $schedule): Response|RedirectResponse
    {
        return $schedule->isRetired() ? $this->isRetired($schedule) : $this->sent($request, $schedule->kind, $schedule);
    }

    public function retireForm(Schedule $schedule): Response|RedirectResponse
    {
        return $schedule->isRetired() ? $this->isRetired($schedule) : $this->askRetire($schedule, new Problems);
    }

    public function retire(Request $request, Schedule $schedule): Response|RedirectResponse
    {
        if ($schedule->isRetired()) {
            return redirect()->route('recurring.schedules.show', $schedule)->with('schedule', ['again' => true, 'words' => "{$schedule->name} was retired already. Nothing changed."]);
        }

        try {
            $this->schedules->retire($schedule, (int) (is_string($request->input('version')) ? $request->input('version') : 0));
        } catch (Refused) {
            return $this->askRetire($schedule->refresh(), (new Problems)->add("{$schedule->name} was changed since you opened this page. Here it is as it is now."), 409);
        }

        return redirect()->route('recurring.schedules.show', $schedule)->with('schedule', ['again' => false, 'words' => "{$schedule->name} is retired. Nothing more of it comes due."]);
    }

    /** The form, sent: a line added or taken away, its dates and totals worked out, or saved. */
    private function sent(Request $request, string $kind, ?Schedule $schedule): Response|RedirectResponse
    {
        $form = ScheduleForm::fromRequest($request, $kind);

        if ($form->document instanceof ExpenseForm) {
            $form = $form->with($form->document->withDefaultAccount($this->vendors, $kind === Schedule::KIND_BILL));
        }

        if (is_string($request->input('remove')) && ctype_digit($request->input('remove'))) {
            return $this->page($form->withoutRow((int) $request->input('remove')), $schedule, new Problems);
        }

        if ($request->input('action') === 'add') {
            $more = $form->withRow();

            return $more === null
                ? $this->page($form, $schedule, (new Problems)->add(Reasons::sentence(Reasons::TOO_MANY_LINES)), 422)
                : $this->page($more, $schedule, new Problems);
        }

        return $request->input('action') === 'save' ? $this->save($form, $schedule) : $this->page($form, $schedule, new Problems);
    }

    private function save(ScheduleForm $form, ?Schedule $schedule): Response|RedirectResponse
    {
        $form = $form->document instanceof EntryForm ? $form->with($form->document->compacted()) : $form;
        $problems = new Problems;
        $fields = $form->fields($problems, $this->taxShown());

        try {
            if ($problems->any()) {
                // Nothing is saved, and whatever else is wrong is said at the same time.
                $this->forms->read($form->kind, $fields, $schedule);

                return $this->refused($form, $schedule, [], $problems);
            }

            if ($schedule === null) {
                $saved = $this->schedules->create($form->kind, $fields, $form->key);

                return $this->saved($saved, $saved->wasRecentlyCreated ? "{$saved->name} is set up." : "This form was sent already: {$saved->name} is set up once.", ! $saved->wasRecentlyCreated);
            }

            $saved = $this->schedules->change($schedule, $form->version ?? 0, $fields);
        } catch (Refused $refused) {
            if ($schedule !== null && in_array(Reasons::SCHEDULE_CHANGED_ELSEWHERE, $refused->reasons(), true)) {
                $now = Schedule::query()->with('lines')->findOrFail($schedule->id);

                return $this->page(ScheduleForm::of($now), $now, new Problems, 409, true);
            }

            if ($schedule !== null && in_array(Reasons::SCHEDULE_RETIRED, $refused->reasons(), true)) {
                return $this->isRetired($schedule);
            }

            return $this->refused($form, $schedule, $refused->refusals(), $problems);
        }

        return $saved->version === $schedule->version
            ? $this->saved($saved, "Nothing was different, so {$saved->name} was not changed.", true)
            : $this->saved($saved, "{$saved->name} is changed. Every date not answered yet is filled in as it says now.", false);
    }

    private function saved(Schedule $schedule, string $words, bool $again): RedirectResponse
    {
        return redirect()->route('recurring.schedules.show', $schedule)->with('schedule', ['again' => $again, 'words' => $words]);
    }

    /** A retired schedule is not changed, and not brought back. */
    private function isRetired(Schedule $schedule): RedirectResponse
    {
        return $this->saved($schedule, "{$schedule->name} is retired, so it does not change. Make a new schedule instead.", true);
    }

    /** @param list<Refusal> $refusals */
    private function refused(ScheduleForm $form, ?Schedule $schedule, array $refusals, Problems $problems): Response
    {
        ScheduleWords::refused($refusals, $form, $problems, ExpenseChoices::chart());

        return $this->page($form, $schedule, $problems, 422);
    }

    private function askRetire(Schedule $schedule, Problems $problems, int $code = 200): Response
    {
        $amount = $this->forms->amount($schedule);
        $due = $this->open->due($schedule);

        return response()->view('recurring.question', [
            'eyebrow' => $schedule->name,
            'title' => "Retire {$schedule->name}?",
            'facts' => array_values(array_filter([
                ['Fills in', ScheduleWords::KINDS[$schedule->kind], null, null],
                $schedule->contact === null ? null : [ScheduleWords::who($schedule->kind), $schedule->contact->name, null, null],
                ['How often', ScheduleWords::howOften($schedule), null, null],
                ['Amount', $amount === null ? 'Asked for each time' : Settling::words($amount), null, null],
                ['Dates due now', $due === [] ? 'None' : implode('; ', array_map(Dates::words(...), $due)), null, null],
            ])),
            'points' => array_values(array_filter([
                'Nothing posts.',
                'What it already made, linked or skipped stays as it is, and so does its page.',
                $due === [] ? null : (count($due) === 1 ? 'The date due now is dropped' : 'The dates due now are dropped').' from what is due, with no answer. To answer '.(count($due) === 1 ? 'it' : 'them').', go back and do that first.',
                'No more dates of it come due.',
            ])),
            'action' => route('recurring.schedules.retire.store', $schedule),
            'hidden' => ['version' => $schedule->version],
            'reason' => null,
            'button' => 'Retire',
            'back' => ['Back to the schedules', route('recurring.schedules')],
            'problems' => $problems,
            'refused' => 'The schedule wasn\'t retired.',
        ], $code);
    }

    /** Whether an invoice's lines offer the Taxable choice: only once a sales tax rate exists. */
    private function taxShown(): bool
    {
        return $this->rates->all() !== [];
    }

    private function page(ScheduleForm $form, ?Schedule $schedule, Problems $problems, int $code = 200, bool $changedElsewhere = false): Response
    {
        $document = $form->document;
        $dates = $form->dates();
        $due = $schedule === null ? [] : $this->open->due($schedule);

        return response()->view('recurring.schedules.form', [
            'form' => $form,
            'schedule' => $schedule,
            'problems' => $problems,
            'changedElsewhere' => $changedElsewhere,
            'from' => $form->from === '' || $schedule !== null ? null : Repeats::of($form->kind, (int) $form->from, Clock::date()),
            // The schedule's own dates not answered yet, or the first ones of a new one.
            'ahead' => match (true) {
                $dates === null => [],
                $schedule === null => [...$dates->through($dates->first), ...OpenDates::after($dates, $dates->first, self::AHEAD - 1)],
                default => array_slice([...$this->open->due($schedule, $dates), ...OpenDates::after($dates, Clock::date(), self::AHEAD)], 0, self::AHEAD),
            },
            'lastOf' => self::lastOf($dates),
            'due' => $due,
            'lines' => match (true) {
                $document instanceof ExpenseForm => $this->ofMoneyOut($form->kind, $document),
                $document instanceof InvoiceForm => $this->ofAnInvoice($document),
                default => $this->ofAnEntry($document, $dates),
            },
        ], $code);
    }

    /** The last date of a number of times, or null when none was given or it is past the year 9999. */
    private static function lastOf(?ScheduleDates $dates): ?string
    {
        $all = $dates?->times === null ? [] : $dates->through('9999-12-31');
        $last = $all === [] ? null : $all[count($all) - 1];

        return $last !== null && strlen($last) === 10 ? $last : null;
    }

    /** @return array<string, mixed> what a bill's and an expense's part of the form is drawn with */
    private function ofMoneyOut(string $kind, ExpenseForm $form): array
    {
        $chart = ExpenseChoices::chart();

        return [
            'placed' => $form->placed(),
            'chart' => $chart,
            'lineAccounts' => ExpenseChoices::lineAccounts($chart, $kind === Schedule::KIND_BILL ? BillAccounts::refusals(...) : null),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'methods' => ExpenseChoices::methods(),
        ];
    }

    /** @return array<string, mixed> an invoice's part: its lists, and its figures while every amount can be read */
    private function ofAnInvoice(InvoiceForm $form): array
    {
        $taxShown = $this->taxShown();
        $read = $form->fields(new Problems, $taxShown);
        $lines = array_map(static fn (array $line): array => ['quantity' => $line['quantity'] === '' ? null : $line['quantity'], 'unit_price_minor' => $line['unit_price_minor'], 'taxable' => (bool) $line['taxable'], 'account_id' => $line['account_id']], $read['lines'] ?? []);

        try {
            $figures = $lines === [] ? null : InvoiceArithmetic::figures($lines, false, null);
        } catch (\InvalidArgumentException) {
            $figures = null;
        }

        $amounts = [];

        foreach ($form->rowOfLine() as $line => $row) {
            $amounts[$row - 1] = $figures?->lineAmounts[$line - 1] ?? null;
        }

        return [
            'customers' => SalesChoices::customers(ctype_digit($form->customer) ? [(int) $form->customer] : []),
            'accounts' => SalesChoices::incomeAccounts($form->accountIds()),
            'items' => SalesChoices::items($form->itemIds()),
            'hasItems' => Item::query()->exists(),
            'taxShown' => $taxShown,
            'amounts' => $amounts,
            'figures' => $figures !== null && $figures->complete && ! $figures->tooLarge ? $figures : null,
            'taxed' => in_array(true, array_column($lines, 'taxable'), true),
        ];
    }

    /** @return array<string, mixed> an entry's part: its lists, and what all its times come to */
    private function ofAnEntry(EntryForm $form, ?ScheduleDates $dates): array
    {
        $totals = $form->totals();
        $balanced = $totals['difference']->isZero() && ! $totals['debits']->isZero();

        return [
            'accounts' => Choices::accounts($form->accountIds()),
            'contacts' => Choices::contacts($form->contactIds()),
            'totals' => $totals,
            'inAll' => $dates?->times === null || ! $balanced ? null : ['times' => $dates->times, 'each' => $totals['debits'], 'all' => Money::ofMinor($totals['debits']->minor() * $dates->times)],
        ];
    }
}
