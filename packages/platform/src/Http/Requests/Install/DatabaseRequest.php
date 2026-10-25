<?php

namespace Anvil\Platform\Http\Requests\Install;

use Anvil\Platform\DatabaseTarget;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\SettingsStore;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The database step: SQLite (a file name in the data folder) or the details of
 * a MySQL or MariaDB server. Also used by "Test connection".
 *
 * Only the fields for the chosen driver are checked and kept. The host and
 * database name are limited to plain characters because they go into the
 * connection string. The port must be 1024 or higher: database servers use
 * such ports, and it keeps "Test connection" away from the well-known ports of
 * other services (mail, web, remote login).
 *
 * When the environment names the database, the step collects nothing, so
 * nothing is checked.
 */
final class DatabaseRequest extends FormRequest
{
    /** The lowest port the wizard accepts. */
    public const LOWEST_PORT = 1024;

    protected $redirectRoute = 'install.database';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        if (Wizard::databaseIsChosenByEnvironment()) {
            return [];
        }

        return [
            'driver' => ['required', Rule::in(SettingsStore::DRIVERS)],
            'file' => ['exclude_unless:driver,sqlite', 'required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*\.(sqlite|sqlite3|db)$/D'],
            'host' => ['exclude_unless:driver,mysql,mariadb', 'required', 'string', 'regex:'.DatabaseTarget::HOST_PATTERN],
            'port' => ['exclude_unless:driver,mysql,mariadb', 'required', 'integer', 'between:'.self::LOWEST_PORT.',65535'],
            'database' => ['exclude_unless:driver,mysql,mariadb', 'required', 'string', 'regex:'.DatabaseTarget::DATABASE_PATTERN],
            'username' => ['exclude_unless:driver,mysql,mariadb', 'required', 'string', 'max:128'],
            'password' => ['exclude_unless:driver,mysql,mariadb', 'nullable', 'string', 'max:256'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'driver.required' => 'Choose SQLite, MySQL or MariaDB.',
            'driver.in' => 'Choose SQLite, MySQL or MariaDB.',
            'file.required' => 'Enter a file name for the SQLite database, such as anvil.sqlite.',
            'file.max' => 'Use a file name of 64 characters or fewer.',
            'file.regex' => 'Use only letters, numbers, dots, dashes and underscores, and end the name with .sqlite, .sqlite3 or .db. A folder is not allowed: the file is kept in the data folder.',
            'host.required' => 'Enter the host name of the database server, such as localhost.',
            'host.regex' => 'The host name can only have letters, numbers, dots, dashes and colons.',
            'port.required' => 'Enter the port of the database server. MySQL and MariaDB usually use 3306.',
            'port.integer' => 'The port must be a whole number. MySQL and MariaDB usually use 3306.',
            'port.between' => 'The port must be a number from '.self::LOWEST_PORT.' to 65535. MySQL and MariaDB usually use 3306.',
            'database.required' => 'Enter the name of the database.',
            'database.regex' => 'The database name can only have letters, numbers, dots, dashes, underscores and dollar signs, up to 64 characters.',
            'username.required' => 'Enter the database user name.',
            'username.max' => 'Use a user name of 128 characters or fewer.',
            'password.max' => 'Use a password of 256 characters or fewer.',
        ];
    }
}
