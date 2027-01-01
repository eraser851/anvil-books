<?php

use Anvil\Platform\Install\OrganizationStep;

/*
|--------------------------------------------------------------------------
| The platform's defaults
|--------------------------------------------------------------------------
|
| Merged under "anvil" by Anvil\Platform\PlatformServiceProvider. An
| application's own config/anvil.php wins for every key it sets, so it only
| needs the product's own (see docs/shared-platform.md).
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Setup
    |--------------------------------------------------------------------------
    |
    | "steps": the setup wizard's steps after the owner step, in order: classes
    | that implement Anvil\Platform\Install\SetupStep. The platform has one, the
    | name of the business or household; an application adds its own.
    |
    */

    'install' => [
        'steps' => [
            OrganizationStep::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Documents
    |--------------------------------------------------------------------------
    |
    | "printed_on": what the product prints the business's name and address on,
    | as the words after "Printed under the address on". With them, Settings >
    | Branding also asks for a phone and an email, and settings.json keeps
    | them. Null, the default: the product prints no documents, and neither is
    | shown or accepted.
    |
    */

    'documents' => [
        'printed_on' => null,
    ],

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
    | The third-party notices
    |--------------------------------------------------------------------------
    |
    | The text file with every part the application is built with and its
    | license text (scripts/bill-of-materials.php writes it for a release).
    | Settings > About links to it when this copy has it. Null means
    | THIRD-PARTY-NOTICES.txt in the application folder.
    |
    */

    'notices_file' => null,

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
    | Reached from other computers
    |--------------------------------------------------------------------------
    |
    | Both are empty for the desktop app and for ordinary web hosting, and
    | matter when the app is put behind a reverse proxy, as a container may be
    | (see docs/install/docker.md).
    |
    | "hosts": the host names this install answers to, separated by spaces or
    | commas, for example "books.example.test". A request for any other name
    | is refused. Empty: every name is answered. This computer's own names
    | (127.0.0.1, localhost) are always answered.
    |
    | "trusted_proxies": the addresses or address ranges of the reverse
    | proxies in front of the app, for example "172.18.0.1" or
    | "172.16.0.0/12". Only they are believed about the address a request
    | really came from, which the sign-in limit counts by. Empty: no one is.
    | There is no "trust everyone".
    |
    */

    'hosts' => env('ANVIL_HOST'),

    /*
    |--------------------------------------------------------------------------
    | SQLite
    |--------------------------------------------------------------------------
    |
    | Every SQLite connection waits up to five seconds for another writer. On
    | this computer's own disk it also uses write-ahead logging; in a container,
    | on a network drive and in a synced folder that stays off, as far as the
    | application can tell (see Anvil\Platform\Support\SqliteSafety).
    | ANVIL_SQLITE_WAL decides it by hand: "false" keeps write-ahead logging off
    | (set it when the data folder is somewhere the application cannot see is
    | unsafe, such as a network drive with a drive letter), "true" switches it on
    | regardless. Left empty, the application decides.
    |
    */

    'sqlite' => [
        'wal' => env('ANVIL_SQLITE_WAL'),
    ],

    'trusted_proxies' => env('ANVIL_TRUSTED_PROXIES'),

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
    | Secrets that travel inside backups
    |--------------------------------------------------------------------------
    |
    | The application's own secrets that a backup carries inside its
    | encryption, and only there (never in an export): name => the class of
    | its keeper, which implements Anvil\Platform\Backup\SealedSecretKeeper.
    | A name is a lower-case word (a letter, then letters, digits and
    | underscores, at most 32). See docs/backup-restore.md, "Secrets in a
    | backup". Books keeps none.
    |
    */

    'backup_secrets' => [],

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
        'trusted_keys_file' => resource_path('update'.DIRECTORY_SEPARATOR.'trusted-keys.txt'),
        'port' => env('ANVIL_PORT'),
        'check_url' => null,
    ],

];
