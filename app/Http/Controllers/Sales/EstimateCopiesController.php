<?php

namespace App\Http\Controllers\Sales;

use App\Estimates\CopyPreview;
use App\Estimates\EstimateCopies;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\EstimateWords;
use App\Invoicing\RequestKeys;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Make an invoice" of an estimate (mockups/books-0.13, choose-lines and
 * choose-lines-refused): the lines to copy to an invoice draft are chosen, and
 * the draft's own form opens. The page starts with every line still left
 * chosen, says where each other line is already, and asks for a tick to take
 * one of those again. The rules, the words that say where a line is and what
 * is left are EstimateCopies'; it posts nothing.
 *
 * The form has a request key: sent twice, it makes one draft, and the second
 * time opens it.
 */
class EstimateCopiesController extends Controller
{
    public function __construct(private readonly EstimateCopies $copies) {}

    public function create(Estimate $estimate): Response|RedirectResponse
    {
        $preview = $this->copies->preview($estimate);

        if (! $preview->reading->mayBeInvoiced()) {
            // Its page says why, and what to do first.
            return redirect()->route('sales.estimates.show', $estimate);
        }

        return $this->page($preview, false, RequestKeys::make(), new Problems);
    }

    public function store(Request $request, Estimate $estimate): Response|RedirectResponse
    {
        $lines = self::lines($request);
        $again = $request->input('again') === '1';
        $key = $request->input('key');
        $key = is_string($key) && preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();

        try {
            $draft = $this->copies->toInvoiceDraft($estimate, $lines, $again, $key);
        } catch (Refused $refused) {
            $preview = $this->copies->preview($estimate, $lines, $again);
            $problems = new Problems;
            EstimateWords::copying($refused->refusals(), $preview->reading, $problems);

            return $this->page($preview, $again, $key, $problems, 422);
        }

        return redirect()->route('sales.drafts.edit', $draft);
    }

    private function page(CopyPreview $preview, bool $again, string $key, Problems $problems, int $code = 200): Response
    {
        return response()->view('estimates.copy', [
            'estimate' => $preview->reading->estimate,
            'preview' => $preview,
            'contact' => Contact::query()->find($preview->reading->estimate->contact_id),
            'again' => $again,
            'key' => $key,
            'problems' => $problems,
        ], $code);
    }

    /**
     * The line numbers ticked. Anything sent that is not one becomes 0, which
     * is no line of any estimate, so it is refused as such.
     *
     * @return list<int>
     */
    private static function lines(Request $request): array
    {
        $sent = $request->input('lines');

        return array_map(static fn (mixed $line): int => is_string($line) && ctype_digit($line) ? (int) $line : 0, is_array($sent) ? array_values($sent) : []);
    }
}
