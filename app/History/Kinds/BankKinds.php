<?php

namespace App\History\Kinds;

use App\Banking\RecordAs;
use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Http\Banking\RecordWords;
use App\Http\Banking\RuleWords;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Models\Deposit;
use App\Models\Expense;
use Closure;

/** The bank: starts, files, lines, matches, rules, deposits and finished statements (note N6). */
final class BankKinds
{
    /** What a line of the bank was recorded as: document type => [what it is called, its page]. */
    private const DOCUMENTS = [
        'expense' => ['Expense', 'expenses.show'],
        'transfer' => ['Transfer', 'expenses.transfers.show'],
        'customer_payment' => ['Payment', 'sales.payment'],
        'customer_refund' => ['Refund', 'sales.refund'],
        'deposit' => ['Deposit', 'bank.deposits.show'],
        'bill_payment' => ['Bill payment', 'expenses.bills.payments.show'],
        'vendor_credit_refund' => ['Credit refund', 'expenses.bills.refunds.show'],
    ];

    /** @return array<string, Kind> */
    public static function all(): array
    {
        $start = static fn (Record $r): ?Row => self::ofAccount($r, 'bank_start', 'Bank start', 'bank.starts.show');
        $import = static fn (Record $r): ?Row => self::ofAccount($r, 'bank_import', 'Bank import', 'bank.imports.show');
        $match = static fn (Record $r): ?Row => self::ofAccount($r, 'bank_match', 'Match', 'bank.matches.show');
        $statement = static fn (Record $r): ?Row => self::ofAccount($r, 'reconciliation', 'Statement', 'bank.statements.show');
        $deposit = static fn (Record $r): ?Row => $r->subject('deposit') === null ? null : $r->link(self::depositWord($r), self::deposit($r), 'bank.deposits.show');
        $rule = static fn (Record $r): ?Row => ($found = $r->subject('bank_rule')) === null || $found->retired_at !== null ? null : $r->link('Bank rule', (new Values(['text' => $found->text], $r->names))->bankText('text'), 'bank.rules.edit');
        $account = static fn (Record $r): ?Row => $r->link('Account', self::accountOf($r), 'bank.account');

        return [
            Action::BANK_START_GIVEN => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Bank start given'.Words::after(' for ', $r->is->account('account_id')).Words::after(', as of ', $r->is->date('start_date')),
                static function (Record $r): array {
                    $r->is->leave('last_entry_id');

                    return [
                        new Row('Account', $r->is->account('account_id')),
                        new Row('Start date', $r->is->date('start_date')),
                        new Row("The bank's balance", $r->is->balance('bank_minor', 'account_id')),
                        new Row('Balance in the books', $r->is->balance('book_minor', 'account_id')),
                        new Row('Not yet at the bank', self::countAndSum($r->is, 'items', 'outstanding_minor')),
                    ];
                },
                $start,
            ),
            Action::BANK_START_TAKEN_OFF => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Bank start'.Words::after(' of ', $r->is->account('account_id')).' taken off',
                static fn (Record $r): array => [
                    new Row('Account', $r->is->account('account_id')),
                    new Row('Start date', $r->is->date('start_date')),
                    new Row('Reason', $r->is->text('reason')),
                ],
                $start,
            ),

