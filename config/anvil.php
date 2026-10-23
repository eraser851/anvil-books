<?php

use App\Support\ReleaseFile;

return [

    /*
    |--------------------------------------------------------------------------
    | Product name
    |--------------------------------------------------------------------------
    |
    | The name shown to people using the application. A branded install can
    | change it with ANVIL_PRODUCT_NAME.
    |
    */

    'name' => env('ANVIL_PRODUCT_NAME', 'Anvil Books'),

    /*
    |--------------------------------------------------------------------------
    | Product key
    |--------------------------------------------------------------------------
    |
    | A short, fixed identifier for the product. It is not shown to users and
    | is not meant to be changed by an install.
    |
    */

    'product' => 'books',

    /*
    |--------------------------------------------------------------------------
    | Version
    |--------------------------------------------------------------------------
    |
    | The version of this copy of the application, read from RELEASE.json in
    | the application folder ({"version": "0.3.0"}), which the desktop build
    | and the package build write. A checkout from the repository has no such
    | file, so its version is unknown (null). Backups and exports record it, a
    | restore refuses a backup made by another version, and the updater refuses
    | to install anything when this install does not know its own version.
    |
    */

    'version' => ReleaseFile::version(dirname(__DIR__).DIRECTORY_SEPARATOR.'RELEASE.json'),

    /*
    |--------------------------------------------------------------------------
    | Logo
    |--------------------------------------------------------------------------
    |
    | The path or URL of a logo image, or null to show the name only.
    |
    */

    'logo' => env('ANVIL_LOGO'),

    /*
    |--------------------------------------------------------------------------
    | Accent color
    |--------------------------------------------------------------------------
    |
    | The one accent color, as a hex value.
    |
    */

    'accent' => env('ANVIL_ACCENT', '#1d5fbf'),

    /*
    |--------------------------------------------------------------------------
    | Palettes
    |--------------------------------------------------------------------------
    |
    | "palette" is the one used when a person has not chosen another.
    | "palettes" lists every available key.
    |
    */

    'palette' => env('ANVIL_PALETTE', 'harbor'),

    'palettes' => [
        'harbor',
        'fern',
        'clay',
        'glacier',
        'orchid',
        'volt',
        'saffron',
        'lagoon',
    ],

    /*
    |--------------------------------------------------------------------------
    | Light and dark mode
    |--------------------------------------------------------------------------
    |
    | The mode used until a person chooses one: "light", "dark" or "system"
    | (follow the device).
    |
    */

    'theme' => env('ANVIL_THEME', 'system'),

    /*
    |--------------------------------------------------------------------------
    | Design page
    |--------------------------------------------------------------------------
    |
    | The /design page shows every interface component in the current palette.
    | It is on everywhere except production, unless ANVIL_DESIGN_PAGE says
    | otherwise.
    |
    */

    'design_page' => env('ANVIL_DESIGN_PAGE', env('APP_ENV', 'production') !== 'production'),

    /*
    |--------------------------------------------------------------------------
    | Online payments
    |--------------------------------------------------------------------------
    |
    | "form_action" is the web address of a hosted payment page that a form
    | on this site may send people to, for example "https://pay.example.com".
    | Leave it empty (the default) and forms can only post to this site. Several
    | addresses can be given, separated by spaces.
    |
    */

    'payments' => [
        'form_action' => env('ANVIL_PAYMENTS_FORM_ACTION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database chosen by the environment
    |--------------------------------------------------------------------------
    |
    | True when the environment names the database with DB_CONNECTION, as the
    | desktop app and a developer's .env file do. Setup then uses that
    | database and does not ask for one. When it is false, setup asks, saves
    | the answer in settings.json in the data folder, and the application
    | connects to that database from then on.
    |
    */

    'database_from_environment' => env('DB_CONNECTION') !== null,

    /*
    |--------------------------------------------------------------------------
    | Data directory
    |--------------------------------------------------------------------------
    |
    | The folder where this installation keeps its own files. Setup writes
    | install.json and settings.json here (settings.json can hold the
    | database password), and keeps setup-code.txt here until it finishes. An
    | install without APP_KEY keeps its application key in app.key here. It
    | must be outside the web root.
    |
    */

    'data_dir' => env('ANVIL_DATA_DIR', storage_path('app')),

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | Encrypted backups (see docs/backup-restore.md).
    |
    | "directory": where backups are kept. Empty means backups/ in the data
    | folder. It must be outside public/.
    |
    | "schedule" and "time": whether the scheduler makes a backup every day,
    | and when, as HH:MM on a 24-hour clock in "timezone" (empty means the
    | application's time zone). The scheduler itself still has to be run (a
    | cron line, or the desktop app's own).
    |
    | "catch_up" and "catch_up_hours": a computer that is switched off at the
    | daily time must still get its daily backup. A check, run every hour by
    | the scheduler and once each time the desktop app starts, makes a backup
    | when the daily time has passed today and there is no backup from the last
    | "catch_up_hours" hours (24 by default). It makes at most one catch-up
    | attempt for each day, and never while another backup is running. "catch_up"
    | false switches the check off; the daily backup is not affected.
    |
    | "keep": how many days, weeks and months of backups retention keeps.
    | The newest backup is always kept, whatever these say.
    |
    | "passphrase", "passphrase_file" and "key_file": where the secret that
    | seals backups comes from. The first that is set is used. With none of
    | them, backup.key in the data folder is used when it exists, and
    | otherwise backups do not run. The values are never shown or logged.
    |
    | "kdf": how hard a passphrase is made to guess: low-memory, interactive,
    | moderate (the default) or sensitive. Only a passphrase uses it.
    |
    | "verify": open each new backup again and check it before keeping it.
    | "prune": delete old backups by "keep" after a good backup.
    |
    */

    'backup' => [
        'directory' => env('ANVIL_BACKUP_DIR'),
        'schedule' => env('ANVIL_BACKUP_SCHEDULE', true),
        'time' => env('ANVIL_BACKUP_TIME', '02:30'),
        'timezone' => env('ANVIL_BACKUP_TIMEZONE'),
        'catch_up' => env('ANVIL_BACKUP_CATCH_UP', true),
        'catch_up_hours' => env('ANVIL_BACKUP_CATCH_UP_HOURS', 24),
        'keep' => [
            'daily' => env('ANVIL_BACKUP_KEEP_DAILY', 7),
            'weekly' => env('ANVIL_BACKUP_KEEP_WEEKLY', 4),
            'monthly' => env('ANVIL_BACKUP_KEEP_MONTHLY', 12),
        ],
        'passphrase' => env('ANVIL_BACKUP_PASSPHRASE'),
        'passphrase_file' => env('ANVIL_BACKUP_PASSPHRASE_FILE'),
        'key_file' => env('ANVIL_BACKUP_KEY_FILE'),
        'kdf' => env('ANVIL_BACKUP_KDF', 'moderate'),
        'verify' => env('ANVIL_BACKUP_VERIFY', true),
        'prune' => env('ANVIL_BACKUP_PRUNE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Updates
    |--------------------------------------------------------------------------
    |
    | Installing a newer version from a package someone downloaded (see
    | docs/updates.md). Only the desktop app installs updates for now.
    |
    | "install_dir": the program folder of the desktop app (the folder that
    | holds the launcher and app/). The launchers set ANVIL_INSTALL_DIR. Empty
    | means this is not the desktop app, and the Updates page only says so.
    |
    | "trusted_keys_file": the public keys a package's signature must come
    | from, one per line. It ships inside the application, so a release can
    | bring a new key signed by the old one. The file in the repository holds
    | no key: a checkout cannot install any update until a build writes one.
    |
    | "port": the loopback port of the desktop app, which the launchers set in
    | ANVIL_PORT. The update helper is given it, to start the new version on it.
    |
    | "check_url": where a later version would look for new releases. Null:
    | the app never looks by itself, and there is no public release yet.
    |
    */

    'update' => [
        'install_dir' => env('ANVIL_INSTALL_DIR'),
        // Deliberately not read from the environment: the keys an install trusts come with its program files.
        'trusted_keys_file' => dirname(__DIR__).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'update'.DIRECTORY_SEPARATOR.'trusted-keys.txt',
        'port' => env('ANVIL_PORT'),
        'check_url' => null,
    ],

];
