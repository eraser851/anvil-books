<?php

namespace Tests\Unit;

use Anvil\Platform\InstallState;
use Anvil\Platform\StorageException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StartsUninstalled;
use Tests\TestCase;

/**
 * The install marker: install.json in the data folder.
 */
class InstallStateTest extends TestCase
{
    use StartsUninstalled;

    private function state(): InstallState
    {
        return new InstallState;
    }

    public function test_a_fresh_data_folder_is_not_installed(): void
    {
        $this->assertFalse($this->state()->isInstalled());
        $this->assertNull($this->state()->marker());
    }

    public function test_the_marker_is_install_json_in_the_configured_data_folder(): void
    {
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'install.json', $this->state()->path());
    }

    public function test_marking_installed_writes_the_time_and_the_product_key(): void
    {
        $before = time();
        $this->state()->markInstalled();

        $this->assertTrue($this->state()->isInstalled());

        $data = json_decode((string) file_get_contents($this->state()->path()), true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(['installed_at', 'product'], array_keys($data));
        $this->assertSame('books', $data['product']);
        $this->assertEqualsWithDelta($before, strtotime($data['installed_at']), 5);
        $this->assertStringEndsWith('Z', $data['installed_at']);
        $this->assertSame($data, $this->state()->marker());
    }

    public function test_marking_installed_creates_the_data_folder_if_it_is_missing(): void
    {
        config(['anvil.data_dir' => $this->dataDirectory().DIRECTORY_SEPARATOR.'new'.DIRECTORY_SEPARATOR.'deeper']);

        $this->state()->markInstalled();

        $this->assertTrue($this->state()->isInstalled());
    }

    public function test_marking_installed_twice_just_replaces_the_marker(): void
    {
        $this->state()->markInstalled();
        $this->state()->markInstalled();

        $this->assertTrue($this->state()->isInstalled());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
        $this->assertCount(1, glob($this->dataDirectory().DIRECTORY_SEPARATOR.'*') ?: []);
    }

    public function test_a_marker_for_another_product_does_not_count(): void
    {
        file_put_contents($this->state()->path(), json_encode(['installed_at' => '2026-10-16T12:00:00Z', 'product' => 'keep']));

        $this->assertFalse($this->state()->isInstalled());
        // It is still a readable marker; it just belongs to someone else.
        $this->assertSame('keep', $this->state()->marker()['product']);
    }

    public function test_the_product_is_compared_with_the_configured_product(): void
    {
        $this->state()->markInstalled();
        config(['anvil.product' => 'keep']);

        $this->assertFalse($this->state()->isInstalled());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableMarkers(): array
    {
        return [
            'empty' => [''],
            'not json' => ['{ not json'],
            'a number' => ['42'],
            'a list' => ['["installed_at","product"]'],
            'no time' => ['{"product":"books"}'],
            'no product' => ['{"installed_at":"2026-10-16T12:00:00Z"}'],
            'an empty time' => ['{"installed_at":"","product":"books"}'],
            'an empty product' => ['{"installed_at":"2026-10-16T12:00:00Z","product":""}'],
            'a time that is not text' => ['{"installed_at":1760616000,"product":"books"}'],
            'a product that is not text' => ['{"installed_at":"2026-10-16T12:00:00Z","product":["books"]}'],
        ];
    }

    #[DataProvider('unusableMarkers')]
    public function test_a_damaged_marker_means_not_installed(string $content): void
    {
        file_put_contents($this->state()->path(), $content);

        $this->assertFalse($this->state()->isInstalled());
        $this->assertNull($this->state()->marker());
    }

    public function test_a_marker_that_is_far_too_large_is_ignored(): void
    {
        file_put_contents($this->state()->path(), json_encode(['installed_at' => '2026-10-16T12:00:00Z', 'product' => 'books', 'padding' => str_repeat('x', 10000)]));

        $this->assertFalse($this->state()->isInstalled());
    }

    public function test_a_folder_named_install_json_is_not_a_marker(): void
    {
        mkdir($this->state()->path());

        $this->assertFalse($this->state()->isInstalled());
    }

    public function test_a_marker_that_cannot_be_written_throws_a_plain_error(): void
    {
        $blocker = $this->dataDirectory().DIRECTORY_SEPARATOR.'a-file';
        file_put_contents($blocker, 'x');
        config(['anvil.data_dir' => $blocker.DIRECTORY_SEPARATOR.'data']);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The data folder could not be created.');

        $this->state()->markInstalled();
    }

    public function test_the_container_can_build_it(): void
    {
        $this->assertInstanceOf(InstallState::class, app(InstallState::class));
    }
}
