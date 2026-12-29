<?php

namespace App\Http\Sales;

use Anvil\Core\Money;
use App\Estimates\EstimateDraftView;
use App\Http\Books\Problems;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An estimate draft's form as typed (mockups/books-0.13, estimate-draft): who
 * it is for, its date, its last day, the introduction, the notes and the terms,
 * as text, so a refused form is drawn again with exactly what was typed. Its
 * lines are an invoice's, so InvoiceForm reads them; what else that form holds
 * stays empty here.
 *
 * A description is a box that wraps (R233). It is still one paragraph, as on
 * an invoice: a line break typed in it is read as a space.
 */
final class EstimateForm
{
    public function __construct(
        public readonly string $contact,
        public readonly string $date,
        public readonly string $goodUntil,
        public readonly string $introduction,
        public readonly string $notes,
        public readonly string $terms,
        public readonly InvoiceForm $typed,
        public readonly ?int $version,
        public readonly string $key,
    ) {}

    /** A new estimate's form: today's date, one empty line, and no last day (R232). */
    public static function blank(string $date): self
    {
        return new self('', $date, '', '', '', '', InvoiceForm::blank('', null), null, (string) Str::uuid());
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        $version = $text('version');
        $typed = InvoiceForm::fromRequest($request);

        return new self(
            $text('contact'), $text('estimate_date'), $text('good_until'), $text('introduction'), $text('notes'), $text('terms'),
            self::lines(array_map(static fn (array $row): array => ['description' => (string) preg_replace('/\s*\R\s*/u', ' ', $row['description'])] + $row, $typed->rows)),
            ctype_digit($version) && strlen($version) < 10 ? (int) $version : null,
            RequestKeys::postedFormKey($text('form_key')) ?? (string) Str::uuid(),
        );
    }

    /** The draft as saved, with $blank empty lines after its own (one when it has none). */
    public static function fromView(EstimateDraftView $view, int $blank = 0): self
    {
        $draft = $view->draft;
        $rows = array_map(static fn (array $line): array => [
            'item' => (string) $line['item_id'],
            'shown_item' => (string) $line['item_id'],
            'description' => (string) $line['description'],
            'quantity' => $line['quantity'] === null ? '' : InvoiceArithmetic::quantityText($line['quantity']),
            'price' => $line['unit_price_minor'] === null ? '' : Money::ofMinor($line['unit_price_minor'])->toPlainString(),
            'account' => (string) $line['account_id'],
            'taxable' => (bool) $line['taxable'],
        ], $view->lines);
        $typed = self::lines($rows);

        for ($i = 0; $i < ($rows === [] ? max(1, $blank) : $blank); $i++) {
            $typed = $typed->withRow();
        }

        return new self(
            (string) $draft->contact_id, (string) $view->estimateDate, (string) $view->goodUntil,
            (string) $draft->introduction, (string) $draft->notes, (string) $draft->terms,
            $typed, $draft->version, (string) ($draft->form_key ?? Str::uuid()),
        );
    }

    public function with(InvoiceForm $typed): self
    {
        return new self($this->contact, $this->date, $this->goodUntil, $this->introduction, $this->notes, $this->terms, $typed, $this->version, $this->key);
    }

    /** Whether nothing is typed in it but its date. */
    public function isEmpty(): bool
    {
        return [$this->contact, $this->goodUntil, $this->introduction, $this->notes, $this->terms] === ['', '', '', '', '']
            && $this->typed->blankRows() === count($this->typed->rows);
    }

    /**
     * The draft's fields as EstimateDrafts takes them, or null when something
     * typed can't be read: each problem is added, marked on its field.
     *
     * @return array<string, mixed>|null
     */
    public function fields(Problems $problems, bool $taxShown): ?array
    {
        foreach (['d-date' => [$this->date, 'estimate date'], 'd-good' => [$this->goodUntil, 'good-until date']] as $id => [$value, $words]) {
            if ($value !== '' && ! Dates::isDate($value)) {
                $problems->add("Enter the {$words} as a whole date, such as 2027-02-03.", $id);
            }
        }

        $typed = $this->typed->fields($problems, $taxShown);

        return $typed === null || $problems->any() ? null : [
            'contact_id' => ctype_digit($this->contact) ? (int) $this->contact : null,
            'estimate_date' => $this->date,
            'good_until' => $this->goodUntil,
            'introduction' => $this->introduction,
            'notes' => $this->notes,
            'terms' => $this->terms,
            'lines' => $typed['lines'],
        ];
    }

    /** @param list<array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool}> $rows */
    private static function lines(array $rows): InvoiceForm
    {
        return new InvoiceForm('', '', '', '', '', '', '', '', $rows, null, '');
    }
}
