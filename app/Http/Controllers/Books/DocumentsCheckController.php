<?php

namespace App\Http\Controllers\Books;

use App\Checks\StoredCheckRecord;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/**
 * "Check stored documents and files" in Settings › About (mockups/books-0.14,
 * BM402 and BM403): runs the check `php artisan anvil:documents:check` runs,
 * keeps its result, and goes back to the panel, which shows it.
 */
class DocumentsCheckController extends Controller
{
    public function __invoke(StoredCheckRecord $check): RedirectResponse
    {
        // Every stored file is read, which takes as long as it takes; and when the browser or a server in front gives up waiting, the result is kept all the same.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);
        $check->run();

        return redirect()->to(route('about.show').'#checks')->with('documents-check-ran', true);
    }
}
