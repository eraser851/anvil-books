<?php

namespace Tests\Unit;

use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\StorageException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A store of files named by their SHA-256 in the data folder, and the list of
 * stores a product registers.
 */
class FileStoreTest extends TestCase
{
    private function store(int $max = 1000): FileStore
    {
        return new FileStore('test_store', $max);
    }

    public function test_bytes_are_stored_under_their_checksum_once_and_read_back(): void
    {
        $store = $this->store();

        $hash = $store->put('receipt bytes');

        $this->assertSame(hash('sha256', 'receipt bytes'), $hash);
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'test_store'.DIRECTORY_SEPARATOR.$hash, $store->path($hash));
        $this->assertTrue($store->has($hash));
        $this->assertTrue($store->matches($hash));
        $this->assertSame('receipt bytes', $store->read($hash));

        $created = null;
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'receipt bytes');
        rewind($stream);
        $this->assertSame($hash, $store->putStream($stream, null, $created));
        fclose($stream);
        $this->assertFalse($created, 'the same bytes are not written twice');

        $this->assertSame([$hash], $store->hashes());
        $this->assertTrue($store->delete($hash));
        $this->assertFalse($store->has($hash));
        $this->assertNull($store->read($hash));
        $this->assertFalse($store->delete($hash));
    }

    public function test_bytes_that_do_not_match_the_expected_checksum_are_refused_and_not_kept(): void
    {
        $store = $this->store();
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'what arrived');
        rewind($stream);

        try {
            $store->putStream($stream, hash('sha256', 'what was promised'));
            $this->fail('The bytes were kept.');
        } catch (StorageException $exception) {
            $this->assertStringContainsString('does not match its checksum', $exception->getMessage());
        } finally {
            fclose($stream);
        }

        $this->assertSame([], $store->hashes());
        $this->assertSame(['.', '..'], scandir($store->folder()), 'no temporary file is left');
    }

    public function test_a_file_larger_than_the_store_keeps_is_refused_and_not_kept(): void
    {
        $store = $this->store(10);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('larger than the test_store store keeps');

        try {
            $store->put('eleven byte');
        } finally {
            $this->assertSame(['.', '..'], scandir($store->folder()));
        }
    }

    public function test_a_restore_puts_back_a_file_over_todays_limit(): void
    {
        $store = $this->store(10);
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'more than ten bytes');
        rewind($stream);

        $created = null;
        $hash = $store->putStream($stream, hash('sha256', 'more than ten bytes'), $created, limited: false);
        fclose($stream);

        $this->assertTrue($created);
        $this->assertSame('more than ten bytes', $store->read($hash));
    }

    public function test_a_damaged_copy_is_replaced_by_good_bytes(): void
    {
        $store = $this->store();
        $hash = $store->put('good');
        file_put_contents($store->path($hash), 'bad');

        $this->assertTrue($store->has($hash));
        $this->assertFalse($store->matches($hash));

        $created = null;
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'good');
        rewind($stream);
        $store->putStream($stream, $hash, $created);
        fclose($stream);

        $this->assertTrue($created);
        $this->assertSame('good', $store->read($hash));
    }

    public function test_only_checksum_names_are_listed_or_reached(): void
    {
        $store = $this->store();
        $hash = $store->put('x');
        file_put_contents($store->folder().DIRECTORY_SEPARATOR.'readme.txt', 'not stored');

        $this->assertSame([$hash], $store->hashes());
        $this->assertFalse($store->has('../settings.json'));
        $this->assertFalse($store->delete('readme.txt'));

        $this->expectException(StorageException::class);
        $store->path('../../settings.json');
    }

    public function test_putting_a_file_copies_it(): void
    {
        $source = $this->dataDirectory().DIRECTORY_SEPARATOR.'source.bin';
        file_put_contents($source, random_bytes(150000));

        $hash = $this->store(200000)->putFile($source);

        $this->assertSame(hash_file('sha256', $source), $hash);
        $this->assertFileEquals($source, $this->store(200000)->path($hash));
    }

    public function test_the_registered_stores_come_from_the_configuration_in_name_order(): void
    {
        config(['anvil.transfer.file_stores' => null]);
        $this->assertSame([], FileStores::all());

        config(['anvil.transfer.file_stores' => ['zeta' => ['max_bytes' => 5], 'attachments' => ['max_bytes' => 10485760]]]);

        $stores = FileStores::all();
        $this->assertSame(['attachments', 'zeta'], array_keys($stores));
        $this->assertSame(10485760, $stores['attachments']->maxBytes);
        $this->assertSame(5, FileStores::find('zeta')?->maxBytes);
        $this->assertNull(FileStores::find('other'));
    }

    public function test_books_registers_the_documents_and_receipts_stores(): void
    {
        $this->assertSame(['documents', 'receipts'], array_keys(FileStores::all()));
        $this->assertSame(10485760, FileStores::find('documents')?->maxBytes);
        $this->assertSame(10485760, FileStores::find('receipts')?->maxBytes);
    }

    /** @return array<string, array{0: mixed}> */
    public static function wrongConfigurations(): array
    {
        return [
            'a name with a capital' => [['Receipts' => ['max_bytes' => 5]]],
            'a name with a dot' => [['re.ceipts' => ['max_bytes' => 5]]],
            'a folder the platform uses' => [['backups' => ['max_bytes' => 5]]],
            'the folder stored files travel in' => [['files' => ['max_bytes' => 5]]],
            'no limit' => [['receipts' => []]],
            'a limit of nothing' => [['receipts' => ['max_bytes' => 0]]],
            'a limit above 1 GiB' => [['receipts' => ['max_bytes' => FileStores::MAX_FILE_BYTES + 1]]],
            'a limit as text' => [['receipts' => ['max_bytes' => '5']]],
            'not a list' => ['receipts'],
        ];
    }

    #[DataProvider('wrongConfigurations')]
    public function test_a_wrong_configuration_is_a_mistake_in_the_product(mixed $configured): void
    {
        config(['anvil.transfer.file_stores' => $configured]);

        $this->expectException(LogicException::class);
        FileStores::all();
    }
}
