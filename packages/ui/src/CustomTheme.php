<?php

namespace Anvil\Ui;

use InvalidArgumentException;

/**
 * A person's choices for the custom theme. Always valid: the constructor
 * refuses anything the deriver would not accept.
 */
final class CustomTheme
{
    private function __construct(
        public readonly string $accent,
        public readonly ?string $sidebar,
        public readonly string $tone,
        public readonly string $heading,
        public readonly string $corners,
    ) {}

    /**
     * @param  string|null  $sidebar  hex color, or null/empty for none
     *
     * @throws InvalidArgumentException when a value is not allowed
     */
    public static function make(
        string $accent,
        ?string $sidebar = null,
        string $tone = 'neutral',
        string $heading = 'inter',
        string $corners = 'soft',
    ): self {
        if (! Color::isHex($accent)) {
            throw new InvalidArgumentException('The accent must be a hex color.');
        }

        if ($sidebar !== null && trim($sidebar) !== '' && ! Color::isHex($sidebar)) {
            throw new InvalidArgumentException('The sidebar must be a hex color or empty.');
        }

        if (! in_array($tone, ThemeDeriver::TONES, true)) {
            throw new InvalidArgumentException('The tone must be cool, neutral or warm.');
        }

        if (! isset(ThemeDeriver::HEADING_FONTS[$heading])) {
            throw new InvalidArgumentException('Unknown heading font.');
        }

        if (! isset(ThemeDeriver::CORNERS[$corners])) {
            throw new InvalidArgumentException('The corners must be square, soft or round.');
        }

        return new self(
            Color::normalize($accent),
            $sidebar === null || trim($sidebar) === '' ? null : Color::normalize($sidebar),
            $tone,
            $heading,
            $corners,
        );
    }

    /**
     * Read choices from an array (for example the decoded cookie).
     * Returns null if anything is missing or not allowed.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $accent = $data['accent'] ?? null;
        $sidebar = $data['sidebar'] ?? null;
        $tone = $data['tone'] ?? null;
        $heading = $data['heading'] ?? null;
        $corners = $data['corners'] ?? null;

        if (! is_string($accent) || ! is_string($tone) || ! is_string($heading) || ! is_string($corners)) {
            return null;
        }

        if ($sidebar !== null && ! is_string($sidebar)) {
            return null;
        }

        try {
            return self::make($accent, $sidebar, $tone, $heading, $corners);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Read choices from JSON text. Returns null if the text is empty, broken or not allowed. */
    public static function fromJson(mixed $json): ?self
    {
        if (! is_string($json) || $json === '' || strlen($json) > 2000) {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) ? self::fromArray($data) : null;
    }

    /**
     * @return array{accent: string, sidebar: string|null, tone: string, heading: string, corners: string}
     */
    public function toArray(): array
    {
        return [
            'accent' => $this->accent,
            'sidebar' => $this->sidebar,
            'tone' => $this->tone,
            'heading' => $this->heading,
            'corners' => $this->corners,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES);
    }

    /**
     * A short fingerprint of the choices and of the derivation rules. The
     * stylesheet address carries it, so a changed choice gets a new address
     * and an old copy is never reused.
     */
    public function hash(): string
    {
        return substr(hash('sha256', ThemeDeriver::VERSION.'|'.$this->toJson()), 0, 12);
    }

    /** The full theme for these choices. */
    public function derive(): DerivedTheme
    {
        return ThemeDeriver::derive($this->accent, $this->sidebar, $this->tone, $this->heading, $this->corners);
    }
}
