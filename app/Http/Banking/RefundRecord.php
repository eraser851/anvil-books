<?php

namespace App\Http\Banking;

use App\Http\Books\Problems;
use App\Http\Controllers\Sales\CreditController;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Models\Contact;
use Illuminate\Http\Request;

/** A customer's credit paid back, from a bank line. */
final class RefundRecord extends RecordForm
{
    /** @var array{customer: string, date: string, method: string, reference: string, memo: string} */
    private array $form;

    protected function fill(array $fields): void
    {
        $this->form = ['customer' => (string) ($fields['contact_id'] ?? ''), 'date' => (string) $fields['refund_date'], 'method' => (string) ($fields['method'] ?? ''), 'reference' => (string) ($fields['reference'] ?? ''), 'memo' => (string) $fields['memo']];
    }

    protected function typed(Request $request): void
    {
        $text = static fn (string $name): string => self::text($request, $name);
        $this->form = ['customer' => $text('customer'), 'date' => $text('date'), 'method' => $text('method'), 'reference' => $text('reference'), 'memo' => $text('memo')];
    }

    public function fields(Problems $problems): array
    {
        return [
            'contact_id' => ctype_digit($this->form['customer']) ? (int) $this->form['customer'] : null,
            'refund_date' => $this->form['date'], 'method' => $this->form['method'], 'reference' => $this->form['reference'], 'memo' => $this->form['memo'],
        ];
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        CreditController::refundRefused($this->aboutTheLine($refusals, $problems), $problems);
    }

    public function hidden(): array
    {
        return $this->carried() + $this->form;
    }

    public function data(): array
    {
        $contact = $this->contact();

        return [
            'form' => $this->form, 'contact' => $contact,
            'credit' => $contact === null || ! Dates::isDate($this->form['date']) ? null : app(Settlements::class)->creditOn($contact->id, $this->form['date']),
            'customers' => SalesChoices::customers($contact === null ? [] : [$contact->id]),
        ];
    }

    public function facts(): array
    {
        return array_values(array_filter([
            ['Customer', (string) $this->contact()?->name, null],
            ['Method', Settling::method($this->form['method'], $this->form['reference']), null],
            self::fact('Memo', $this->form['memo']),
        ]));
    }

    public function about(array $lines): array
    {
        return ['It is drawn from their oldest credit first; Anvil Books records which payment or credit note it came from.'];
    }

    public function date(): string
    {
        return $this->form['date'];
    }

    public function dateField(): string
    {
        return 'r-date';
    }

    private function contact(): ?Contact
    {
        return ctype_digit($this->form['customer']) ? Contact::query()->find((int) $this->form['customer']) : null;
    }
}
