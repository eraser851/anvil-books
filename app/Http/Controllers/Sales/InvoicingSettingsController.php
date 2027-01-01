<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoicingSettings;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\WriteOff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Settings › Invoicing (mockups/books-0.7: settings-invoicing,
 * settings-invoicing-number): the terms and note on new invoices, the next
 * number of each document sequence (forward only), and the invoicing start
 * date: offered as the books' start date, and fixed, said plainly, once any
 * document exists. One Save; everything it asks is checked, every reason said
 * at once, and nothing is kept unless all of it is.
 */
class InvoicingSettingsController extends Controller
{
    /** Each sequence on the form: key => [field name, id on the page, label, its prefix's label]. */
    private const NUMBERS = [
        DocumentNumbers::INVOICE => ['invoice_next', 's-inv-next', 'Next invoice number', 'Invoice prefix'],
        DocumentNumbers::CREDIT_NOTE => ['credit_next', 's-cn-next', 'Next credit note number', 'Credit note prefix'],
        DocumentNumbers::CARRIED_IN_CREDIT => ['carried_in_next', 's-ci-next', 'Next carried-in credit number', 'Carried-in credit prefix'],
    ];

    public function __construct(
        private readonly InvoicingSettings $settings,
        private readonly DocumentNumbers $numbers,
    ) {}

    public function edit(): Response
    {
        $values = [
            'terms' => (string) $this->settings->termsDays(),
            'note' => (string) $this->settings->note(),
            'start_date' => (string) $this->settings->suggestedStartDate(),
        ];

        foreach (self::NUMBERS as $key => [$field]) {
            $values[$field] = (string) self::digits($this->numbers->peek($key));
        }

        return $this->page($values, new Problems);
    }

    public function update(Request $request): Response|RedirectResponse
    {
        $text = static fn (string $key): string => is_string($request->input($key)) ? trim((string) $request->input($key)) : '';
        $values = ['terms' => $text('terms_days'), 'note' => $text('note'), 'start_date' => $text('start_date')];
        $problems = new Problems;
        $fixed = self::startFixed();

        if (! ctype_digit($values['terms']) || (int) $values['terms'] > InvoicingSettings::MAX_TERMS_DAYS) {
            $problems->add(Reasons::sentence(Reasons::TERMS_INVALID), 's-terms');
        }

        if (! $fixed && $values['start_date'] !== '' && ! Dates::isDate($values['start_date'])) {
            $problems->add('Enter the invoicing start date as a whole date, such as 2027-02-01.', 's-start');
        }

        $next = [];

        foreach (self::NUMBERS as $key => [$field, $id, $label]) {
            $values[$field] = $text($field);

            if (! ctype_digit($values[$field]) || strlen($values[$field]) > 9) {
                $problems->add("{$label}: give a whole number, such as ".self::digits($this->numbers->peek($key)).'.', $id);
            } else {
                $next[$key] = (int) $values[$field];
            }
        }

        if ($problems->any()) {
            return $this->page($values, $problems, 422);
        }

        $fields = ['terms_days' => (int) $values['terms'], 'note' => $values['note'] === '' ? null : $values['note']];

        if (! $fixed) {
            $fields['start_date'] = $values['start_date'] === '' ? null : $values['start_date'];
        }

        try {
            DB::transaction(function () use ($fields, $next, $problems): void {
                $refusals = [];

                // The sequences before the ledger, which changing the settings holds: a document being issued has
                // its sequence and waits for the ledger.
                foreach (array_keys($next) as $key) {
                    $this->numbers->hold($key);
                }

                try {
                    $this->settings->change($fields);
                } catch (Refused $refused) {
                    foreach ($refused->refusals() as $refusal) {
                        $this->settingsProblem($refusal, $problems);
                    }
                    $refusals[] = $refused;
                }

                foreach ($next as $key => $number) {
                    try {
                        $this->numbers->setNext($key, $number);
                    } catch (Refused $refused) {
                        $this->numberProblem($key, $refused->reason(), $refused->refusals()[0]->sentence, $problems);
                        $refusals[] = $refused;
                    }
                }

                if ($refusals !== []) {
                    throw $refusals[0];
                }
            });
        } catch (Refused) {
            return $this->page($values, $problems, 422);
        }

        return redirect()->route('invoicing-settings.edit')->with('status', 'The invoicing settings were saved.');
    }

