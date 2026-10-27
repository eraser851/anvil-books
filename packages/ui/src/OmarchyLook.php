<?php

namespace Anvil\Ui;

/**
 * The current Omarchy theme as read (see Omarchy): its name, the six colors read,
 * and the theme made from them.
 */
final class OmarchyLook
{
    /**
     * @param  array{background: string, foreground: string, blue: string, green: string, yellow: string, red: string}  $colors  as read
     */
    public function __construct(
        public readonly string $name,
        public readonly array $colors,
        public readonly DerivedTheme $theme,
    ) {}

    /** light or dark: the Omarchy theme's own. */
    public function mode(): string
    {
        return $this->theme->only ?? 'dark';
    }

    /**
     * A fingerprint of the colors read and of the derivation rules. The
     * stylesheet's address carries it, so a changed Omarchy theme gets a new one.
     */
    public function hash(): string
    {
        return substr(hash('sha256', ThemeDeriver::VERSION.'|'.$this->name.'|'.json_encode($this->colors)), 0, 12);
    }

    /**
     * What each color read became, for the Appearance page: [key, label, read, used, what it is for].
     *
     * @return list<array{key: string, label: string, read: string, used: string, use: string}>
     */
    public function rows(): array
    {
        $map = [
            'background' => ['Background', 'surface', 'the page'],
            'foreground' => ['Foreground', 'ink', 'body text'],
            'blue' => ['Blue', 'accent', 'the accent'],
            'green' => ['Green', 'success', 'paid, done'],
            'yellow' => ['Yellow', 'warning', 'needs attention'],
            'red' => ['Red', 'danger', 'overdue, errors'],
        ];

        $rows = [];

        foreach ($map as $key => [$label, $token, $use]) {
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'read' => $this->colors[$key],
                'used' => $this->theme->tokens($this->mode())[$token],
                'use' => $use,
            ];
        }

        return $rows;
    }

    /**
     * The stylesheet: the theme under [data-palette="omarchy"], and the swatches the
     * Appearance page shows (the color read and the color used), as classes, since a
     * page may carry no inline style.
     */
    public function css(): string
    {
        $css = $this->theme->css(Palettes::OMARCHY, 'Follow Omarchy: the theme "'.$this->name.'"');

        foreach ($this->rows() as $row) {
            $css .= '.om-src-'.$row['key'].' { background: '.$row['read']."; }\n";
            $css .= '.om-use-'.$row['key'].' { background: '.$row['used']."; }\n";
        }

        return $css;
    }
}
