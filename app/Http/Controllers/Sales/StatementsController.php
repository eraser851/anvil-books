<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Statements;
use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A customer's statement for two dates (mockups/books-0.7: statement,
 * pdf-statement): the page (App\Invoicing\Statements) and its PDF, made when
 * asked (App\Invoicing\InvoicePdfs::statement), shown in the browser to print
 * or downloaded (?download=1). Nothing is stored. Without a customer the page
 * is its form; a customer that isn't one, a date that can't be read, or a
 * "from" after the "to" is said on the form.
 */
class StatementsController extends Controller
{
    public function __construct(private readonly Statements $statements, private readonly InvoicingSettings $settings) {}

    public function show(Request $request): Response
    {
        [$contact, $from, $to, $problems] = $this->asked($request);

        if ($contact === null || $from === null || $to === null) {
            return $this->page($request, null, $contact, $from, $to, $problems);
        }

        return $this->page($request, $this->statements->for($contact->id, $from, $to), $contact, $from, $to, $problems);
    }

    public function pdf(Request $request, InvoicePdfs $pdfs): Response
    {
        [$contact, $from, $to, $problems] = $this->asked($request);

        if ($contact === null || $from === null || $to === null) {
            return $this->page($request, null, $contact, $from, $to, $problems);
        }

        $bytes = $pdfs->statement($this->statements->for($contact->id, $from, $to), Clock::now());
        $name = 'statement-'.$contact->id.'-'.$from.'-to-'.$to.'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The customer and dates asked for, each null when it isn't given or
     * can't be used, and what to say about them.
     *
     * @return array{0: Contact|null, 1: string|null, 2: string|null, 3: Problems}
     */
    private function asked(Request $request): array
    {
        $problems = new Problems;
        $today = Clock::date();
        [$from, $to] = ReadingDates::between($request, substr($today, 0, 8).'01', $today, 'st-from', 'st-to', $problems);
        $typed = ReadingDates::typed($request, 'customer');
        $contact = null;

        if ($typed !== null) {
            $contact = ctype_digit($typed) ? Contact::query()->whereKey((int) $typed)->first() : null;

            if ($contact === null || (! $contact->is_customer && ! Invoice::query()->where('contact_id', $contact->id)->exists())) {
                $contact = null;
                $problems->add('That customer isn\'t one Anvil Books knows. Choose a customer from the list.', 'st-customer');
            }
        }

        return [$contact, $from, $to, $problems];
    }

    /** @param array<string, mixed>|null $statement */
    private function page(Request $request, ?array $statement, ?Contact $contact, ?string $from, ?string $to, Problems $problems): Response
    {
        return response()->view('invoicing.statements.show', [
            'statement' => $statement,
            'contact' => $contact,
            'customers' => Contact::query()->where('is_customer', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'retired_at']),
            'from' => ReadingDates::shown($request, 'from', $from ?? (ReadingDates::typed($request, 'from') === null ? substr(Clock::date(), 0, 8).'01' : null)),
            'to' => ReadingDates::shown($request, 'to', $to ?? (ReadingDates::typed($request, 'to') === null ? Clock::date() : null)),
            'problems' => $problems,
            'startDate' => $this->settings->startDate(),
        ], $problems->any() ? 422 : 200);
    }
}
