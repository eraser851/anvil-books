<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Settings > Export, for the owner only (the "manage-export" gate, applied in
 * the routes): download everything in this install as one ZIP file that
 * another install of the same version can import (see Anvil\Platform\Transfer\Exporter and
 * docs/backup-restore.md).
 *
 * The file holds the account password hashes and all of the business data, so
 * the page says so plainly. The download is a form post (it does a lot of work,
 * and a link someone is sent should not start it), needs a signed-in person and
 * is limited to a few a minute (see the "export" limit in AnvilServiceProvider).
 * The file is made in the data folder, never in public/, is sent as a download
 * that browsers and shared caches must not keep, and is deleted once it has been
 * sent. A leftover from a download that never finished is swept up by the next
 * export.
 */
class ExportController
{
    public function show(): View
    {
        return view('anvil-platform::settings.export', ['available' => ExportFormat::isAvailable()]);
    }

    public function download(Exporter $exporter): BinaryFileResponse|RedirectResponse
    {
        // A big install takes longer than a web request is usually allowed.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $file = Exporter::temporaryName($exporter->folder(), 'download');

        try {
            $exporter->export($file);
        } catch (TransferException $exception) {
            // The message is a plain sentence that is safe to show.
            return redirect()->route('export.show')->withErrors(['export' => $exception->getMessage()]);
        }

        $response = response()->download($file, Exporter::fileName(), [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ]);

        // A download response is public by default. This one holds password hashes, so
        // no shared cache may keep it.
        $response->setPrivate();
        $response->deleteFileAfterSend(true);

        return $response;
    }
}
