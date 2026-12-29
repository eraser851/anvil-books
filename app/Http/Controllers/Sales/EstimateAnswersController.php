<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateReader;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Estimate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Recording the answer to an estimate (mockups/books-0.13, answer): accepted,
 * declined or withdrawn, its date and a note, recorded at once with no
 * question page (R231), because a later answer can be recorded over it. The
 * form has a request key: sent twice, it records one answer. The rules are
 * EstimateAnswers'.
 */
class EstimateAnswersController extends Controller
{
    /** The field each refusal belongs to; one of the estimate itself belongs to none. */
    private const FIELDS = [
        Reasons::ANSWER_UNKNOWN => 'an-answer',
        Reasons::DATE_REQUIRED => 'an-date',
        Reasons::DATE_INVALID => 'an-date',
        Reasons::ANSWER_BEFORE_ESTIMATE => 'an-date',
        Reasons::TOO_LONG => 'an-note',
    ];

    public function create(Estimate $estimate, EstimateReader $reader): Response|RedirectResponse
    {
        if (! $reader->of($estimate)->mayBeAnswered()) {
            // Its page says which estimate replaced it.
            return redirect()->route('sales.estimates.show', $estimate);
        }

        $date = Settling::startDate(Clock::date(), Dates::plain((string) $estimate->estimate_date));

        return $this->page($estimate, ['answer' => '', 'date' => $date, 'note' => ''], RequestKeys::make(), new Problems);
    }

    public function store(Request $request, Estimate $estimate, EstimateAnswers $answers): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        $typed = ['answer' => $text('answer'), 'date' => $text('date'), 'note' => $text('note')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $text('key')) === 1 ? $text('key') : RequestKeys::make();

        try {
            $answer = $answers->record($estimate, $typed, $key);
        } catch (Refused $refused) {
            $problems = new Problems;
            Settling::refused($refused->refusals(), $problems, self::FIELDS);

            return $this->page($estimate, $typed, $key, $problems, 422);
        }

        return redirect()->route('sales.estimates.show', $estimate)->with('answered', ['id' => $answer->id, 'again' => ! $answer->wasRecentlyCreated]);
    }

    /** @param array{answer: string, date: string, note: string} $typed */
    private function page(Estimate $estimate, array $typed, string $key, Problems $problems, int $code = 200): Response
    {
        return response()->view('estimates.answer', [
            'estimate' => $estimate,
            'typed' => $typed,
            'key' => $key,
            'problems' => $problems,
        ], $code);
    }
}