    /** @param array<string, string> $values */
    private function page(array $values, Problems $problems, int $code = 200): Response
    {
        $startDate = $this->settings->startDate();
        $last = [];

        foreach (array_keys(self::NUMBERS) as $key) {
            $last[$key] = self::lastGiven($key, $this->numbers->peek($key));
        }

        return response()->view('invoicing.settings.edit', [
            'values' => $values,
            'problems' => $problems,
            'startDate' => $startDate,
            'fixed' => self::startFixed(),
            'suggested' => $this->settings->suggestedStartDate(),
            'receivables' => LedgerAccount::query()->where('role', 'receivables')->first(),
            'prefixes' => array_map(static fn (array $sequence): string => $sequence[0], DocumentNumbers::SEQUENCES),
            'numbers' => self::NUMBERS,
            'last' => $last,
            'today' => Clock::date(),
        ], $code);
    }

    private function settingsProblem(Refusal $refusal, Problems $problems): void
    {
        $field = match ($refusal->reason) {
            Reasons::TERMS_INVALID => 's-terms',
            Reasons::TOO_LONG => 's-note',
            Reasons::START_DATE_FIXED, Reasons::DATE_INVALID, Reasons::BEFORE_BOOKS_START, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::START_DATE_BEFORE_RECEIVABLES => 's-start',
            default => null,
        };

        $problems->add($refusal->sentence, $field);
    }

    private function numberProblem(string $key, string $reason, string $sentence, Problems $problems): void
    {
        [, $id] = self::NUMBERS[$key];
        $last = self::lastGiven($key, $this->numbers->peek($key));
        $next = self::digits($this->numbers->peek($key));

        if ($reason === Reasons::NEXT_NUMBER_NOT_FORWARD && $last !== null && ! str_starts_with($sentence, 'The next number is at most')) {
            $kind = $key === DocumentNumbers::INVOICE ? 'Invoice numbers' : ($key === DocumentNumbers::CREDIT_NOTE ? 'Credit note numbers' : 'Carried-in credit numbers');
            $problems->add(
                sprintf('%s are given once and never again: %s was given on %s, so the next number can be %d or higher.', $kind, $last['number'], Dates::words($last['date']), $next),
                $id,
                sprintf('%s has been given. The next number can be %d or higher.', $last['number'], $next),
            );

            return;
        }

        $problems->add($sentence, $id);
    }

    /**
     * The number given last in a sequence, and the date it was given, or null
     * when none has been given.
     *
     * @return array{number: string, date: string}|null
     */
    private static function lastGiven(string $key, string $nextNumber): ?array
    {
        [$prefix, $padding] = DocumentNumbers::SEQUENCES[$key];
        $previous = self::digits($nextNumber) - 1;

        if ($previous < 1) {
            return null;
        }

        $number = $prefix.str_pad((string) $previous, $padding, '0', STR_PAD_LEFT);
        $document = $key === DocumentNumbers::INVOICE
            ? Invoice::query()->where('kind', Invoice::KIND_INVOICE)->where('number', $number)->first(['number', 'issued_at'])
            : CreditNote::query()->where('number', $number)->first(['number', 'issued_at']);

        if ($document === null || $document->issued_at === null) {
            return null;
        }

        return ['number' => $number, 'date' => Clock::local($document->issued_at)->format('Y-m-d')];
    }

    /** "INV-1045" → 1045. */
    private static function digits(string $number): int
    {
        return (int) preg_replace('/\D/', '', $number);
    }

    /** Whether any document exists, so the start date is fixed. */
    private static function startFixed(): bool
    {
        return Invoice::query()->exists() || CreditNote::query()->exists() || CustomerPayment::query()->exists()
            || CustomerRefund::query()->exists() || WriteOff::query()->exists();
    }
}