            Action::BANK_IMPORTED => new Kind(
                Group::Bank,
                static function (Record $r): string {
                    $new = Words::counted($r->is->whole('new_count'), 'new line', 'new lines');
                    $for = Words::after(' for ', $r->is->account('account_id'));

                    return $r->is->raw('format') === 'typed'
                        ? "Bank lines typed{$for}, {$new}"
                        : 'Bank file'.Words::after(' ', $r->is->bankText('file_name'))." brought in{$for}, {$new}";
                },
                static function (Record $r): array {
                    $r->is->leave('sha256');

                    return [
                        new Row('Account', $r->is->account('account_id')),
                        new Row('File', $r->is->bankText('file_name')),
                        new Row('Kind of file', $r->is->oneOf('format', ['csv' => 'CSV', 'ofx' => 'OFX', 'qfx' => 'QFX', 'typed' => 'Typed by hand'])),
                        new Row('Size', ($bytes = $r->is->whole('size_bytes')) === null ? '' : Figures::fileSize($bytes)),
                        new Row('First line', $r->is->date('first_date')),
                        new Row('Last line', $r->is->date('last_date')),
                        new Row("The bank's balance", $r->is->balance('bank_balance_minor', 'account_id')),
                        new Row('Balance on', $r->is->date('bank_balance_date')),
                        new Row($r->is->raw('format') === 'typed' ? 'Lines typed' : 'Lines in the file', self::number($r->is, 'file_lines')),
                        new Row('New lines', self::number($r->is, 'new_count')),
                        new Row('Already here', self::number($r->is, 'already_here_count', false)),
                        new Row('Looked like one already here', self::number($r->is, 'looks_alike_count', false)),
                        new Row('Before the bank start', self::number($r->is, 'before_start_count', false)),
                        new Row('In a finished statement', self::number($r->is, 'reconciled_count', false)),
                        new Row('Left out', self::number($r->is, 'left_out_count', false)),
                    ];
                },
                $import,
            ),
            Action::BANK_IMPORT_TAKEN_OFF => new Kind(
                Group::Bank,
                static function (Record $r): string {
                    $file = $r->subject('bank_import')?->file_name;
                    $name = $file === null ? '' : (new Values(['name' => $file], $r->names))->bankText('name');

                    return ($name === '' ? 'Bank lines brought in' : "Bank file {$name}").Words::after(' for ', $r->is->account('account_id')).' taken off';
                },
                static fn (Record $r): array => [
                    new Row('Account', $r->is->account('account_id')),
                    new Row('Lines taken off', self::number($r->is, 'lines')),
                    new Row('Reason', $r->is->text('reason')),
                ],
                $import,
            ),

