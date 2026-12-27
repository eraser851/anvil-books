<?php

namespace App\Http\Bills;

use App\Bills\BillSettlements;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\Response;

/**
 * The questions asked before a payment (mockups/books-0.11, BM291), a vendor
 * credit or a refund of one is recorded: the facts, what recording it does,
 * and what it posts, line by line, as the service says it would. The last two
 * have no sheet: they are drawn as the payment's and the bill's (BM279), with
 * their own facts.
 */
final class SettlementQuestion
{
    /**
     * @param  array{lines: list<LineInput>, notices: list<string>, balance_after_minor: int|null}  $asked  BillPayments::preview(), nothing refused
     */
    public static function payment(PaymentForm $form, array $asked): Response
    {
        $account = self::account($asked['lines'][0]);
        [$vendor, $date, $amount] = [(string) $form->contact()?->name, Dates::words($form->date), Settling::words((int) $form->minor())];
        $left = (int) $asked['balance_after_minor'];

        return self::draw([
            'title' => 'Record this payment?',
            'eyebrow' => 'Record a bill payment',
            'facts' => [
                ['Vendor', $vendor, null],
                ['Date paid', $date, $form->date],
                ['Paid from', ExpenseWords::account($account), null],
                ['Method', ExpenseWords::method($form->method, $form->reference), null],
                ['Amount', $amount, null],
                ...self::memo($form->memo),
                [self::isCard($account) ? 'Owed on the card after it' : 'Left in the account', Settling::words(self::isCard($account) ? -$left : $left), null],
            ],
            'points' => [
                self::pays($form),
                ...$asked['notices'],
                'It is recorded once and never edited: a mistake is corrected by voiding it.',
                self::posts($asked['lines'], $date, $vendor),
            ],
            'action' => route('expenses.bills.payments.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the payment',
        ], $asked['lines']);
    }

    /**
     * @param  array{lines: list<LineInput>, notices: list<string>}  $asked  VendorCredits::preview(), nothing refused
     * @param  Problems|null  $problems  why the files chosen were not kept, when the question is asked again
     */
    public static function credit(CreditForm $form, array $asked, ?Problems $problems = null): Response
    {
        $typed = $form->typed;
        [$vendor, $date] = [(string) $form->vendor()?->name, Dates::words($typed->date)];

        return self::draw([
            'title' => 'Record this credit?',
            'eyebrow' => 'Record a vendor credit',
            'facts' => [
                ['Vendor', $vendor, null],
                ...($form->number === '' ? [] : [['The vendor\'s number', $form->number, null]]),
                ['Credit date', $date, $typed->date],
                ['On bill', $form->bill === '' ? 'None' : "Bill {$form->bill}", null],
                ['Amount', Settling::words(abs($asked['lines'][0]->amountMinor)), null],
                ...self::memo($typed->memo),
            ],
            'points' => [
                'No money moves: it lowers what you owe the vendor.',
                ...$asked['notices'],
                'It is recorded once and never edited: a mistake is corrected by voiding it.',
                ...ExpenseQuestion::receiptsKept($typed->kept, $typed->copiedFrom === null ? null : "Vendor credit {$typed->copiedFrom}", 'credit'),
                self::posts($asked['lines'], $date, $vendor),
            ],
            'action' => route('expenses.bills.credits.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the credit',
            'receipts' => true,
            'problems' => $problems ?? new Problems,
            'refused' => 'The credit wasn\'t recorded.',
        ], $asked['lines'], $problems === null ? 200 : 422);
    }

    /** @param list<LineInput> $lines VendorCreditRefunds::preview()'s, nothing refused */
    public static function refund(CreditRefundForm $form, array $lines): Response
    {
        [$vendor, $date] = [(string) $form->contact()?->name, Dates::words($form->date)];

        return self::draw([
            'title' => 'Record this refund?',
            'eyebrow' => 'Record a credit refunded',
            'facts' => [
                ['Vendor', $vendor, null],
                ['Date received', $date, $form->date],
                ['Received into', ExpenseWords::account(self::account($lines[0])), null],
                ['Method', ExpenseWords::method($form->method, $form->reference), null],
                ['Amount', Settling::words($lines[0]->amountMinor), null],
                ...self::memo($form->memo),
            ],
            'points' => [
                self::paysBack($form),
                'It is recorded once and never edited: a mistake is corrected by voiding it.',
                self::posts($lines, $date, $vendor),
            ],
            'action' => route('expenses.bills.refunds.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the refund',
        ], $lines);
    }

    /**
     * The options of "The bill it is for": the bills VendorCredits::billsFor() offers, and the one the form names.
     *
     * @param  list<array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}>  $bills
     * @return list<array{0: int, 1: string}> "Bill 3, K-30418, $312.40"
     */
    public static function billOptions(array $bills, string $named, ?Contact $vendor): array
    {
        $offered = array_column($bills, 'bill');
        $id = Sent::id($named);

        if ($id !== null && ! in_array($id, array_map(static fn (VendorBill $bill): int => $bill->id, $offered), true)) {
            $sent = VendorBill::query()->where('contact_id', $vendor->id ?? 0)->find($id);
            $offered = $sent === null ? $offered : [...$offered, $sent];
        }

        return array_map(static fn (VendorBill $bill): array => [$bill->id, implode(', ', array_filter([$bill->label(), $bill->number, Settling::words($bill->total_minor)]))], $offered);
    }

    /** "A, B and C", every one of them: the question leaves nothing out. @param list<string> $names */
    public static function all(array $names): string
    {
        return count($names) < 2 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }

    /** "1010 Checking and 2100 Accounts payable both down by $400.00", or each with its own way. @param list<LineInput> $lines */
    public static function moved(array $lines): string
    {
        $moves = array_map(static fn (LineInput $line): string => ExpenseWords::moves(self::account($line), $line->amountMinor), array_slice($lines, 0, 2));
        $amount = Settling::words(abs($lines[0]->amountMinor));

        if (count($lines) !== 2) {
            return "{$moves[0]} by {$amount}, and each line's account by its amount";
        }

        $down = array_map(static fn (string $move): ?string => preg_match('/^(.+?)( owed)? (up|down)$/', $move, $of) === 1 && $of[2] === '' ? "{$of[1]}|{$of[3]}" : null, $moves);
        [$first, $second] = [explode('|', (string) $down[0]), explode('|', (string) $down[1])];

        return $down[0] !== null && $down[1] !== null && $first[1] === $second[1]
            ? "{$first[0]} and {$second[0]} both {$first[1]} by {$amount}"
            : "{$moves[0]} by {$amount}, {$moves[1]} by the same";
    }

    /** @param list<LineInput> $lines */
    private static function posts(array $lines, string $date, string $vendor): string
    {
        return "It posts to the books on {$date}: ".self::moved($lines).", {$vendor} named on every line.";
    }

    public static function isCard(LedgerAccount $account): bool
    {
        return $account->subtype === 'credit_card';
    }

    private static function account(LineInput $line): LedgerAccount
    {
        return ExpenseChoices::chart()[$line->account];
    }

    /** "It pays Bill 7, $50.00." */
    public static function pays(PaymentForm $form): string
    {
        $pays = array_map(static fn (int $id): string => "Bill {$id}, ".Settling::words((int) Settling::amount($form->rows[$id], new Problems, '', '')), $form->billIds());

        return $pays === [] ? 'It pays no bill now.' : 'It pays '.self::all($pays).'.';
    }

    /** "It pays back $20.00 of Vendor credit 2." */
    public static function paysBack(CreditRefundForm $form): string
    {
        $draws = [];

        foreach ($form->draws as $name => $cents) {
            [$type, $id] = explode('-', $name);
            $draws[] = Settling::words($cents).' of '.BillSettlements::source($type, (int) $id)?->label();
        }

        return 'It pays back '.self::all($draws).'.';
    }

    /** @return list<array{0: string, 1: string, 2: null}> */
    private static function memo(string $memo): array
    {
        return $memo === '' ? [] : [['Memo', $memo, null]];
    }

    /**
     * @param  array<string, mixed>  $question
     * @param  list<LineInput>  $lines
     */
    private static function draw(array $question, array $lines, int $code = 200): Response
    {
        return response()->view('invoicing.settle.confirm', $question + [
            'posts' => array_map(static fn (LineInput $line): array => Settling::line((int) $line->account, $line->contactId, $line->amountMinor), $lines),
            'postsTitle' => 'The entry, line by line',
            'postsNote' => null,
            'back' => 'Back to the form, as typed',
        ], $code);
    }
}
