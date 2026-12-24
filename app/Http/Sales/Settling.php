<?php

namespace App\Http\Sales;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Money;
use App\Http\Books\Choices;
use App\Http\Books\Problems;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;

/**
 * What the pages that settle and correct a document share (mockups/books-0.7:
 * payment-form, apply-credit, refund, write-off, the void forms): reading a
 * typed amount, the lists of bank and expense accounts and of methods, a
 * customer's credits as the forms name them, the lines an entry will post
 * ("What it posts"), and a service's refusals put on the form's fields. No
 * rule lives here: every rule and figure is the services'.
 */
final class Settling
{
    /** The methods, in the order the forms list them: labels only, nothing is charged or processed. */
    public const METHODS = ['check' => 'Check', 'cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'other' => 'Other'];

    /**
     * A typed amount in cents: null when nothing was typed, or when it can't
     * be read (then the problem is added, on the field).
     */
    public static function amount(string $typed, Problems $problems, string $field, string $what, ?int $line = null): ?int
    {
        if (trim($typed) === '') {
            return null;
        }

        try {
            return AmountParser::parse($typed)->minor();
        } catch (AmountException $exception) {
            $problems->add(ucfirst($what)." can't be read as an amount: {$exception->getMessage()}", $field, "This can't be read as an amount: {$exception->getMessage()}", null, $line);

            return null;
        }
    }

    /** 1,030.34, or −25.70: a figure in a column. */
    public static function plain(int $minor): string
    {
        return ($minor < 0 ? Money::MINUS : '').Money::ofMinor(abs($minor))->plain();
    }

    /** $1,030.34, or −$25.70: a figure in a sentence. */
    public static function words(int $minor): string
    {
        return ($minor < 0 ? Money::MINUS : '').Money::ofMinor(abs($minor))->format();
    }

    /** 1030.34: an amount as a field shows it, to be typed over. */
    public static function typed(int $minor): string
    {
        return Money::ofMinor($minor)->toPlainString();
    }

    /**
     * The bank-type accounts not retired, and the one the form names.
     *
     * @return list<array{0: int, 1: string}>
     */
    public static function bankAccounts(?int $named = null): array
    {
        return LedgerAccount::query()
            ->where(static fn ($query) => $query->where(static fn ($inUse) => $inUse->where('subtype', 'bank')->whereNull('retired_at'))->orWhere('id', $named ?? 0))
            ->orderBy('code')->get()
            ->map(static fn (LedgerAccount $account): array => [$account->id, Choices::accountLabel($account)])->all();
    }

    /**
     * The expense accounts not retired, and the one the form names.
     *
     * @return list<array{0: int, 1: string}>
     */
    public static function expenseAccounts(?int $named = null): array
    {
        return LedgerAccount::query()
            ->where(static fn ($query) => $query->where(static fn ($inUse) => $inUse->where('type', 'expense')->whereNull('retired_at'))->orWhere('id', $named ?? 0))
            ->orderBy('code')->get()
            ->map(static fn (LedgerAccount $account): array => [$account->id, Choices::accountLabel($account)])->all();
    }

    /** "check 50817", "cash": a payment's or refund's method and reference. */
    public static function method(string $method, ?string $reference): string
    {
        $words = ['check' => 'check', 'cash' => 'cash', 'bank_transfer' => 'bank transfer', 'card' => 'card', 'other' => 'other'][$method] ?? $method;

        return $reference === null || $reference === '' ? $words : "{$words} {$reference}";
    }

    /**
     * A customer's credits that have something left on a date, oldest first,
     * each as the forms name it: "Payment 3 (check 50817)", "Credit note
     * CN-0002", "Carried-in credit CI-0001".
     *
     * @return list<array{label: string, date: string, left: int, url: string|null}>
     */
    public static function credits(Settlements $settlements, int $contactId, string $date): array
    {
        $credits = [];

        foreach ($settlements->creditSources($contactId) as $source) {
            $left = $settlements->leftOn($source, $date);

            if ($left <= 0) {
                continue;
            }

            if ($source['type'] === InvoiceApplication::FROM_PAYMENT) {
                $payment = CustomerPayment::query()->find($source['id']);
                $label = "Payment {$source['id']}".($payment === null ? '' : ' ('.self::method($payment->method, $payment->reference).')');
                $url = route('sales.payment', $source['id']);
            } else {
                $note = CreditNote::query()->find($source['id']);
                $label = ($note?->kind === CreditNote::KIND_CARRIED_IN ? 'Carried-in credit ' : 'Credit note ').(string) $note?->number;
                $url = route('sales.credit-note', $source['id']);
            }

            $credits[] = ['label' => $label, 'date' => $source['date'], 'left' => $left, 'url' => $url];
        }

        return $credits;
    }

    /**
     * The lines of an entry turned around, as its reversal will post them.
     *
     * @return list<array{account: string, contact: string, debit: int|null, credit: int|null}>
     */
    public static function turnedAround(int $entryId): array
    {
        $rows = [];

        foreach (LedgerLine::query()->where('entry_id', $entryId)->orderBy('line_no')->get() as $line) {
            $rows[] = self::line($line->account_id, $line->contact_id, -$line->amount_minor);
        }

        return $rows;
    }

    /**
     * One line of "What it posts": an account, a contact, and the amount as a
     * debit (above zero) or a credit (below).
     *
     * @return array{account: string, contact: string, debit: int|null, credit: int|null}
     */
    public static function line(int $accountId, ?int $contactId, int $amount): array
    {
        $account = LedgerAccount::query()->find($accountId);

        return [
            'account' => $account === null ? '' : Choices::accountLabel($account),
            'contact' => $contactId === null ? '' : (string) Contact::query()->whereKey($contactId)->value('name'),
            'debit' => $amount > 0 ? $amount : null,
            'credit' => $amount < 0 ? -$amount : null,
        ];
    }

    /**
     * A service's refusals on the form: each reason on its field, the rest in
     * the summary only.
     *
     * @param  list<Refusal>  $refusals
     * @param  array<string, string>  $fields  reason => the id of its field
     * @param  array<int, array{text: string, href: string}>  $leads  by the refusal's place: the words it begins with, as a link to what stands in the way
     */
    public static function refused(array $refusals, Problems $problems, array $fields, array $leads = []): void
    {
        foreach ($refusals as $index => $refusal) {
            $problems->add($refusal->sentence, $fields[$refusal->reason] ?? null, lead: $leads[$index] ?? null);
        }
    }

    /** The date a form starts on: today, or the document's date when that is later. */
    public static function startDate(string $today, string ...$after): string
    {
        return max($today, ...$after);
    }

    /** "March 16, 2027", or the date as typed when it is not one. */
    public static function dateWords(string $date): string
    {
        return Dates::isDate($date) ? Dates::words($date) : $date;
    }
}