            Action::BANK_ACCOUNT_REMEMBERED => new Kind(
                Group::Bank,
                static function (Record $r): string {
                    $account = self::accountOf($r);

                    return match ($r->is->keys()) {
                        ['last_four'] => 'Bank number'.Words::after(' ending in ', $r->is->text('last_four')).' remembered'.Words::after(' for ', $account),
                        ['csv_answers'] => 'Way of reading CSV files remembered'.Words::after(' for ', $account),
                        ['sign_answer'] => 'Way of reading amounts remembered'.Words::after(' for ', $account),
                        default => 'Way of reading bank files remembered'.Words::after(' for ', $account),
                    };
                },
                self::remembered(...),
                $account,
            ),
            Action::BANK_ACCOUNT_NUMBER_FORGOTTEN => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Bank number'.Words::after(' ending in ', $r->was->text('last_four')).' forgotten'.Words::after(' for ', self::accountOf($r)),
                self::remembered(...),
                $account,
            ),

            Action::BANK_MATCHED => new Kind(
                Group::Bank,
                static function (Record $r): string {
                    $of = Words::after(' of ', $r->is->account('account_id'));
                    $lines = $r->is->count('bank_lines') ?? 1;
                    [$document] = self::document($r);

                    return match ($r->is->raw('made')) {
                        'recorded', 'returned' => ($document === '' ? 'A document' : $document)." recorded from a bank line{$of}",
                        default => ($lines === 1 ? 'Bank line' : "{$lines} bank lines")."{$of} matched",
                    }.Words::after(', ', $r->is->money('amount_minor'));
                },
                static function (Record $r): array {
                    [$document, $route, $id] = self::document($r);
                    $rule = $r->names->get('bank_rule', $r->is->whole('rule_id'));

                    return [
                        new Row('Account', $r->is->account('account_id')),
                        new Row('How', $r->is->oneOf('made', ['matched' => 'Matched to what was in the books', 'recorded' => 'Recorded from the bank line', 'returned' => 'The bank returned the payment'])),
                        $route === null ? null : $r->link('Recorded as', $document, $route, $id),
                        new Row('Suggested by the bank rule', $rule === null ? '' : (new Values(['text' => $rule->text], $r->names))->bankText('text')),
                        new Row('Amount', $r->is->money('amount_minor')),
                        new Row('Bank lines', (string) $r->is->count('bank_lines')),
                        new Row('Lines in the books', ($count = $r->is->count('ledger_lines')) === 0 ? '' : (string) $count),
                        new Row('Items of the bank start', ($count = $r->is->count('start_items')) === 0 ? '' : (string) $count),
                        new Row('Reason', $r->is->text('reason')),
                    ];
                },
                $match,
            ),
            Action::BANK_MATCH_TAKEN_OFF => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Match'.Words::after(' on ', $r->is->account('account_id')).' taken off',
                static fn (Record $r): array => [
                    new Row('Account', $r->is->account('account_id')),
                    new Row('How it was made', $r->is->oneOf('made', ['matched' => 'Matched to what was in the books', 'recorded' => 'Recorded from the bank line', 'returned' => 'The bank returned the payment'])),
                    new Row('Reason', $r->is->text('reason')),
                ],
                $match,
            ),

            Action::DEPOSIT_RECORDED => new Kind(
                Group::Bank,
                static fn (Record $r): string => Words::numbered('Deposit', $r->id()).Words::after(' of ', $r->is->money('amount_minor')).Words::after(' into ', $r->is->account('account_id')).' recorded',
                static fn (Record $r): array => [
                    new Row('Deposit', Words::numbered('Deposit', $r->id())),
                    new Row('Date', $r->is->date('deposit_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('Into', $r->is->account('account_id')),
                    new Row('Payments in it', Words::listed(array_map(static fn (int $id): string => "Payment {$id}", $r->is->ids('payments')))),
                    new Row('From', $r->is->joined('lines', Words::onAccount(...))),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                $deposit,
            ),
            Action::DEPOSIT_RETURNED => new Kind(
                Group::Bank,
                static fn (Record $r): string => Words::numbered('Payment', $r->is->whole('payment')).Words::after(' of ', $r->is->money('amount_minor')).' returned by the bank',
                static fn (Record $r): array => [
                    new Row('Return', Words::numbered('Return', $r->id())),
                    new Row('Payment', Words::numbered('Payment', $r->is->whole('payment'))),
                    new Row('It had been in', ($in = $r->is->whole('deposit')) === null ? '' : "Deposit {$in}"),
                    new Row('Date', $r->is->date('deposit_date')),
                    new Row('Amount', $r->is->money('amount_minor')),
                    new Row('From', $r->is->account('account_id')),
                    $r->entryNumbered('Entry', $r->is, 'entry'),
                ],
                $deposit,
            ),
            Action::DEPOSIT_VOIDED => new Kind(
                Group::Bank,
                static fn (Record $r): string => self::deposit($r).' voided',
                static fn (Record $r): array => [new Row(self::depositWord($r), self::deposit($r)), ...Words::void($r)],
                $deposit,
            ),

            Action::BANK_RULE_MADE => self::rule('made', $rule),
            Action::BANK_RULE_CHANGED => self::rule('changed', $rule),
            Action::BANK_RULE_REMOVED => self::rule('removed', $rule),
            Action::BANK_RULES_REORDERED => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Bank rules put in another order',
                static function (Record $r): array {
                    $order = static fn (Values $of): string => implode('; ', array_map(static function (int $id) use ($r): string {
                        $rule = $r->names->get('bank_rule', $id);

                        return $rule === null ? 'a rule no longer there' : '"'.(new Values(['text' => $rule->text], $r->names))->bankText('text').'"';
                    }, $of->ids('rules')));

                    return [$r->change('Order', 'rules', $order)];
                },
                static fn (Record $r): ?Row => $r->link('Bank rules', 'The list of rules', 'bank.rules'),
            ),

            Action::STATEMENT_FINISHED => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Statement'.Words::after(' of ', $r->is->account('account_id')).Words::after(' to ', $r->is->date('end_date')).' finished'.Words::after(', closing balance ', $r->is->balance('closing_minor', 'account_id')),
                static function (Record $r): array {
                    $r->is->leave('last_entry_id', 'last_match_id');

                    return [
                        new Row('Account', $r->is->account('account_id')),
                        new Row('Statement to', $r->is->date('end_date')),
                        new Row('Closing balance', $r->is->balance('closing_minor', 'account_id')),
                        new Row('Balance in the books', $r->is->balance('book_minor', 'account_id')),
                        new Row('Bank lines', self::number($r->is, 'bank_line_count')),
                        new Row('Not yet at the bank', self::countAndSum($r->is, 'outstanding_count', 'outstanding_minor')),
                        new Row('On the other side of the end date', self::countAndSum($r->is, 'straddling_count', 'straddling_minor')),
                    ];
                },
                $statement,
            ),
            Action::STATEMENT_UNDONE => new Kind(
                Group::Bank,
                static fn (Record $r): string => 'Statement'.Words::after(' of ', $r->is->account('account_id')).Words::after(' to ', $r->is->date('end_date')).' undone',
                static fn (Record $r): array => [
                    new Row('Account', $r->is->account('account_id')),
                    new Row('Statement to', $r->is->date('end_date')),
                    new Row('Reason', $r->is->text('reason')),
                ],
                $statement,
            ),
        ];
    }

    /** @param  Closure(Record): (Row|null)  $about */
    private static function rule(string $verb, Closure $about): Kind
    {
        $fields = [
            'Text looked for' => ['text', static fn (Values $of): string => $of->bankText('text')],
            'How it is looked for' => ['how', static fn (Values $of): string => ($how = $of->oneOf('how', RuleWords::HOW)) === '' ? '' : "The description {$how} it"],
            'On the account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
            'Which way' => ['direction', static fn (Values $of): string => $of->oneOf('direction', RuleWords::WAY)],
            'Amount' => ['amount_minor', static fn (Values $of): string => $of->money('amount_minor')],
            'Recorded as' => ['kind', static fn (Values $of): string => $of->oneOf('kind', self::recordedAs())],
            'Vendor' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
            'To the account' => ['to_account_id', static fn (Values $of): string => $of->account('to_account_id')],
            'Memo' => ['memo', static fn (Values $of): string => $of->bankText('memo')],
        ];

        return new Kind(
            Group::Bank,
            static function (Record $r) use ($verb): string {
                $text = $r->was->has('text') ? $r->was->bankText('text') : $r->is->bankText('text');
                $now = $r->subject('bank_rule')?->text;
                $text = $text === '' && $now !== null ? (new Values(['text' => $now], $r->names))->bankText('text') : $text;

                return 'Bank rule'.($text === '' ? '' : " for \"{$text}\"")." {$verb}";
            },
            static function (Record $r) use ($verb, $fields): array {
                $r->is->leave('sort_order');

                return $verb === 'changed' ? $r->changes($fields) : array_map(static fn (string $label): Row => new Row($label, $fields[$label][1]($r->any())), array_keys($fields));
            },
            $about,
        );
    }

    /** @return array<string, string> */
    private static function recordedAs(): array
    {
        $words = [];

        foreach (RecordAs::cases() as $kind) {
            $words[$kind->value] = RecordWords::name($kind);
        }

        return $words;
    }

    /** What is remembered for an account's files: never more of its number than the last four, and never what stands for it. @return list<Row|null> */
    private static function remembered(Record $r): array
    {
        foreach ([$r->was, $r->is] as $of) {
            $of->leave('file_key');
        }

        $fields = [
            'Number ends in' => ['last_four', static fn (Values $of): string => substr($of->text('last_four'), -4)],
            'Purchases in its CSV files' => ['sign_answer', static fn (Values $of): string => $of->oneOf('sign_answer', ['minus' => 'With a minus', 'plus' => 'Without a minus'])],
            'How its CSV files are read' => ['csv_answers', self::csvAnswers(...)],
        ];

        return $r->entry->old_values === null
            ? array_map(static fn (string $label): Row => new Row($label, $fields[$label][1]($r->is)), array_keys($fields))
            : $r->changes($fields);
    }

    /** 'Date in "Posted" as MM/DD/YYYY; description in "Details"; amount in "Amount"': which columns are which. */
    private static function csvAnswers(Values $of): string
    {
        $answers = $of->inside('csv_answers');

        if ($answers === null) {
            return '';
        }

        $answers->leave('headings', 'has_headings');
        $said = [];

        foreach (['date' => 'date', 'description' => 'description', 'amount' => 'amount', 'out' => 'money out', 'in' => 'money in', 'memo' => 'memo', 'check_number' => 'check number', 'balance' => 'balance'] as $key => $what) {
            $column = $answers->text($key);

            if ($column !== '') {
                $said[] = "{$what} in \"{$column}\"".($key === 'date' ? Words::after(' as ', $answers->text('date_format')) : '');
            }
        }

        $mark = $answers->oneOf('decimal_mark', ['.' => 'a point', ',' => 'a comma']);

        return ucfirst(implode('; ', [...$said, ...($mark === '' ? [] : ["cents after {$mark}"])]));
    }

    /** "1, −$120.00": how many and their sum. */
    private static function countAndSum(Values $of, string $count, string $sum): string
    {
        $many = $of->whole($count);
        $minor = $of->whole($sum);

        return $many === null || $many === 0 ? '' : number_format($many).($minor === null ? '' : ', '.Settling::words($minor));
    }

    private static function number(Values $of, string $key, bool $zero = true): string
    {
        $number = $of->whole($key);

        return $number === null || ($number === 0 && ! $zero) ? '' : number_format($number);
    }

    /**
     * What the line became, its page and its id: "Expense 31", "Return 3", "Void of Payment 17".
     *
     * @return array{string, string|null, int|null}
     */
    private static function document(Record $r): array
    {
        $types = ['void', ...array_keys(self::DOCUMENTS)];
        $type = $r->is->oneOf('document_type', array_combine($types, $types));
        $id = $r->is->whole('document_id');
        $void = $type === 'void' ? $r->names->get('void', $id) : null;

        if ($void !== null) {
            [$type, $id] = [(string) $void->document_type, (int) $void->document_id];
        }

        if (! isset(self::DOCUMENTS[$type])) {
            return ['', null, null];
        }

        return [($void === null ? '' : 'Void of ').match ($type) {
            Expense::DOCUMENT_TYPE => Words::expense($r, $id),
            Deposit::DOCUMENT_TYPE => Words::numbered($r->names->get('deposit', $id)?->kind === Deposit::KIND_RETURN ? 'Return' : 'Deposit', $id),
            default => Words::numbered(self::DOCUMENTS[$type][0], $id),
        }, self::DOCUMENTS[$type][1], $id];
    }

    private static function depositWord(Record $r): string
    {
        return $r->entry->action === Action::DEPOSIT_RETURNED || $r->subject('deposit')?->kind === Deposit::KIND_RETURN ? 'Return' : 'Deposit';
    }

    private static function deposit(Record $r): string
    {
        return Words::numbered(self::depositWord($r), $r->id());
    }

    /** The account the record is about, by its own id. */
    private static function accountOf(Record $r): string
    {
        $account = $r->subject('account');

        return $account === null ? '' : Values::accountName($account);
    }

    private static function ofAccount(Record $r, string $of, string $label, string $route): ?Row
    {
        $row = $r->subject($of);

        return $row === null ? null : $r->link($label, 'The '.lcfirst($label), $route);
    }
}
