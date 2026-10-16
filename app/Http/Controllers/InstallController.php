<?php

namespace App\Http\Controllers;

use Anvil\Platform\ConnectionTester;
use Anvil\Platform\DatabaseTarget;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use App\Http\Requests\Install\BusinessRequest;
use App\Http\Requests\Install\ChartRequest;
use App\Http\Requests\Install\DatabaseRequest;
use App\Http\Requests\Install\OwnerRequest;
use App\Install\FinishInstall;
use App\Install\InstallException;
use App\Install\Wizard;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * The first-run setup wizard at /install: welcome, database, owner, business,
 * chart of accounts, then a review page that finishes setup.
 *
 * Each step checks its form, keeps its part in the session (see Wizard) and
 * moves on. The routes keep the steps in order and keep the whole wizard
 * closed once setup is finished (see InstallGuard and EnsureInstallStep).
 *
 * No password is ever shown, logged or put back into a form.
 */
class InstallController extends Controller
{
    /** How the chart-of-accounts choices are described. */
    private const CHARTS = [
        'template' => [
            'label' => 'Start from a standard chart',
            'help' => 'A ready-made list of accounts for a small service business, which you can change.',
        ],
        'empty' => [
            'label' => 'Start empty',
            'help' => 'No accounts at first. You add each one yourself.',
        ],
        'import-later' => [
            'label' => 'Import my own chart later',
            'help' => 'Skip this for now and bring in a chart from a file after setup.',
        ],
    ];

    public function welcome(): View
    {
        return view('install.welcome', ['writable' => DataDirectory::isWritable()]);
    }

    // Database ----------------------------------------------------------------

    public function database(Request $request): View
    {
        $wizard = Wizard::for($request);
        $saved = $wizard->draft('database') ?? $wizard->data('database') ?? [];

        return view('install.database', [
            'values' => [
                'driver' => (string) old('driver', $saved['driver'] ?? 'sqlite'),
                'file' => (string) old('file', $saved['file'] ?? 'anvil.sqlite'),
                'host' => (string) old('host', $saved['host'] ?? 'localhost'),
                'port' => (string) old('port', $saved['port'] ?? 3306),
                'database' => (string) old('database', $saved['database'] ?? ''),
                'username' => (string) old('username', $saved['username'] ?? ''),
            ],
            'passwordSaved' => isset($saved['secret']),
            'connection' => $request->session()->get('connection'),
        ]);
    }

    public function storeDatabase(DatabaseRequest $request): RedirectResponse
    {
        $wizard = Wizard::for($request);

        $wizard->remember('database', $this->databaseStep($request, $wizard));

        return redirect()->route('install.owner');
    }

    /** "Test connection": tries the entered details and comes back to the same page with the result. */
    public function testDatabase(DatabaseRequest $request, ConnectionTester $tester): RedirectResponse
    {
        $wizard = Wizard::for($request);
        $step = $this->databaseStep($request, $wizard);

        // Kept so the password does not have to be typed again, but this does not complete the step.
        $wizard->rememberDraft('database', $step);

        return redirect()
            ->route('install.database')
            ->with('connection', $this->tryConnection($tester, $step));
    }

    // Owner -------------------------------------------------------------------

    public function owner(Request $request): View
    {
        $saved = Wizard::for($request)->data('owner') ?? [];

        return view('install.owner', [
            'values' => [
                'name' => (string) old('name', $saved['name'] ?? ''),
                'email' => (string) old('email', $saved['email'] ?? ''),
            ],
            'passwordChosen' => isset($saved['password_hash']),
        ]);
    }

    public function storeOwner(OwnerRequest $request): RedirectResponse
    {
        $wizard = Wizard::for($request);
        $password = $request->validated('password');

        // The password is hashed here and only the hash is kept in the session.
        // Left empty on a return visit, the earlier choice stays.
        $hash = is_string($password) && $password !== ''
            ? Hash::make($password)
            : $wizard->data('owner')['password_hash'];

        $wizard->remember('owner', [
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password_hash' => $hash,
        ]);

        return redirect()->route('install.business');
    }

