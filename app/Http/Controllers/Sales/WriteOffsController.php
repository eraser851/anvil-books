<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Invoicing\WriteOffs;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Writing off an invoice's open balance (mockups/books-0.7, write-off), and a
 * write-off's place: its invoice's page, where it is shown and undone. The
 * form takes a date, an expense account and a reason; the amount is not typed
 * (the whole open balance on the date and every later date). Sent, it is
 * checked with what WriteOffs says without writing; then one plain question
 * says what will be recorded, and the answer records it, once per request key.
 */
class WriteOffsController extends Controller
{
    /** The refusals that belong to a field of the form. */
    private const FIELDS = [
        Reasons::DATE_IN_CLOSED_BOOKS => 'wo-date',
        Reasons::BEFORE_BOOKS_START => 'wo-date',
        Reasons::BEFORE_INVOICING_START => 'wo-date',
        Reasons::WRITE_OFF_DATE_TOO_EARLY => 'wo-date',
        Reasons::NOTHING_TO_WRITE_OFF => 'wo-date',
        Reasons::ACCOUNT_NOT_EXPENSE => 'wo-account',
        Reasons::REASON_REQUIRED => 'wo-reason',
        Reasons::TOO_LONG => 'wo-reason',
    ];

    public function __construct(
        private readonly WriteOffs $writeOffs,
        private readonly Lock $lock,
    ) {}

    /** A write-off's place: its invoice's page. */
    public function show(WriteOff $writeOff): RedirectResponse
    {
        return redirect()->to(route('sales.invoice', $writeOff->invoice_id).'#written-off');
    }

    public function create(Invoice $invoice): Response
    {
        $date = Settling::startDate(Clock::date(), Dates::plain((string) $invoice->issue_date));

        return $this->page($invoice, $date, (string) $this->writeOffs->defaultAccount()?->id, '', RequestKeys::make(), new Problems);
    }

    public function store(Request $request, Invoice $invoice): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $account, $reason] = [$text('date'), $text('account'), $text('reason')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $text('key')) === 1 ? $text('key') : RequestKeys::make();
        $step = $text('step') === '' ? 'check' : $text('step');
        $fields = ['write_off_date' => $date, 'account_id' => ctype_digit($account) ? (int) $account : null, 'reason' => $reason];
        $problems = new Problems;

        if ($step === 'edit') {
            return $this->page($invoice, $date, $account, $reason, $key, $problems);
        }

        if (! Dates::isDate($date)) {
            $problems->add('Enter the date as a whole date, such as 2027-04-28.', 'wo-date');

            return $this->page($invoice, $date, $account, $reason, $key, $problems, 422);
        }

        if ($step === 'confirm') {
            try {
                $writeOff = $this->writeOffs->record($invoice, $fields, $key);
            } catch (Refused $refused) {
                Settling::refused($refused->refusals(), $problems, self::FIELDS);

                return $this->page($invoice, $date, $account, $reason, $key, $problems, 422);
            }

            $entry = LedgerEntry::query()->find($writeOff->entry_id, ['id', 'number']);

            return redirect()->route('sales.invoice', $invoice)->with('news', [
                'done' => "{$invoice->number} was written off", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $writeOff->wasRecentlyCreated,
            ]);
        }

        // Checked without writing: the invoice and the date (WriteOffs), then the account and the reason.
        Settling::refused($this->writeOffs->refusalsOn($invoice, $date), $problems, self::FIELDS);
        $chosen = $fields['account_id'] === null ? null : LedgerAccount::query()->find($fields['account_id']);

        if ($chosen === null || $chosen->type !== 'expense' || $chosen->retired_at !== null) {
            $problems->add(Reasons::sentence(Reasons::ACCOUNT_NOT_EXPENSE), 'wo-account');
        }

        if ($reason === '') {
            $problems->add('Give the reason for the write-off.', 'wo-reason');
        } elseif (mb_strlen($reason) > WriteOffs::REASON_LIMIT) {
            $problems->add('The reason is at most '.WriteOffs::REASON_LIMIT.' characters.', 'wo-reason');
        }

        if ($problems->any()) {
            return $this->page($invoice, $date, $account, $reason, $key, $problems, 422);
        }

        /** @var LedgerAccount $chosen */
        $amount = $this->writeOffs->amountOn($invoice, $date);
        $words = Dates::words($date);
        $receivables = (int) LedgerAccount::query()->where('role', 'receivables')->value('id');

        return response()->view('invoicing.settle.confirm', [
            'title' => "Write off {$invoice->number}?",
            'eyebrow' => "Invoice {$invoice->number}",
            'facts' => [['Customer', $invoice->bill_to_name, null], ['Amount: the whole open balance', Settling::words($amount), null], ['Date', $words, $date], ['Expense account', "{$chosen->code} {$chosen->name}", null], ['Reason', $reason, null]],
            'points' => [
                "It posts an entry dated {$words}: {$chosen->code} {$chosen->name} up by ".Settling::words($amount).", receivables down by the same for {$invoice->bill_to_name}.",
                (int) $invoice->tax_minor !== 0 ? 'The sales tax in it, '.Settling::words((int) $invoice->tax_minor).', stays as charged: Anvil Books does not take tax back on a bad debt.' : 'It charged no sales tax, so no tax is involved.',
                "While it stands, {$invoice->number} takes no payment, credit or void. Undoing it is a reversal.",
                'It is recorded at once, with its reason, and stays in the books.',
            ],
            'posts' => [Settling::line($chosen->id, null, $amount), Settling::line($receivables, $invoice->contact_id, -$amount)],
            'postsTitle' => 'The write-off\'s entry',
            'postsNote' => null,
            'action' => route('sales.write-offs.store', $invoice),
            'hidden' => ['date' => $date, 'account' => $account, 'reason' => $reason, 'key' => $key],
            'button' => 'Write off '.Settling::words($amount),
            'back' => 'Back to the form',
        ]);
    }

    private function page(Invoice $invoice, string $date, string $account, string $reason, string $key, Problems $problems, int $code = 200): Response
    {
        $on = Dates::isDate($date) ? max($date, Dates::plain((string) $invoice->issue_date)) : Settling::startDate(Clock::date(), Dates::plain((string) $invoice->issue_date));
        $refusals = $this->writeOffs->refusalsOn($invoice, $on);
        $standing = in_array(Reasons::WRITE_OFF_STANDS, array_map(static fn ($refusal): string => $refusal->reason, $refusals), true)
            || in_array(Reasons::INVOICE_VOID, array_map(static fn ($refusal): string => $refusal->reason, $refusals), true);

        return response()->view('invoicing.write-offs.form', [
            'invoice' => $invoice,
            'date' => $date,
            'account' => $account,
            'reason' => $reason,
            'key' => $key,
            'problems' => $problems,
            'amount' => $standing ? null : max(0, $this->writeOffs->amountOn($invoice, $on)),
            'blocked' => $standing ? $refusals : [],
            'accounts' => Settling::expenseAccounts(ctype_digit($account) ? (int) $account : null),
            'defaultAccount' => $this->writeOffs->defaultAccount(),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
