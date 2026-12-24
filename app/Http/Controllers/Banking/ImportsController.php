<?php

namespace App\Http\Controllers\Banking;

use App\Banking\BankImports;
use App\Banking\BankLineReading;
use App\Http\Banking\BankPages;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatchLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The imports (the bank import plan's section D; mockups/books-0.9, "Imports"
 * and "Done"): the list, an import's own page, and taking one off whole, which
 * is one page with its reason. The rules are App\Banking\BankImports'.
 */
class ImportsController extends Controller
{
    public const PER_PAGE = 50;

    /** The matched lines named when an import can't be taken off. */
    private const MATCHED_SHOWN = 50;

    public const REASON_LIMIT = 200;

    public function __construct(private readonly BankImports $imports) {}

    public function index(): Response
    {
        return response()->view('bank.imports.index', [
            'imports' => BankImport::query()->with(['account', 'removal'])->orderByDesc('imported_at')->orderByDesc('id')->paginate(self::PER_PAGE),
        ]);
    }

    public function show(BankImport $import): Response
    {
        $import->load(['account', 'removal']);

        return response()->view('bank.imports.show', [
            'import' => $import,
            'account' => $import->account,
            'names' => BankPages::names([$import->imported_by, $import->removal?->removed_by]),
            'lines' => BankLine::query()->where('bank_import_id', $import->id)->orderBy('line_date')->orderBy('id')->paginate(100),
        ]);
    }

    /** The question, or what stands in the way. One already off goes to its page. */
    public function takeOffForm(BankImport $import, BankLineReading $lines): Response|RedirectResponse
    {
        return $import->removal()->exists() ? redirect()->route('bank.imports.show', $import) : $this->page($import, $lines, '', new Problems);
    }

    public function takeOff(Request $request, BankImport $import, BankLineReading $lines): Response|RedirectResponse
    {
        $reason = is_string($request->input('reason')) ? trim($request->input('reason')) : '';
        $again = $import->removal()->exists();

        try {
            $this->imports->takeOff($import, $reason);
        } catch (Refused $refused) {
            $problems = new Problems;
            // What stands in the way is on the page already; then a missing reason is not worth saying.
            $stays = array_column($this->imports->whyItStays($import), 'reason');

            foreach ($refused->refusals() as $refusal) {
                if ($stays === [] || in_array($refusal->reason, $stays, true)) {
                    $problems->add($refusal->sentence, in_array($refusal->reason, [Reasons::REASON_REQUIRED, Reasons::TOO_LONG], true) ? 'o-reason' : null);
                }
            }

            return $this->page($import, $lines, $reason, $problems, 422);
        }

        return redirect()->route('bank.imports.show', $import)->with('bank_import', $again ? 'off-again' : 'off');
    }

    private function page(BankImport $import, BankLineReading $lines, string $reason, Problems $problems, int $code = 200): Response
    {
        $import->load('account');
        $stays = $this->imports->whyItStays($import);

        if (! $problems->any()) {
            array_map(static fn (Refusal $refusal): Problems => $problems->add($refusal->sentence), $stays);
        }

        $matched = static fn () => $lines->matchedLines($import->id);
        // The import's own dates are its file's, whose lines need not all have come in.
        $dated = BankLine::query()->where('bank_import_id', $import->id);

        return response()->view('bank.imports.take-off', [
            'import' => $import, 'account' => $import->account, 'reason' => $reason, 'problems' => $problems, 'stays' => $stays !== [],
            'names' => BankPages::names([$import->imported_by]),
            'dates' => [Dates::plain((string) $dated->min('line_date')), Dates::plain((string) $dated->max('line_date'))],
            'matched' => $stays === [] ? [] : array_values($matched()->with('bankLine')->orderBy('id')->limit(self::MATCHED_SHOWN)->get()->map(static fn (BankMatchLine $line): array => ['line' => $line->bankLine, 'match' => $line->bank_match_id])->all()),
            'matchedCount' => $stays === [] ? 0 : $matched()->count(),
        ], $code);
    }
}
