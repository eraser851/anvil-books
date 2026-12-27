<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillSettlements;
use App\Bills\BillVoids;
use App\Http\Bills\BillLinks;
use App\Http\Bills\BillWords;
use App\Http\Bills\Sent;
use App\Http\Bills\SettlementQuestion;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Voiding a bill, a payment of bills, a vendor credit or a refund of one, and
 * "Void and copy" of the first three (the bills plan's section C): the date
 * and the reason, one question, then the void (App\Bills\BillVoids), as an
 * expense is voided and with its form (mockups/books-0.8, BM153 to BM158: the
 * bills' mockups draw none of their own). After "Void and copy" the document's
 * form opens, filled from the voided one. A carried-in bill or credit posted
 * nothing here, so there is nothing to void: its address is not found.
 *
 * Which of the four it is comes from the route ("type").
 */
class BillVoidsController extends Controller
{
    private const DOCUMENTS = [VendorBill::DOCUMENT_TYPE => VendorBill::class, BillPayment::DOCUMENT_TYPE => BillPayment::class, VendorCredit::DOCUMENT_TYPE => VendorCredit::class, VendorCreditRefund::DOCUMENT_TYPE => VendorCreditRefund::class];

    /** What each is called in a sentence. */
    private const NOUNS = [VendorBill::DOCUMENT_TYPE => 'bill', BillPayment::DOCUMENT_TYPE => 'payment', VendorCredit::DOCUMENT_TYPE => 'credit', VendorCreditRefund::DOCUMENT_TYPE => 'refund'];

    /** Where the copy's form opens. */
    private const COPIES = [VendorBill::DOCUMENT_TYPE => 'expenses.bills.create', BillPayment::DOCUMENT_TYPE => 'expenses.bills.payments.create', VendorCredit::DOCUMENT_TYPE => 'expenses.bills.credits.create'];

    public function __construct(
        private readonly BillVoids $voids,
        private readonly BillSettlements $settlements,
        private readonly Lock $lock,
    ) {}

    /** The form, empty: today's date (or the document's, when later). One void already goes to its page. */
    public function form(Request $request): Response|RedirectResponse
    {
        $document = self::document($request);

        if (DocumentVoid::query()->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->exists()) {
            return redirect()->to(BillLinks::to($document));
        }

        return $this->page($document, self::starts($document), '', RequestKeys::make(), self::copies($document) && $request->query('copy') === '1', new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $document = self::document($request);
        [$date, $reason, $key, $step] = [Sent::text($request, 'date'), Sent::text($request, 'reason'), Sent::key($request), Sent::text($request, 'step')];
        $copy = self::copies($document) && Sent::text($request, 'copy') === '1';

        if ($step === 'edit') {
            return $this->page($document, $date, $reason, $key, $copy, new Problems);
        }

        // A date that is not one is said here: the service takes only dates.
        $refusals = Dates::isDate($date) ? ($step === 'confirm' ? [] : $this->voids->refusalsOn($document, $date, $reason)) : [
            Refusal::of(Reasons::DATE_INVALID),
            // The rest, on a date nothing is said about: the reason, and what stands in the way whatever the date.
            ...array_filter($this->voids->refusalsOn($document, self::starts($document), $reason), static fn (Refusal $refusal): bool => (BillWords::VOID[$refusal->reason] ?? null) !== 'v-date'),
        ];

        return match (true) {
            $refusals !== [] => $this->refused($refusals, $document, $date, $reason, $key, $copy),
            $step === 'confirm' => $this->record($document, $date, $reason, $key, $copy),
            default => $this->confirm($document, $date, $reason, $key, $copy),
        };
    }

    private function record(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, string $reason, string $key, bool $copy): Response|RedirectResponse
    {
        try {
            $void = match (true) {
                $document instanceof VendorCreditRefund => $this->voids->voidRefund($document, $date, $reason, $key),
                $copy => $this->voids->voidAndCopy($document, $date, $reason, $key)->void,
                $document instanceof VendorBill => $this->voids->voidBill($document, $date, $reason, $key),
                $document instanceof BillPayment => $this->voids->voidPayment($document, $date, $reason, $key),
                default => $this->voids->voidCredit($document, $date, $reason, $key),
            };
        } catch (Refused $refused) {
            return $this->refused($refused->refusals(), $document, $date, $reason, $key, $copy);
        }

        if ($copy) {
            return redirect()->route(self::COPIES[$document::DOCUMENT_TYPE], ['copy' => $document->id]);
        }

        $entry = LedgerEntry::query()->find($void->reversal_entry_id, ['id', 'number']);

        return redirect()->to(BillLinks::to($document))->with('news', [
            'done' => "{$document->label()} was voided", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $void->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(array $refusals, VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, string $reason, string $key, bool $copy): Response
    {
        $problems = new Problems;
        BillWords::voidRefused($refusals, (int) $document->entry_id, self::dated($document), self::amount($document), $date, $problems, $this->lock->closedThrough());

        return $this->page($document, $date, $reason, $key, $copy, $problems, 422);
    }

    /** "Void Bill 6?": what the void posts and does, and that it is final. */
    private function confirm(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, string $reason, string $key, bool $copy): Response
    {
        [$name, $words, $amount, $dated] = [$document->label(), Dates::words($date), Settling::words(self::amount($document)), self::dated($document)];
        $closedThrough = $this->lock->closedThrough();
        // Payables first of a bill and a credit, the money account first of a payment and a refund.
        $lines = $document->entry->lines()->with('account')->orderBy('line_no')->get();
        $costs = $document instanceof VendorBill || $document instanceof VendorCredit;
        $points = [sprintf(
            'It posts a reversal dated %s: every line of %s turned around, so %s by %s and %s.',
            $words, $document->entry->number, ExpenseWords::changes($lines[0]->account, -$lines[0]->amount_minor), $amount,
            $lines->count() === 2
                ? ExpenseWords::changes($lines[1]->account, -$lines[1]->amount_minor).' by the same'.($costs ? ' in '.ExpenseWords::month($date, $date) : '')
                : 'each line\'s account goes back by its amount',
        ), ...$this->undone($document, $words)];

        if ($closedThrough !== null && $dated <= $closedThrough) {
            $month = ExpenseWords::month($dated, $date);
            $points[] = "{$month} is closed: {$month} keeps the {$amount}, and its figures do not change.";
        }

        if ($copy && ! $document instanceof VendorCreditRefund) {
            $form = $this->voids->copyForm($document, $date);
            $points[] = sprintf('Then the %s form opens, filled from %s and dated %s, ready to correct.', self::NOUNS[$document::DOCUMENT_TYPE], $name, Dates::words($form['bill_date'] ?? $form['payment_date'] ?? $form['credit_date']));
        }

        $points[] = 'A void is final: it can\'t be undone.';
        $points[] = "{$name} stays listed, marked void. Nothing recorded is edited.";

        return response()->view('invoicing.settle.confirm', [
            'title' => "Void {$name}?",
            'eyebrow' => $name,
            'facts' => [[$name, implode(', ', [Dates::words($dated), $document->contact->name, $amount]), null], ['Void date', $words, $date], ['Reason', $reason, null]],
            'points' => $points,
            'posts' => Settling::turnedAround((int) $document->entry_id),
            'postsTitle' => "The reversal of {$document->entry->number}",
            'postsNote' => "Each line of {$document->entry->number} with its debit and credit swapped, dated {$words}.",
            'action' => self::action($document),
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key, 'copy' => $copy ? '1' : '0'],
            'button' => $copy ? 'Void and copy' : "Void {$name}",
            'back' => 'Back to the form, as typed',
        ]);
    }

    /**
     * What the void undoes beside its entry: what the document put on bills, or paid back, and what is left of it.
     *
     * @return list<string>
     */
    private function undone(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date): array
    {
        if ($document instanceof VendorBill) {
            return [];
        }

        if ($document instanceof VendorCreditRefund) {
            $draws = $document->draws()->orderBy('id')->get()->map(static fn ($draw): string => Settling::words($draw->amount_minor).' of '.BillSettlements::source($draw->from_type, $draw->from_id)?->label())->all();

            return ['What it paid back is left as credit again from '.$date.': '.SettlementQuestion::all($draws).'.'];
        }

        $released = $this->released($document);
        $left = self::amount($document) - array_sum($released);
        $owed = array_map(static fn (int $bill, int $amount): string => Settling::words($amount)." on Bill {$bill}", array_keys($released), $released);

        return array_values(array_filter([
            $owed === [] ? null : 'It is taken off what it was put on, which is owed again from '.$date.': '.SettlementQuestion::all($owed).'.',
            $left === 0 ? null : 'The '.Settling::words($left)." left of it is no longer credit with {$document->contact->name}.",
        ]));
    }

    /** @return array<int, int> bill id => what stands on it from a payment or a credit */
    private function released(BillPayment|VendorCredit $document): array
    {
        $on = [];

        foreach ($this->settlements->standing($this->settlements->applicationsFrom($document)) as $row) {
            /** @var BillApplication $row */
            $on[$row->vendor_bill_id] = ($on[$row->vendor_bill_id] ?? 0) + $row->amount_minor;
        }

        return $on;
    }

    private static function document(Request $request): VendorBill|BillPayment|VendorCredit|VendorCreditRefund
    {
        $route = $request->route();
        $model = self::DOCUMENTS[$route->defaults['type']];
        $document = $model::query()->findOrFail((int) $route->parameter($route->parameterNames()[0]));
        abort_if(($document instanceof VendorBill || $document instanceof VendorCredit) && $document->isCarriedIn(), 404);

        return $document;
    }

    /** A refund of a credit is entered again, not copied. */
    private static function copies(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): bool
    {
        return isset(self::COPIES[$document::DOCUMENT_TYPE]);
    }

    private static function action(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): string
    {
        return BillLinks::to($document).'/void';
    }

    private static function amount(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): int
    {
        return $document instanceof VendorBill || $document instanceof VendorCredit ? $document->total_minor : $document->amount_minor;
    }

    private static function dated(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): string
    {
        return Dates::plain((string) match (true) {
            $document instanceof VendorBill => $document->bill_date,
            $document instanceof BillPayment => $document->payment_date,
            $document instanceof VendorCredit => $document->credit_date,
            default => $document->refund_date,
        });
    }

    private static function starts(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): string
    {
        return Settling::startDate(Clock::date(), self::dated($document));
    }

    /** @return list<array{0: string, 1: string}|null> the document's facts beside its date */
    private static function facts(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): array
    {
        $amount = ['Amount', Settling::words(self::amount($document))];

        if ($document instanceof VendorBill || $document instanceof VendorCredit) {
            return [
                ['Vendor', $document->contact->name],
                $document->number === null ? null : ['The vendor\'s number', $document->number],
                $document instanceof VendorBill ? ['Due date', Dates::words(Dates::plain((string) $document->due_date))] : ['On bill', $document->bill?->label() ?? 'None'],
                $amount,
            ];
        }

        return [
            ['Vendor', $document->contact->name],
            ['Method', ExpenseWords::method($document->method, $document->reference)],
            [$document instanceof BillPayment ? 'Paid from' : 'Received into', ExpenseWords::account($document->account)],
            $amount,
        ];
    }

    private function page(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, string $reason, string $key, bool $copy, Problems $problems, int $code = 200): Response
    {
        return response()->view('expenses.void', [
            'document' => $document,
            'facts' => array_values(array_filter(self::facts($document))),
            'action' => self::action($document),
            'back' => BillLinks::to($document),
            'dated' => self::dated($document),
            'noun' => self::NOUNS[$document::DOCUMENT_TYPE],
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'copies' => self::copies($document),
            'copy' => $copy,
            'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
