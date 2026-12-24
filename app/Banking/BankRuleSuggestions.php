<?php

namespace App\Banking;

use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankRule;

/**
 * What the bank rules say of an account's lines (the bank import plan's section
 * F): for each, the first rule in the person's order that fits it, and the form
 * it would record. Nothing is recorded or written here, and nothing is locked.
 *
 * Something in the books comes first: a line that BankSuggestions has an answer
 * for is offered as a match, and no rule speaks for it, or what is in the books
 * already would be recorded a second time. Rules speak only for the rest.
 *
 * NEVER AGAIN ON WHAT WAS UNDONE: once a match of a line that a rule suggested
 * is taken off, that rule is passed over for that line, whatever it says since;
 * the next one that fits may speak.
 *
 * The form is BankRecordings::startingForms()', so the amount, the account and
 * the date are the bank's, with the rule's vendor, account and memo in it. A
 * rule whose vendor or account was retired since still speaks, and says why
 * what it suggests can't be recorded: were it passed over in silence, a later
 * rule would take its lines.
 *
 * What it costs beside BankSuggestions': the same few queries whatever the
 * number of lines and rules.
 */
final class BankRuleSuggestions
{
    public function __construct(
        private readonly BankRules $rules,
        private readonly BankRecordings $recordings,
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /** @param  Suggestions  $beside  what BankSuggestions::read() gives for the account */
    public function read(Suggestions $beside): RuleSuggestions
    {
        $rest = [];

        foreach ($beside->lines as $line) {
            if ($line->answers === []) {
                $rest[$line->bankLineId] = $line;
            }
        }

        $start = $rest === [] ? null : $this->starts->standing($beside->accountId);
        $rules = $start === null ? null : $this->rules->inOrder()->load(['contact', 'toAccount']);

        if ($start === null || $rules === null || $rules->isEmpty()) {
            return new RuleSuggestions($beside->accountId, []);
        }

        $toTry = array_map(static fn (BankRule $rule, int $index): RuleToTry => new RuleToTry($rule, $index + 1), $rules->all(), array_keys($rules->all()));
        $undone = $this->matches->rulesTakenOff($this->lines->counting($start)->select('id'));
        $form = $this->recordings->startingForms($beside->accountId);
        $found = [];
        $rows = $this->matches->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE)->toBase()
            ->orderBy('line_date')->orderBy('id')->select(['id', 'account_id', 'line_date', 'amount_minor', 'description', 'check_number']);

        foreach ($rows->cursor() as $row) {
            $beforehand = $rest[(int) $row->id] ?? null;
            $words = $beforehand === null ? '' : IncomingLine::words((string) $row->description);

            foreach ($beforehand === null ? [] : $toTry as $try) {
                if ($try->fits($beside->accountId, (int) $row->amount_minor, $words) && ! in_array($try->rule->id, $undone[(int) $row->id] ?? [], true)) {
                    $line = (new BankLine)->newFromBuilder($row);
                    $kind = $try->kind ?? throw new \LogicException('A rule of no kind fits no line.');
                    $found[] = new SuggestedRecording(
                        $line->id, Dates::plain((string) $line->line_date), $line->amount_minor, (string) $line->description, $beforehand->attempt,
                        $try->rule->id, $try->place, $try->why(), $kind, self::filledIn($form($line, $kind), $try->rule, $kind, $line),
                        BankRules::named(BankRules::describe($try->rule), $try->rule->toAccount, $try->rule->contact),
                    );

                    break;
                }
            }
        }

        return new RuleSuggestions($beside->accountId, $found);
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private static function filledIn(array $form, BankRule $rule, RecordAs $kind, BankLine $line): array
    {
        // The bank's words may be longer than a memo; nobody types this one, so it is cut.
        $form = ['memo' => $rule->memo ?? mb_substr((string) $form['memo'], 0, BankRules::MEMO_LIMIT)] + $form;

        return $form + ($kind === RecordAs::Transfer
            ? [$line->amount_minor < 0 ? 'to_account_id' : 'from_account_id' => $rule->to_account_id]
            : ['contact_id' => $rule->contact_id, 'lines' => [['account_id' => $rule->to_account_id, 'amount_minor' => abs($line->amount_minor), 'memo' => null]]]);
    }
}