    // Business ----------------------------------------------------------------

    public function business(Request $request): View
    {
        $saved = Wizard::for($request)->data('business') ?? [];

        return view('install.business', [
            'values' => [
                'name' => (string) old('name', $saved['name'] ?? ''),
                'address' => (string) old('address', $saved['address'] ?? ''),
            ],
        ]);
    }

    public function storeBusiness(BusinessRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('business', [
            'name' => $request->validated('name'),
            'address' => $request->validated('address'),
        ]);

        return redirect()->route('install.chart');
    }

    // Chart of accounts -------------------------------------------------------

    public function chart(Request $request): View
    {
        $saved = Wizard::for($request)->data('chart') ?? [];

        return view('install.chart', [
            'choices' => self::CHARTS,
            'selected' => (string) old('chart', $saved['choice'] ?? 'template'),
        ]);
    }

    public function storeChart(ChartRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('chart', ['choice' => $request->validated('chart')]);

        return redirect()->route('install.done');
    }

    // Review and finish -------------------------------------------------------

    public function review(Request $request): View
    {
        $wizard = Wizard::for($request);

        return view('install.done', [
            'database' => $wizard->data('database'),
            'owner' => $wizard->data('owner'),
            'business' => $wizard->data('business'),
            'chart' => self::CHARTS[$wizard->data('chart')['choice']]['label'],
        ]);
    }

    public function finish(Request $request, FinishInstall $finish): RedirectResponse
    {
        $wizard = Wizard::for($request);

        try {
            $finish($wizard);
        } catch (InstallException|StorageException $exception) {
            // Both carry a plain sentence that is safe to show.
            return redirect()->route('install.done')->withErrors(['finish' => $exception->getMessage()]);
        }

        // Setup is finished: forget what was collected, and end this session
        // so nothing from it (not even the encrypted values) is left behind.
        $wizard->forget();
        $request->session()->invalidate();

        return redirect()->route('login');
    }

    // Helpers -----------------------------------------------------------------

    /**
     * What the database step stores for a form that passed validation. The
     * password is encrypted; if the box was left empty, the password already
     * saved for the same server and user is kept.
     *
     * @return array<string, mixed>
     */
    private function databaseStep(DatabaseRequest $request, Wizard $wizard): array
    {
        $input = $request->validated();

        if ($input['driver'] === 'sqlite') {
            return ['driver' => 'sqlite', 'file' => $input['file']];
        }

        $step = [
            'driver' => $input['driver'],
            'host' => $input['host'],
            'port' => (int) $input['port'],
            'database' => $input['database'],
            'username' => $input['username'],
        ];

        $password = (string) ($input['password'] ?? '');

        if ($password === '') {
            $password = $wizard->savedDatabasePassword($step);
        }

        if ($password !== '') {
            $step['secret'] = Wizard::seal($password);
        }

        return $step;
    }

    /**
     * Runs the connection test for the stored database step.
     *
     * @param  array<string, mixed>  $step
     * @return array{level: string, message: string}
     */
    private function tryConnection(ConnectionTester $tester, array $step): array
    {
        if ($step['driver'] === 'sqlite') {
            return ['level' => 'info', 'message' => 'SQLite needs no connection test. Its file is kept in the data folder.'];
        }

        $password = isset($step['secret']) ? Wizard::unseal($step['secret']) : '';

        if ($password === null) {
            return ['level' => 'danger', 'message' => 'The saved password could not be read. Type the password again and retry.'];
        }

        try {
            $result = $tester->test(new DatabaseTarget($step['driver'], $step['host'], $step['port'], $step['database'], $step['username'], $password));
        } catch (Throwable) {
            // Not reported and not shown: the text of an error from the database
            // driver can contain the user name and the host that were typed.
            return ['level' => 'danger', 'message' => 'The test could not be run. Check the details and try again.'];
        }

        return ['level' => $result->ok ? 'success' : 'danger', 'message' => $result->message];
    }
}
