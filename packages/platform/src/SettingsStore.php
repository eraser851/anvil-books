<?php

namespace Anvil\Platform;

use Anvil\Core\Clock;
use Anvil\Core\Product;
use Anvil\Platform\Install\SetupSteps;
use InvalidArgumentException;
use JsonException;

/**
 * The settings the setup wizard collects, kept in `settings.json` in the data
 * folder (config('anvil.data_dir')), never in the repository.
 *
 * The file holds only these fields, and nothing else can be written to it:
 *
 *     database            (only when setup asked for the database; see
 *                         config('anvil.database_from_environment'))
 *                         driver (sqlite, mysql or mariadb), then
 *                           for sqlite: file (a file name in the data folder)
 *                           for the others: host, port, database, username, password
 *     business            name, address (optional): the business or household; in a
 *                         product that prints documents also phone and email, each only
 *                         when there is one (see BusinessContact for what they may be)
 *     timezone            the install's time zone, as PHP names it ("America/Chicago"):
 *                         what "today" and "this month" mean, and the clock times are
 *                         shown on (see Anvil\Core\Clock). Without it the install is on UTC.
 *     lock_minutes        the app lock: 5, 15 or 60 minutes without use before the next
 *                         page asks for the person's password again (see
 *                         Anvil\Platform\Lock\AppLock). Without it the lock is off.
 *     and one field for each of the product's setup steps (see SetupSteps; in
 *     Books, chart_of_accounts: template, empty or import-later), checked by its step
 *
 * The database password is stored in the file, in plain text, because the
 * application needs it to connect. That is why the file is private to its
 * owner (mode 0600, where the platform supports it) and why it lives outside
 * the web root. The owner's account is not in this file: it lives in the
 * `users` table, with a hashed password.
 *
 * Writes are atomic: the file is either the old one or the whole new one.
 * Setup writes the whole file once (write()); afterwards Settings > Branding
 * can change the business details (updateBusiness()), Settings >
 * General the time zone (updateTimezone()) and Settings > Security the app lock
 * (updateLockMinutes()), without touching anything else in it.
 */
final class SettingsStore
{
    public const FILE = 'settings.json';

    public const DRIVERS = ['sqlite', 'mysql', 'mariadb'];

    private const SERVER_FIELDS = ['driver', 'host', 'port', 'database', 'username', 'password'];

    private const DATABASE_FIELDS = [
        'sqlite' => ['driver', 'file'],
        'mysql' => self::SERVER_FIELDS,
        'mariadb' => self::SERVER_FIELDS,
    ];

    /** The app lock's choices, in minutes without use. No field means off. */
    public const LOCK_MINUTES = [5, 15, 60];

    /**
     * The time zone last read, with the file it was read from: [place|time|size, zone].
     *
     * @var array{0: string, 1: string|null}|null
     */
    private static ?array $timezoneRead = null;

