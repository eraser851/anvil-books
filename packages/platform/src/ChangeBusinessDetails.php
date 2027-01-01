<?php

namespace Anvil\Platform;

use Anvil\Platform\Transfer\FileChanges;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Saves the details of Settings › Branding (name, address and, in a product that prints
 * documents, phone and email) and tells the product what changed, both or neither: the
 * details are in settings.json and a product's history is in the database, so the file is
 * written last inside the database transaction, and put back if that does not commit.
 * Saving what is saved already tells nobody anything.
 */
final class ChangeBusinessDetails
{
    public function __construct(private readonly SettingsStore $settings) {}

    /**
     * @param  array{phone?: string|null, email?: string|null}  $contact  as SettingsStore::updateBusiness() takes it
     *
     * @throws InvalidArgumentException|StorageException as SettingsStore::updateBusiness(); nothing was changed
     * @throws PDOException the database refused it; nothing was changed
     */
    public function save(string $name, ?string $address, array $contact = []): void
    {
        $was = $this->settings->business() ?? [];
        $is = $this->settings->checkBusiness(['name' => $name, 'address' => $address, ...array_intersect_key($was, array_flip(BusinessContact::FIELDS)), ...$contact]);
        [$before, $after] = [[], []];

        foreach (['name', 'address', ...BusinessContact::FIELDS] as $field) {
            if (($was[$field] ?? null) !== ($is[$field] ?? null)) {
                $before[$field] = $was[$field] ?? null;
                $after[$field] = $is[$field] ?? null;
            }
        }

        $files = new FileChanges;
        $written = false;

        try {
            DB::transaction(function () use ($files, $before, $after, $name, $address, $contact, &$written): void {
                if ($after !== []) {
                    Event::dispatch(new BusinessDetailsWereChanged($before, $after));
                }

                $files->remember($this->settings->path());
                $this->settings->updateBusiness($name, $address, $contact);
                $written = true;
            });
        } catch (Throwable $exception) {
            if ($written) {
                $files->rollBack();
            }

            throw $exception;
        }
    }
}
