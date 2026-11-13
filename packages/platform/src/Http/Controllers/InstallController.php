<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Platform\ConnectionTester;
use Anvil\Platform\DatabaseTarget;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Http\Requests\Install\BusinessRequest;
use Anvil\Platform\Http\Requests\Install\DatabaseRequest;
use Anvil\Platform\Http\Requests\Install\OwnerRequest;
use Anvil\Platform\Install\FinishInstall;
use Anvil\Platform\Install\InstallException;
use Anvil\Platform\Install\SetupOpenFile;
use Anvil\Platform\Install\SetupStep;
use Anvil\Platform\Install\SetupSteps;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\SetupCode;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\TimeZoneList;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * The first-run setup wizard at /install: welcome (with the setup code),
 * database, owner, the business or household name, the product's own steps (see
 * SetupSteps), then a review page that finishes setup.
 *
 * Each step checks its form, keeps its part in the session (see Wizard) and
 * moves on. The routes keep the steps closed until the setup code is entered,
 * keep them in order, limit how often they can be used, and close the whole
 * wizard once setup is finished (see InstallGuard, EnsureInstallStep and the
 * rate limits in PlatformServiceProvider).
 *
 * No password and no setup code is ever shown, logged or put back into a form.
 */
class InstallController
{
    public function welcome(Request $request, SetupCode $code, SetupOpenFile $openFile): View|RedirectResponse
    {
        $unlocked = Wizard::for($request)->isUnlocked($code);
        $saved = true;

        // The desktop app's own window: its launcher left the one-time file, and the request
        // comes from this computer (see SetupOpenFile). Setup opens without the code being typed,
        // and without it ever being in an address.
        if (! $unlocked && $openFile->opens($request, $code)) {
            $request->session()->regenerate();
            Wizard::for($request)->unlock($code);

            return redirect()->route('install.database');
        }

        if (! $unlocked) {
            // Make the code now if there is none, so there is a file to look in.
            try {
                $code->current();
            } catch (StorageException) {
                $saved = false;
            }
        }

        // The desktop app runs on the person's own computer (its launcher names the program
        // folder), so its welcome page says nothing about a server or a database.
        $desktop = self::isTheDesktopApp();

        return view('anvil-platform::install.welcome', [
            'writable' => DataDirectory::isWritable(),
            'unlocked' => $unlocked,
            'desktop' => $desktop,
            'summary' => self::listInWords([
                ...($desktop ? [] : [Wizard::databaseIsChosenByEnvironment() ? 'see where your data is kept' : 'choose a database']),
                'create your account',
                ...array_map(static fn (SetupStep $step): string => $step->welcomePhrase(), SetupSteps::all()),
            ]),
            ...$this->codeFileLocation($request, $code, $saved, $desktop),
        ]);
    }

    /** The setup code typed on the welcome page: from the posted form only, never from the address. */
    public function unlock(Request $request, SetupCode $code): RedirectResponse
    {
        return $this->tryCode($request, $code, $request->post('code'));
    }

    // Database ----------------------------------------------------------------

