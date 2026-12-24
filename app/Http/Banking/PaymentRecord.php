<?php

namespace App\Http\Banking;

use App\Http\Books\Problems;
use App\Http\Controllers\Sales\PaymentsController;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\CustomerPayments;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Http\Request;

/**
 * One customer's payment from a bank line: the payment form's own way of
 * filling the invoices, the oldest due first, and of keeping what is over as
 * credit (App\Http\Controllers\Sales\PaymentsController says how the tick works).
 */
final class PaymentRecord extends RecordForm
{
    private string $customer = '';

    private string $date = '';

    private string $method = '';

    private string $reference = '';

    private string $memo = '';

    /** @var array<int, string> invoice id => amount as typed */
    private array $rows = [];

    private bool $keep = false;

    protected function fill(array $fields): void
    {
        [$this->date, $this->method, $this->reference, $this->memo] = [(string) $fields['payment_date'], (string) ($fields['method'] ?? ''), (string) ($fields['reference'] ?? ''), (string) $fields['memo']];
    }

    protected function typed(Request $request): void
    {
        [$this->customer, $this->date, $this->method, $this->reference, $this->memo] = array_map(static fn (string $name): string => self::text($request, $name), ['customer', 'date', 'method', 'reference', 'memo']);
        $given = $request->input('apply');

        foreach (is_array($given) ? $given : [] as $invoiceId => $typed) {
            if (preg_match('/\A\d{1,18}\z/', (string) $invoiceId) === 1) {
                $this->rows[(int) $invoiceId] = is_string($typed) ? trim($typed) : '';
            }
        }

        // The tick keeps the very amount it was shown with.
        $this->keep = $request->input('keep') === '1' && self::text($request, 'shown_left') === (string) $this->sums()['left'];
    }

    public function pressed(Request $request, Problems $problems): void
    {
        $changed = $this->customer !== self::text($request, 'shown_customer') || $this->date !== self::text($request, 'shown_date');

        if ($changed && ctype_digit($this->customer) && Dates::isDate($this->date)) {
            $this->rows = [];
            $this->keep = false;

            foreach (app(CustomerPayments::class)->proposeFill((int) $this->customer, $this->date, $this->amount())['rows'] as $row) {
                $this->rows[$row['invoice_id']] = $row['amount_minor'] === 0 ? '' : Settling::typed($row['amount_minor']);
            }
        }
    }

    /** @return array{applied: int, left: int} an amount that can't be read counts nothing */
    private function sums(): array
    {
        $quiet = new Problems;
        $applied = array_sum(array_map(static fn (string $typed): int => (int) Settling::amount($typed, $quiet, 'x', 'x'), $this->rows));

        return ['applied' => $applied, 'left' => $this->amount() - $applied];
    }

    /** @return list<array{invoice_id: int, amount_minor: int}> */
    private function applied(Problems $problems): array
    {
        $rows = [];

        foreach ($this->rows as $invoiceId => $typed) {
            $minor = Settling::amount($typed, $problems, "a-{$invoiceId}", 'the amount applied to '.Invoice::query()->whereKey($invoiceId)->value('number'));

            if ($minor !== null && $minor !== 0) {
                $rows[] = ['invoice_id' => $invoiceId, 'amount_minor' => $minor];
            }
        }

        return $rows;
    }

    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => ctype_digit($this->customer) ? (int) $this->customer : null,
            'payment_date' => $this->date, 'method' => $this->method, 'reference' => $this->reference, 'memo' => $this->memo,
            'applications' => $this->applied($problems), 'keep_credit' => $this->keep,
        ];
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        PaymentsController::refused(app(CustomerPayments::class), $this->aboutTheLine($refusals, $problems), $this->applied(new Problems), ['customer' => $this->customer, 'date' => $this->date], $problems);
    }

    public function hidden(): array
    {
        $hidden = $this->carried() + [
            'customer' => $this->customer, 'date' => $this->date, 'method' => $this->method, 'reference' => $this->reference, 'memo' => $this->memo,
            'shown_customer' => $this->customer, 'shown_date' => $this->date, 'shown_left' => (string) $this->sums()['left'],
        ] + ($this->keep ? ['keep' => '1'] : []);

        foreach ($this->rows as $invoiceId => $typed) {
            $hidden["apply[{$invoiceId}]"] = $typed;
        }

        return $hidden;
    }

    public function data(): array
    {
        $contact = $this->contact();

        return [
            'form' => ['customer' => $this->customer, 'date' => $this->date, 'method' => $this->method, 'reference' => $this->reference, 'memo' => $this->memo, 'rows' => $this->rows, 'keep' => $this->keep],
            'contact' => $contact,
            'open' => $contact !== null && Dates::isDate($this->date) ? app(CustomerPayments::class)->openInvoices($contact->id, $this->date) : [],
            'customers' => SalesChoices::customers($contact === null ? [] : [$contact->id]),
            ...$this->sums(),
        ];
    }

    public function facts(): array
    {
        return array_values(array_filter([
            ['Customer', (string) $this->contact()?->name, null],
            ['Method', Settling::method($this->method, $this->reference), null],
            self::fact('Memo', $this->memo),
        ]));
    }

    public function about(array $lines): array
    {
        $rows = $this->applied(new Problems);
        $numbers = Invoice::query()->whereIn('id', array_column($rows, 'invoice_id'))->pluck('number', 'id');
        $left = $this->sums()['left'];

        return array_values(array_filter([
            $rows === [] ? null : 'It pays '.implode(', ', array_map(static fn (array $row): string => Settling::words($row['amount_minor'])." of {$numbers[$row['invoice_id']]}", $rows)).'.',
            $left > 0 ? Settling::words($left)." is kept as {$this->contact()?->name}'s credit." : null,
        ]));
    }

    public function date(): string
    {
        return $this->date;
    }

    public function dateField(): string
    {
        return 'p-date';
    }

    private function contact(): ?Contact
    {
        return ctype_digit($this->customer) ? Contact::query()->find((int) $this->customer) : null;
    }
}
