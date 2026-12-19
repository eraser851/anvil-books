<?php

namespace App\Http\Controllers\Books;

use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\ChartCsv;
use App\Ledger\Refused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A chart from a CSV file (mockups/books-0.6, chart-import): upload, a preview
 * of every row (ready, already in the chart, or refused with its reason), and
 * the import once every row is ready, all or nothing (App\Ledger\ChartCsv).
 * The file is kept in the session between the preview and the import, so what
 * is imported is what was previewed; it is read again when imported.
 */
class ChartImportController extends Controller
{
    /** The session key of the uploaded file. */
    public const SESSION = 'books.chart_import';

    /** The largest chart file taken: far more than a chart needs. */
    public const MOST_BYTES = 524288;

    public function __construct(private readonly ChartCsv $csv) {}

    public function form(): Response
    {
        return response()->view('books.accounts.import', ['preview' => null, 'problems' => new Problems]);
    }

    public function preview(Request $request): Response
    {
        $problems = new Problems;
        $file = $request->file('file');

        if ($file === null || ! $file->isValid()) {
            $problems->add('Choose a CSV file to upload.', 'chart-file');
        } elseif ($file->getSize() > self::MOST_BYTES) {
            $problems->add('The file is larger than a chart can be (512 KB). Choose the chart\'s CSV file.', 'chart-file');
        }

        if ($problems->any()) {
            return response()->view('books.accounts.import', ['preview' => null, 'problems' => $problems], 422);
        }

        $bytes = (string) file_get_contents($file->getRealPath());

        try {
            $preview = $this->csv->preview($bytes);
        } catch (Refused $refused) {
            $request->session()->forget(self::SESSION);

            return response()->view('books.accounts.import', ['preview' => null, 'problems' => $problems->add($refused->getMessage(), 'chart-file')], 422);
        }

        $request->session()->put(self::SESSION, base64_encode($bytes));

        return response()->view('books.accounts.import', ['preview' => $preview, 'problems' => $problems], $preview->isReady() ? 200 : 422);
    }

    public function confirm(Request $request): Response|RedirectResponse
    {
        $kept = $request->session()->get(self::SESSION);

        if (! is_string($kept)) {
            return redirect()->route('accounts.import');
        }

        try {
            $added = $this->csv->import((string) base64_decode($kept, true));
        } catch (Refused $refused) {
            return response()->view('books.accounts.import', ['preview' => null, 'problems' => (new Problems)->add($refused->getMessage(), 'chart-file')], 422);
        }

        $request->session()->forget(self::SESSION);
        $count = count($added);

        return redirect()->route('accounts')->with('status', $count === 0 ? 'Every account in the file is in the chart already. Nothing was added.' : ($count === 1 ? '1 account was added.' : "{$count} accounts were added."));
    }

    public function export(): Response
    {
        return JournalController::csv($this->csv->export(), 'chart-of-accounts.csv');
    }
}