    public function database(Request $request): View
    {
        $wizard = Wizard::for($request);
        $saved = $wizard->draft('database') ?? $wizard->data('database') ?? [];

        return view('anvil-platform::install.database', [
            'chosenByEnvironment' => Wizard::databaseIsChosenByEnvironment(),
            'environmentLabel' => Wizard::environmentDatabaseLabel(),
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

        // When the environment names the database there is nothing to collect.
        $wizard->remember('database', Wizard::databaseIsChosenByEnvironment()
            ? ['chosen_by' => 'environment']
            : $this->databaseStep($request, $wizard));

        return redirect()->route('install.owner');
    }

    /** "Test connection": tries the entered details and comes back to the same page with the result. */
    public function testDatabase(DatabaseRequest $request, ConnectionTester $tester): RedirectResponse
    {
        if (Wizard::databaseIsChosenByEnvironment()) {
            return redirect()->route('install.database');
        }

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

        return view('anvil-platform::install.owner', [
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
            // Kept in lower case, so signing in does not depend on how it was typed.
            'email' => Str::lower($request->validated('email')),
            'password_hash' => $hash,
        ]);

        return redirect()->route(Wizard::route(Wizard::next('owner')));
    }

    // Business or household (OrganizationStep) ---------------------------------

    public function business(Request $request): View
    {
        $saved = Wizard::for($request)->data('business') ?? [];
        $zone = old('timezone', $saved['timezone'] ?? null);
        $chosen = is_string($zone) && Clock::isZone($zone);

        return view('anvil-platform::install.business', [
            'values' => [
                'name' => (string) old('name', $saved['name'] ?? ''),
                'address' => (string) old('address', $saved['address'] ?? ''),
                'timezone' => $chosen ? $zone : Clock::DEFAULT_ZONE,
            ],
            'zones' => TimeZoneList::groups(),
            // Until a zone has been chosen, the page script starts the list at the browser's own.
            'proposeTimezone' => ! $chosen && ! $request->session()->hasOldInput(),
        ]);
    }

    public function storeBusiness(BusinessRequest $request): RedirectResponse
    {
        Wizard::for($request)->remember('business', [
            'name' => $request->validated('name'),
            'address' => $request->validated('address'),
            'timezone' => $request->validated('timezone') ?? Clock::DEFAULT_ZONE,
        ]);

        return redirect()->route(Wizard::route(Wizard::next('business')));
    }

    // Review and finish -------------------------------------------------------

    public function review(Request $request): View
    {
        $wizard = Wizard::for($request);

        return view('anvil-platform::install.done', [
            'chosenByEnvironment' => Wizard::databaseIsChosenByEnvironment(),
            'environmentLabel' => Wizard::environmentDatabaseLabel(),
            'database' => $wizard->data('database'),
            'owner' => $wizard->data('owner'),
            // Each of the product's steps draws its own row, from its answers.
            'steps' => array_map(static fn (SetupStep $step): array => ['view' => $step->reviewView(), 'answers' => $wizard->data($step->name()) ?? []], SetupSteps::all()),
            'finishingNotes' => implode('', array_map(static fn (string $note): string => ' '.$note, array_values(array_filter(array_map(static fn (SetupStep $step): ?string => $step->finishingNote(), SetupSteps::all()))))),
            'back' => Wizard::route(Wizard::previous('done')),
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
     * "a, b and c": a list in words, for a sentence.
     *
     * @param  list<string>  $items
     */
    private static function listInWords(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    /**
     * Unlocks the wizard for this session if the code is right. The session gets
     * a new identity at that moment, so an identity from before cannot be reused.
     */
    private function tryCode(Request $request, SetupCode $code, mixed $typed): RedirectResponse
    {
        if (is_string($typed) && strlen($typed) <= 64 && $code->matches($typed)) {
            $request->session()->regenerate();
            Wizard::for($request)->unlock($code);

            return redirect()->route('install.database');
        }

        $message = is_string($typed) && trim($typed) !== ''
            ? 'That is not the setup code. Check it and try again.'
            : 'Enter the setup code.';

        return redirect()->route('install.welcome')->withErrors(['code' => $message]);
    }

    /** Whether this is the desktop app: its launcher names the program folder (ANVIL_INSTALL_DIR). */
    private static function isTheDesktopApp(): bool
    {
        $folder = config('anvil.update.install_dir');

        return is_string($folder) && $folder !== '';
    }

    /**
     * Where the welcome page says the code file is. Inside the application's own
     * folder, the path from there (such as storage/app/setup-code.txt); anywhere
     * else, only the file name, so the page never shows a full server path.
     *
     * The one exception is the desktop app asked from its own computer: if its
     * launcher could not open setup by itself, the person has to find the file,
     * and the folder is their own, so the page gives the whole path (codeFilePath).
     *
     * @return array{codeFile: string|null, codeFileIsRelative: bool, codeFilePath: string|null}
     */
    private function codeFileLocation(Request $request, SetupCode $code, bool $saved, bool $desktop): array
    {
        if (! $saved) {
            return ['codeFile' => null, 'codeFileIsRelative' => false, 'codeFilePath' => null];
        }

        $base = rtrim(base_path(), '/\\').DIRECTORY_SEPARATOR;
        $path = $code->path();

        if ($desktop && SetupOpenFile::isFromThisComputer($request)) {
            return ['codeFile' => SetupCode::FILE, 'codeFileIsRelative' => false, 'codeFilePath' => $path];
        }

        if (str_starts_with($path, $base)) {
            return ['codeFile' => str_replace('\\', '/', substr($path, strlen($base))), 'codeFileIsRelative' => true, 'codeFilePath' => null];
        }

        return ['codeFile' => SetupCode::FILE, 'codeFileIsRelative' => false, 'codeFilePath' => null];
    }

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
