<?php

namespace App\Http\Bills;

use Illuminate\Http\Request;

/**
 * A payment run's form as ticked (mockups/books-0.11, BM285), and its question
 * page's answer (BM286): beside the ticks, the question sends back what it
 * showed each bill is owed, which is what is paid, and a check number for each
 * vendor with the one it had suggested. Back at the bills, only the numbers a
 * person changed are kept: the others are suggested again for what is ticked
 * then.
 */
final class RunForm
{
    /**
     * @param  list<int>  $ticked  bill ids
     * @param  array<int, string>  $owed  bill id => cents, as the question showed
     * @param  array<int, string>  $checks  contact id => the number typed
     * @param  array<int, string>  $suggested  contact id => the number the question had suggested
     * @param  string  $told  a mark of what the question pointed out
     */
    private function __construct(
        public readonly string $date,
        public readonly string $account,
        public readonly string $method,
        public readonly array $ticked,
        public readonly array $owed,
        public readonly array $checks,
        public readonly array $suggested,
        public readonly string $told,
        public readonly string $key,
    ) {}

    /** The form as it is first opened: nothing ticked. */
    public static function blank(string $date, string $account, string $key): self
    {
        return new self($date, $account, 'check', [], [], [], [], '', $key);
    }

    public static function fromRequest(Request $request, string $today): self
    {
        $date = Sent::text($request, 'date');
        // The numbers changed on the question are of its account and method: with another of either they are suggested again.
        $same = Sent::text($request, 'checks_of') === Sent::text($request, 'account').' '.Sent::text($request, 'method');

        return new self(
            $date === '' ? $today : $date, Sent::text($request, 'account'), Sent::text($request, 'method'),
            array_keys(array_filter(Sent::byId($request, 'pay'), static fn (string $sent): bool => $sent === '1')),
            Sent::byId($request, 'owed'), $same ? Sent::byId($request, 'check') : [], Sent::byId($request, 'suggested'), Sent::text($request, 'told'), Sent::key($request),
        );
    }

    /** @return array<int, string> the numbers a person changed, one emptied too */
    public function changedChecks(): array
    {
        return array_filter($this->checks, fn (string $typed, int $contact): bool => $typed !== ($this->suggested[$contact] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The fields as App\Bills\BillPaymentRuns takes them.
     *
     * @param  bool  $answer  whether they are the question's answer: what it showed is owed, and every number as it stands
     * @return array<string, mixed>
     */
    public function fields(bool $answer): array
    {
        return [
            'payment_date' => $this->date,
            'account_id' => $this->account,
            'method' => $this->method,
            'bills' => array_map(fn (int $id): array => ['vendor_bill_id' => $id] + ($answer ? ['owed_minor' => $this->owed[$id] ?? '0'] : []), $this->ticked),
            'references' => $answer ? $this->checks : $this->changedChecks(),
        ];
    }

    /** @return array<string, string> the form as hidden fields, for the question */
    public function hidden(): array
    {
        return ['key' => $this->key, 'date' => $this->date, 'account' => $this->account, 'method' => $this->method, 'checks_of' => "{$this->account} {$this->method}"] + Sent::hidden('pay', array_fill_keys($this->ticked, '1'));
    }
}
