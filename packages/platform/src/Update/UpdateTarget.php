<?php

namespace Anvil\Platform\Update;

/**
 * The kind of computer a package is for: the platform ("windows" or "linux") and
 * the processor ("x86_64" or "aarch64"). A package names both in its manifest,
 * and the updater installs only a package made for the computer it runs on.
 *
 * current() reads them from PHP. The container hands out current(); a test binds
 * another one to pretend to be the other platform.
 */
final class UpdateTarget
{
    public const PLATFORMS = ['windows', 'linux'];

    public const ARCHES = ['x86_64', 'aarch64'];

    public function __construct(
        public readonly ?string $platform,
        public readonly ?string $arch,
    ) {}

    /** This computer. A platform or processor the desktop app is not built for is null. */
    public static function current(): self
    {
        $platform = match (PHP_OS_FAMILY) {
            'Windows' => 'windows',
            'Linux' => 'linux',
            default => null,
        };

        return new self($platform, self::normalizeArch(php_uname('m')));
    }

    /** "AMD64" (Windows), "x86_64" and "x64" are x86_64; "aarch64" and "arm64" are aarch64; anything else is null. */
    public static function normalizeArch(string $machine): ?string
    {
        return match (strtolower(trim($machine))) {
            'x86_64', 'amd64', 'x64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
    }

    /** Whether the desktop app is built for this platform and processor at all. */
    public function isSupported(): bool
    {
        return $this->platform !== null && $this->arch !== null;
    }

    public function label(): string
    {
        return ($this->platform ?? 'an unsupported system').' '.($this->arch ?? 'on an unsupported processor');
    }
}