    /** Where the settings file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /**
     * What is saved, or an empty array if there is no usable file.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $path = $this->path();

        if (! is_file($path)) {
            return [];
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return [];
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /**
     * The saved database section, checked as write() checks it, or null when
     * there is none or it is not usable.
     *
     * @return array<string, string|int>|null
     */
    public function database(): ?array
    {
        $saved = $this->read();

        if (! array_key_exists('database', $saved)) {
            return null;
        }

        try {
            return $this->validatedDatabase($saved['database']);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The saved business section, or null when there is none or it is not usable.
     *
     * Its phone and email are there only when they are set, and only in a product
     * that prints documents.
     *
     * @return array{name: string, address: string|null, phone?: string, email?: string}|null
     */
    public function business(): ?array
    {
        $saved = $this->read();

        if (! array_key_exists('business', $saved)) {
            return null;
        }

        try {
            return $this->validatedBusiness($saved['business']);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The install's time zone as saved, or null when there is none or it is not
     * a zone PHP knows. Asked on every page, so the answer is kept for as long as
     * the file is the same one (its place, its time and its size).
     */
    public function timezone(): ?string
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $stamp = $path.'|'.filemtime($path).'|'.filesize($path);

        if (self::$timezoneRead !== null && self::$timezoneRead[0] === $stamp) {
            return self::$timezoneRead[1];
        }

        $zone = $this->read()['timezone'] ?? null;
        $zone = is_string($zone) && Clock::isZone($zone) ? $zone : null;

        self::$timezoneRead = [$stamp, $zone];

        return $zone;
    }

    /**
     * The app lock's minutes as saved (5, 15 or 60), or null when the lock is
     * off: no field, or a file that cannot be read. Asked on every request of
     * someone signed in.
     */
    public function lockMinutes(): ?int
    {
        $minutes = $this->read()['lock_minutes'] ?? null;

        return is_int($minutes) && in_array($minutes, self::LOCK_MINUTES, true) ? $minutes : null;
    }

    /**
     * Set the app lock (5, 15 or 60 minutes; null turns it off, which removes
     * the field) and change nothing else, the way updateTimezone() does. A file
     * that cannot be read is never replaced.
     *
     * @throws InvalidArgumentException the minutes are not a choice, or the saved file holds something write() refuses
     * @throws StorageException the saved file cannot be read, or the new file could not be written
     */
    public function updateLockMinutes(?int $minutes): void
    {
        $saved = $this->readForUpdate();
        unset($saved['lock_minutes']);

        if ($minutes !== null) {
            $saved['lock_minutes'] = $minutes;
        }

        $this->write($saved);
    }

    /**
     * Save these settings, replacing the whole file.
     *
     * Anything that is not one of the fields named in the class description is
     * refused. The exception names the field, never the value.
     *
     * @param  array<string, mixed>  $settings
     *
     * @throws InvalidArgumentException a field is unknown or has the wrong kind of value
     * @throws StorageException the file could not be written
     */
    public function write(array $settings): void
    {
        $clean = $this->validated($settings);

        AtomicFile::write($this->path(), json_encode(
            $clean,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ).PHP_EOL);

        // The clock reads the time zone from this file: it must not keep the old answer.
        self::$timezoneRead = null;
    }

    /**
     * Check settings exactly as write() would, without saving anything, and
     * return them in the form write() would save. An import uses this to refuse
     * a settings file it would not be allowed to write, before it changes
     * anything.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException a field is unknown or has the wrong kind of value
     */
    public function check(array $settings): array
    {
        return $this->validated($settings);
    }

    /**
     * Change the business details and nothing else.
     *
     * The saved file is read, only its `business` section is replaced, and the
     * whole file is written again through write(), so every other field, the
     * database section and its password included, comes back exactly as it was
     * and the file is still either the old one or the whole new one. The values
     * are checked as write() checks them; this does not loosen that check.
     *
     * A file that is there but cannot be read is never replaced: it may hold
     * the only copy of the database password, and writing over it would lose
     * that. The same goes for a file with a field write() would refuse.
     *
     * @param  string|null  $address  null or empty for no address
     * @param  array{phone?: string|null, email?: string|null}  $contact  null or empty for none; one that is left out stays as it is saved
     *
     * @throws InvalidArgumentException one of them is not usable, or the saved file holds something write() refuses
     * @throws StorageException the saved file cannot be read, or the new file could not be written
     */
    public function updateBusiness(string $name, ?string $address, array $contact = []): void
    {
        $saved = $this->readForUpdate();
        $kept = is_array($saved['business'] ?? null) ? array_intersect_key($saved['business'], array_flip(self::contactFields())) : [];
        $saved['business'] = ['name' => $name, 'address' => $address, ...$kept, ...$contact];

        $this->write($saved);
    }

    /**
     * Change the install's time zone and nothing else, the way updateBusiness()
     * changes the business: read, replace the one field, write the whole file.
     * A file that cannot be read is never replaced.
     *
     * @throws InvalidArgumentException the zone is not one PHP knows, or the saved file holds something write() refuses
     * @throws StorageException the saved file cannot be read, or the new file could not be written
     */
    public function updateTimezone(string $timezone): void
    {
        $saved = $this->readForUpdate();
        $saved['timezone'] = $timezone;

        $this->write($saved);
    }

    /**
     * Change one of the fields the product's setup steps save (see SetupSteps)
     * and nothing else, the way updateTimezone() does: read, replace the one
     * field, write the whole file. The value is checked by its step, as write()
     * checks it. Whether the field may change at all is the product's rule, to be
     * asked before this is called. A file that cannot be read is never replaced.
     *
     * @throws InvalidArgumentException the field is not one of the product's, the value is refused, or the saved file holds something write() refuses
     * @throws StorageException the saved file cannot be read, or the new file could not be written
     */
    public function updateProductField(string $field, mixed $value): void
    {
        if (! array_key_exists($field, $this->productFields())) {
            throw new InvalidArgumentException("The field \"{$field}\" is not one of the product's settings.");
        }

        $saved = $this->readForUpdate();
        $saved[$field] = $value;

        $this->write($saved);
    }

    /**
     * The saved settings for read-modify-write. No file at all is the same as an
     * empty one; a file that cannot be read as settings is an error.
     *
     * @return array<string, mixed>
     *
     * @throws StorageException
     */
    private function readForUpdate(): array
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path)) {
            return [];
        }

        $json = @file_get_contents($path);

        try {
            $data = $json === false ? null : json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        if (! is_array($data)) {
            throw new StorageException('The settings file in the data folder could not be read, so it was left as it is.');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function validated(array $settings): array
    {
        $fields = $this->productFields();

        $this->onlyKeys($settings, ['database', 'business', 'timezone', 'lock_minutes', ...array_keys($fields)], 'settings');

        $clean = [];

        if (array_key_exists('database', $settings)) {
            $clean['database'] = $this->validatedDatabase($settings['database']);
        }

        if (array_key_exists('business', $settings)) {
            $clean['business'] = $this->validatedBusiness($settings['business']);
        }

        if (array_key_exists('timezone', $settings)) {
            $clean['timezone'] = $this->validatedTimezone($settings['timezone']);
        }

        if (array_key_exists('lock_minutes', $settings)) {
            if (! is_int($settings['lock_minutes']) || ! in_array($settings['lock_minutes'], self::LOCK_MINUTES, true)) {
                throw new InvalidArgumentException('The setting "lock_minutes" must be 5, 15 or 60.');
            }

            $clean['lock_minutes'] = $settings['lock_minutes'];
        }

        foreach ($fields as $field => $step) {
            if (array_key_exists($field, $settings)) {
                $clean[$field] = $step->checkSetting($settings[$field]);
            }
        }

        return $clean;
    }

    /** @return array<string, string|int> */
    private function validatedDatabase(mixed $database): array
    {
        if (! is_array($database) || ! in_array($database['driver'] ?? null, self::DRIVERS, true)) {
            throw new InvalidArgumentException('The setting "database.driver" must be one of: '.implode(', ', self::DRIVERS).'.');
        }

        $fields = self::DATABASE_FIELDS[$database['driver']];

        $this->onlyKeys($database, $fields, 'database');

        $clean = [];

        foreach ($fields as $field) {
            // A database user may have no password; every other field is needed.
            if (! array_key_exists($field, $database)) {
                if ($field === 'password') {
                    $database[$field] = '';
                } else {
                    throw new InvalidArgumentException("The setting \"database.{$field}\" is missing.");
                }
            }

            $value = $database[$field];

            if ($field === 'port') {
                if (! is_int($value) || $value < 1 || $value > 65535) {
                    throw new InvalidArgumentException('The setting "database.port" must be a whole number from 1 to 65535.');
                }
            } elseif (! is_string($value) || ($field !== 'password' && $value === '')) {
                throw new InvalidArgumentException("The setting \"database.{$field}\" must be text.");
            }

            $clean[$field] = $value;
        }

        return $clean;
    }

    /**
     * The fields an export carries from one install to another: every field but the
     * database section, in the order they are saved. The time zone travels with the
     * data, so a restore or an import keeps the clock the entries were made on; the
     * app lock too, so a restored install is not left open where it was locked.
     *
     * @return list<string>
     */
    public function carriedFields(): array
    {
        return ['business', 'timezone', 'lock_minutes', ...array_keys($this->productFields())];
    }

    /**
     * The business section, checked as write() checks it (OrganizationStep uses this).
     *
     * @return array{name: string, address: string|null, phone?: string, email?: string}
     *
     * @throws InvalidArgumentException
     */
    public function checkBusiness(mixed $business): array
    {
        return $this->validatedBusiness($business);
    }

    /**
     * A time zone, checked as write() checks it: a name PHP knows, exactly as PHP writes it.
     *
     * @throws InvalidArgumentException
     */
    public function checkTimezone(mixed $timezone): string
    {
        return $this->validatedTimezone($timezone);
    }

    private function validatedTimezone(mixed $timezone): string
    {
        if (! is_string($timezone) || ! Clock::isZone($timezone)) {
            throw new InvalidArgumentException('The setting "timezone" must be a time zone this server knows, such as America/Chicago.');
        }

        return $timezone;
    }

    /**
     * The fields the product's setup steps save, besides "business" (the platform's own).
     *
     * @return array<string, Install\SetupStep>
     */
    private function productFields(): array
    {
        return array_diff_key(SetupSteps::settingFields(), ['business' => true, 'timezone' => true, 'lock_minutes' => true]);
    }

    /**
     * The fields of the business that only a product that prints documents has.
     *
     * @return list<string>
     */
    private static function contactFields(): array
    {
        return Product::printedOn() === null ? [] : BusinessContact::FIELDS;
    }

    /** @return array{name: string, address: string|null, phone?: string, email?: string} */
    private function validatedBusiness(mixed $business): array
    {
        if (! is_array($business)) {
            throw new InvalidArgumentException('The setting "business" must be a list of fields.');
        }

        $this->onlyKeys($business, ['name', 'address', ...self::contactFields()], 'business');

        if (! is_string($business['name'] ?? null) || $business['name'] === '') {
            throw new InvalidArgumentException('The setting "business.name" must be text.');
        }

        $address = $business['address'] ?? null;

        if ($address !== null && ! is_string($address)) {
            throw new InvalidArgumentException('The setting "business.address" must be text or empty.');
        }

        $clean = ['name' => $business['name'], 'address' => $address === '' ? null : $address];

        foreach (self::contactFields() as $field) {
            $value = $business[$field] ?? null;

            if ($value !== null && ! is_string($value)) {
                throw new InvalidArgumentException("The setting \"business.{$field}\" must be text or empty.");
            }

            $value = BusinessContact::clean($value);

            if ($value === null) {
                continue;
            }

            if (BusinessContact::problem($field, $value) !== null) {
                throw new InvalidArgumentException("The setting \"business.{$field}\" is not one that can be kept: it is too long, is more than one line, or is not an address.");
            }

            $clean[$field] = $value;
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $allowed
     */
    private function onlyKeys(array $values, array $allowed, string $where): void
    {
        foreach (array_keys($values) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('The field "'.(is_string($key) ? $key : '#'.$key)."\" is not allowed in {$where}.");
            }
        }
    }
}
